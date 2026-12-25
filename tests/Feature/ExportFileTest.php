<?php

declare(strict_types=1);

use FancyCompliance\DataRights\ExportWriter;
use FancyCompliance\DataRights\Registrants\ConsentLedgerRegistrant;
use FancyCompliance\DataRights\SubjectKeys;
use FancyCompliance\DataRights\TemporaryFile;
use FancyCompliance\Facades\DataRights;
use FancyCompliance\Tests\Support\TestApp;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;

/*
 * The export file: what a cut or altered one is taken for, what a killed build
 * leaves behind, and what the export says it left out.
 */

/** The local disk, whose reads stop after `$bytes` bytes, as a dropped connection does. */
function cutDisk(int $bytes): object
{
    $local = app('filesystem')->disk('local');
    $disk = new class($local->getDriver(), $local->getAdapter(), ['throw' => false]) extends FilesystemAdapter
    {
        public ?int $cut = null;

        public function readStream($path)
        {
            $stream = parent::readStream($path);
            if ($this->cut === null) {
                return $stream;
            }
            $short = fopen('php://temp', 'w+b');
            stream_copy_to_stream($stream, $short, $this->cut);
            rewind($short);

            return $short;
        }
    };
    $disk->cut = $bytes;
    app('filesystem')->set('local', $disk);

    return $disk;
}

/** A ready export of several encrypted chunks. @return array{FancyCompliance\Tests\Support\User, string, string} person, URL and the file's path */
function bigExport(): array
{
    DataRights::register(registrant('app.big', export: fn (SubjectKeys $k, ExportWriter $w) => $w->json('text', ['a' => str_repeat('abcdefgh', 100_000)])));
    $ada = makeUser();
    $url = downloadPath(postExport($ada)['body']['export']);
    $file = TestApp::storagePath().'/'.diskFiles()[0];
    expect(count(file($file)))->toBeGreaterThan(3);

    return [$ada, $url, $file];
}

it('answers 503 and keeps the export when the disk stops part-way through it', function (Closure $at): void {
    rightsApp();
    [$ada, $url, $file] = bigExport();
    $disk = cutDisk($at((string) file_get_contents($file)));

    $answer = rawHttp('GET', $url, $ada);

    expect($answer['status'])->toBe(503)
        ->and(json_decode($answer['content'], true))->toBe(['error' => 'storage_unavailable'])
        ->and(DB::table('fancy_compliance_exports')->value('status'))->toBe('ready')
        ->and(is_file($file))->toBeTrue();

    $disk->cut = null;
    expect(rawHttp('GET', $url, $ada)['status'])->toBe(200);
})->with([
    'before the first byte' => [fn (string $file): int => 0],
    'inside a piece' => [fn (string $file): int => 1000],
    'between two pieces' => [fn (string $file): int => strpos($file, "\n") + 1],
    'just before the end' => [fn (string $file): int => strlen($file) - 1],
]);

it('expires an export whose stored file is damaged', function (Closure $damage): void {
    rightsApp();
    [$ada, $url, $file] = bigExport();
    file_put_contents($file, $damage(file($file)));

    expect(rawHttp('GET', $url, $ada)['status'])->toBe(410)
        ->and(DB::table('fancy_compliance_exports')->value('status'))->toBe('expired')
        ->and(is_file($file))->toBeFalse();
})->with([
    'two pieces swapped' => [fn (array $lines): array => [$lines[1], $lines[0], ...array_slice($lines, 2)]],
    'a piece repeated in place of the next' => [fn (array $lines): array => [$lines[0], $lines[0], ...array_slice($lines, 2)]],
    'a piece missing' => [fn (array $lines): array => array_slice($lines, 1)],
    'the end missing' => [fn (array $lines): array => array_slice($lines, 0, -1)],
    'cut inside a piece' => [fn (array $lines): string => substr(implode('', $lines), 0, 1000)],
    'emptied' => [fn (): string => ''],
    'more after the end' => [fn (array $lines): array => [...$lines, $lines[0]]],
]);

it('deletes what a killed build left in the temp folder, and nothing else', function (): void {
    rightsApp(['fancy-compliance.data_rights.exports.pending_minutes' => 30]);
    $dir = sys_get_temp_dir().'/';
    $old = 'fancy-compliance-export-'.str_repeat('a', 32);
    $new = 'fancy-compliance-export-'.str_repeat('b', 32);
    $files = [
        $old => 31,
        $new => 29,
        'fancy-compliance-export-old' => 31,
        $old.'.bak' => 31,
        'fancy-compliance-export-'.str_repeat('g', 32) => 31,
        'fancy-compliance-other-old' => 31,
        'another-export-old' => 31,
    ];
    foreach ($files as $name => $minutes) {
        file_put_contents($dir.$name, 'a person\'s data');
        touch($dir.$name, time() - $minutes * 60);
    }

    try {
        postExport(makeUser());
        clearstatcache();
        $left = array_values(array_filter(array_keys($files), fn (string $name): bool => is_file($dir.$name)));
        expect($left)->toBe(array_values(array_diff(array_keys($files), [$old])));

        // The scheduled command does it too, for an app where nobody asks for another export.
        touch($dir.$new, time() - 31 * 60);
        runErasureDue();
        clearstatcache();
        expect(is_file($dir.$new))->toBeFalse();
    } finally {
        array_map(fn (string $name) => @unlink($dir.$name), array_keys($files));
    }
});

it('never sweeps a temporary file this process still uses, however old it looks', function (): void {
    $file = new TemporaryFile;
    $file->write('a person\'s data');
    // Closed for writing, and still to be read: nothing but the class's own list protects it.
    $file->close();
    touch($file->path, time() - 3600);
    clearstatcache();

    TemporaryFile::sweep(30);

    clearstatcache();
    expect(is_file($file->path))->toBeTrue();
});

it('names its temporary files so that they can be found again, readable by nobody else', function (): void {
    rightsApp();
    $seen = [];
    DataRights::register(registrant('app.looks', export: function () use (&$seen): void {
        $seen = glob(sys_get_temp_dir().'/fancy-compliance-export*') ?: [];
        if (DIRECTORY_SEPARATOR === '/') {
            expect(fileperms($seen[0]) & 0o077)->toBe(0);
        }
    }));

    expect(postExport(makeUser())['body']['export']['status'])->toBe('ready')
        ->and($seen)->not->toBe([]);
});

it('says how many decisions of a shared browser the export leaves out, and why', function (): void {
    rightsApp();
    $ada = makeUser('Ada');
    $guest = http('POST', '/fancy-compliance/consent', ['granted' => ['analytics'], 'source' => 'banner']);
    $token = $guest['cookies'][GUEST_COOKIE]->getValue();
    http('POST', '/fancy-compliance/consent', ['granted' => [], 'source' => 'preferences'], [GUEST_COOKIE => $token]);
    makeRequest('POST', '/', [GUEST_COOKIE => $token], $ada);
    consent()->linkGuestToUser(app('request'), $ada);
    expect(exportOf($ada)['sections']['fancy-compliance.consents'])->not->toHaveKey('not_included');

    $bob = makeUser('Bob');
    makeRequest('POST', '/', [GUEST_COOKIE => $token], $bob);
    consent()->linkGuestToUser(app('request'), $bob);

    expect(exportOf($ada)['sections']['fancy-compliance.consents'])->toHaveKey('consents')
        ->and(exportOf($ada)['sections']['fancy-compliance.consents']['not_included'])
        ->toBe([['table' => 'fancy_compliance_consents', 'rows' => 2, 'reason' => ConsentLedgerRegistrant::SHARED_REASON]]);
});
