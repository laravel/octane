<?php

namespace Laravel\Octane\Testing;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Lottery;
use Illuminate\Support\Once;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use Illuminate\View\Component;
use Laravel\Octane\CurrentApplication;
use Laravel\Octane\Events\RequestReceived;
use ReflectionClass;

trait WithApplicationSandbox
{
    /**
     * The root application instance, which is booted for the first test.
     */
    private static ?Application $rootApplication = null;

    /**
     * The root application and its services, each with the properties it had after booting.
     *
     * @var array<int, array{object, array<string, mixed>}>
     */
    private static array $rootState = [];

    /**
     * The morph map the application registered while booting.
     *
     * @var array<string, class-string<\Illuminate\Database\Eloquent\Model>>
     */
    private static array $rootMorphMap = [];

    /**
     * The resource wrapper the application configured while booting.
     */
    private static ?string $rootResourceWrapper = null;

    /**
     * The booted models, their callbacks and their global scopes, as they were after booting.
     *
     * @var array{array<class-string, bool>, array<class-string, array<int, \Closure>>, array<class-string, array<string, mixed>>}
     */
    private static array $rootModels = [[], [], []];

    /**
     * The routes that were matched during the current test.
     *
     * @var array<int, \Illuminate\Routing\Route>
     */
    private static array $matchedRoutes = [];

    /**
     * Refresh the application instance.
     */
    protected function refreshApplication(): void
    {
        if (! self::$rootApplication || Container::getInstance() !== self::$rootApplication) {
            $this->rememberRootApplication($this->createApplication());
        }

        CurrentApplication::set($sandbox = clone self::$rootApplication);

        $this->prepareSandbox(self::$rootApplication, $sandbox);

        $this->app = $sandbox;
    }

    /**
     * Remember the root application and the state to reset it to after each test.
     */
    private function rememberRootApplication(Application $app): void
    {
        $app->make('events')->listen(RouteMatched::class, function ($event) {
            self::$matchedRoutes[] = $event->route;
        });

        $app->forgetScopedInstances();

        self::$rootApplication = $app;
        self::$rootMorphMap = Relation::morphMap();
        self::$rootResourceWrapper = JsonResource::$wrap;
        self::$rootState = [];

        self::$rootModels = Closure::bind(static function () {
            return [Model::$booted, Model::$bootedCallbacks, Model::$globalScopes];
        }, null, Model::class)();

        $services = array_values((fn () => $this->instances)->call($app));
        $services[] = $routes = $app->make('router')->getRoutes();

        if ($routes instanceof CompiledRouteCollection) {
            $services[] = (fn () => $this->routes)->call($routes);
        }

        foreach ([$app, ...$services] as $service) {
            if (is_object($service) && ! (new ReflectionClass($service))->isInternal()) {
                self::$rootState[] = [$service, (fn () => get_object_vars($this))->call($service)];
            }
        }
    }

    /**
     * Prepare the sandbox as Octane does for a request, along with what only tests use.
     */
    private function prepareSandbox(Application $app, Application $sandbox): void
    {
        (new HandleExceptions)->bootstrap($sandbox);
        (new SetRequestForConsole)->bootstrap($sandbox);

        $events = $sandbox->make('events');

        $events->dispatch(new RequestReceived($app, $sandbox, $sandbox->make('request')));

        // Listeners and commands should be resolved from the sandbox, where a test may bind what they use...
        (fn () => $this->container = $sandbox)->call($events);
        (fn () => $this->app = $sandbox)->call($sandbox->make(Kernel::class));

        if ($sandbox->resolved('session')) {
            $session = $sandbox->make('session')->setContainer($sandbox)->forgetDrivers();

            (fn () => $this->config = $sandbox->make('config'))->call($session);

            $sandbox->forgetInstance('session.store');
        }

        // Models that booted along with the application stay booted, because the listeners they registered are kept...
        Closure::bind(static function ($models) {
            [Model::$booted, Model::$bootedCallbacks, Model::$globalScopes] = $models;
        }, null, Model::class)(self::$rootModels);

        Model::setEventDispatcher($events);
    }

    /**
     * Undo what a test may fake, as Octane's listeners reset what a request may change.
     */
    protected function flushState(): void
    {
        HandleExceptions::flushState($this);
        Lottery::determineResultsNormally();
        Once::flush();
        Sleep::fake(false);
        Str::resetFactoryState();
        Validator::flushState();
        WorkCommand::flushState();

        if (self::$rootApplication) {
            $this->resetRootApplication(self::$rootApplication);
        }
    }

    /**
     * Reset the root application and the services it shares with the sandbox to their state after booting.
     */
    private function resetRootApplication(Application $app): void
    {
        // Routes keep their controller, along with everything that was injected into it...
        foreach (self::$matchedRoutes as $route) {
            $route->flushController();
        }

        self::$matchedRoutes = [];

        foreach (self::$rootState as [$service, $state]) {
            (function () use ($state) {
                foreach ($state as $property => $value) {
                    if (! isset($this->{$property}) || $this->{$property} !== $value) {
                        $this->{$property} = $value;
                    }
                }
            })->call($service);
        }

        // Components remember the view factory, and inline views the view finder no longer knows...
        Component::flushCache();
        Component::forgetFactory();

        JsonResource::$wrap = self::$rootResourceWrapper;
        Relation::morphMap(self::$rootMorphMap, merge: false);

        CurrentApplication::set($app);
    }
}
