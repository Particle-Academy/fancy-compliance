<?php

declare(strict_types=1);

use FancyCompliance\DataRights\ErasurePlan;
use FancyCompliance\DataRights\ExportWriter;
use FancyCompliance\DataRights\SubjectKeys;
use FancyCompliance\Facades\DataRights;
use FancyCompliance\Tests\Support\NullBus;
use FancyCompliance\Tests\Support\TestApp;
use FancyCompliance\Tests\Support\User;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Two things at once, for real: the test holds one connection to a database (a
 * SQLite file, or a server in CI), and a second PHP process opens its own and
 * acts at the worst moment. SQLite lets one of them write at a time, so only
 * the servers show what a row lock does.
 */

/** A kernel on a database file another process can open. */
function sharedApp(array $config = []): string
{
    $db = str_replace('\\', '/', (string) tempnam(sys_get_temp_dir(), 'fcrace'));
    rightsApp(['database.connections.sqlite.database' => $db, 'database.connections.sqlite.busy_timeout' => 5000, ...$config]);
    Schema::create('notes', function (Blueprint $table): void {
        $table->id();
        $table->string('owner');
    });

    return $db;
}

/** @return array<string, mixed> what the other process said, plus its `exit` code */
function elsewhere(string $db, string $action, array $input = []): array
{
    return start($db, $action, $input)();
}

/** Starts the other process and does not wait. @return Closure(): array<string, mixed> waits for it, and returns what it said */
function start(string $db, string $action, array $input = []): Closure
{
    $payload = base64_encode(json_encode(['db' => $db, 'now' => Carbon::now()->toDateTimeString(), 'action' => $action, ...$input], JSON_THROW_ON_ERROR));
    $process = proc_open([PHP_BINARY, dirname(__DIR__).'/Support/worker.php', $payload], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    return function () use ($process, $pipes): array {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $exit = proc_close($process);
        $result = json_decode((string) $out, true);
        if (! is_array($result) && $exit === 0) {
            throw new RuntimeException("The other process said: {$out}{$err}");
        }

        return ['exit' => $exit, ...($result ?? ['output' => $out.$err])];
    };
}

/** Waits until the other process waits for a lock this one holds. SQLite cannot tell, so there it only gets the time to. */
function otherIsWaiting(): bool
{
    if (TestApp::driver() === 'sqlite') {
        usleep(1_500_000);

        return true;
    }
    $waiting = TestApp::driver() === 'pgsql'
        ? 'select count(*) as n from pg_locks where not granted'
        : "select count(*) as n from information_schema.innodb_trx where trx_state = 'LOCK WAIT'";
    for ($tries = 0; $tries < 50; $tries++) {
        if ((int) DB::selectOne($waiting)->n > 0) {
            return true;
        }
        usleep(150_000);
    }

    return false;
}

/** Runs `$then` once, right after the first query matching `$pattern`. */
function afterQuery(string $pattern, Closure $then): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($pattern, $then, &$done): void {
        if (! $done && preg_match($pattern, strtr($query->sql, '`', '"')) === 1) {
            $done = true;
            $then();
        }
    });
}

function deleteNotes(): void
{
    DataRights::register(registrant('app.notes', erase: fn (SubjectKeys $k, ErasurePlan $p) => $p->delete('notes', DB::table('notes')->where('owner', (string) $k->get('user'))->delete())));
}

function noteFor(User $user): void
{
    DB::table('notes')->insert(['owner' => (string) $user->id]);
}

const READS_THE_REQUEST = '/^select \* from "fancy_compliance_erasure_requests" where .*"id" = /';

it('does not say cancelled when the deletion ran between the cancel reading and writing', function (): void {
    $db = sharedApp();
    deleteNotes();
    $ada = makeUser();
    noteFor($ada);
    $id = postErasure($ada)['body']['erasure']['id'];
    Carbon::setTestNow('2026-12-06 00:00:00');
    $other = null;
    afterQuery(READS_THE_REQUEST, function () use (&$other, $db, $id): void {
        $other = elsewhere($db, 'execute', ['id' => $id]);
    });

    $answer = http('POST', "/fancy-compliance/erasure/{$id}/cancel", [], [], $ada);

    expect($other['status'])->toBe('executed')
        ->and(DB::table('notes')->count())->toBe(0)
        ->and($answer['status'])->toBe(409)
        ->and($answer['body']['error'])->toBe('not_cancellable')
        ->and($answer['body']['erasure']['status'])->toBe('executed')
        ->and(DB::table('fancy_compliance_erasure_requests')->value('status'))->toBe('executed')
        ->and(DB::table('fancy_compliance_erasures')->pluck('event')->all())->not->toContain('cancelled');
});

it('deletes nothing when the person cancelled between the execution reading and writing', function (): void {
    $db = sharedApp();
    deleteNotes();
    $ada = makeUser();
    noteFor($ada);
    $id = postErasure($ada)['body']['erasure']['id'];
    Carbon::setTestNow('2026-12-06 00:00:00');
    $other = null;
    afterQuery(READS_THE_REQUEST, function () use (&$other, $db, $id): void {
        $other = elsewhere($db, 'cancel', ['id' => $id]);
    });

    runErasureDue();

    expect($other['status'])->toBe('cancelled')
        ->and(DB::table('notes')->count())->toBe(1)
        ->and(DB::table('fancy_compliance_erasure_requests')->value('status'))->toBe('cancelled')
        ->and(DB::table('fancy_compliance_erasures')->pluck('event')->all())->toBe(['requested', 'cancelled']);
});

