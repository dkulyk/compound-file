# Changelog

All notable changes to this project are documented in this file. The format is
based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the
project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.4.1] - 2026-11-30

### Security

- Deeply nested storages no longer cost memory quadratic in the directory
  size. Every entry's path repeats its ancestors' names, so a 1 MiB file of
  nested storages needed about 3 GiB. The parser now rejects a directory whose
  paths average more than 2048 UTF-8 bytes per entry (including the root in
  the entry count). The writer enforces the same budget before writing;
  this is a byte budget, not a fixed nesting-depth limit.
- A stream that declares a size larger than the compound file is rejected at
  open. Before, a version 4 size near `PHP_INT_MAX` overflowed an offset
  calculation and threw `TypeError` instead of `CfbfException`.
- Files in which two streams share sectors are rejected at open. Overlapping
  chains let a small file expand without limit when its streams were read or
  the file was rewritten; a 324 KiB file rewrote to 125 MiB. Broken or cyclic
  chains are still reported when the affected stream is read.
- The stream wrapper opens only plain filesystem paths and `file://` URLs as
  the container. Other wrappers, such as `phar://`, `php://`, `data:` or a
  nested `ole2://`, are refused, including registered schemes beginning with
  a digit, `+`, `-`, or `.`.

### Changed

- The Composer package no longer ships tests, development tools, CI
  configuration and contributor files. It contains `src/`, `docs/`, the
  README, the changelog, the licence and the security policy, and the archive
  is about half the size.

## [0.4.0] - 2026-10-09

### Added

- `CompoundFileWriter::close()` releases the source file that `open()` holds
  for lazy stream copying, and a writer now calls it when it is destroyed.
  Before, the handle stayed open until PHP's cycle collector ran, so a worker
  opening many files could run out of descriptors. It never closes a resource
  or parser supplied by the caller.
- `CompoundFile::release()` closes the parser once no stream opened from it is
  left: open streams stay readable, and the handle is closed when the last one
  is destroyed. `close()` is unchanged and still closes at once.

### Removed

- **Breaking:** big-endian support. MS-CFB requires the byte-order field to be
  0xFFFE, little-endian, and no known producer writes anything else, so the
  big-endian variant was an extension that only this library could read.
  `CompoundFile` now rejects such a file with "Invalid CFBF byte-order marker;
  only little-endian files are supported.", and `CompoundFileWriter::create()`
  no longer takes a byte order. `Header::LITTLE_ENDIAN`, `Header::BIG_ENDIAN`,
  `Header::getByteOrder()`, `Header::isLittleEndian()` and
  `Header::isBigEndian()` are gone, and the `Header` constructor no longer
  takes a byte order.

### Fixed

- `FileTime::toTicks()` and `encode()` raised a `TypeError` for a date in the
  last representable second, 30828-09-14 02:48:05 UTC, once its fraction went
  past .477580. They now throw `CfbfException`, like any other date outside
  the range.
- `FileTime::ticks()` throws `InvalidArgumentException` when a half is not an
  unsigned 32-bit value. It used to return a meaningless count, negative for a
  negative half.
- Directory entry names are validated instead of repaired. A name whose last
  two bytes are not a null terminator, that is not valid UTF-16 (an unpaired
  surrogate), that contains a null character, or that is empty outside the
  root entry is rejected with a `CfbfException`. Before, the terminator bytes
  were dropped unchecked, an unpaired surrogate became "?", and an embedded
  null was kept, so two different on-disk names could read back as the same
  path; a stream with an empty name took the root's path and was dropped when
  the file was rewritten.

## [0.3.1] - 2026-09-23

### Changed

- Sector chains are checked for cycles with Floyd's algorithm instead of a set
  of every visited sector. The set held one entry per sector of the stream
  being read, so memory grew with the stream: reading a single 160 MiB stream
  now peaks at 20 MiB instead of 46 MiB, at the same speed. A looping chain
  still fails with "Cycle in sector chain." before any repeated sector is
  returned, but the error can now arrive up to one cycle length earlier: when
  the loop does not go back to the stream's first sector, a read that stops
  just short of the repeat fails as well.
- Cached sector chains are stored as packed 32-bit values, 4 bytes per sector
  instead of about 16. After reading a 160 MiB stream in 64 KiB chunks, the
  open file holds 10.0 MiB instead of 16.8 MiB. Reading and rewriting a
  64 MiB stream peaks at 12.0 and 14.3 MiB instead of 14.0 and 18.3 MiB, at
  the same speed.
- Opening a file no longer copies its FAT, mini-FAT and DIFAT while decoding
  them. Reading a 160 MiB stream now peaks at 11.3 MiB instead of 18.0 MiB,
  and opening a 64 MiB file at 8.0 MiB instead of 12.0 MiB. Open and read
  times are unchanged.
