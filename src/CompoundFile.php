<?php

declare(strict_types=1);

namespace DK\CompoundFile;

use DK\CompoundFile\Exception\CfbfException;
use DK\CompoundFile\Internal\PathNormalizer;
use DK\CompoundFile\Internal\RandomAccessReader;
use DK\CompoundFile\Internal\SectorChain;
use DK\CompoundFile\Internal\SectorChainCache;

/**
 * Read-only parser for an OLE2 Compound File Binary Format (CFBF) container.
 *
 * Use {@see open()} for a file path or {@see fromResource()} for an existing
 * seekable PHP stream. The object owns resources it opens, but never closes a
 * resource supplied by the caller.
 */
final class CompoundFile
{
    private const NONE = 0xFFFFFFFF;
    private const MINI_STREAM_BLOCK_SIZE = 65536;
    private const MINI_STREAM_CACHE_BLOCKS = 16;
    private const CHAIN_CACHE_ENTRIES = 1024;
    private const CHAIN_CACHE_SECTORS = 32768;
    /**
     * Average path bytes allowed per directory record. Paths are materialized for
     * every entry, so deep nesting would otherwise cost memory quadratic in the
     * directory size. 2048 bytes is 64 levels of maximum-length names on average.
     */
    private const MAX_PATH_BYTES_PER_ENTRY = 2048;

    private RandomAccessReader $reader;
    private int $openStreams = 0;
    private bool $released = false;
    private Header $header;
    private int $majorVersion;
    private int $sectorSize;
    private int $miniSectorSize;
    private int $miniCutoff;
    /** @var list<int> */
    private array $fat = [];
    /** @var list<int> */
    private array $difat = [];
    /** @var list<int> */
    private array $miniFat = [];
    /** @var array<int, DirectoryEntry> */
    private array $entries = [];
    /** @var array<string, DirectoryEntry> */
    private array $entriesByPath = [];
    /** @var array<string, list<DirectoryEntry>> */
    private array $childrenByPath = [];
    private ?DirectoryEntry $root = null;
    private int $miniStreamSize = 0;
    /** @var list<int> */
    private array $miniStreamSectors = [];
    /** @var array<int, string> Bounded FIFO cache of mini-stream payload blocks. */
    private array $miniStreamBlocks = [];
    private SectorChainCache $regularChainCache;
    private SectorChainCache $miniChainCache;

    private function __construct(RandomAccessReader $reader)
    {
        $this->reader = $reader;
        $this->regularChainCache = new SectorChainCache(self::CHAIN_CACHE_ENTRIES, self::CHAIN_CACHE_SECTORS);
        $this->miniChainCache = new SectorChainCache(self::CHAIN_CACHE_ENTRIES, self::CHAIN_CACHE_SECTORS);
        try {
            $this->parse();
        } catch (\Throwable $exception) {
            $this->close();
            throw $exception;
        }
    }

    /** Opens and parses a compound file from a filesystem path. */
    public static function open(string $path): self
    {
        return new self(RandomAccessReader::open($path));
    }

    /**
     * Parses a compound file from a seekable PHP stream.
     *
     * @param resource $resource Open seekable stream; ownership stays with the caller.
     */
    public static function fromResource($resource): self
    {
        return new self(RandomAccessReader::wrap($resource));
    }

    /**
     * Releases the parser's filesystem handle and drops every cache.
     *
     * Directory entries reference the parser, so the object graph is only
     * reclaimed by cycle collection. Clearing the caches here releases the
     * bulk of the retained memory immediately.
     */
    public function close(): void
    {
        $this->reader->close();
        $this->regularChainCache->clear();
        $this->miniChainCache->clear();
        $this->miniStreamBlocks = [];
    }

    /**
     * Closes the parser once no stream opened from it is left.
     *
     * Unlike close(), streams that are already open stay readable; the parser
     * closes when the last of them is destroyed, or at once when there is none.
     */
    public function release(): void
    {
        $this->released = true;
        if ($this->openStreams === 0) {
            $this->close();
        }
    }

