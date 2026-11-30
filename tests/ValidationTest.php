<?php

declare(strict_types=1);

namespace DK\CompoundFile\Tests;

use DK\CompoundFile\CompoundFile;
use DK\CompoundFile\CompoundFileWriter;
use DK\CompoundFile\Exception\CfbfException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ValidationTest extends TestCase
{
    private const HEADER_MAJOR_VERSION = 26;
    private const HEADER_SECTOR_SHIFT = 30;
    private const HEADER_MINI_SECTOR_SHIFT = 32;
    private const HEADER_MINI_STREAM_CUTOFF = 56;
    private const DIRECTORY_SECOND_ENTRY = 512 + 128;

    /** @return iterable<string, array{string, bool}> */
    public static function reservedDirectoryNames(): iterable
    {
        foreach (['/' => 'slash', '\\' => 'backslash', ':' => 'colon', '!' => 'exclamation'] as $character => $label) {
            foreach ([false, true] as $streamParent) {
                yield $label . '-' . ($streamParent ? 'stream-parent' : 'missing-parent') => ['A' . $character . 'B', $streamParent];
            }
        }
    }

    #[DataProvider('reservedDirectoryNames')]
    public function testRejectsReservedNamesBeforeWriterImport(string $name, bool $streamParent): void
    {
        $bytes = FixtureBuilder::regular($name);
        if ($streamParent) {
            // Add a root sibling stream A: interpreting A/B as a path would
            // otherwise attach the imported entry beneath a stream on save.
            $entry = substr(FixtureBuilder::regular('A'), self::DIRECTORY_SECOND_ENTRY, 128);
            $bytes = substr_replace($bytes, $entry, self::DIRECTORY_SECOND_ENTRY + 128, 128);
            $bytes = substr_replace($bytes, pack('V', 2), self::DIRECTORY_SECOND_ENTRY + 68, 4);
        }

        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('contains a reserved character');
        CompoundFileWriter::fromCompoundFile($this->parse($bytes));
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function malformedDirectoryNames(): iterable
    {
        // The fixture stream is named "Data": four UTF-16LE units and a terminator.
        yield 'non-null terminator' => [8, "X\0", 'is not null-terminated'];
        yield 'half-null terminator' => [8, "\0\x01", 'is not null-terminated'];
        yield 'unpaired high surrogate' => [2, "\x00\xD8", 'is not valid UTF-16'];
        yield 'unpaired low surrogate' => [2, "\x00\xDC", 'is not valid UTF-16'];
        yield 'embedded null' => [2, "\0\0", 'contains a null character'];
    }

    #[DataProvider('malformedDirectoryNames')]
    public function testRejectsMalformedDirectoryNames(int $offset, string $unit, string $message): void
    {
        $bytes = substr_replace(FixtureBuilder::regular(), $unit, self::DIRECTORY_SECOND_ENTRY + $offset, 2);

        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage($message);
        $this->parse($bytes);
    }

    public function testRejectsEmptyNamesOutsideTheRoot(): void
    {
        // An empty name would give the stream the root's path and drop it on rewrite.
        $bytes = substr_replace(FixtureBuilder::regular(), pack('v', 2), self::DIRECTORY_SECOND_ENTRY + 64, 2);
        $bytes = substr_replace($bytes, "\0\0", self::DIRECTORY_SECOND_ENTRY, 2);

        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('Directory entry name is empty.');
        $this->parse($bytes);
    }

    public function testAcceptsSurrogatePairsInDirectoryNames(): void
    {
        $entry = $this->parse(FixtureBuilder::regular("A\u{1F600}B"))->findEntry("A\u{1F600}B");

        self::assertNotNull($entry);
    }

    #[RunInSeparateProcess]
    public function testParseFailureImmediatelyClosesOwnedFileHandle(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ole-invalid-');
        self::assertIsString($file);
        // Invalid root child is detected after directory entries have created
        // a reference cycle back to the partially constructed parser.
        $bytes = substr_replace(FixtureBuilder::regular(), pack('V', 123), 512 + 76, 4);
        file_put_contents($file, $bytes);
        gc_collect_cycles();
        $gcEnabled = gc_enabled();
        gc_disable();
        $baseline = count(get_resources('stream'));

        try {
            for ($iteration = 0; $iteration < 100; $iteration++) {
                try {
                    CompoundFile::open($file);
                    self::fail('The malformed directory tree must be rejected.');
                } catch (CfbfException $exception) {
                    self::assertStringContainsString('missing entry', $exception->getMessage());
                }
                self::assertCount($baseline, get_resources('stream'));
            }
        } finally {
            if ($gcEnabled) {
                gc_enable();
            }
            gc_collect_cycles();
            unlink($file);
        }
    }

    public function testRejectsTruncatedFile(): void
    {
        $bytes = substr(FixtureBuilder::regular(), 0, -100);

        $this->expectException(CfbfException::class);
        $this->parse($bytes)->getStreamContents('Data');
    }

    public function testRejectsFatCycle(): void
    {
        $bytes = FixtureBuilder::regular();
        // FAT entry zero describes the directory chain. Make it self-referential.
        $bytes = substr_replace($bytes, pack('V', 0), 1024, 4);

        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('Cycle in sector chain.');
        $this->parse($bytes);
    }

    public function testRejectsFatReferenceOutsideFile(): void
    {
        $bytes = substr_replace(FixtureBuilder::regular(), pack('V', 127), 1024, 4);

        $this->expectException(CfbfException::class);
        $this->parse($bytes);
    }

    public function testRejectsDeclaredFatLargerThanTheFile(): void
    {
        $bytes = substr_replace(FixtureBuilder::regular(), pack('V', 12), 44, 4);

        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('Declared FAT size');
        $this->parse($bytes);
    }

    public function testRejectsDuplicateFatSectorReferences(): void
    {
        $bytes = substr_replace(FixtureBuilder::regular(), pack('V', 2), 44, 4);
        $bytes = substr_replace($bytes, pack('V', 1), 80, 4);

        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('duplicate FAT sector');
        $this->parse($bytes);
    }

    public function testRejectsRegularChainShorterThanDeclaredStreamSize(): void
    {
        $bytes = substr_replace(FixtureBuilder::regular(), pack('V', 0xFFFFFFFE), 1024 + 5 * 4, 4);
        $stream = $this->parse($bytes)->openStream('Data');

        self::assertSame(2048, strlen($stream->read(2048)));
        self::assertFalse($stream->eof());
        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('shorter than the requested byte range');
        $stream->read(2048);
    }

    public function testRejectsMiniFatCycle(): void
    {
        $bytes = substr_replace(FixtureBuilder::mini(), pack('V', 0), 1024, 4);

        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('Cycle in sector chain.');
        $this->parse($bytes)->getStreamContents('Small');
    }

    public function testRejectsCycleShorterThanTheRequestedRange(): void
    {
        // Data occupies sectors 2 to 9. Sending sector 5 back to 3 makes the chain
        // repeat after four sectors, far below the 128 entries of its FAT, so a
        // detector that only counts steps against the table size would return the
        // looping sectors as data. The first read ends before the cycle and must
        // succeed; the second runs into it and must fail.
        $payload = str_repeat('x', 4096);
        $bytes = substr_replace(FixtureBuilder::regularWithPayload($payload), pack('V', 3), 1024 + 5 * 4, 4);
        $stream = $this->parse($bytes)->openStream('Data');
        self::assertSame(1024, strlen($stream->read(1024)));

        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('Cycle in sector chain.');
        $stream->read(3072);
    }

    public function testCycleErrorIsNotCachedForLaterReads(): void
    {
        // Sectors 2, 3 and 4 hold A, B and C, and FAT[4] = 2 closes the loop at the
        // chain's first sector. After a failed read, a later read that runs past
        // the part of the chain the failed walk had covered must fail too, rather
        // than resuming a half-walked chain with a stale cycle detector.
        $payload = str_repeat('A', 512) . str_repeat('B', 512) . str_repeat('C', 512) . str_repeat('x', 2560);
        $bytes = substr_replace(FixtureBuilder::regularWithPayload($payload), pack('V', 2), 1024 + 4 * 4, 4);
        $file = $this->parse($bytes);
        foreach ([1, 2] as $attempt) {
            try {
                $file->getStreamContents('Data');
                self::fail(sprintf('Full read %d returned looping data.', $attempt));
            } catch (CfbfException $exception) {
                self::assertSame('Cycle in sector chain.', $exception->getMessage());
            }
        }

        $stream = $file->openStream('Data');
        $stream->seek(1536);
        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('Cycle in sector chain.');
        $stream->read(1536);
    }

    public function testAllowsRootMiniStreamSizeLargerThanItsFatChain(): void
    {
        $bytes = substr_replace(FixtureBuilder::mini(), pack('V2', 1024, 0), 512 + 120, 8);
        $file = $this->parse($bytes);

        self::assertSame(str_repeat('mini-', 20), $file->getStreamContents('Small'));
    }

    public function testRejectsMiniFatReferenceOutsideMiniStream(): void
    {
        $bytes = substr_replace(FixtureBuilder::mini(), pack('V', 127), 1024, 4);

        $this->expectException(CfbfException::class);
        $this->parse($bytes)->getStreamContents('Small');
    }

    public function testReadsFragmentedMiniFatChainWithoutCrossingPhysicalMiniSectors(): void
    {
        self::assertSame(str_repeat('fragmented-', 10), $this->parse(FixtureBuilder::fragmentedMini())->getStreamContents('Small'));
    }

    public function testIgnoresFileTimeValuesOutsideThePhpIntegerRange(): void
    {
        $bytes = substr_replace(FixtureBuilder::regular(), pack('V2', 0xFFFFFFFF, 0xFFFFFFFF), self::DIRECTORY_SECOND_ENTRY + 100, 8);
        $file = $this->parse($bytes);
        $entry = $file->findEntry('Data');

        self::assertNotNull($entry);
        self::assertNull($entry->getCreationTime());
        self::assertNull($entry->getCreationFileTimeTicks());
        self::assertSame(str_repeat('OLE2', 1024), $file->getStreamContents('Data'));
    }

    public function testIndexesDegenerateSiblingListsWithoutRecursion(): void
    {
        $count = 1500;
        $writer = CompoundFileWriter::create();
        for ($index = 0; $index < $count; $index++) {
            $writer->setStreamContents(sprintf('Entry %04d', $index), (string) $index);
        }
        $resource = fopen('php://temp', 'w+b');
        self::assertIsResource($resource);
        $writer->saveToResource($resource);
        rewind($resource);
        $bytes = stream_get_contents($resource);
        self::assertIsString($bytes);
        $directory = 512 + CompoundFile::fromResource($resource)->getHeader()->getDirectoryStartSector() * 512;

        // Relink every entry as one long right-sibling list under the root.
        $bytes = substr_replace($bytes, pack('V', 1), $directory + 76, 4);
        for ($id = 1; $id <= $count; $id++) {
            $links = pack('V2', 0xFFFFFFFF, $id < $count ? $id + 1 : 0xFFFFFFFF);
            $bytes = substr_replace($bytes, $links, $directory + $id * 128 + 68, 8);
        }

        $file = $this->parse($bytes);
        self::assertCount($count + 1, $file->getEntries());
        self::assertSame('1499', $file->getStreamContents('Entry 1499'));
    }

    public function testRejectsDirectoryTreeCycle(): void
    {
        $bytes = FixtureBuilder::regular();
        // Point the Data entry's right sibling back to itself.
        $bytes = substr_replace($bytes, pack('V', 1), 512 + 128 + 72, 4);

        $this->expectException(CfbfException::class);
        $this->parse($bytes);
    }

    #[DataProvider('invalidHeaderProvider')]
    public function testRejectsInvalidHeaderFields(int $offset, string $replacement): void
    {
        $bytes = substr_replace(FixtureBuilder::regular(), $replacement, $offset, strlen($replacement));

        $this->expectException(CfbfException::class);
        $this->parse($bytes);
    }

    /** @return iterable<string, array{int, string}> */
    public static function invalidHeaderProvider(): iterable
    {
        yield 'version 3 with 4096-byte sectors' => [self::HEADER_SECTOR_SHIFT, pack('v', 12)];
        yield 'version 4 with 512-byte sectors' => [self::HEADER_MAJOR_VERSION, pack('v', 4)];
        yield 'unsupported mini-sector size' => [self::HEADER_MINI_SECTOR_SHIFT, pack('v', 7)];
        yield 'unsupported mini-stream cutoff' => [self::HEADER_MINI_STREAM_CUTOFF, pack('V', 2048)];
    }

    #[DataProvider('invalidDirectoryEntryProvider')]
    public function testRejectsInvalidDirectoryEntry(int $relativeOffset, string $replacement): void
    {
        $bytes = substr_replace(
            FixtureBuilder::regular(),
            $replacement,
            self::DIRECTORY_SECOND_ENTRY + $relativeOffset,
            strlen($replacement),
        );

        $this->expectException(CfbfException::class);
        $this->parse($bytes);
    }

    public function testRejectsDuplicateDirectoryPaths(): void
    {
        $bytes = FixtureBuilder::regular();
        $dataEntry = substr($bytes, self::DIRECTORY_SECOND_ENTRY, 128);
        $bytes = substr_replace($bytes, pack('V', 2), self::DIRECTORY_SECOND_ENTRY + 72, 4);
        $bytes = substr_replace($bytes, $dataEntry, self::DIRECTORY_SECOND_ENTRY + 128, 128);

        $this->expectException(CfbfException::class);
        $this->parse($bytes);
    }

    public function testIgnoresDirectoryEntriesUnreachableFromTheRootTree(): void
    {
        $bytes = FixtureBuilder::regular();
        $orphan = substr($bytes, self::DIRECTORY_SECOND_ENTRY, 128);
        $orphan = substr_replace($orphan, pack('V', 0), 116, 4);
        $bytes = substr_replace($bytes, $orphan, self::DIRECTORY_SECOND_ENTRY + 128, 128);

        $file = $this->parse($bytes);
        self::assertSame(['', 'Data'], array_map(static fn ($entry): string => $entry->getPath(), $file->getEntries()));
        self::assertNull($file->getEntryById(2));

        $rewritten = $this->roundTrip(CompoundFileWriter::fromCompoundFile($file));
        self::assertSame(str_repeat('OLE2', 1024), $rewritten->getStreamContents('Data'));
        self::assertCount(2, $rewritten->getEntries());
    }

    /** @return iterable<string, array{int, string}> */
    public static function invalidDirectoryEntryProvider(): iterable
    {
        yield 'unknown object type' => [66, chr(3)];
        yield 'unknown tree color' => [67, chr(2)];
        yield 'second root entry' => [66, chr(5)];
    }

    public function testRejectsStreamSizeLargerThanTheFile(): void
    {
        $bytes = FixtureBuilder::regular();
        $bytes = substr_replace($bytes, pack('V', strlen($bytes) + 1), self::DIRECTORY_SECOND_ENTRY + 120, 4);

        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('declares a size larger than the compound file');
        $this->parse($bytes);
    }

    public function testVersion4StreamSizeNearPhpIntMaxIsRejectedAsCfbfException(): void
    {
        $resource = fopen('php://temp', 'w+b');
        self::assertIsResource($resource);
        CompoundFileWriter::create(4)->setStreamContents('Big', str_repeat('x', 8192))->saveToResource($resource);
        rewind($resource);
        $bytes = (string) stream_get_contents($resource);
        fclose($resource);
        // Directory sector 0 follows the 4096-byte header; entry 1 is the stream.
        $bytes = substr_replace($bytes, pack('V2', 0xFFFFFFFF, 0x7FFFFFFF), 4096 + 128 + 120, 8);

        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('declares a size larger than the compound file');
        $this->parse($bytes)->getStreamContents('Big');
    }

    /** @return iterable<string, array{string}> */
    public static function overlappingChainFixtures(): iterable
    {
        yield 'regular' => ['regular'];
        yield 'mini' => ['mini'];
    }

    #[DataProvider('overlappingChainFixtures')]
    public function testRejectsStreamsSharingSectors(string $fixture): void
    {
        // A second stream that points at the first one's chain: every stream read,
        // or a rewrite, would otherwise copy the same sectors again.
        $bytes = FixtureBuilder::$fixture();
        $copy = substr(FixtureBuilder::$fixture('Copy'), self::DIRECTORY_SECOND_ENTRY, 128);
        $bytes = substr_replace($bytes, $copy, self::DIRECTORY_SECOND_ENTRY + 128, 128);
        $bytes = substr_replace($bytes, pack('V', 2), self::DIRECTORY_SECOND_ENTRY + 72, 4);

        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('sector chains overlap');
        $this->parse($bytes);
    }

    public function testReadsModeratelyNestedStorages(): void
    {
        $path = implode('/', array_fill(0, 100, str_repeat('N', 31)));
        $file = $this->roundTrip(CompoundFileWriter::create()->createStorage($path)->setStreamContents($path . '/Data', 'deep'));

        self::assertSame('deep', $file->getStreamContents($path . '/Data'));
    }

    /** @return iterable<string, array{int, string}> */
    public static function excessiveDirectoryPaths(): iterable
    {
        yield 'ASCII' => [200, str_repeat('N', 31)];
        yield 'UTF-8' => [50, str_repeat('界', 31)];
    }

    #[DataProvider('excessiveDirectoryPaths')]
    public function testRejectsDirectoryPathsThatGrowQuadratically(int $depth, string $name): void
    {
        // Each nested storage repeats every ancestor name in its path, so without
        // a budget a 1 MiB directory of nested storages needs gigabytes of paths.
        $this->expectException(CfbfException::class);
        $this->expectExceptionMessage('Directory tree is nested too deeply.');
        $this->parse(FixtureBuilder::nestedStorages($depth, $name));
    }

    public function testMissingStreamReturnsNullAndFalse(): void
    {
        $file = $this->parse(FixtureBuilder::regular());

        self::assertNull($file->findEntry('Missing'));
        self::assertFalse($file->hasStream('Missing'));
    }

    private function parse(string $bytes): CompoundFile
    {
        $resource = fopen('php://temp', 'w+b');
        self::assertIsResource($resource);
        fwrite($resource, $bytes);
        rewind($resource);

        return CompoundFile::fromResource($resource);
    }

    private function roundTrip(CompoundFileWriter $writer): CompoundFile
    {
        $resource = fopen('php://temp', 'w+b');
        self::assertIsResource($resource);
        $writer->saveToResource($resource);
        rewind($resource);

        return CompoundFile::fromResource($resource);
    }
}
