<?php

namespace Laravel\Octane\Tests;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Pipeline\Hub;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Notifications\ChannelManager;
use Laravel\Octane\Events\RequestHandled;
use Laravel\Octane\Events\WorkerErrorOccurred;
use RuntimeException;

class ManagersAfterOperationTest extends TestCase
{
    public function test_managers_are_given_the_worker_application_back_after_a_request()
    {
        [$app, $worker] = $this->createOctaneContext([
            Request::create('/first', 'GET'),
        ]);

        $this->resolveManagers($app);

        $app['router']->get('/first', fn () => 'ok');

        $worker->run();

        $this->assertManagersHold($app);
    }

    public function test_managers_are_given_the_worker_application_back_after_a_failed_request()
    {
        [$app, $worker, $client] = $this->createOctaneContext([
            Request::create('/first', 'GET'),
        ]);

        $this->resolveManagers($app);

        // Fail after the kernel has handled the request, so the worker's own
        // error handling runs instead of the exception handler.
        $app['events']->listen(RequestHandled::class, function () {
            throw new RuntimeException('Fails outside the kernel.');
        });
        $app['events']->forget(WorkerErrorOccurred::class);

        $app['router']->get('/first', fn () => 'ok');

        $bufferLevel = ob_get_level();

        $worker->run();

        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }

        $this->assertCount(1, $client->errors);

        $this->assertManagersHold($app);
    }

    public function test_managers_are_given_the_worker_application_back_after_a_task()
    {
        [$app, $worker] = $this->createOctaneContext([
            fn () => 'ok',
        ]);

        $this->resolveManagers($app);

        $worker->runTasks();

        $this->assertManagersHold($app);
    }

    public function test_managers_are_given_the_worker_application_back_after_a_tick()
    {
        [$app, $worker] = $this->createOctaneContext([
            fn () => 'ok',
        ]);

        $this->resolveManagers($app);

        $worker->runTicks();

        $this->assertManagersHold($app);
    }

    public function test_the_log_manager_can_still_log_after_a_request()
    {
        [$app, $worker] = $this->createOctaneContext([
            Request::create('/first', 'GET'),
        ]);

        $app['log'];

        $app['router']->get('/first', fn () => 'ok');

        $worker->run();

        // A fatal error raised between requests is reported through the log
        // manager by the shutdown handler, which runs after the sandbox flush.
        $this->assertSame($app['config']['logging.default'], $app['log']->getDefaultDriver());
    }

    protected function resolveManagers(Application $app): void
    {
        foreach (['log', 'auth', 'cache', 'db', 'filesystem', 'queue', 'mail.manager', 'validator', 'view', Gate::class, Hub::class, ChannelManager::class] as $abstract) {
            $app[$abstract];
        }
    }

    protected function assertManagersHold(Application $app): void
    {
        $application = fn () => $this->app;
        $container = fn () => $this->container;

        foreach (['log', 'auth', 'cache', 'db', 'filesystem', 'queue', 'mail.manager'] as $manager) {
            $this->assertSame($app, $application->call($app[$manager]), "The [{$manager}] manager holds the flushed sandbox.");
        }

        foreach (['router', 'validator', Gate::class, Hub::class, ChannelManager::class] as $holder) {
            $this->assertSame($app, $container->call($app[$holder]), "The [{$holder}] holds the flushed sandbox.");
        }

        $this->assertSame($app, $app['view']->getContainer());
        $this->assertSame($app, $app['view']->getShared()['app']);
    }
}