    /** @internal */
    public function streamOpened(): void
    {
        $this->openStreams++;
    }

    /** @internal */
    public function streamClosed(): void
    {
        if (--$this->openStreams === 0 && $this->released) {
            $this->close();
        }
    }

    /** Returns the CFB major version (3 or 4). */
    public function getMajorVersion(): int
    {
        return $this->majorVersion;
    }

    /** Returns immutable metadata parsed from the CFBF header. */
    public function getHeader(): Header
    {
        return $this->header;
    }

    /** Returns a diagnostic snapshot of the DIFAT, FAT, and mini-FAT tables. */
    public function getAllocationTable(): AllocationTable
    {
        return new AllocationTable($this->difat, $this->fat, $this->miniFat);
    }

    /** Finds a directory entry by its raw numeric identifier. */
    public function getEntryById(int $id): ?DirectoryEntry
    {
        return $this->entries[$id] ?? null;
    }

    /** Returns all directory entries reachable from the root tree, including the root entry.
     * @return list<DirectoryEntry>
     */
    public function getEntries(): array
    {
        return array_values($this->entries);
    }

    /** Finds an entry by its case-insensitive slash-separated path, or returns null. */
    public function findEntry(string $path): ?DirectoryEntry
    {
        $key = $this->normalizePath($path);
        return $this->entriesByPath[$key] ?? null;
    }

    /** Returns true when a stream exists at the supplied path. */
    public function hasStream(string $path): bool
    {
        $entry = $this->findEntry($path);
        return $entry !== null && $entry->isStream();
    }

    /**
     * Returns the direct children of a storage.
     *
     * Pass an empty path for the root storage.
     *
     * @return list<DirectoryEntry>
     */
    public function getChildren(string $storagePath = ''): array
    {
        $key = $this->normalizePath($storagePath);
        $storage = $this->entriesByPath[$key] ?? null;
        if ($storage === null || !$storage->isStorage()) {
            throw new CfbfException(sprintf('Storage "%s" does not exist.', $storagePath));
        }

        return $this->childrenByPath[$key] ?? [];
    }

    /** Opens a named stream for incremental, seekable reading. */
    public function openStream(string|DirectoryEntry $path): Stream
    {
        if ($path instanceof DirectoryEntry) {
            $this->assertOwnEntry($path);
            $entry = $path;
        } else {
            $entry = $this->findEntry($path);
        }
        if ($entry === null || !$entry->isStream()) {
            $description = $path instanceof DirectoryEntry ? $path->getPath() : $path;
            throw new CfbfException(sprintf('Stream "%s" does not exist.', $description));
        }
        return new Stream($this, $entry);
    }

    /** Returns the complete contents of a named stream. */
    public function getStreamContents(string|DirectoryEntry $path): string
    {
        return $this->openStream($path)->getContents();
    }

    /** @internal Reads a byte range from a directory stream. */
    public function readEntry(DirectoryEntry $entry, int $offset, int $length): string
    {
        $this->assertOwnEntry($entry);
        $size = $entry->getSize();
        if ($offset < 0 || $offset > $size) {
            throw new \InvalidArgumentException('Stream offset is outside the stream.');
        }
        $length = min($length, $size - $offset);
        if ($length <= 0) {
            return '';
        }
        if ($size < $this->miniCutoff) {
            return $this->readChainRange($this->miniFat, $this->miniSectorSize, $entry->getStartSector(), $offset, $length);
        }
        return $this->readRegularChainRange($entry->getStartSector(), $offset, $length);
    }

