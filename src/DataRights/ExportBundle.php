<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Everything the registrants wrote for one export, and the two formats it
 * renders to (docs/data-rights-protocol.md, "The export file").
 *
 * Nothing is kept in memory: each write goes straight to a temporary file and
 * the finished document is assembled from it, so an export's size is bounded
 * by `exports.max_bytes` and not by PHP's memory limit. The temporary files
 * are plaintext and live only as long as this object (or the process).
 */
final class ExportBundle
{
    public const FORMAT = 'fancy-compliance.export';

    public const VERSION = 1;

    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    /** @var list<array{registrant: string, name: string, file: bool, offset: int, bytes: int, sha256: string, rows: int|null}> */
    private array $parts = [];

    /** @var array<string, true> */
    private array $seen = [];

    /** @var list<string> */
    private array $registrants = [];

    private int $bytes = 0;

    private readonly TemporaryFile $spool;

    public function __construct(private readonly int $maxBytes, private readonly int $maxFiles)
    {
        $this->spool = new TemporaryFile;
    }

    public function writerFor(string $registrant): ExportWriter
    {
        $this->registrants[] = $registrant;

        return new ExportWriter($registrant, $this);
    }

    /** One value, encoded whole. */
    public function addSection(string $registrant, string $section, mixed $data, ?int $rows): void
    {
        $this->add($registrant, $section, false, static fn (): iterable => [json_encode($data, self::JSON)], $rows);
    }

    /**
     * A list, encoded one row at a time.
     *
     * @param  iterable<mixed>  $data
     */
    public function addRows(string $registrant, string $section, iterable $data, ?int $rows = null): void
    {
        $count = 0;
        $chunks = static function () use ($data, &$count): iterable {
            foreach ($data as $row) {
                yield ($count === 0 ? "[\n" : ",\n").json_encode($row, self::JSON);
                $count++;
            }
            yield $count === 0 ? '[]' : "\n]";
        };
        $index = $this->add($registrant, $section, false, $chunks, null);
        $this->parts[$index]['rows'] = $rows ?? $count;
    }

    /** @param string|resource $contents */
    public function addFile(string $registrant, string $name, mixed $contents): void
    {
        $this->add($registrant, $name, true, static function () use ($contents): iterable {
            if (is_string($contents)) {
                yield $contents;

                return;
            }
            while (! feof($contents)) {
                $chunk = fread($contents, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Could not read an attached file.');
                }
                yield $chunk;
            }
        }, null);
    }

    /**
     * The finished export in a temporary file, deleted with the object.
     *
     * @param  array{type: string, id: string}  $subject
     */
    public function render(string $format, array $subject, string $generatedAt): TemporaryFile
    {
        $this->spool->close();
        $file = $format === 'zip' ? $this->zip($subject, $generatedAt) : $this->json($subject, $generatedAt);
        if ($file->bytes() > $this->maxBytes) {
            throw new ExportLimitExceeded('too_large');
        }

        return $file;
    }

    /** @param array{type: string, id: string} $subject */
    private function json(array $subject, string $generatedAt): TemporaryFile
    {
        $sections = [];
        $omitted = [];
        foreach ($this->parts as $part) {
            if ($part['file']) {
                $omitted[] = ['registrant' => $part['registrant'], 'name' => $part['name'], 'bytes' => $part['bytes']];
            } else {
                $sections[$part['registrant']][] = $part;
            }
        }

        $out = new TemporaryFile;
        $head = json_encode(['format' => self::FORMAT, 'version' => self::VERSION, 'subject' => $subject, 'generated_at' => $generatedAt], self::JSON);
        $out->write(substr($head, 0, -1).",\n\"sections\":{");
        $spool = $this->spool->reader();
        $firstRegistrant = true;
        foreach ($sections as $registrant => $parts) {
            $out->write(($firstRegistrant ? '' : ',')."\n".json_encode((string) $registrant, self::JSON).':{');
            $firstRegistrant = false;
            foreach ($parts as $i => $part) {
                $out->write(($i === 0 ? '' : ',')."\n".json_encode($part['name'], self::JSON).':');
                $out->copy($spool, $part['offset'], $part['bytes']);
            }
            $out->write('}');
        }
        fclose($spool);
        $out->write("},\n\"files_omitted\":".json_encode($omitted, self::JSON)."}\n");
        $out->close();

        return $out;
    }

    /** @param array{type: string, id: string} $subject */
    private function zip(array $subject, string $generatedAt): TemporaryFile
    {
        if (! DataRightsConfig::zipAvailable()) {
            throw new ExportLimitExceeded('zip_unavailable');
        }
        $path = static fn (array $part): string => $part['registrant'].'/'.($part['file'] ? 'files/'.$part['name'] : $part['name'].'.json');
        $manifest = [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'subject' => $subject,
            'generated_at' => $generatedAt,
            'registrants' => $this->registrants,
            'files' => array_map(static fn (array $part): array => [
                'path' => $path($part),
                'sha256' => $part['sha256'],
                'bytes' => $part['bytes'],
                'rows' => $part['rows'],
            ], $this->parts),
        ];

        $out = new TemporaryFile;
        $out->close();
        $zip = new ZipArchive;
        if ($zip->open($out->path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not open the export archive.');
        }
        $added = $zip->addFromString('manifest.json', json_encode($manifest, self::JSON | JSON_PRETTY_PRINT));
        foreach ($this->parts as $part) {
            // Read from the spool when the archive is closed, not now. A length of 0 would mean "to the end".
            $added = $added && ($part['bytes'] === 0
                ? $zip->addFromString($path($part), '')
                : $zip->addFile($this->spool->path, $path($part), $part['offset'], $part['bytes']));
        }
        if (! $added || $zip->close() !== true) {
            throw new RuntimeException('Could not write the export archive.');
        }

        return $out;
    }

    /**
     * @param  callable(): iterable<string>  $chunks
     * @return int the part's index
     */
    private function add(string $registrant, string $name, bool $file, callable $chunks, ?int $rows): int
    {
        $id = $registrant.($file ? '/files/' : '/').$name;
        if (isset($this->seen[$id])) {
            throw new InvalidArgumentException(($file ? 'File' : 'Section')." [{$name}] was written twice.");
        }
        if (count($this->parts) >= $this->maxFiles) {
            throw new ExportLimitExceeded('too_many_files');
        }
        $this->seen[$id] = true;
        $offset = $this->spool->bytes();
        $hash = hash_init('sha256');
        foreach ($chunks() as $chunk) {
            $this->bytes += strlen($chunk);
            if ($this->bytes > $this->maxBytes) {
                throw new ExportLimitExceeded('too_large');
            }
            hash_update($hash, $chunk);
            $this->spool->write($chunk);
        }
        $this->parts[] = [
            'registrant' => $registrant, 'name' => $name, 'file' => $file, 'offset' => $offset,
            'bytes' => $this->spool->bytes() - $offset, 'sha256' => hash_final($hash), 'rows' => $rows,
        ];

        return count($this->parts) - 1;
    }
}