it('leaves a request that is running now alone, even with --retry', function (): void {
    $db = sharedApp();
    $ada = makeUser();
    noteFor($ada);
    $calls = 0;
    $other = null;
    DataRights::register(registrant('app.notes', erase: function (SubjectKeys $k, ErasurePlan $p) use (&$calls, &$other, $db): void {
        $calls++;
        $other = elsewhere($db, 'erasure-due', ['input' => ['--retry' => true]]);
        $p->delete('notes', DB::table('notes')->where('owner', (string) $k->get('user'))->delete());
    }));
    $id = postErasure($ada)['body']['erasure']['id'];
    Carbon::setTestNow('2026-12-06 00:00:00');

    [$code] = runErasureDue();

    $view = http('GET', "/fancy-compliance/erasure/{$id}", null, [], $ada)['body']['erasure'];
    $audit = DB::table('fancy_compliance_erasures')->pluck('event');
    expect($other['code'])->toBe(0)
        ->and($other['output'])->not->toContain($id)
        ->and($code)->toBe(0)
        ->and($calls)->toBe(1)
        ->and(array_column($view['registrants'], 'deleted', 'key')['app.notes'])->toBe(['notes' => 1])
        ->and($audit->filter(fn (string $e): bool => $e === 'executing')->count())->toBe(1);
});

it('resumes a request whose worker died, once it has been silent long enough, and repeats nothing it finished', function (): void {
    $db = sharedApp();
    deleteNotes();
    $ada = makeUser();
    seedConsents($ada);
    noteFor($ada);
    $id = postErasure($ada)['body']['erasure']['id'];
    Carbon::setTestNow('2026-12-06 00:00:00');

    $died = elsewhere($db, 'execute', ['id' => $id, 'die' => true]);

    expect($died['exit'])->toBe(9)
        ->and(DB::table('fancy_compliance_erasure_requests')->value('status'))->toBe('executing')
        // The dying registrant's delete was rolled back; the ledger's work and its result were kept.
        ->and(DB::table('notes')->count())->toBe(1)
        ->and(json_decode((string) DB::table('fancy_compliance_erasure_requests')->value('results'), true)['fancy-compliance.consents']['retained'][0]['rows'])->toBe(2);

    runErasureDue(['--retry' => true]);
    expect(DB::table('notes')->count())->toBe(1, 'it was taken over while it could still be running');

    Carbon::setTestNow('2026-12-06 01:00:01');
    expect(runErasureDue()[0])->toBe(1);
    [$code] = runErasureDue(['--retry' => true]);

    $view = http('GET', "/fancy-compliance/erasure/{$id}", null, [], $ada)['body']['erasure'];
    $byKey = array_column($view['registrants'], null, 'key');
    expect($code)->toBe(0)
        ->and($view['status'])->toBe('executed')
        ->and(DB::table('notes')->count())->toBe(0)
        ->and($byKey['app.notes']['deleted'])->toBe(['notes' => 1])
        ->and($byKey['fancy-compliance.consents']['retained'][0]['rows'])->toBe(2)
        ->and(DB::table('fancy_compliance_erasures')->where('registrant', 'fancy-compliance.consents')->count())->toBe(1);
});

it('records one deletion when two are requested at once, so cancelling it leaves none', function (): void {
    $db = sharedApp();
    deleteNotes();
    $ada = makeUser();
    noteFor($ada);
    $other = null;
    // The host's blocker runs after the checks and before the insert: the widest part of the window.
    DataRights::blockErasure(function () use (&$other, $db): ?string {
        $other ??= elsewhere($db, 'request-erasure');

        return null;
    });

    $answer = postErasure($ada);

    expect($other['status'])->toBe('pending')
        ->and(DB::table('fancy_compliance_erasure_requests')->count())->toBe(1)
        ->and($answer['status'])->toBe(409)
        ->and($answer['body']['error'])->toBe('erasure_pending')
        ->and($answer['body']['erasure']['id'])->toBe($other['id']);

    http('POST', "/fancy-compliance/erasure/{$other['id']}/cancel", [], [], $ada);
    Carbon::setTestNow('2026-12-06 00:00:00');
    runErasureDue(['--retry' => true]);
    expect(DB::table('notes')->count())->toBe(1);
});

