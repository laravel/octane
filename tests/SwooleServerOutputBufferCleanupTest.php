<?php

namespace Laravel\Octane\Tests;

use Symfony\Component\Process\Process;

class SwooleServerOutputBufferCleanupTest extends TestCase
{
    public function test_swoole_server_stops_worker_clears_timer_and_reports_before_stopping()
    {
        if (! extension_loaded('openswoole') && ! extension_loaded('swoole')) {
            $this->markTestSkipped('Require openswoole/swoole extension');
        }

        $root = sys_get_temp_dir().'/octane-swoole-ob-'.bin2hex(random_bytes(6));
        $eventsFile = $root.'/events.jsonl';
        $stateFile = $root.'/state.json';
        $process = null;

        try {
            $port = $this->reserveAvailablePort();

            mkdir($root.'/bootstrap', 0777, true);
            mkdir($root.'/public', 0777, true);
            symlink(dirname(__DIR__).'/vendor', $root.'/vendor');

            $this->writeFixtureApp($root, $eventsFile);
            $this->writeServerState($stateFile, $root, $port);

            $process = new Process(
                [PHP_BINARY, dirname(__DIR__).'/bin/swoole-server', $stateFile],
                dirname(__DIR__).'/bin',
                [
                    'APP_BASE_PATH' => $root,
                    'COMPOSER_VENDOR_DIR' => dirname(__DIR__).'/vendor',
                ],
            );

            $process->setTimeout(20);
            $process->start();

            $baseline = $this->waitForOk($port, $process);

            $this->request($port, '/fail-report-ok');
            $afterReportOk = $this->waitForNewWorker($port, $baseline['pid'], $process);

            $this->assertSame($baseline['ob_level'], $afterReportOk['ob_level']);
            $this->assertSame(1, $afterReportOk['hits']);

            $this->request($port, '/fail-report-throws');
            $afterReportThrows = $this->waitForNewWorker($port, $afterReportOk['pid'], $process);

            $this->assertSame($baseline['ob_level'], $afterReportThrows['ob_level']);
            $this->assertSame(1, $afterReportThrows['hits']);

            $events = $this->readEvents($eventsFile);

            $this->assertWorkerAbortedCleanly($events, $baseline['pid'], expectReport: true);
            $this->assertWorkerAbortedCleanly($events, $afterReportOk['pid'], expectReport: false, expectReporterThrow: true);
        } finally {
            $process?->stop(3);

            @unlink($root.'/bootstrap/app.php');
            @unlink($root.'/vendor');
            @unlink($eventsFile);
            @unlink($stateFile);
            @rmdir($root.'/bootstrap');
            @rmdir($root.'/public');
            @rmdir($root);
        }
    }

    /**
     * Assert that a failing worker reported before stopping, cleared its timer row, and skipped operationReleased().
     */
    protected function assertWorkerAbortedCleanly(
        array $events,
        int $pid,
        bool $expectReport,
        bool $expectReporterThrow = false
    ): void {
        $workerEvents = array_values(array_filter(
            $events,
            static fn (array $event): bool => ($event['pid'] ?? null) === $pid,
        ));

        $stopIndex = null;
        $reportIndex = null;
        $reporterThrowIndex = null;
        $stopEvent = null;
        $failHit = null;
        $releasedHits = [];

        foreach ($workerEvents as $index => $event) {
            match ($event['type']) {
                'fail_request' => $failHit = $event['hit'],
                'report_ob_error' => $reportIndex = $index,
                'reporter_throws' => $reporterThrowIndex = $index,
                'operation_released' => $releasedHits[] = $event['hit'],
                'worker_stop' => [$stopIndex, $stopEvent] = [$index, $event],
                default => null,
            };
        }

        $this->assertNotNull($failHit, "Missing fail_request event for worker {$pid}");
        $this->assertNotNull($stopEvent, "Missing worker_stop event for worker {$pid}");
        $this->assertFalse($stopEvent['timer_exists'], "timerTable entry was not cleared for worker {$pid}");
        $this->assertNotContains($failHit, $releasedHits, "operationReleased() ran after cleanup failure on worker {$pid}");

        if ($expectReport) {
            $this->assertNotNull($reportIndex, "Missing report_ob_error event for worker {$pid}");
            $this->assertLessThan($stopIndex, $reportIndex, "report() did not run before worker_stop on worker {$pid}");
        }

        if ($expectReporterThrow) {
            $this->assertNotNull($reporterThrowIndex, "Missing reporter_throws event for worker {$pid}");
            $this->assertLessThan($stopIndex, $reporterThrowIndex, "worker_stop did not run after reporter threw on worker {$pid}");
        }
    }

