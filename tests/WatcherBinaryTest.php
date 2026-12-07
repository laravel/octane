<?php

namespace Laravel\Octane\Tests;

use Laravel\Octane\Commands\StartFrankenPhpCommand;
use Mockery;
use Symfony\Component\Process\ExecutableFinder;

class WatcherBinaryTest extends TestCase
{
    public function test_bun_is_used_when_node_is_not_available()
    {
        $app = $this->createApplication();

        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('node')->andReturnNull();
        $finder->shouldReceive('find')->with('bun')->andReturn('/usr/local/bin/bun');

        $app->instance(ExecutableFinder::class, $finder);

        $binary = (fn () => $this->findWatcherBinary())->call(new StartFrankenPhpCommand);

        $this->assertSame('/usr/local/bin/bun', $binary);
    }
}
