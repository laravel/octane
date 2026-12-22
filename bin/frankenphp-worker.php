<?php

use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Exceptions\OutputBufferCleanupException;
use Laravel\Octane\FrankenPhp\FrankenPhpClient;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Stream;
use Laravel\Octane\Worker;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\HttpFoundation\Response;

if ((! ($_SERVER['FRANKENPHP_WORKER'] ?? false)) || ! function_exists('frankenphp_handle_request')) {
    echo 'FrankenPHP must be in worker mode to use this script.';

    exit(1);
}

ignore_user_abort(true);

$basePath = require __DIR__.'/bootstrap.php';

/*
|--------------------------------------------------------------------------
| Start The Octane Worker
|--------------------------------------------------------------------------
|
| Next we will start the Octane worker, which is a long running process to
| handle incoming requests to the application. This worker will be used
| by FrankenPHP to serve an entire Laravel application at high speed.
|
*/

$frankenPhpClient = new FrankenPhpClient();

try {
    $worker = tap(new Worker(
        new ApplicationFactory($basePath), $frankenPhpClient
    ))->boot();
} catch (Throwable $e) {
    try {
        $container = Container::getInstance();

        if ($container && $container->bound(ExceptionHandler::class)) {
            $container->make(ExceptionHandler::class)
                ->renderForConsole(new ConsoleOutput, $e);
        } else {
            Stream::throwable($e);
        }
    } catch (Throwable) {
        Stream::throwable($e);
    }

    exit(1);
}

$requestCount = 0;
$workerShouldExit = false;
$debugMode = $_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? 'false';
$maxRequests = $_ENV['MAX_REQUESTS'] ?? $_SERVER['MAX_REQUESTS'] ?? 1000;
$requestMaxExecutionTime = $_ENV['REQUEST_MAX_EXECUTION_TIME'] ?? $_SERVER['REQUEST_MAX_EXECUTION_TIME'] ?? null;

if (PHP_OS_FAMILY === 'Linux' && ! is_null($requestMaxExecutionTime)) {
    set_time_limit((int) $requestMaxExecutionTime);
}

try {
    $handleRequest = static function () use ($worker, $frankenPhpClient, $debugMode, &$workerShouldExit) {
        try {
            [$request, $context] = $frankenPhpClient->marshalRequest(new RequestContext());

            $worker->handle($request, $context);
        } catch (Throwable $e) {
            if ($e instanceof OutputBufferCleanupException) {
                $workerShouldExit = true;

                if ($worker) {
                    report($e);
                }

                Stream::shutdown($e);

                return;
            }

            if ($worker) {
                report($e);
            }

            $response = new Response(
                $debugMode === 'true' ? (string) $e : 'Internal Server Error',
                500,
                [
                    'Status' => '500 Internal Server Error',
                    'Content-Type' => 'text/plain',
                ],
            );

            $response->send();

            Stream::shutdown($e);
        }
    };

    while ($requestCount < $maxRequests && @frankenphp_handle_request($handleRequest)) {
        $requestCount++;

        if ($workerShouldExit) {
            break;
        }

        $worker->operationReleased();
    }
} finally {
    $worker?->terminate();

    gc_collect_cycles();
}
