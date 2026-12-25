<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use RuntimeException;

/**
 * An export file ended before its last piece. Whether the file itself is short
 * or only this read of it was, its size on the disk says.
 *
 * @internal
 */
final class ExportCutShort extends RuntimeException
{
    public function __construct(public readonly int $read)
    {
        parent::__construct("An export file ended early, after {$read} bytes.");
    }
}