    private function parse(): void
    {
        $header = $this->reader->read(0, 512);
        if (substr($header, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            throw new CfbfException('Invalid CFBF signature.');
        }
        // MS-CFB allows only the little-endian marker, 0xFFFE.
        if (substr($header, 28, 2) !== "\xFE\xFF") {
            throw new CfbfException('Invalid CFBF byte-order marker; only little-endian files are supported.');
        }

        $versionFields = unpack(
            'vminorVersion/vmajorVersion/x2/vsectorShift/vminiSectorShift',
            $header,
            24,
        );
        if ($versionFields === false) {
            throw new CfbfException('Cannot decode the CFBF version fields.');
        }
        $this->majorVersion = $versionFields['majorVersion'];
        $minorVersion = $versionFields['minorVersion'];
        $sectorShift = $versionFields['sectorShift'];
        if (
            ($this->majorVersion !== 3 && $this->majorVersion !== 4)
            || ($this->majorVersion === 3 && $sectorShift !== 9)
            || ($this->majorVersion === 4 && $sectorShift !== 12)
        ) {
            throw new CfbfException('Unsupported CFBF version or sector size.');
        }
        $this->sectorSize = 1 << $sectorShift;
        $miniSectorShift = $versionFields['miniSectorShift'];
        if ($miniSectorShift !== 6) {
            throw new CfbfException('Unsupported CFBF mini-sector size.');
        }
        $this->miniSectorSize = 1 << $miniSectorShift;
        $headerValues = $this->uint32Array(substr($header, 44, 32));
        if (count($headerValues) !== 8) {
            throw new CfbfException('Cannot decode the CFBF header.');
        }
        [
            $fatCount,
            $directoryStart,
            $transactionSignature,
            $this->miniCutoff,
            $miniFatStart,
            $miniFatCount,
            $difatStart,
            $difatCount,
        ] = $headerValues;
        if ($this->miniCutoff !== 4096) {
            throw new CfbfException('Unsupported CFBF mini-stream cutoff.');
        }
        if ($fatCount > intdiv($this->reader->size(), $this->sectorSize)) {
            throw new CfbfException('Declared FAT size exceeds the compound file size.');
        }

        $this->header = new Header(
            $minorVersion,
            $this->majorVersion,
            $sectorShift,
            $miniSectorShift,
            $fatCount,
            $directoryStart,
            $transactionSignature,
            $this->miniCutoff,
            $miniFatStart,
            $miniFatCount,
            $difatStart,
            $difatCount,
            $this->u32($header, 40),
        );

        $fatSectors = [];
        foreach ($this->uint32Array(substr($header, 76, 109 * 4)) as $id) {
            if ($id !== SectorChain::FREE) {
                $fatSectors[] = $id;
            }
        }
        $visited = [];
        for ($n = 0; $n < $difatCount && $difatStart !== SectorChain::END; $n++) {
            if (isset($visited[$difatStart])) {
                throw new CfbfException('Cycle in DIFAT chain.');
            }
            $visited[$difatStart] = true;
            $sector = $this->sector($difatStart);
            $difatEntries = $this->uint32Array($sector);
            $nextDifat = array_pop($difatEntries);
            foreach ($difatEntries as $id) {
                if ($id !== SectorChain::FREE) {
                    $fatSectors[] = $id;
                }
            }
            $difatStart = $nextDifat ?? SectorChain::END;
        }
        if (count($fatSectors) < $fatCount) {
            throw new CfbfException('DIFAT contains fewer FAT sectors than declared.');
        }
        $this->difat = array_slice($fatSectors, 0, $fatCount);
        if (count(array_unique($this->difat)) !== count($this->difat)) {
            throw new CfbfException('DIFAT contains duplicate FAT sector references.');
        }
        $fatBytes = $this->readSectorRuns($this->difat, 0, $fatCount * $this->sectorSize);
        $this->fat = $this->uint32Array($fatBytes);

        if ($miniFatCount > 0) {
            $bytes = $this->readRegularChain($miniFatStart, $miniFatCount * $this->sectorSize);
            $this->miniFat = $this->uint32Array($bytes);
        }
        $this->parseDirectory($this->readRegularChain($directoryStart));
        if (!$this->root instanceof DirectoryEntry) {
            throw new CfbfException('Root directory entry is missing.');
        }
        $root = $this->root;
        if ($root->getSize() > 0) {
            $sectors = $this->chain($root->getStartSector(), $this->fat);
            $available = count($sectors) * $this->sectorSize;
            $this->miniStreamSize = min($root->getSize(), $available);
            $this->miniStreamSectors = $sectors;
            // Retain eager bounds validation without loading the payload.
            $remaining = $this->miniStreamSize;
            foreach ($sectors as $sector) {
                if ($remaining === 0) {
                    break;
                }
                $length = min($remaining, $this->sectorSize);
                if ($this->sectorOffset($sector) > $this->reader->size() - $length) {
                    throw new CfbfException('Attempted to read outside the compound file.');
                }
                $remaining -= $length;
            }
        }
        $parentKeys = $this->indexDirectoryTree($root);
        $root->setPath('');
        $this->entriesByPath[''] = $root;
        $this->entries = array_intersect_key($this->entries, $parentKeys + [$root->getId() => '']);
        // Preserve directory-record order, as exposed by getEntries().
        foreach ($this->entries as $id => $entry) {
            if ($entry !== $root) {
                $this->childrenByPath[$parentKeys[$id]][] = $entry;
            }
        }
        $this->assertDisjointStreamChains();
    }

    /**
     * Rejects files in which two streams share a sector.
     *
     * Overlapping chains are never produced by a conforming writer, and they let a
     * small file expand without limit when every stream is read or the file is
     * rewritten. Only links needed for each stream's declared size are walked. A
     * chain that is broken or cycles simply stops here: reading that stream
     * reports the precise error, as before.
     */
    private function assertDisjointStreamChains(): void
    {
        $regular = str_repeat("\0", count($this->fat));
        foreach ($this->miniStreamSectors as $sector) {
            $regular[$sector] = "\1";
        }
        $mini = str_repeat("\0", count($this->miniFat));
        foreach ($this->entries as $entry) {
            $size = $entry->getSize();
            if (!$entry->isStream() || $size === 0) {
                continue;
            }
            if ($size < $this->miniCutoff) {
                $this->claimChain($mini, $this->miniFat, $entry->getStartSector(), intdiv($size + $this->miniSectorSize - 1, $this->miniSectorSize));
            } else {
                $this->claimChain($regular, $this->fat, $entry->getStartSector(), intdiv($size + $this->sectorSize - 1, $this->sectorSize));
            }
        }
    }

    /** @param array<int, int> $table */
    private function claimChain(string &$claimed, array $table, int $start, int $units): void
    {
        $current = $start;
        for ($walked = 0; $walked < $units && $current !== SectorChain::END; $walked++) {
            // Every marker is at or above DIFAT; a broken link ends the walk.
            if ($current >= SectorChain::DIFAT || !isset($table[$current])) {
                return;
            }
            if ($claimed[$current] !== "\0") {
                // Rare, so tell a cycle in this chain from another stream's sector
                // by walking this chain again up to here.
                for ($unit = $start, $step = 0; $step < $walked; $unit = $table[$unit], $step++) {
                    if ($unit === $current) {
                        return;
                    }
                }
                throw new CfbfException('Streams share sectors; sector chains overlap.');
            }
            $claimed[$current] = "\1";
            $current = $table[$current];
        }
    }

    private function parseDirectory(string $bytes): void
    {
        $format = 'x64/vnameLength/Ctype/Ccolor/VleftId/VrightId/VchildId/a16classId/VstateBits/'
            . 'VcreationLow/VcreationHigh/VmodifiedLow/VmodifiedHigh/VstartSector/VsizeLow/VsizeHigh';
        $length = strlen($bytes);

        for ($offset = 0, $id = 0; $offset + 128 <= $length; $offset += 128, $id++) {
            $fields = unpack($format, $bytes, $offset);
            if ($fields === false) {
                throw new CfbfException('Cannot decode a directory entry.');
            }
            $type = $fields['type'];
            if ($type === 0) {
                continue;
            }
            if (!in_array($type, [DirectoryEntry::TYPE_STORAGE, DirectoryEntry::TYPE_STREAM, DirectoryEntry::TYPE_ROOT], true)) {
                throw new CfbfException('Invalid directory entry type.');
            }
            if ($fields['color'] !== 0 && $fields['color'] !== 1) {
                throw new CfbfException('Invalid directory entry color.');
            }
            $nameLength = $fields['nameLength'];
            if ($nameLength < 2 || $nameLength > 64 || $nameLength % 2 !== 0) {
                throw new CfbfException('Invalid directory entry name length.');
            }
            if ($nameLength === 2 && $type !== DirectoryEntry::TYPE_ROOT) {
                throw new CfbfException('Directory entry name is empty.');
            }
            $encoded = substr($bytes, $offset, $nameLength - 2);
            if (substr($bytes, $offset + $nameLength - 2, 2) !== "\0\0") {
                throw new CfbfException('Directory entry name is not null-terminated.');
            }
            if (!mb_check_encoding($encoded, 'UTF-16LE')) {
                throw new CfbfException('Directory entry name is not valid UTF-16.');
            }
            $name = mb_convert_encoding($encoded, 'UTF-8', 'UTF-16LE');
            if (str_contains($name, "\0")) {
                throw new CfbfException('Directory entry name contains a null character.');
            }
            if (strpbrk($name, '/\\:!') !== false) {
                throw new CfbfException(sprintf('Directory entry name "%s" contains a reserved character.', $name));
            }
            $low = $fields['sizeLow'];
            $high = $fields['sizeHigh'];
            $size = $this->majorVersion === 3 ? $low : $this->combine64($low, $high);
            // No stream can hold more bytes than its container; rejecting larger
            // sizes also keeps every later offset computation inside int range.
            if ($type === DirectoryEntry::TYPE_STREAM && $size > $this->reader->size()) {
                throw new CfbfException(sprintf('Stream "%s" declares a size larger than the compound file.', $name));
            }
            $creationFileTime = FileTime::ticks($fields['creationLow'], $fields['creationHigh']);
            $modifiedFileTime = FileTime::ticks($fields['modifiedLow'], $fields['modifiedHigh']);
            $entry = new DirectoryEntry(
                $this,
                $id,
                $name,
                $nameLength,
                $type,
                $fields['color'],
                $fields['leftId'],
                $fields['rightId'],
                $fields['childId'],
                $this->decodeClassId($fields['classId']),
                $fields['stateBits'],
                FileTime::fromTicks($creationFileTime),
                FileTime::fromTicks($modifiedFileTime),
                $fields['startSector'],
                $size,
                $creationFileTime,
                $modifiedFileTime,
            );
            $this->entries[$id] = $entry;
            if ($type === DirectoryEntry::TYPE_ROOT) {
                if ($this->root !== null) {
                    throw new CfbfException('Multiple root directory entries.');
                }
                $this->root = $entry;
            }
        }
    }

    /**
     * Assigns paths to every entry reachable from the root using an explicit
     * stack, so degenerate sibling lists cannot exhaust the call stack.
     *
     * @return array<int, string> Normalized parent path of each reachable non-root entry, by ID.
     */
    private function indexDirectoryTree(DirectoryEntry $root): array
    {
        $seen = [$root->getId() => true];
        $parentKeys = [];
        $pathBytes = 0;
        $pathBudget = count($this->entries) * self::MAX_PATH_BYTES_PER_ENTRY;
        $stack = [[$root->childId, '', '']];
        while ($stack !== []) {
            [$id, $parent, $parentKey] = array_pop($stack);
            if ($id === self::NONE) {
                continue;
            }
            if (isset($seen[$id])) {
                throw new CfbfException('Cycle in directory tree.');
            }
            if (!isset($this->entries[$id])) {
                throw new CfbfException('Directory tree references a missing entry.');
            }
            $seen[$id] = true;
            $entry = $this->entries[$id];
            $path = $parent === '' ? $entry->getName() : $parent . '/' . $entry->getName();
            $pathBytes += strlen($path);
            if ($pathBytes > $pathBudget) {
                throw new CfbfException('Directory tree is nested too deeply.');
            }
            $entry->setPath($path);
            $normalizedPath = $this->normalizePath($path);
            if (isset($this->entriesByPath[$normalizedPath])) {
                throw new CfbfException('Directory contains duplicate entry paths.');
            }
            $this->entriesByPath[$normalizedPath] = $entry;
            $parentKeys[$id] = $parentKey;
            $stack[] = [$entry->rightId, $parent, $parentKey];
            $stack[] = [$entry->leftId, $parent, $parentKey];
            if ($entry->isStorage()) {
                $stack[] = [$entry->childId, $path, $normalizedPath];
            }
        }

        return $parentKeys;
    }

    private function readRegularChain(int $start, ?int $limit = null): string
    {
        $sectors = $this->chain($start, $this->fat);
        $length = $limit ?? count($sectors) * $this->sectorSize;

        return $this->readSectorRuns($sectors, 0, $length);
    }

    private function readRegularChainRange(int $start, int $offset, int $length): string
    {
        $first = intdiv($offset, $this->sectorSize);
        $inside = $offset % $this->sectorSize;
        $count = intdiv($inside + $length + $this->sectorSize - 1, $this->sectorSize);
        $sectors = $this->regularChainCache->range($start, $this->fat, $first, $count);

        return $this->readSectorRuns($sectors, $inside, $length);
    }

    /**
     * Reads adjacent physical sectors in a single I/O operation.
     *
     * @param list<int> $sectors
     */
    private function readSectorRuns(array $sectors, int $inside, int $length): string
    {
        $result = '';
        $remaining = $length;
        $count = count($sectors);
        for ($index = 0; $index < $count && $remaining > 0;) {
            $runStart = $sectors[$index];
            $runLength = 1;
            while (
                $index + $runLength < $count
                && $sectors[$index + $runLength] === $runStart + $runLength
            ) {
                $runLength++;
            }

            $available = $runLength * $this->sectorSize - $inside;
            $readLength = min($available, $remaining);
            $result .= $this->reader->read($this->sectorOffset($runStart) + $inside, $readLength);
            $remaining -= $readLength;
            $inside = 0;
            $index += $runLength;
        }
        if ($remaining !== 0) {
            throw new CfbfException('Sector chain is shorter than the requested byte range.');
        }

        return $result;
    }

    /** @param array<int, int> $table */
    private function readChainRange(array $table, int $unitSize, int $start, int $offset, int $length): string
    {
        $first = intdiv($offset, $unitSize);
        $inside = $offset % $unitSize;
        $count = intdiv($inside + $length + $unitSize - 1, $unitSize);
        $units = $this->miniChainCache->range($start, $table, $first, $count);

        $result = '';
        $unitCount = count($units);
        $unitsPerBlock = intdiv(self::MINI_STREAM_BLOCK_SIZE, $unitSize);
        for ($index = 0; $index < $unitCount;) {
            $unit = $units[$index];
            $run = 1;
            while (
                $index + $run < $unitCount
                && $units[$index + $run] === $unit + $run
                && intdiv($unit + $run, $unitsPerBlock) === intdiv($unit, $unitsPerBlock)
            ) {
                $run++;
            }
            if ($unit < 0 || $unit + $run > intdiv($this->miniStreamSize, $unitSize)) {
                throw new CfbfException('Mini-sector chain references data outside the mini-stream.');
            }
            $available = $run * $unitSize - $inside;
            $result .= $this->readMiniStreamRange(
                $unit * $unitSize + $inside,
                min($available, $length - strlen($result)),
            );
            $inside = 0;
            $index += $run;
            if (strlen($result) >= $length) {
                break;
            }
        }
        if (strlen($result) !== $length) {
            throw new CfbfException('Sector chain is shorter than the declared stream size.');
        }
        return $result;
    }

    /** Reads a run of mini-sectors contained within one cache block. */
    private function readMiniStreamRange(int $offset, int $length): string
    {
        $block = intdiv($offset, self::MINI_STREAM_BLOCK_SIZE);
        if (!isset($this->miniStreamBlocks[$block])) {
            if (count($this->miniStreamBlocks) >= self::MINI_STREAM_CACHE_BLOCKS) {
                unset($this->miniStreamBlocks[array_key_first($this->miniStreamBlocks)]);
            }
            $blockOffset = $block * self::MINI_STREAM_BLOCK_SIZE;
            $blockLength = min(self::MINI_STREAM_BLOCK_SIZE, $this->miniStreamSize - $blockOffset);
            $sectors = array_slice(
                $this->miniStreamSectors,
                intdiv($blockOffset, $this->sectorSize),
                intdiv($blockLength + $this->sectorSize - 1, $this->sectorSize),
            );
            $this->miniStreamBlocks[$block] = $this->readSectorRuns($sectors, 0, $blockLength);
        }
        return substr($this->miniStreamBlocks[$block], $offset % self::MINI_STREAM_BLOCK_SIZE, $length);
    }

    /**
     * @param array<int, int> $table
     * @return list<int>
     */
    private function chain(int $start, array $table): array
    {
        $sectors = [];
        $hare = $start;
        $current = $start;
        while ($current !== SectorChain::END) {
            SectorChain::visit($current, $hare, $table, $sectors === []);
            $sectors[] = $current;
            $current = $table[$current];
        }

        return $sectors;
    }

    private function sector(int $id): string
    {
        return $this->reader->read($this->sectorOffset($id), $this->sectorSize);
    }

    private function sectorOffset(int $id): int
    {
        // In version 4 the 512-byte header is padded to one 4096-byte sector.
        return $this->sectorSize + $id * $this->sectorSize;
    }

    /** @return list<int> */
    private function uint32Array(string $bytes): array
    {
        $usable = strlen($bytes) & ~3;
        if ($usable === 0) {
            return [];
        }

        // unpack() numbers from 1. Decoding a leading dummy word and shifting it off
        // renumbers the array in place; array_values() would copy the whole table.
        $values = unpack('V*', "\0\0\0\0" . substr($bytes, 0, $usable));
        if ($values !== false) {
            array_shift($values);
        }
        if ($values === false || !array_is_list($values)) {
            throw new CfbfException('Cannot decode a 32-bit integer array.');
        }

        return $values;
    }

    private function u16(string $bytes, int $offset): int
    {
        $value = unpack('v', substr($bytes, $offset, 2));
        if ($value === false) {
            throw new CfbfException('Cannot decode a 16-bit integer.');
        }
        return $value[1];
    }

    private function u32(string $bytes, int $offset): int
    {
        $value = unpack('V', substr($bytes, $offset, 4));
        if ($value === false) {
            throw new CfbfException('Cannot decode a 32-bit integer.');
        }
        return $value[1];
    }

    private function combine64(int $low, int $high): int
    {
        if (PHP_INT_SIZE < 8 && $high !== 0) {
            throw new CfbfException('This stream size requires a 64-bit PHP build.');
        }
        if ($high > 0x7FFFFFFF) {
            throw new CfbfException('Stream size exceeds PHP integer range.');
        }
        return $high * 4294967296 + $low;
    }

    private function decodeClassId(string $bytes): string
    {
        if ($bytes === str_repeat("\0", 16)) {
            return '00000000-0000-0000-0000-000000000000';
        }
        $first = $this->u32($bytes, 0);
        $second = $this->u16($bytes, 4);
        $third = $this->u16($bytes, 6);
        return sprintf(
            '%08x-%04x-%04x-%s-%s',
            $first,
            $second,
            $third,
            bin2hex(substr($bytes, 8, 2)),
            bin2hex(substr($bytes, 10, 6)),
        );
    }

    private function normalizePath(string $path): string
    {
        return PathNormalizer::normalize($path);
    }

    private function assertOwnEntry(DirectoryEntry $entry): void
    {
        if (($this->entries[$entry->getId()] ?? null) !== $entry) {
            throw new \InvalidArgumentException('Directory entry belongs to a different compound file.');
        }
    }
}
