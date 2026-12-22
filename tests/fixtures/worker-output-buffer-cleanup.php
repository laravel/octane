<?php

$root = sys_get_temp_dir().'/octane-frankenphp-ob-'.bin2hex(random_bytes(6));
mkdir($root.'/bootstrap', 0777, true);

file_put_contents($root.'/bootstrap/app.php', <<<'APP'
<?php

use Carbon\Laravel\ServiceProvider as CarbonServiceProvider;
use Laravel\Octane\Events\OperationReleased;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\WorkerStopping;
use Laravel\Octane\OctaneServiceProvider;

$app = (new Laravel\Octane\ApplicationFactory(Orchestra\Testbench\default_skeleton_path()))->createApplication();
$app['config']->set('logging.default', 'stderr');
$app->register(new CarbonServiceProvider($app));
$app->register(new OctaneServiceProvider($app));

$app['events']->listen(RequestReceived::class, function () {
    $GLOBALS['fixtureRequests']++;
    ob_start(static fn ($output) => $output, 0, 0);

    throw new RuntimeException('Uncaught worker failure');
});

$app['events']->listen(OperationReleased::class, function () {
    $GLOBALS['fixtureOperationReleased']++;
});

$app['events']->listen(WorkerStopping::class, function () {
    $GLOBALS['fixtureWorkerStopped'] = true;
});

return $app;
APP);

$GLOBALS['fixtureStubCalls'] = 0;
$GLOBALS['fixtureRequests'] = 0;
$GLOBALS['fixtureOperationReleased'] = 0;
$GLOBALS['fixtureWorkerStopped'] = false;

register_shutdown_function(static function () use ($root) {
    fwrite(
        STDERR,
        sprintf(
            "RESULT stub_calls=%d requests=%d operation_released=%d stopped=%d\n",
            $GLOBALS['fixtureStubCalls'],
            $GLOBALS['fixtureRequests'],
            $GLOBALS['fixtureOperationReleased'],
            $GLOBALS['fixtureWorkerStopped'] ? 1 : 0,
        ),
    );

    @unlink($root.'/bootstrap/app.php');
    @rmdir($root.'/bootstrap');
    @rmdir($root);
});

function frankenphp_handle_request(callable $handler): bool
{
    if ($GLOBALS['fixtureStubCalls'] >= 2) {
        return false;
    }

    $GLOBALS['fixtureStubCalls']++;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/request-'.$GLOBALS['fixtureStubCalls'];

    $handler();

    return true;
}

$_SERVER['FRANKENPHP_WORKER'] = '1';
$_SERVER['APP_BASE_PATH'] = $root;
$_ENV['COMPOSER_VENDOR_DIR'] = dirname(__DIR__, 2).'/vendor';
$_ENV['MAX_REQUESTS'] = '2';

require dirname(__DIR__, 2).'/bin/frankenphp-worker.php';
