<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use RuntimeException;

/**
 * A private temporary file that is deleted with the object, and at the end of
 * the process if a fatal error (running out of memory, say) skips that. It
 * holds a person's data in plaintext while an export is assembled.
 *
 * @internal
 */
final class TemporaryFile
{
    public readonly string $path;

    /** @var resource|null */
    private $handle;

    private int $bytes = 0;

    /** @var array<string, true> */
    private static array $open = [];

    private static bool $registered = false;

    public function __construct()
    {
        $path = tempnam(sys_get_temp_dir(), 'fancy-compliance-export');
        if ($path === false) {
            throw new RuntimeException('Could not create a temporary file for the export.');
        }
        $this->path = $path;
        self::$open[$path] = true;
        if (! self::$registered) {
            self::$registered = true;
            register_shutdown_function(static function (): void {
                foreach (array_keys(self::$open) as $left) {
                    @unlink($left);
                }
            });
        }
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Could not open a temporary file for the export.');
        }
        $this->handle = $handle;
    }

    public function __destruct()
    {
        $this->close();
        if (@unlink($this->path)) {
            unset(self::$open[$this->path]);
        }
    }

    public function write(string $data): void
    {
        // A full disk writes fewer bytes than asked.
        if ($this->handle === null || fwrite($this->handle, $data) !== strlen($data)) {
            throw new RuntimeException('Could not write a temporary file for the export.');
        }
        $this->bytes += strlen($data);
    }

    /** @param resource $from */
    public function copy($from, int $offset, int $length): void
    {
        if ($this->handle === null || fseek($from, $offset) !== 0 || stream_copy_to_stream($from, $this->handle, $length) !== $length) {
            throw new RuntimeException('Could not write a temporary file for the export.');
        }
        $this->bytes += $length;
    }

    public function close(): void
    {
        if ($this->handle !== null) {
            $handle = $this->handle;
            $this->handle = null;
            if (! fclose($handle)) {
                throw new RuntimeException('Could not write a temporary file for the export.');
            }
        }
    }

    /** @return resource for reading, from the start; the caller closes it */
    public function reader()
    {
        $this->close();
        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Could not read a temporary file for the export.');
        }

        return $handle;
    }

    /** The size so far while writing; the size on disk once closed. */
    public function bytes(): int
    {
        if ($this->handle !== null) {
            return $this->bytes;
        }
        clearstatcache(true, $this->path);

        return (int) filesize($this->path);
    }
}
