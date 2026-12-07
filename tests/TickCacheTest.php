<?php

namespace Laravel\Octane\Tests;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\Swoole\InvokeTickCallable;

class TickCacheTest extends TestCase
{
    public function test_ticks_can_be_registered_and_invoked_without_the_octane_cache()
    {
        $app = $this->createApplication();
        $app['config']->set('octane.cache', false);
        $app->instance('cache', new CacheManager($app));
        Cache::clearResolvedInstance('cache');
        $app->register(new OctaneServiceProvider($app));
        $app->boot();

        $calls = 0;
        $tick = $app['octane']->tick('metrics', function () use (&$calls) {
            $calls++;
        }, 10);

        $tick();
        $tick();

        $this->assertSame(1, $calls);
        $this->assertSame($app['octane.tickCache'], $app['octane.tickCache']);
    }

    public function test_separate_tick_listeners_share_the_timestamp_table()
    {
        if (! extension_loaded('openswoole') && ! extension_loaded('swoole')) {
            $this->markTestSkipped('Require openswoole/swoole extension');
        }

        $serverState = ['octaneConfig' => ['cache' => false]];
        $table = require __DIR__.'/../bin/createSwooleTickCacheTable.php';
        $calls = 0;
        $callback = function () use (&$calls) {
            $calls++;
        };

        $listeners = [];

        foreach (range(1, 2) as $worker) {
            $app = $this->createApplication();
            $app['config']->set('octane.cache', false);
            $app->instance('octane.tickCacheTable', $table);
            $app->register(new OctaneServiceProvider($app));
            $app->boot();

            $listeners[] = new InvokeTickCallable('shared', $callback, 10, false,
                $app['octane.tickCache'], $app->make(ExceptionHandler::class));
        }

        try {
            Carbon::setTestNow(now());
            $listeners[0]();
            Carbon::setTestNow(now()->addSeconds(5));
            $listeners[1]();
            $this->assertSame(0, $calls);

            Carbon::setTestNow(now()->addSeconds(5));
            $listeners[1]();
            $listeners[0]();
            $this->assertSame(1, $calls);
        } finally {
            Carbon::setTestNow();
        }
    }
}
