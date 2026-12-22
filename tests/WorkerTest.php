<?php

namespace Laravel\Octane\Tests;

use Exception;
use Illuminate\Http\Request;
use Laravel\Octane\Events\OperationReleased;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Monolog\Handler\TestHandler;
use stdClass;
use Symfony\Component\Process\Process;
use WeakReference;

class WorkerTest extends TestCase
{
    public function test_worker_can_dispatch_request_to_application_and_returns_responses_to_client()
    {
        [$app, $worker, $client] = $this->createOctaneContext([
            Request::create('/first', 'GET'),
            Request::create('/second', 'GET'),
        ]);

        $app['router']->get('/first', fn () => 'First Response');
        $app['router']->get('/second', fn () => 'Second Response');

        $worker->run();

        $this->assertCount(2, $client->responses);
        $this->assertEquals('First Response', $client->responses[0]->getContent());
        $this->assertEquals('Second Response', $client->responses[1]->getContent());
    }

    public function test_worker_releases_the_request_once_it_is_handled()
    {
        [$app, $worker, $client] = $this->createOctaneContext([
            Request::create('/', 'GET'),
        ]);

        $app['router']->get('/', function () {
            auth()->guard();

            return 'Hello World';
        });

        $client->requests[0]->attributes->set('payload', $payload = new stdClass);
        $released = WeakReference::create($payload);
        unset($payload);

        $this->assertNotNull($released->get());

        $worker->run();

        $this->assertEquals('Hello World', $client->responses[0]->getContent());
        $this->assertNotNull($released->get());

        $client->requests = [];

        $this->assertNull($released->get());
    }

    public function test_worker_reports_exceptions_thrown_by_operation_released_listeners()
    {
        [$app, $worker] = $this->createOctaneContext([]);

        $app['events']->listen(OperationReleased::class, function () {
            throw new Exception('Released');
        });

        $exception = null;

        $app['events']->forget(WorkerErrorOccurred::class);
        $app['events']->listen(WorkerErrorOccurred::class, function ($event) use (&$exception) {
            $exception = $event->exception;
        });

        $worker->operationReleased();

        $this->assertInstanceOf(Exception::class, $exception);
        $this->assertSame('Released', $exception->getMessage());
    }

    public function test_worker_can_report_exceptions_after_handling_a_request()
    {
        [$app, $worker] = $this->createOctaneContext([
            Request::create('/', 'GET'),
        ]);

        $app['config']->set('logging.default', 'test');
        $app['config']->set('logging.channels.test', ['driver' => 'monolog', 'handler' => TestHandler::class]);

        $app['router']->get('/', function () {
            logger('Handling request');

            return 'Hello World';
        });

        $worker->run();

        report(new Exception('Thrown between requests'));

        $this->assertTrue($app['log']->channel('test')->getLogger()->getHandlers()[0]->hasErrorThatContains('Thrown between requests'));
    }

    public function test_worker_can_dispatch_task_to_application_and_returns_responses_to_client()
    {
        [$app, $worker, $client] = $this->createOctaneContext([
            fn () => 'foo',
            fn () => 'bar',
            function () {
            },
        ]);

        $responses = $worker->runTasks();

        $this->assertEquals('foo', $responses[0]->result);
        $this->assertEquals('bar', $responses[1]->result);
        $this->assertNull($responses[2]->result);
    }

    public function test_worker_can_dispatch_ticks_to_application_and_returns_responses_to_client()
    {
        [$app, $worker, $client] = $this->createOctaneContext([
            null,
            null,
        ]);

        $worker->runTicks();

        $this->assertTrue(true);
    }

    public function test_worker_doesnt_throw_buffer_error()
    {
        [$app, $worker, $client] = $this->createOctaneContext([
            Request::create('/test'),
        ]);

        $app['router']->get('/test', function () {
            $baselineBufferLevel = ob_get_level();

            while (ob_get_level() > $baselineBufferLevel) {
                ob_end_clean();
            }

            return 'Test Response';
        });

        $worker->run();

        $this->assertCount(1, $client->responses);
        $this->assertEquals('Test Response', $client->responses[0]->getContent());
    }

    public function test_worker_cleans_up_output_buffers_when_request_throws_uncaught_exception()
    {
        [$app, $worker] = $this->createOctaneContext([
            Request::create('/first', 'GET'),
            Request::create('/second', 'GET'),
        ]);

        $app['events']->listen(RequestReceived::class, function () {
            echo 'partial output';
            ob_start();
            echo 'nested output';

            throw new Exception('Uncaught worker failure');
        });

        $exceptions = [];

        $app['events']->forget(WorkerErrorOccurred::class);
        $app['events']->listen(WorkerErrorOccurred::class, function ($event) use (&$exceptions) {
            $exceptions[] = $event->exception->getMessage();
        });

        $initialBufferLevel = ob_get_level();

        $worker->run();

        $this->assertSame(['Uncaught worker failure', 'Uncaught worker failure'], $exceptions);
        $this->assertSame($initialBufferLevel, ob_get_level());
    }

    public function test_worker_aborts_when_request_output_buffer_cannot_be_closed()
    {
        $process = new Process([PHP_BINARY, __DIR__.'/fixtures/worker-output-buffer-cleanup.php']);
        $process->setTimeout(10);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('RESULT stub_calls=1 requests=1 operation_released=0 stopped=1', $process->getErrorOutput());
        $this->assertStringContainsString('"type":"shutdown"', $process->getErrorOutput());
        $this->assertStringContainsString('OutputBufferCleanupException', $process->getErrorOutput());
        $this->assertStringContainsString('Unable to clean up output buffers created while handling the request.', $process->getErrorOutput());
        $this->assertStringNotContainsString('Target class [config] does not exist.', $process->getErrorOutput());
        $this->assertStringNotContainsString('Internal Server Error', $process->getOutput());
    }
}