- The writer builds the FAT and mini-FAT directly as bytes instead of filling
  an array entry by entry and packing it. Saving a 160 MiB file peaks 3.7 MiB
  above its input instead of 16.0 MiB, and building the FAT for it takes
  about 1.4 ms instead of 5.6 ms. Output is byte-for-byte unchanged.

## [0.3.0] - 2026-09-23

### Added

- `FileTime` converts between Windows FILETIME and PHP date objects. Compound
  files use FILETIME for directory entry timestamps, and property set streams
  such as `\x05SummaryInformation` use the same encoding for `VT_FILETIME`
  values, so code that parses those payloads no longer needs its own
  conversion. `decode()`/`encode()` work on the eight little-endian bytes,
  `ticks()`/`fromTicks()`/`toTicks()` on the raw tick count. `encode()` and
  `toTicks()` accept any `DateTimeInterface`; results are always
  `DateTimeImmutable` and keep microsecond precision. Dates outside the
  representable range, 1601-01-01 to 30828-09-14 UTC, raise `CfbfException`
  instead of overflowing, and a negative tick count decodes to `null`. A date
  object resolves to microseconds, so `ticks()` and `fromTicks()` are the way
  to keep an exact tick count when rewriting a value that was read rather than
  computed.

### Changed

- `CompoundFileWriter::setTimestamps()` accepts any `DateTimeInterface`, so a
  plain `DateTime` no longer has to be converted by the caller. Mutable dates
  are copied on the way in, and `DirectoryEntry` still returns
  `DateTimeImmutable`.

## [0.2.7] - 2026-09-09

### Fixed

- Close the owned file handle immediately when parsing fails. Directory entries
  form a reference cycle back to the parser, so the handle previously stayed
  open until cyclic garbage collection ran. Caller-owned resources passed to
  `fromResource()` are still left open.
- Reject a `DirectoryEntry` that belongs to a different parser. Passing a
  foreign entry to `openStream()` or `getStreamContents()` previously applied
  its sector metadata to the receiving file and silently returned bytes from
  the wrong container. Misuse now raises `InvalidArgumentException`.
