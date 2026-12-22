<?php

namespace Laravel\Octane\Tests;

use Exception;
use InvalidArgumentException;
use Laravel\Octane\Exceptions\DdException;
use Laravel\Octane\Exceptions\TaskException;
use Laravel\Octane\Exceptions\TaskExceptionResult;
use Laravel\Octane\Exceptions\TaskTimeoutException;
use Laravel\Octane\Swoole\SwooleTaskDispatcher;
use Laravel\Octane\Swoole\TaskResult;
use Mockery;
use Orchestra\Testbench\TestCase;
use Swoole\Http\Server;

class SwooleTaskDispatcherTest extends TestCase
{
    public function test_tasks_can_only_be_resolved_via_server_context()
    {
        $dispatcher = new SwooleTaskDispatcher();

        $this->expectException(InvalidArgumentException::class);

        $dispatcher->resolve(['first' => fn () => 1]);
    }

    public function test_tasks_can_only_be_dispatched_via_server_context()
    {
        $dispatcher = new SwooleTaskDispatcher();

        $this->expectException(InvalidArgumentException::class);

        $dispatcher->dispatch(['first' => fn () => 1]);
    }

    public function test_resolving_tasks_may_timeout()
    {
        $dispatcher = new SwooleTaskDispatcher();

        $this->instance(Server::class, Mockery::mock(Server::class, function ($mock) {
            $mock->shouldReceive('taskWaitMulti')
                ->with(\Mockery::any(), 2)
                ->once()
                ->andReturn(false);
        }));

        $this->expectException(TaskTimeoutException::class);
        $this->expectExceptionMessage('Task timed out after 2000 milliseconds.');

        $dispatcher->resolve(['first' => fn () => 1], 2000);
    }

    public function test_resolving_tasks_propagate_exceptions()
    {
        $dispatcher = new SwooleTaskDispatcher();

        $this->instance(Server::class, Mockery::mock(Server::class, function ($mock) {
            $mock->shouldReceive('taskWaitMulti')
                ->once()
                ->andReturn([TaskExceptionResult::from(new Exception('Something went wrong'))]);
        }));

        $this->expectException(TaskException::class);
        $this->expectExceptionMessage('Something went wrong');

        $dispatcher->resolve(['first' => fn () => 1]);
    }

    public function test_resolving_tasks_propagate_dd_calls()
    {
        $dispatcher = new SwooleTaskDispatcher();

        $this->instance(Server::class, Mockery::mock(Server::class, function ($mock) {
            $mock->shouldReceive('taskWaitMulti')
                ->once()
                ->andReturn([TaskExceptionResult::from(
                    new DdException(['foo' => 'bar'])
                )]);
        }));

        $this->expectException(DdException::class);
        $this->expectExceptionMessage(json_encode(['foo' => 'bar']));

        $dispatcher->resolve([
            'first' => fn () => throw new DdException(['foo' => 'bar']),
        ]);
    }

    public function test_dispatching_tasks_do_not_propagate_exceptions()
    {
        $dispatcher = new SwooleTaskDispatcher();

        $this->instance(Server::class, Mockery::mock(Server::class, function ($mock) {
            $mock->shouldReceive('task')
                ->once();
        }));

        $dispatcher->dispatch(['first' => fn () => throw new Exception('Something went wrong.')]);
    }

    public function test_tasks_can_be_resolved()
    {
        $dispatcher = new SwooleTaskDispatcher();

        $this->instance(Server::class, Mockery::mock(Server::class, function ($mock) {
            $mock->shouldReceive('taskWaitMulti')
                ->once()
                ->andReturn([new TaskResult(1), new TaskResult(2)]);
        }));

        $this->assertEquals([
            'first' => 1,
            'second' => 2,
        ], $dispatcher->resolve([
            'first' => fn () => 1,
            'second' => fn () => 2,
        ]));
    }

    public function test_tasks_that_did_not_finish_resolve_to_false()
    {
        $dispatcher = new SwooleTaskDispatcher();

        // Swoole 6.1+ returns false for a task it could not dispatch, and 6.3+ also for a task that timed out.
        // Earlier versions leave a timed-out task out of the results.
        $this->instance(Server::class, Mockery::mock(Server::class, function ($mock) {
            $mock->shouldReceive('taskWaitMulti')
                ->once()
                ->andReturn([0 => new TaskResult(1), 1 => false]);
        }));

        $this->assertSame([
            'first' => 1,
            'second' => false,
            'third' => false,
        ], $dispatcher->resolve([
            'first' => fn () => 1,
            'second' => fn () => 2,
            'third' => fn () => 3,
        ]));
    }

    public function test_tasks_are_passed_to_swoole_as_a_list()
    {
        $dispatcher = new SwooleTaskDispatcher();

        $this->instance(Server::class, Mockery::mock(Server::class, function ($mock) {
            $mock->shouldReceive('taskWaitMulti')
                ->with(Mockery::on(fn ($tasks) => array_is_list($tasks) && count($tasks) === 2), Mockery::any())
                ->once()
                ->andReturn([new TaskResult(1), new TaskResult(2)]);
        }));

        $this->assertEquals([
            'first' => 1,
            'second' => 2,
        ], $dispatcher->resolve([
            'first' => fn () => 1,
            'second' => fn () => 2,
        ]));
    }
}