    protected function writeFixtureApp(string $root, string $eventsFile): void
    {
        $exportedEventsFile = var_export($eventsFile, true);
        $exportedSkeletonPath = var_export(\Orchestra\Testbench\default_skeleton_path(), true);

        file_put_contents($root.'/bootstrap/app.php', <<<PHP
<?php

use Carbon\Laravel\ServiceProvider as CarbonServiceProvider;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Laravel\Octane\Events\OperationReleased;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\WorkerStopping;
use Laravel\Octane\Exceptions\OutputBufferCleanupException;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\Swoole\WorkerState;

\$app = (new Laravel\Octane\ApplicationFactory({$exportedSkeletonPath}))->createApplication();
\$app['config']->set('logging.default', 'null');
\$app->register(new CarbonServiceProvider(\$app));
\$app->register(new OctaneServiceProvider(\$app));

\$record = static function (string \$type, array \$extra = []): void {
    file_put_contents(
        {$exportedEventsFile},
        json_encode(array_merge(['type' => \$type, 'pid' => getmypid()], \$extra))."\\n",
        FILE_APPEND | LOCK_EX,
    );
};

\$GLOBALS['fixtureHits'] = 0;
\$GLOBALS['fixtureBreakReporter'] = false;

\$innerHandler = \$app->make(ExceptionHandler::class);
\$app->singleton(ExceptionHandler::class, fn () => new class(\$innerHandler, \$record) extends Orchestra\Testbench\Exceptions\Handler
{
    public function __construct(private \$inner, private \$record)
    {
        parent::__construct(app());
    }

    public function report(Throwable \$e)
    {
        if (\$e instanceof OutputBufferCleanupException) {
            if (\$GLOBALS['fixtureBreakReporter']) {
                (\$this->record)('reporter_throws');

                throw new RuntimeException('reporter-down');
            }

            (\$this->record)('report_ob_error');
        }

        return \$this->inner->report(\$e);
    }
});

\$app['events']->listen(RequestReceived::class, function (\$event) use (\$record) {
    \$GLOBALS['fixtureHits']++;
    \$path = \$event->request->path();

    if (\$path === 'fail-report-ok' || \$path === 'fail-report-throws') {
        \$GLOBALS['fixtureBreakReporter'] = \$path === 'fail-report-throws';
        \$record('fail_request', ['hit' => \$GLOBALS['fixtureHits']]);
        ob_start(static fn (\$output) => \$output, 0, 0);

        throw new RuntimeException('uncaught-failure');
    }
});

\$app['events']->listen(OperationReleased::class, function () use (\$record) {
    \$record('operation_released', ['hit' => \$GLOBALS['fixtureHits']]);
});

\$app['events']->listen(WorkerStopping::class, function () use (\$app, \$record) {
    \$state = \$app->make(WorkerState::class);
    \$timerExists = \$state->timerTable ? \$state->timerTable->get(\$state->workerId) !== false : false;

    \$record('worker_stop', ['timer_exists' => \$timerExists]);
});

\$app['router']->get('/ok', function () {
    return response()->json([
        'pid' => getmypid(),
        'hits' => \$GLOBALS['fixtureHits'],
        'ob_level' => ob_get_level(),
    ]);
});

return \$app;
PHP);
    }

    protected function writeServerState(string $stateFile, string $root, int $port): void
    {
        file_put_contents($stateFile, json_encode([
            'masterProcessId' => null,
            'managerProcessId' => null,
            'state' => [
                'appName' => 'octane-swoole-ob-test',
                'host' => '127.0.0.1',
                'port' => $port,
                'workers' => 1,
                'taskWorkers' => 0,
                'maxRequests' => 100,
                'publicPath' => $root.'/public',
                'storagePath' => $root,
                'defaultServerOptions' => [
                    'enable_coroutine' => false,
                    'worker_num' => 1,
                    'task_worker_num' => 0,
                    'max_request' => 100,
                    'dispatch_mode' => 1,
                ],
                'octaneConfig' => [
                    'base_path' => $root,
                    'max_execution_time' => 5,
                    'tick' => false,
                    'serve_static_files' => false,
                    'swoole' => [
                        'options' => [
                            'worker_num' => 1,
                            'task_worker_num' => 0,
                        ],
                    ],
                ],
            ],
        ]));
    }

    protected function reserveAvailablePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($socket, "Unable to reserve port: {$errstr}");

        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr(strrchr($address, ':'), 1);
    }

    protected function waitForOk(int $port, Process $process): array
    {
        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline) {
            $body = $this->request($port, '/ok');

            if ($body !== null && is_array($data = json_decode($body, true)) && isset($data['pid'])) {
                return $data;
            }

            usleep(100_000);
        }

        $this->fail("Timed out waiting for Swoole server on port {$port}.\nSTDERR:\n{$process->getErrorOutput()}\nSTDOUT:\n{$process->getOutput()}");
    }

    protected function waitForNewWorker(int $port, int $previousPid, Process $process): array
    {
        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline) {
            $body = $this->request($port, '/ok');

            if ($body !== null && is_array($data = json_decode($body, true)) && isset($data['pid']) && $data['pid'] !== $previousPid) {
                return $data;
            }

            usleep(100_000);
        }

        $this->fail("Timed out waiting for Swoole worker {$previousPid} to be replaced.\nSTDERR:\n{$process->getErrorOutput()}\nSTDOUT:\n{$process->getOutput()}");
    }

    protected function request(int $port, string $path): ?string
    {
        $context = stream_context_create([
            'http' => [
                'ignore_errors' => true,
                'timeout' => 2,
            ],
        ]);

        $body = @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $context);

        return $body === false ? null : $body;
    }

    protected function readEvents(string $eventsFile): array
    {
        $lines = file_exists($eventsFile) ? file($eventsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return array_map(static fn (string $line): array => json_decode($line, true), $lines ?: []);
    }
}
