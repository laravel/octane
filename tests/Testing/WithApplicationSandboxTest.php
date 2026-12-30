<?php

namespace Laravel\Octane\Tests\Testing;

use BadMethodCallException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Session\NullSessionHandler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\Testing\WithApplicationSandbox;
use RuntimeException;
use stdClass;

use function Orchestra\Testbench\default_skeleton_path;

class WithApplicationSandboxTest extends TestCase
{
    use WithApplicationSandbox;

    public static int $timesBooted = 0;

    public function createApplication(): Application
    {
        self::$timesBooted++;

        $app = require default_skeleton_path('bootstrap/app.php');

        $app->make(Kernel::class)->bootstrap();
        $app->register(new OctaneServiceProvider($app));

        $app->instance('test.service', new CountingController);

        config(['session.driver' => 'array']);
        JsonResource::withoutWrapping();

        SandboxModel::addGlobalScope('while-booting', fn () => null);
        new SandboxModel;

        $app->make('session');

        $app->make('router')->get('/session', fn () => session()->getId().'|'.session('name'))->middleware('web');
        $app->make('router')->get('/counter', CountingController::class);
        $app->make('router')->get('/fails', fn () => throw new RuntimeException('Failed.'));

        return $app;
    }

    public function test_application_is_booted_once()
    {
        if (! method_exists(TestCase::class, 'flushState')) {
            $this->markTestSkipped('The application is only reused on Laravel 13 and later.');
        }

        $first = $this->app;
        $timesBooted = self::$timesBooted;

        $this->startNextTest();

        $this->assertSame($timesBooted, self::$timesBooted);
        $this->assertNotSame($first, $this->app);
        $this->assertSame($this->app, app());
        $this->assertSame($this->app, Artisan::getFacadeApplication());
    }

    public function test_application_is_booted_again_after_another_one()
    {
        $timesBooted = self::$timesBooted;

        $this->tearDownTheTestEnvironment();

        $this->createApplication();

        $this->setUpTheTestEnvironment();

        $this->assertSame($timesBooted + 2, self::$timesBooted);
    }

    public function test_bindings_and_configuration_are_reset()
    {
        config(['app.name' => 'Changed']);
        $this->app->instance('test.binding', true);
        $this->app->singleton('test.singleton', fn () => new stdClass);

        $this->startNextTest();

        $this->assertNotSame('Changed', config('app.name'));
        $this->assertFalse($this->app->bound('test.binding'));
        $this->assertFalse($this->app->bound('test.singleton'));
    }

    public function test_listeners_and_abilities_are_reset()
    {
        Event::listen('test.event', fn () => 'heard');
        Gate::define('test-ability', fn () => true);

        $this->assertSame(['heard'], event('test.event'));
        $this->assertTrue(Gate::has('test-ability'));

        $this->startNextTest();

        $this->assertSame([], event('test.event'));
        $this->assertFalse(Gate::has('test-ability'));
    }

    public function test_listeners_receive_what_the_test_binds()
    {
        $counter = new CountingController;
        $counter->count = 5;

        $this->app->instance(CountingController::class, $counter);

        Event::listen('test.event', CountingListener::class);

        $this->assertSame([5], event('test.event'));
    }

    public function test_faked_events_are_reset()
    {
        Event::fake();

        $this->startNextTest();

        Event::listen('test.event', fn () => 'heard');

        $this->assertSame(['heard'], event('test.event'));
    }

    public function test_sessions_are_reset()
    {
        $this->withSession(['name' => 'Taylor'])->get('/session')->assertSee('Taylor');
        $id = session()->getId();

        $this->startNextTest();

        $this->assertNotSame($id, session()->getId());
        $this->get('/session')->assertOk()->assertDontSee('Taylor');
    }

    public function test_session_driver_can_be_configured()
    {
        $this->assertNotSame('null', config('session.driver'));

        session()->driver();

        $this->startNextTest();

        config(['session.driver' => 'null']);

        $this->assertInstanceOf(NullSessionHandler::class, session()->getHandler());
    }

    public function test_route_controllers_are_reset()
    {
        $this->get('/counter')->assertSee('1');

        $this->startNextTest();

        $this->get('/counter')->assertSee('1');
    }

    public function test_routes_are_reset()
    {
        Route::get('/temporary', fn () => 'ok');

        $this->get('/temporary')->assertOk();

        $this->startNextTest();

        $this->get('/temporary')->assertNotFound();
    }

