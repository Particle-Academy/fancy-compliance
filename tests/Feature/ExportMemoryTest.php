<?php

declare(strict_types=1);

/*
 * The default size cap has to work in the process most hosts have: a real PHP
 * with a memory limit of 128M, building an export just under the cap and then
 * serving it.
 */

/** @return array<string, mixed> */
function buildAt128M(array $input): array
{
    $payload = base64_encode(json_encode(['db' => ':memory:', 'action' => 'big-export', ...$input], JSON_THROW_ON_ERROR));
    $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', dirname(__DIR__).'/Support/worker.php', $payload], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    proc_close($process);

    return json_decode($out, true) ?? ['status' => 'died', 'why' => substr($out.$err, 0, 300)];
}

it('builds and serves an export at the default cap with 128M of memory, from rows handed over as one array', function (string $format): void {
    $result = buildAt128M(['format' => $format]);

    expect($result)->toMatchArray(['status' => 'ready', 'error' => null, 'limit' => '128M'])
        ->and($result['sent'])->toBe($result['bytes'])
        ->and($result['peak'])->toBeLessThan(128 * 1024 * 1024);
})->with(['json', 'zip']);

it('builds and serves an export far larger than memory when the rows are lazy', function (): void {
    $result = buildAt128M(['format' => 'json', 'lazy' => true, 'bytes' => 160_000_000, 'config' => ['fancy-compliance.data_rights.exports.max_bytes' => 200_000_000]]);

    expect($result)->toMatchArray(['status' => 'ready', 'limit' => '128M'])
        ->and($result['sent'])->toBe($result['bytes'])
        ->and($result['bytes'])->toBeGreaterThan(150_000_000);
});
