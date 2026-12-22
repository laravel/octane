<?php

use Carbon\Laravel\ServiceProvider as CarbonServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Exceptions\OutputBufferCleanupException;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\Testing\Fakes\FakeClient;
use Laravel\Octane\Testing\Fakes\FakeWorker;

require __DIR__.'/../../vendor/autoload.php';

$appFactory = new ApplicationFactory(Orchestra\Testbench\default_skeleton_path());
$app = $appFactory->createApplication();

$appFactory = new class($app) extends ApplicationFactory
{
    public function __construct(private Application $app)
    {
    }

    public function createApplication(array $initialInstances = []): Application
    {
        return $this->app;
    }
};

$app->register(new CarbonServiceProvider($app));
$app->register(new OctaneServiceProvider($app));

$client = new FakeClient([
    Request::create('/first', 'GET'),
    Request::create('/second', 'GET'),
]);

$worker = new FakeWorker($appFactory, $client);
$worker->boot();

$requestReceivedCount = 0;

$app['events']->listen(RequestReceived::class, function () use (&$requestReceivedCount) {
    $requestReceivedCount++;
    ob_start(static fn ($output) => $output, 0, 0);

    throw new RuntimeException('Uncaught worker failure');
});

try {
    $worker->run();
} catch (RuntimeException $e) {
    if ($e instanceof OutputBufferCleanupException &&
        $requestReceivedCount === 1) {
        fwrite(STDERR, 'worker-aborted');

        exit(0);
    }

    fwrite(STDERR, (string) $e);

    exit(1);
}

fwrite(STDERR, 'Worker continued after output buffer cleanup failed: '.$requestReceivedCount);

exit(1);
