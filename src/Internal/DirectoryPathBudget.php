<?php

declare(strict_types=1);

namespace DK\CompoundFile\Internal;

use DK\CompoundFile\Exception\CfbfException;

/** @internal Bounds the total UTF-8 path bytes materialized by the reader. */
final class DirectoryPathBudget
{
    private const BYTES_PER_ENTRY = 2048;

    private int $remaining;

    public function __construct(int $entryCount)
    {
        $this->remaining = $entryCount * self::BYTES_PER_ENTRY;
    }

    public function add(int $pathBytes): void
    {
        if ($pathBytes > $this->remaining) {
            throw new CfbfException('Directory tree is nested too deeply.');
        }
        $this->remaining -= $pathBytes;
    }
}