    public function test_shared_view_data_and_validation_rules_are_reset()
    {
        $rules = fn () => validator(['name' => 'Taylor'], ['name' => 'test_rule']);

        View::share('test', 'shared');
        Validator::extend('test_rule', fn () => true);
        $this->assertTrue($rules()->passes());

        $this->startNextTest();

        $this->assertNull(View::shared('test'));
        $this->expectException(BadMethodCallException::class);

        $rules()->passes();
    }

    public function test_cache_locks_are_reset()
    {
        $this->assertTrue(Cache::store('array')->lock('test')->get());

        $this->startNextTest();

        $this->assertTrue(Cache::store('array')->lock('test')->get());
    }

    public function test_services_of_packages_are_reset()
    {
        $this->app->make('test.service')->count = 5;

        $this->startNextTest();

        $this->assertSame(0, $this->app->make('test.service')->count);
    }

    public function test_inline_templates_can_be_rendered_again()
    {
        $this->assertSame('Hello Taylor', Blade::render('Hello {{ $name }}', ['name' => 'Taylor']));

        $this->startNextTest();

        $this->assertSame('Hello Abigail', Blade::render('Hello {{ $name }}', ['name' => 'Abigail']));
    }

    public function test_logged_exceptions_are_reset()
    {
        $this->assertCount(1, $this->get('/fails')->assertServerError()->exceptions);

        $this->startNextTest();

        $this->assertCount(0, $this->get('/session')->exceptions);
    }

    public function test_state_configured_while_booting_is_kept()
    {
        JsonResource::wrap('items');

        $this->startNextTest();

        $this->assertNull(JsonResource::$wrap);
    }

    public function test_listeners_of_models_booted_with_the_application_run_once()
    {
        $this->assertSame(1, (new SandboxModel)->countSavingListeners());

        $this->startNextTest();

        $this->assertSame(1, (new SandboxModel)->countSavingListeners());
    }

    public function test_listeners_of_models_booted_by_a_test_run_once()
    {
        $this->assertSame(1, (new OtherSandboxModel)->countSavingListeners());

        $this->startNextTest();

        $this->assertSame(1, (new OtherSandboxModel)->countSavingListeners());
    }

    public function test_global_scopes_are_reset()
    {
        SandboxModel::addGlobalScope('while-testing', fn () => null);

        $this->startNextTest();

        $this->assertTrue(SandboxModel::hasGlobalScope('while-booting'));
        $this->assertFalse(SandboxModel::hasGlobalScope('while-testing'));
    }

    public function test_memoized_values_are_reset()
    {
        $value = SandboxModel::memoized();

        $this->assertSame($value, SandboxModel::memoized());

        $this->tearDownTheTestEnvironment();

        try {
            $this->assertNotSame($value, SandboxModel::memoized());
        } finally {
            $this->setUpTheTestEnvironment();
        }
    }

    public function test_queue_worker_listens_for_events_in_every_test()
    {
        $work = function () {
            config(['cache.default' => 'array']);

            $this->artisan('queue:work', ['connection' => 'sync', '--once' => true, '--sleep' => 0])->run();
        };

        $this->assertFalse(Event::hasListeners(JobFailed::class));

        $work();

        $this->assertTrue(Event::hasListeners(JobFailed::class));

        $this->startNextTest();

        $work();

        $this->assertTrue(Event::hasListeners(JobFailed::class));
    }

    public function test_commands_run_in_the_current_application()
    {
        $this->startNextTest();

        $this->app->instance('test.binding', 'bound');

        Artisan::command('test:command', function () {
            $this->line($this->laravel->make('test.binding'));
        });

        $this->artisan('test:command')->expectsOutput('bound')->assertSuccessful();
    }

    protected function startNextTest(): void
    {
        $this->tearDownTheTestEnvironment();
        $this->setUpTheTestEnvironment();
    }
}

class CountingController
{
    public int $count = 0;

    public function __invoke(): string
    {
        return (string) ++$this->count;
    }
}

class CountingListener
{
    public function __construct(public CountingController $counter)
    {
    }

    public function handle(): int
    {
        return $this->counter->count;
    }
}

class SandboxModel extends Model
{
    public static int $saving = 0;

    protected static function booted(): void
    {
        static::saving(function () {
            self::$saving++;
        });
    }

    public function countSavingListeners(): int
    {
        self::$saving = 0;

        $this->fireModelEvent('saving');

        return self::$saving;
    }

    public static function memoized(): stdClass
    {
        return once(fn () => new stdClass);
    }
}

class OtherSandboxModel extends SandboxModel
{
}
