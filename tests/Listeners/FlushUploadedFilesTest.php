<?php

namespace Laravel\Octane\Listeners;

use Illuminate\Support\Str;
use Laravel\Octane\Tests\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * @covers \Laravel\Octane\Listeners\FlushUploadedFiles
 */
class FlushUploadedFilesTest extends TestCase
{
    public function test_files_removed()
    {
        try {
            [$file1path, $file2path, $file3path] = [
                \tempnam($tmpDir = \sys_get_temp_dir(), $prefix = 'unit-'),
                \tempnam($tmpDir, $prefix),
                \tempnam($tmpDir, $prefix),
            ];

            ($request = Request::create('http://127.0.0.1:123/foo'))->files->add([
                [new UploadedFile($file1path, Str::random())],
                [new UploadedFile($file2path, Str::random())],
                new UploadedFile($file3path, Str::random()),
            ]);

            $this->assertTrue(\rename($file3path, $file3newPath = $file3path.Str::random()));

            $this->assertFileExists($file1path);
            $this->assertFileExists($file2path);
            $this->assertFileExists($file3newPath);

            $event = new \stdClass();
            $event->request = $request;

            (new FlushUploadedFiles)->handle($event);

            $this->assertFileDoesNotExist($file1path);
            $this->assertFileDoesNotExist($file2path);
            $this->assertFileExists($file3newPath); // still exists
        } finally {
            foreach ([$file1path, $file2path, $file3newPath] as $fileName) {
                if (\is_file($fileName)) {
                    \unlink($fileName);
                }
            }
        }
    }

    public function test_nested_files_removed()
    {
        try {
            [$file1path, $file2path] = [
                \tempnam($tmpDir = \sys_get_temp_dir(), $prefix = 'unit-'),
                \tempnam($tmpDir, $prefix),
            ];

            // As sent by fields like items[0][attachment] and items[1][images][].
            ($request = Request::create('http://127.0.0.1:123/foo'))->files->add([
                'items' => [
                    ['attachment' => new UploadedFile($file1path, Str::random())],
                    ['images' => [new UploadedFile($file2path, Str::random())]],
                ],
            ]);

            $event = new \stdClass();
            $event->request = $request;

            (new FlushUploadedFiles)->handle($event);

            $this->assertFileDoesNotExist($file1path);
            $this->assertFileDoesNotExist($file2path);
        } finally {
            foreach ([$file1path, $file2path] as $fileName) {
                if (\is_file($fileName)) {
                    \unlink($fileName);
                }
            }
        }
    }
}
