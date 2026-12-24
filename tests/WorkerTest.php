<?php

namespace Laravel\Octane\Tests;

use Exception;
use Illuminate\Http\Request;
use Laravel\Octane\Events\OperationReleased;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Monolog\Handler\TestHandler;
use stdClass;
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

    public function test_worker_handles_exception_thrown_by_output_buffer_callback()
    {
        [$app, $worker, $client] = $this->createOctaneContext([
            Request::create('/test', 'GET'),
        ]);

        $app['events']->listen(RequestReceived::class, function () {
            ob_start(function () {
                throw new Exception('from callback');
            });

            echo 'x';

            throw new Exception('original');
        });

        $exceptions = [];

        $app['events']->forget(WorkerErrorOccurred::class);
        $app['events']->listen(WorkerErrorOccurred::class, function ($event) use (&$exceptions) {
            $exceptions[] = $event->exception->getMessage();
        });

        $initialBufferLevel = ob_get_level();

        $worker->run();

        $this->assertCount(1, $client->errors);
        $this->assertSame(['original'], $exceptions);
        $this->assertSame($initialBufferLevel, ob_get_level());
    }
}
