<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use RuntimeException;

/**
 * Encrypts an export file with the app key, a chunk at a time, so neither side
 * holds the whole file. One line per chunk. Each chunk carries, inside the
 * encryption, the export's id, its position and whether it is the last one, so
 * a file that was cut short, reordered or swapped with another does not
 * decrypt.
 *
 * @internal
 */
final class ExportCipher
{
    private const CHUNK = 262_144;

    public function __construct(private readonly StringEncrypter $encrypter) {}

    public function encrypt(string $exportId, TemporaryFile $plain): TemporaryFile
    {
        $out = new TemporaryFile;
        $in = $plain->reader();
        $index = 0;
        do {
            $chunk = stream_get_contents($in, self::CHUNK);
            if ($chunk === false) {
                throw new RuntimeException('Could not read a temporary file for the export.');
            }
            // A short read is the end; a file that is an exact multiple ends with an empty chunk.
            $last = strlen($chunk) < self::CHUNK;
            $out->write($this->encrypter->encryptString($this->header($exportId, $index, $last).$chunk)."\n");
            $index++;
        } while (! $last);
        fclose($in);
        $out->close();

        return $out;
    }

    /**
     * @param  resource  $in
     *
     * @throws DecryptException when any part of it is not what was written
     * @throws ExportCutShort when it ends too early: the file was cut, or only this read of it
     */
    public function decrypt(string $exportId, $in): TemporaryFile
    {
        $out = new TemporaryFile;
        $index = 0;
        $last = false;
        $read = 0;
        while (! $last) {
            $line = fgets($in);
            $read += strlen((string) $line);
            if ($line === false || ! str_ends_with($line, "\n")) {
                throw new ExportCutShort($read);
            }
            $chunk = $this->encrypter->decryptString(rtrim($line, "\n"));
            $last = str_starts_with($chunk, $this->header($exportId, $index, true));
            $header = $this->header($exportId, $index, $last);
            if (! str_starts_with($chunk, $header)) {
                throw new DecryptException('The export file is damaged.');
            }
            $out->write(substr($chunk, strlen($header)));
            $index++;
        }
        if (fgets($in) !== false) {
            throw new DecryptException('The export file is damaged.');
        }
        $out->close();

        return $out;
    }

    private function header(string $exportId, int $index, bool $last): string
    {
        return $exportId.':'.$index.':'.($last ? 'last' : 'more')."\n";
    }
}