it('makes a takeover wait for the registrant that is working, and then finds it has moved on', function (): void {
    // SQLite refuses at once, whatever the timeout, when two transactions that began by reading both want to write.
    $config = ['database.connections.sqlite.transaction_mode' => 'IMMEDIATE'];
    $db = sharedApp($config);
    $ada = makeUser();
    noteFor($ada);
    $waited = null;
    $other = null;
    DataRights::register(registrant('app.notes', erase: function (SubjectKeys $k, ErasurePlan $p) use (&$waited, &$other, $db, $config): void {
        $p->delete('notes', DB::table('notes')->where('owner', (string) $k->get('user'))->delete());
        // An hour goes by. To the other worker this one looks dead.
        Carbon::setTestNow('2026-12-06 01:00:01');
        $other = start($db, 'execute', ['id' => DB::table('fancy_compliance_erasure_requests')->value('id'), 'config' => $config]);
        $waited = otherIsWaiting();
    }));
    $id = postErasure($ada)['body']['erasure']['id'];
    Carbon::setTestNow('2026-12-06 00:00:00');

    [$code] = runErasureDue();
    $said = $other();

    $view = http('GET', "/fancy-compliance/erasure/{$id}", null, [], $ada)['body']['erasure'];
    expect($waited)->toBeTrue('the other worker took over without waiting')
        ->and($said['exit'])->toBe(0)
        ->and($code)->toBe(0)
        ->and($view['status'])->toBe('executed')
        ->and(array_column($view['registrants'], 'deleted', 'key')['app.notes'])->toBe(['notes' => 1])
        ->and(DB::table('fancy_compliance_erasures')->where('registrant', 'app.notes')->pluck('event')->all())->toBe(['registrant_executed']);
});

it('answers erasure_pending to a second request that arrives before the first is committed', function (): void {
    $db = sharedApp();
    $ada = makeUser();
    $waited = null;
    $other = null;
    afterQuery('/^insert into "fancy_compliance_erasure_requests"/', function () use (&$waited, &$other, $db): void {
        $other = start($db, 'request-erasure');
        $waited = otherIsWaiting();
    });

    $answer = postErasure($ada);
    $said = $other();

    expect($waited)->toBeTrue('the second request did not wait for the first')
        ->and($answer['status'])->toBe(202)
        ->and($said['error'] ?? $said)->toBe('erasure_pending')
        ->and($said['erasure']['id'])->toBe($answer['body']['erasure']['id'])
        ->and(DB::table('fancy_compliance_erasure_requests')->count())->toBe(1);
});

it('does not make one person\'s request wait for another\'s', function (): void {
    $db = sharedApp();
    $ada = makeUser('Ada');
    $bob = makeUser('Bob');
    $other = null;
    afterQuery('/^insert into "fancy_compliance_erasure_requests"/', function () use (&$other, $db, $bob): void {
        $other = elsewhere($db, 'request-erasure', ['user' => $bob->id]);
    });

    $answer = postErasure($ada);

    expect($answer['status'])->toBe(202)
        ->and($other['status'] ?? $other)->toBe('pending')
        ->and(DB::table('fancy_compliance_erasure_requests')->count())->toBe(2);
})->skip(TestApp::driver() === 'sqlite', 'SQLite has one writer at a time');

it('records one export when two are requested at once', function (): void {
    $config = ['fancy-compliance.data_rights.exports.queue.enabled' => true];
    $db = sharedApp($config);
    app()->instance(Dispatcher::class, $bus = new NullBus);
    $ada = makeUser();
    $other = null;
    afterQuery('/from "fancy_compliance_exports" where .*"created_at" > /', function () use (&$other, $db, $config): void {
        $other = elsewhere($db, 'request-export', ['config' => $config]);
    });

    $answer = postExport($ada);

    expect($other['status'])->toBe('pending')
        ->and(DB::table('fancy_compliance_exports')->count())->toBe(1)
        ->and($answer['status'])->toBe(409)
        ->and($answer['body']['error'])->toBe('export_in_progress')
        ->and($answer['body']['export']['id'])->toBe($other['id'])
        ->and($bus->jobs)->toBe([]);
});

it('leaves no export behind when the person is erased while it is being built', function (): void {
    $db = sharedApp();
    $ada = makeUser();
    seedConsents($ada);
    $id = postErasure($ada)['body']['erasure']['id'];
    $other = null;
    DataRights::register(registrant('app.profile', export: function (SubjectKeys $k, ExportWriter $w) use (&$other, $db, $id): void {
        $w->json('profile', ['email' => 'ada@example.com']);
        $other = elsewhere($db, 'execute', ['id' => $id]);
    }));

    $answer = postExport($ada);

    expect($other['status'])->toBe('executed')
        ->and($answer['status'])->toBe(409)
        ->and($answer['body'])->toBe(['error' => 'erasure_in_progress'])
        ->and(DB::table('fancy_compliance_exports')->count())->toBe(0)
        ->and(diskFiles())->toBe([]);
});

it('gives the file to one of two downloads that use the same token at once', function (): void {
    $db = sharedApp();
    $ada = makeUser();
    $view = postExport($ada)['body']['export'];
    $other = null;
    afterQuery('/^select \* from "fancy_compliance_exports"/', function () use (&$other, $db, $view): void {
        $other = elsewhere($db, 'download', ['id' => $view['id'], 'url' => $view['download']['url']]);
    });

    $mine = rawHttp('GET', $view['download']['url'], $ada);

    expect($other['status'])->toBe(200)
        ->and($mine['status'])->toBe(404);
});
