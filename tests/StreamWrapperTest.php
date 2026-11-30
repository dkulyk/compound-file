<?php

declare(strict_types=1);

namespace DK\CompoundFile\Tests;

use DK\CompoundFile\StreamWrapper;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class StreamWrapperTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testOperationsReleaseFileHandlesWithoutGarbageCollection(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ole2-');
        file_put_contents($file, FixtureBuilder::regular());
        StreamWrapper::register();
        gc_collect_cycles();
        $gcEnabled = gc_enabled();
        gc_disable();
        $baseline = count(get_resources('stream'));

        try {
            for ($iteration = 0; $iteration < 100; $iteration++) {
                $handle = fopen(StreamWrapper::url($file, 'Data'), 'rb');
                self::assertIsResource($handle);
                self::assertSame('OLE2', fread($handle, 4));
                fclose($handle);
                self::assertCount($baseline, get_resources('stream'), 'fclose must release the underlying file.');

                self::assertFalse(@fopen(StreamWrapper::url($file, 'Missing'), 'rb'));
                self::assertCount($baseline, get_resources('stream'), 'Failed stream opens must release the file.');

                clearstatcache();
                self::assertTrue(file_exists(StreamWrapper::url($file, 'Data')));
                self::assertFalse(file_exists(StreamWrapper::url($file, 'Missing')));
                self::assertCount($baseline, get_resources('stream'), 'Stat calls must release the file.');

                $directory = opendir(StreamWrapper::directoryUrl($file));
                self::assertIsResource($directory);
                self::assertCount($baseline + 1, get_resources('stream'), 'Only the directory wrapper should remain open.');
                self::assertSame('.', readdir($directory));
                self::assertSame('..', readdir($directory));
                self::assertSame('Data', readdir($directory));
                closedir($directory);
                self::assertFalse(@opendir(StreamWrapper::directoryUrl($file, 'Missing')));
                self::assertCount($baseline, get_resources('stream'), 'Directory operations must release the file.');
            }
        } finally {
            if ($gcEnabled) {
                gc_enable();
            }
            gc_collect_cycles();
            unlink($file);
        }
    }

    public function testNativePhpStreamAccess(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ole2-');
        file_put_contents($file, FixtureBuilder::regular());
        StreamWrapper::register();
        $handle = fopen(StreamWrapper::url($file, 'Data'), 'rb');
        self::assertIsResource($handle);
        self::assertSame('OLE2', fread($handle, 4));
        fseek($handle, -4, SEEK_END);
        self::assertSame('OLE2', fread($handle, 4));
        fclose($handle);
        unlink($file);
    }

    public function testNativeDirectoryAccess(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ole2-');
        file_put_contents($file, FixtureBuilder::regular());
        StreamWrapper::register();

        $entries = scandir(StreamWrapper::directoryUrl($file));

        self::assertSame(['.', '..', 'Data'], $entries);
        self::assertTrue(is_dir(StreamWrapper::directoryUrl($file)));
        self::assertTrue(is_file(StreamWrapper::url($file, 'Data')));
        unlink($file);
    }

    public function testOpeningMissingCompoundFileFails(): void
    {
        StreamWrapper::register();

        self::assertFalse(@fopen(StreamWrapper::url('/file/does/not/exist.cfb', 'Data'), 'rb'));
    }

    public function testOpeningMissingInternalStreamFails(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ole2-');
        file_put_contents($file, FixtureBuilder::regular());
        StreamWrapper::register();

        self::assertFalse(@fopen(StreamWrapper::url($file, 'Missing'), 'rb'));
        unlink($file);
    }

    public function testFileExistsReportsMissingEntriesAndFiles(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ole2-');
        file_put_contents($file, FixtureBuilder::regular());
        StreamWrapper::register();

        self::assertTrue(file_exists(StreamWrapper::url($file, 'Data')));
        self::assertTrue(file_exists(StreamWrapper::directoryUrl($file)));
        self::assertFalse(file_exists(StreamWrapper::url($file, 'Missing')));
        self::assertFalse(file_exists(StreamWrapper::directoryUrl($file, 'Missing')));
        self::assertFalse(file_exists(StreamWrapper::url('/file/does/not/exist.cfb', 'Data')));
        unlink($file);
    }

    public function testOpensOnlyLocalContainerPaths(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ole2-');
        file_put_contents($file, FixtureBuilder::regular());
        StreamWrapper::register();

        try {
            $handle = fopen(StreamWrapper::url('file://' . $file, 'Data'), 'rb');
            self::assertIsResource($handle);
            fclose($handle);

            foreach (['php://filter/resource=' . $file, 'compress.zlib://' . $file, StreamWrapper::url($file, 'Data'), 'data:,x'] as $container) {
                self::assertFalse(@fopen(StreamWrapper::url($container, 'Data'), 'rb'), $container);
                self::assertFalse(@fopen('ole2://' . $container . '#Data', 'rb'), $container);
                self::assertFalse(file_exists(StreamWrapper::url($container, 'Data')), $container);
                self::assertFalse(@opendir(StreamWrapper::directoryUrl($container)), $container);
            }
        } finally {
            unlink($file);
        }
    }

    public function testRejectsNonAlphabeticWrapperSchemesBeforeOpeningThem(): void
    {
        $wrapper = new class () {
            public mixed $context = null;
            public static bool $opened = false;

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                self::$opened = true;
                return false;
            }
        };
        StreamWrapper::register();
        foreach (['1probe', '+probe', '.probe', '-probe'] as $scheme) {
            self::assertTrue(stream_wrapper_register($scheme, $wrapper::class));
            try {
                $container = $scheme . '://payload';
                self::assertFalse(@fopen(StreamWrapper::url($container, 'Data'), 'rb'));
                self::assertFalse(@fopen('ole2://' . $container . '#Data', 'rb'));
                self::assertFalse(file_exists(StreamWrapper::url($container, 'Data')));
                self::assertFalse(@opendir(StreamWrapper::directoryUrl($container)));
                self::assertFalse($wrapper::$opened, 'The container wrapper must never be invoked.');
            } finally {
                stream_wrapper_unregister($scheme);
            }
        }
    }

    public function testSupportsFragmentStyleUrl(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ole2-');
        file_put_contents($file, FixtureBuilder::regular());
        StreamWrapper::register();

        $handle = fopen('ole2://' . $file . '#Data', 'rb');

        self::assertIsResource($handle);
        self::assertSame('OLE2', fread($handle, 4));
        fclose($handle);
        unlink($file);
    }
}