- Reject directory entry names containing the reserved characters `/`, `\`,
  `:` and `!`. Such names fabricated a hierarchy that no directory entry
  described, which raised a confusing writer error on import or, for a name
  whose fabricated parent was a stream, silently dropped the entry. Files the
  reader previously accepted are now rejected.

## [0.2.6] - 2026-09-07

### Added

- Synthetic time and memory benchmark scenarios covering many storages, many
  mini-streams, and one large stream. Each measured operation runs in a fresh
  process with Xdebug disabled, and re-reading is measured separately from the
  first read.

### Changed

- Read the mini-stream payload on demand in 64 KiB blocks, capped at 1 MiB per
  parser, instead of loading it in full when opening a container.
- Bound the resolved sector-chain caches to 1,024 chains and 32,768 sectors,
  evicting the least recently inserted chains first. Reading 8,000 mini-streams
  from one parser now retains 4 MiB instead of 35 MiB.
- Drop the chain and mini-stream caches in `CompoundFile::close()`, so the
  retained memory is released without waiting for cycle collection.
- Index storage children while parsing, so `getChildren()` no longer scans
  every directory entry.

### Fixed

- Release the compound file handle as soon as a wrapper stream is closed, and
  when a stat call or directory listing finishes.
- Return `false` from the stream wrapper `url_stat()` for missing entries, so
  `file_exists()` no longer reports absent streams and storages as present.
- Decode FILETIME values outside the PHP integer range as unset instead of
  rejecting the whole container with a misleading stream-size error.
- Index the directory tree with an explicit stack, so long degenerate sibling
  lists cannot exhaust the call stack or trip Xdebug nesting limits.

## [0.2.5] - 2026-09-03

### Added

- Expose the version 4 directory-sector count through `Header`.
- Expose raw 100-nanosecond FILETIME values on directory entries and preserve
  them exactly when rewriting imported containers.
- Include full writer rewrite time and throughput in the benchmark output.

### Changed

- Use consistent Unicode-aware path lookup in the reader and writer.
- Copy imported regular streams in 1 MiB blocks instead of one sector at a
  time, substantially improving full-file rewrite throughput.

### Fixed

- Tolerate a root mini-stream size larger than its available FAT chain while
  retaining strict bounds checks for individual mini-stream reads.
- Use the same CFBF uppercase folding for path registries and directory-tree
  ordering, so equivalent names such as `Straße` and `STRASSE` cannot diverge.

## [0.2.4] - 2026-09-03

### Security

- Bound declared FAT data by the input file size and reject duplicate FAT
  sector references, preventing disproportionate memory allocation from a
  small malicious container.

### Fixed

- Reject regular FAT chains that end before the requested stream range.
- Exclude unreachable directory entries so rewriting cannot resurrect orphaned
  or shadowing streams.
- Apply `0666 & ~umask()` permissions when saving a new filesystem file.
- Reject version 3 streams larger than the 2 GiB specification limit before
  allocating tables or copying stream bytes.

## [0.2.3] - 2026-09-02

### Added

- Deterministic mutation coverage for bit flips, integer overwrites, and file
  truncation across regular, mini-FAT, and big-endian containers.
- Repeated writer round-trip coverage for versions 3 and 4 in both byte orders.
- Reproducible real-world benchmark corpus pinned to checksum-verified
  LibreOffice DOC, XLS, and PPT fixtures.

### Changed

- Report median parser-open time, first extraction, random-read throughput, and
  warm extraction throughput for multiple files in text or JSON format.

## [0.2.2] - 2026-09-02

### Fixed

- Read fragmented mini-stream chains without crossing physical mini-sector
  boundaries.
- Reject mini-sector references outside the root mini-stream.

### Changed

- Validate CFBF version/sector-size pairs, mini-sector size, mini-stream cutoff,
  directory entry types and colors, duplicate roots, and duplicate paths.
- Add scheduled LibreOffice interoperability and reader benchmark workflows.
- Avoid duplicate CI runs for pushes to pull-request branches.

## [0.2.1] - 2026-08-26

### Added

- Explicit `CompoundFile::close()` lifecycle API.
- PHP 8.1 through 8.5, lowest-dependency, and Windows CI coverage.

### Fixed

- Durable atomic saves with flushing and synchronization.
- Repeated replacement of an imported source file on Windows.
- Preservation of existing POSIX file permissions during replacement.

## [0.2.0] - 2026-08-26

### Added

- Creation and full-file rewriting of CFBF version 3 and version 4 files.
- Storage and stream creation, replacement, removal, metadata editing, lazy
  copying, resource-backed streams, and atomic filesystem saves.
- Writer interoperability and round-trip tests.

## [0.1.6] - 2026-08-26

### Fixed

- Removed quadratic chain-cache copying for large streams.

## [0.1.5] - 2026-08-26

### Changed

- Reduced directory parsing overhead.

## [0.1.4] - 2026-08-26

### Changed

- Reduced DIFAT decoding overhead.

## [0.1.3] - 2026-08-26

### Changed

- Decode FAT and mini-FAT arrays with bulk `unpack()` operations.

## [0.1.2] - 2026-08-26

### Changed

- Coalesce contiguous sector reads and reuse the current input position.

## [0.1.1] - 2026-08-26

### Added

- Seekable random-access stream reading and reader benchmarks.

## [0.1.0] - 2026-08-26

### Added

- Initial CFBF reader with FAT, DIFAT, mini-FAT, endian-aware parsing, Unicode
  names, resource input, and the read-only `ole2://` stream wrapper.

[Unreleased]: https://github.com/dkulyk/compound-file/compare/v0.4.1...HEAD
[0.4.1]: https://github.com/dkulyk/compound-file/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/dkulyk/compound-file/compare/v0.3.1...v0.4.0
[0.3.1]: https://github.com/dkulyk/compound-file/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/dkulyk/compound-file/compare/v0.2.7...v0.3.0
[0.2.7]: https://github.com/dkulyk/compound-file/compare/v0.2.6...v0.2.7
[0.2.6]: https://github.com/dkulyk/compound-file/compare/v0.2.5...v0.2.6
[0.2.5]: https://github.com/dkulyk/compound-file/compare/v0.2.4...v0.2.5
[0.2.4]: https://github.com/dkulyk/compound-file/compare/v0.2.3...v0.2.4
[0.2.3]: https://github.com/dkulyk/compound-file/compare/v0.2.2...v0.2.3
[0.2.2]: https://github.com/dkulyk/compound-file/compare/v0.2.1...v0.2.2
[0.2.1]: https://github.com/dkulyk/compound-file/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/dkulyk/compound-file/compare/v0.1.6...v0.2.0
[0.1.6]: https://github.com/dkulyk/compound-file/compare/v0.1.5...v0.1.6
[0.1.5]: https://github.com/dkulyk/compound-file/compare/v0.1.4...v0.1.5
[0.1.4]: https://github.com/dkulyk/compound-file/compare/v0.1.3...v0.1.4
[0.1.3]: https://github.com/dkulyk/compound-file/compare/v0.1.2...v0.1.3
[0.1.2]: https://github.com/dkulyk/compound-file/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/dkulyk/compound-file/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/dkulyk/compound-file/releases/tag/v0.1.0
