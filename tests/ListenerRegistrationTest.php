<?php

namespace Laravel\Octane\Tests;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Queue;
use Laravel\Octane\OctaneServiceProvider;

class ListenerRegistrationTest extends TestCase
{
    public function test_listeners_are_called_in_order()
    {
        $app = $this->bootWithListeners([
            ListenerRegistrationFirst::class,
            ListenerRegistrationQueued::class,
            ListenerRegistrationSecond::class,
            ListenerRegistrationFirst::class,
        ]);

        Queue::fake();

        $app[Dispatcher::class]->dispatch($event = new ListenerRegistrationEvent);

        $this->assertSame(['first', 'second'], $event->calls);
        Queue::assertPushed(\Illuminate\Events\CallQueuedListener::class, 1);
    }

    public function test_returning_false_stops_propagation()
    {
        $app = $this->bootWithListeners([
            ListenerRegistrationFirst::class,
            ListenerRegistrationHalting::class,
            ListenerRegistrationSecond::class,
        ]);

        $app[Dispatcher::class]->dispatch($event = new ListenerRegistrationEvent);

        $this->assertSame(['first', 'halting'], $event->calls);
    }

    public function test_shared_listeners_are_resolved_once()
    {
        $app = $this->bootWithListeners([ListenerRegistrationCounting::class, ListenerRegistrationShared::class]);
        $app->singleton(ListenerRegistrationShared::class);

        ListenerRegistrationCounting::$instances = 0;
        ListenerRegistrationShared::$instances = 0;

        $app[Dispatcher::class]->dispatch(new ListenerRegistrationEvent);
        $app[Dispatcher::class]->dispatch(new ListenerRegistrationEvent);

        $this->assertSame(2, ListenerRegistrationCounting::$instances);
        $this->assertSame(1, ListenerRegistrationShared::$instances);
    }

    protected function bootWithListeners(array $listeners)
    {
        $app = $this->createApplication();

        $app['config']->set('octane.listeners', [ListenerRegistrationEvent::class => $listeners]);

        $app->register(new OctaneServiceProvider($app), force: true);

        return $app;
    }
}

class ListenerRegistrationEvent
{
    public array $calls = [];
}

class ListenerRegistrationFirst
{
    public function handle(ListenerRegistrationEvent $event): void
    {
        $event->calls[] = 'first';
    }
}

class ListenerRegistrationSecond
{
    public function handle(ListenerRegistrationEvent $event): void
    {
        $event->calls[] = 'second';
    }
}

class ListenerRegistrationHalting
{
    public function handle(ListenerRegistrationEvent $event): bool
    {
        $event->calls[] = 'halting';

        return false;
    }
}

class ListenerRegistrationQueued implements ShouldQueue
{
    public function handle(ListenerRegistrationEvent $event): void
    {
        $event->calls[] = 'queued';
    }
}

class ListenerRegistrationCounting
{
    public static int $instances = 0;

    public function __construct()
    {
        static::$instances++;
    }

    public function handle(ListenerRegistrationEvent $event): void
    {
    }
}

class ListenerRegistrationShared
{
    public static int $instances = 0;

    public function __construct()
    {
        static::$instances++;
    }

    public function handle(ListenerRegistrationEvent $event): void
    {
    }
}
