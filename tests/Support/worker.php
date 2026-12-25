<?php

declare(strict_types=1);

/*
 * A second process, for the tests about two things happening at once: it opens
 * its own connection to the parent's database (a SQLite file, or the server the
 * environment names) and does one thing. Input is
 * JSON on the command line (base64), output one line of JSON.
 *
 * `php worker.php <base64 of {db, now, config, action, ...}>`
 */

use FancyCompliance\Console\ErasureDueCommand;
use FancyCompliance\DataRights\DataRightsRefused;
use FancyCompliance\DataRights\DataSubject;
use FancyCompliance\DataRights\ErasurePlan;
use FancyCompliance\DataRights\ErasureService;
use FancyCompliance\DataRights\ExportService;
use FancyCompliance\DataRights\ExportWriter;
use FancyCompliance\DataRights\SubjectKeys;
use FancyCompliance\Facades\DataRights;
use FancyCompliance\Tests\Support\NullBus;
use FancyCompliance\Tests\Support\TestApp;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require_once dirname(__DIR__).'/registrant.php';

$in = json_decode((string) base64_decode($argv[1], true), true, flags: JSON_THROW_ON_ERROR);
if (isset($in['now'])) {
    Carbon::setTestNow($in['now']);
}
$app = TestApp::boot([
    'fancy-compliance.categories' => [],
    'database.connections.sqlite.database' => $in['db'],
    'database.connections.sqlite.busy_timeout' => 5000,
    ...($in['config'] ?? []),
], attach: ($in['db'] !== ':memory:'));
$app->instance(Dispatcher::class, new NullBus);
$subject = DataSubject::of('user', (string) ($in['user'] ?? '1'));

DataRights::register(registrant('app.notes', erase: function (SubjectKeys $k, ErasurePlan $p) use ($in): void {
    $rows = DB::table('notes')->where('owner', (string) $k->get('user'))->delete();
    if ($in['die'] ?? false) {
        exit(9);
    }
    $p->delete('notes', $rows);
}));

$rows = static function (int $bytes): iterable {
    // Small fields, as a table row has them: this is what costs most in PHP memory per byte of JSON.
    for ($i = 0, $size = 0; $size < $bytes; $i++) {
        $row = ['id' => $i, 'status' => 'paid', 'reference' => 'ORD-'.$i, 'currency' => 'EUR', 'total' => $i % 997, 'note' => str_repeat(chr(97 + $i % 26), 80)];
        $size += strlen((string) json_encode($row)) + 2;
        yield $row;
    }
};

$out = match ($in['action']) {
    'execute' => ['status' => $app->make(ErasureService::class)->execute($in['id'], true)?->status],
    'cancel' => call(fn () => DataRights::cancelErasure($subject, $in['id'])),
    'request-erasure' => call(fn () => DataRights::requestErasure($subject)),
    'request-export' => call(fn () => DataRights::export($subject)),
    'download' => call(function () use ($app, $subject, $in): array {
        parse_str((string) parse_url($in['url'], PHP_URL_QUERY), $query);

        return ['status' => $app->make(ExportService::class)->download($subject, $subject, $in['id'], $query['token'])->getStatusCode()];
    }),
    'erasure-due' => (function () use ($app, $in): array {
        $command = $app->make(ErasureDueCommand::class);
        $command->setLaravel($app);
        $output = new BufferedOutput;

        return ['code' => $command->run(new ArrayInput($in['input'] ?? []), $output), 'output' => $output->fetch()];
    })(),
    // Builds and downloads an export of `bytes` bytes, and says what it peaked at.
    'big-export' => (function () use ($app, $subject, $in, $rows): array {
        $bytes = $in['bytes'] ?? (int) config('fancy-compliance.data_rights.exports.max_bytes') - 100_000;
        DataRights::register(registrant('app.orders', export: function (SubjectKeys $k, ExportWriter $w) use ($in, $rows, $bytes): void {
            ($in['lazy'] ?? false) ? $w->rows('orders', $rows($bytes)) : $w->json('orders', iterator_to_array($rows($bytes), false));
        }));
        $view = DataRights::export($subject, $in['format']);
        $sent = 0;
        if ($view['download'] !== null) {
            parse_str((string) parse_url($view['download']['url'], PHP_URL_QUERY), $query);
            $response = $app->make(ExportService::class)->download($subject, $subject, $view['id'], $query['token']);
            ob_start(function (string $chunk) use (&$sent): string {
                $sent += strlen($chunk);

                return '';
            }, 65536);
            $response->sendContent();
            ob_end_clean();
        }

        return ['status' => $view['status'], 'error' => $view['error'], 'bytes' => $view['bytes'], 'sent' => $sent, 'limit' => ini_get('memory_limit'), 'peak' => memory_get_peak_usage(true)];
    })(),
};

echo json_encode($out, JSON_THROW_ON_ERROR), "\n";

/** @return array<string, mixed> */
function call(Closure $do): array
{
    try {
        return $do();
    } catch (DataRightsRefused $e) {
        return $e->body() + ['http' => $e->status];
    }
}
