<?php

declare(strict_types=1);

use FancyCompliance\Console\ErasureCloseCommand;
use FancyCompliance\DataRights\DataRightsManager;
use FancyCompliance\DataRights\DataSubject;
use FancyCompliance\DataRights\ErasureHeld;
use FancyCompliance\DataRights\ErasurePlan;
use FancyCompliance\DataRights\MissingSubjectKey;
use FancyCompliance\DataRights\SubjectKeys;
use FancyCompliance\Events\ErasureExecuted;
use FancyCompliance\Facades\DataRights;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * An erasure that cannot finish: what a retry may repair, what it must not
 * repeat, and how an operator ends a request that nothing can repair.
 */

const REQUESTS = 'fancy_compliance_erasure_requests';

const OTHER_ERASURE_KEY = 'zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz';

function erasureEvents(): array
{
    return DB::table('fancy_compliance_erasures')->orderBy('id')->pluck('event')->all();
}

/** @return ArrayObject<int, ErasureExecuted> filled as they are dispatched */
function heardErasures(): ArrayObject
{
    $heard = new ArrayObject;
    app('events')->listen(ErasureExecuted::class, fn (ErasureExecuted $e) => $heard->append($e));

    return $heard;
}

function closeErasure(?string $id, ?string $reason): array
{
    return runCommand(ErasureCloseCommand::class, ['id' => $id] + ($reason === null ? [] : ['--reason' => $reason]));
}

/** A package removed in a deploy. */
function unregister(string $key): void
{
    $manager = app(DataRightsManager::class);
    $property = new ReflectionProperty($manager, 'registrants');
    $property->setValue($manager, array_diff_key($property->getValue($manager), [$key => true]));
}

/** @return array<string, mixed> the keys a request holds */
function storedKeys(string $id): array
{
    return json_decode(app('encrypter')->decryptString((string) DB::table(REQUESTS)->where('id', $id)->value('subject')), true)['keys'];
}

/** A request, held under the usual key, and a later one made while another key was set. @return array{string, string} */
function twoRequestsUnderTwoKeys(FancyCompliance\Tests\Support\User $user): array
{
    $old = postErasure($user)['body']['erasure']['id'];
    config(['fancy-compliance.data_rights.erasure.key' => OTHER_ERASURE_KEY]);
    Carbon::setTestNow('2026-11-25 12:00:00');
    $new = postErasure($user)['body']['erasure']['id'];

    return [$old, $new];
}

// Keys that were missing when the person asked.

it('finishes once the host returns the key that was missing when the person asked', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $ada = makeUser();
    seedConsents($ada);
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['member' => 7]));
    $id = postErasure($ada)['body']['erasure']['id'];
    expect(auditErrors())->toBe(['fancy-compliance.consents' => MissingSubjectKey::class]);

    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['member' => 7, 'user' => $s->id]));
    [$code] = runErasureDue(['--retry' => true]);

    expect($code)->toBe(0)
        ->and(DB::table(REQUESTS)->where('id', $id)->value('status'))->toBe('executed')
        ->and(rekeyedRows())->toBe(2);
});

it('gives a package added during the grace period the key it needs', function (): void {
    rightsApp();
    $ada = makeUser();
    $id = postErasure($ada)['body']['erasure']['id'];
    $seen = null;
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => $s->id, 'courier' => 'c-9']));
    DataRights::register(registrant('app.parcels', erase: function (SubjectKeys $k, ErasurePlan $p) use (&$seen): void {
        $seen = $k->require('courier');
    }));
    Carbon::setTestNow('2026-12-06 00:00:00');

    runErasureDue();

    expect($seen)->toBe('c-9')
        ->and(DB::table(REQUESTS)->where('id', $id)->value('status'))->toBe('executed');
});

it('counts with the key that was missing in a dry run, and stores nothing', function (): void {
    rightsApp();
    $ada = makeUser();
    seedConsents($ada);
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['member' => 7]));
    $id = postErasure($ada)['body']['erasure']['id'];
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['member' => 7, 'user' => $s->id]));
    Carbon::setTestNow('2026-12-06 00:00:00');

    [$code, $output] = runErasureDue(['--dry-run' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('fancy-compliance.consents: 2')
        ->and(storedKeys($id))->toBe(['member' => 7]);
});

it('never replaces a key that was stored, whatever the host says now', function (): void {
    rightsApp();
    $ada = makeUser();
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => $s->id, 'phones' => [], 'member' => 0]));
    postErasure($ada);
    $seen = null;
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => 'someone-else', 'phones' => ['+44'], 'member' => 8, 'added' => 'new']));
    DataRights::register(registrant('app.reads', erase: function (SubjectKeys $k) use (&$seen): void {
        $seen = $k->all();
    }));
    Carbon::setTestNow('2026-12-06 00:00:00');

    runErasureDue();

    expect($seen)->toBe(['user' => (string) $ada->id, 'phones' => [], 'member' => 0, 'added' => 'new']);
});

it('runs with the stored keys when the resolver fails', function (Closure $resolver): void {
    rightsApp();
    $ada = makeUser();
    seedConsents($ada);
    postErasure($ada);
    $asked = 0;
    DataRights::resolveFor(function (DataSubject $s) use (&$asked, $resolver): mixed {
        $asked++;

        return $resolver($s);
    });
    Carbon::setTestNow('2026-12-06 00:00:00');

    [$code] = runErasureDue();

    expect($asked)->toBe(1)
        ->and($code)->toBe(0)
        ->and(rekeyedRows())->toBe(2);
})->with([
    'it throws' => [fn () => throw new RuntimeException('the account is gone')],
    'it returns something else' => [fn () => null],
    'it returns a key that cannot be stored' => [fn () => SubjectKeys::of(['name' => "\xB1\x31"])],
]);

it('keeps an added key with the request, for a retry after the account is gone', function (): void {
    rightsApp();
    $ada = makeUser();
    $id = postErasure($ada)['body']['erasure']['id'];
    $down = true;
    $seen = null;
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => $s->id, 'courier' => 'c-9']));
    DataRights::register(registrant('app.parcels', erase: function (SubjectKeys $k) use (&$down, &$seen): void {
        if ($down) {
            throw new RuntimeException('down');
        }
        $seen = $k->require('courier');
    }));
    Carbon::setTestNow('2026-12-06 00:00:00');
    runErasureDue();
    expect(storedKeys($id))->toBe(['user' => (string) $ada->id, 'courier' => 'c-9']);

    DataRights::resolveFor(fn () => throw new RuntimeException('the account is gone'));
    $down = false;
    runErasureDue(['--retry' => true]);

    expect($seen)->toBe('c-9');
});

// Retries that change nothing.

it('tells listeners and the trail once about a failure that repeats, and again when it changes', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $error = new RuntimeException('down');
    DataRights::register(registrant('app.mail', erase: function () use (&$error): void {
        if ($error !== null) {
            throw $error;
        }
    }));
    $heard = heardErasures();
    postErasure(makeUser());
    $first = erasureEvents();
    expect($first)->toBe(['requested', 'executing', 'registrant_executed', 'registrant_failed', 'registrant_executed', 'partially_executed'])
        ->and($heard)->toHaveCount(1);

    for ($hour = 1; $hour <= 24; $hour++) {
        Carbon::setTestNow(Carbon::now()->addHour());
        expect(runErasureDue(['--retry' => true])[0])->toBe(1);
    }
    expect(erasureEvents())->toBe($first)
        ->and($heard)->toHaveCount(1);

    $error = new LogicException('a different failure');
    runErasureDue(['--retry' => true]);
    expect(array_slice(erasureEvents(), count($first)))->toBe(['registrant_failed', 'partially_executed'])
        ->and(auditErrors())->toBe(['app.mail' => LogicException::class])
        ->and($heard)->toHaveCount(2);

    $error = null;
    expect(runErasureDue(['--retry' => true])[0])->toBe(0)
        ->and(array_slice(erasureEvents(), count($first) + 2))->toBe(['registrant_executed', 'executed'])
        ->and($heard)->toHaveCount(3)
        ->and($heard[2]->status)->toBe('executed');
});

it('says so when one part finishes while another still fails', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $down = true;
    DataRights::register(registrant('app.first', erase: function () use (&$down): void {
        if ($down) {
            throw new RuntimeException('down');
        }
    }));
    DataRights::register(registrant('app.second', erase: fn () => throw new RuntimeException('down')));
    $heard = heardErasures();
    postErasure(makeUser());
    $first = count(erasureEvents());

    $down = false;
    runErasureDue(['--retry' => true]);

    expect(array_slice(erasureEvents(), $first))->toBe(['registrant_executed', 'partially_executed'])
        ->and($heard)->toHaveCount(2)
        ->and(array_column($heard[1]->results, 'status', 'key')['app.first'])->toBe('done');
});

it('keeps the reason for a failure out of what the person and listeners see', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    DataRights::register(registrant('app.mail', erase: fn () => throw new RuntimeException('down')));
    $heard = heardErasures();

    $view = postErasure(makeUser())['body']['erasure'];

    expect(json_encode([$view, $heard[0]->results]))->not->toContain('RuntimeException');
});

// Two workers.

it('undoes a registrant\'s work when the claim is lost before its result is saved', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    hostNotes();
    $ada = makeUser();
    seedNotes($ada);
    // As another worker would, on a database whose rows are not locked while this one works.
    DataRights::register(registrant('app.taken', erase: function (SubjectKeys $k, ErasurePlan $p): void {
        $p->delete('notes', DB::table('notes')->where('kind', 'invoice')->delete());
        DB::table(REQUESTS)->update(['claim' => str_repeat('a', 32)]);
    }));

    postErasure($ada);

    expect(DB::table('notes')->where('kind', 'invoice')->count())->toBe(1)
        ->and(json_decode((string) DB::table(REQUESTS)->value('results'), true))->not->toHaveKey('app.taken')
        ->and(DB::table('fancy_compliance_erasures')->where('registrant', 'app.taken')->count())->toBe(0);
});

// Closing a request that cannot finish.

it('closes a request whose erasure key is lost, says why, and lets the person ask again', function (): void {
    rightsApp();
    hostNotes();
    $ada = makeUser();
    seedNotes($ada);
    $id = postErasure($ada)['body']['erasure']['id'];
    config(['fancy-compliance.data_rights.erasure.key' => null]);
    Carbon::setTestNow('2026-12-06 00:00:00');

    [$code, $output] = closeErasure($id, 'Ticket 4411: the erasure key was lost.');

    $row = DB::table(REQUESTS)->where('id', $id)->first();
    $last = DB::table('fancy_compliance_erasures')->orderByDesc('id')->first();
    expect($code)->toBe(0)
        ->and($output)->toContain($id)
        ->and($row->status)->toBe('closed')
        ->and($row->subject)->toBeNull()
        ->and($row->active_key)->toBeNull()
        ->and($row->executed_at)->toBeNull()
        ->and($last->event)->toBe('closed')
        ->and($last->reason)->toBe('Ticket 4411: the erasure key was lost.')
        ->and($last->request_id)->toBe($id)
        ->and(erasureEvents())->not->toContain('executed')
        ->and(DB::table('notes')->count())->toBe(3);

    config(['fancy-compliance.data_rights.erasure.key' => ERASURE_KEY]);
    expect(http('GET', '/fancy-compliance/erasure', null, [], $ada)['body']['erasure'])
        ->toMatchArray(['id' => $id, 'status' => 'closed', 'closedAt' => '2026-12-06T00:00:00Z', 'executedAt' => null, 'cancelledAt' => null])
        ->and(postErasure($ada)['status'])->toBe(202);
});

it('closes a partly executed request whose app key is lost, keeping what it did', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    DataRights::register(registrant('app.mail', erase: fn () => throw new RuntimeException('down')));
    $ada = makeUser();
    seedConsents($ada);
    $id = postErasure($ada)['body']['erasure']['id'];
    app()->instance('encrypter', new Encrypter(str_repeat('q', 32), 'AES-256-CBC'));
    expect(runErasureDue(['--retry' => true])[0])->toBe(1);
    $heard = heardErasures();

    [$code] = closeErasure($id, 'The app key was lost.');

    $view = http('GET', "/fancy-compliance/erasure/{$id}", null, [], $ada)['body']['erasure'];
    $byKey = array_column($view['registrants'], 'status', 'key');
    expect($code)->toBe(0)
        ->and($view['status'])->toBe('closed')
        ->and($view['executedAt'])->toBeNull()
        ->and($byKey['fancy-compliance.consents'])->toBe('done')
        ->and($byKey['app.mail'])->toBe('failed')
        ->and($heard)->toHaveCount(0)
        ->and(runErasureDue(['--retry' => true])[0])->toBe(0);
});

it('closes a request whose registrant was removed for good, and never runs it again', function (): void {
    rightsApp();
    hostNotes();
    $ada = makeUser();
    seedNotes($ada);
    $id = postErasure($ada)['body']['erasure']['id'];
    unregister('app.notes');
    Carbon::setTestNow('2026-12-06 00:00:00');
    [, $output] = runErasureDue();
    expect($output)->toContain('fancy-compliance:erasure-close');

    closeErasure($id, 'The notes package is gone, and its table with it.');

    expect(DataRights::executeErasure($id)['status'])->toBe('closed')
        ->and(runErasureDue(['--retry' => true])[0])->toBe(0)
        ->and(http('POST', "/fancy-compliance/erasure/{$id}/cancel", [], [], $ada)['body']['error'])->toBe('not_cancellable')
        ->and(postExport($ada)['status'])->toBe(202);
});

it('closes nothing without a reason, an id it knows, or a request that is still open', function (?string $id, ?string $reason, string $says): void {
    rightsApp(['fancy-compliance.data_rights.erasure.reason_max_length' => 40]);
    $open = postErasure(makeUser('Ada'))['body']['erasure']['id'];
    $bob = makeUser('Bob');
    $cancelled = postErasure($bob)['body']['erasure']['id'];
    http('POST', "/fancy-compliance/erasure/{$cancelled}/cancel", [], [], $bob);
    $before = erasureEvents();

    [$code, $output] = closeErasure(['open' => $open, 'cancelled' => $cancelled][$id] ?? $id, $reason);

    expect($code)->not->toBe(0)
        ->and($output)->toContain($says)
        ->and(erasureEvents())->toBe($before)
        ->and(DB::table(REQUESTS)->orderBy('id')->pluck('status')->sort()->values()->all())->toBe(['cancelled', 'pending']);
})->with([
    'no reason' => ['open', null, '--reason'],
    'a blank reason' => ['open', '   ', '--reason'],
    'a reason that is too long' => ['open', str_repeat('x', 41), '40'],
    'an unknown id' => [str_repeat('0', 32), 'Lost key.', 'no erasure request'],
    'something that is not an id' => ['%', 'Lost key.', 'no erasure request'],
    'a cancelled one' => ['cancelled', 'Lost key.', 'cancelled'],
]);

it('does not close a request that is running, but does once its worker has gone silent', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $during = null;
    DataRights::register(registrant('app.slow', erase: function () use (&$during): void {
        $during ??= closeErasure(DB::table(REQUESTS)->value('id'), 'Too slow.');
    }));
    $id = postErasure(makeUser())['body']['erasure']['id'];
    expect($during[0])->toBe(1)
        ->and($during[1])->toContain('running')
        ->and(DB::table(REQUESTS)->value('status'))->toBe('executed');

    DB::table(REQUESTS)->update(['status' => 'executing', 'claim' => str_repeat('a', 32), 'claimed_at' => Carbon::now()->subMinutes(61)]);
    expect(closeErasure($id, 'Its worker died.')[0])->toBe(0)
        ->and(DB::table(REQUESTS)->value('claim'))->toBeNull();
});

// A held request, and a newer one.

it('does not run an old request when its key comes back after the person made a newer one', function (string $then): void {
    rightsApp();
    hostNotes();
    $ada = makeUser();
    seedNotes($ada);
    [$old, $new] = twoRequestsUnderTwoKeys($ada);
    if ($then === 'cancelled') {
        expect(http('POST', "/fancy-compliance/erasure/{$new}/cancel", [], [], $ada)['status'])->toBe(200);
    }
    config(['fancy-compliance.data_rights.erasure.key' => ERASURE_KEY]);
    Carbon::setTestNow('2026-12-06 00:00:00');

    [$dryCode, $dry] = runErasureDue(['--dry-run' => true]);
    [$code, $output] = runErasureDue(['--retry' => true]);

    expect($dryCode)->toBe(1)
        ->and($dry)->toContain('not run')->toContain($new)
        ->and($code)->toBe(1)
        ->and($output)->toContain($old)->toContain($new)->toContain('fancy-compliance:erasure-close')
        ->and(DB::table('notes')->count())->toBe(3)
        ->and(DB::table(REQUESTS)->where('id', $old)->value('status'))->toBe('pending')
        ->and(fn () => DataRights::executeErasure($old))->toThrow(ErasureHeld::class, $new);
})->with(['the newer one is waiting' => 'waiting', 'the newer one was cancelled' => 'cancelled']);

it('runs the newer request on its own day once the old one is closed', function (): void {
    rightsApp();
    hostNotes();
    $ada = makeUser();
    seedNotes($ada);
    [$old, $new] = twoRequestsUnderTwoKeys($ada);
    closeErasure($old, 'Replaced by a newer request.');

    Carbon::setTestNow('2026-12-20 00:00:00');
    expect(runErasureDue()[0])->toBe(0)
        ->and(DB::table('notes')->count())->toBe(3);
    Carbon::setTestNow('2026-12-26 00:00:00');
    expect(runErasureDue()[0])->toBe(0)
        ->and(DB::table(REQUESTS)->where('id', $new)->value('status'))->toBe('executed')
        ->and(DB::table('notes')->where('kind', 'private')->count())->toBe(0);
});

it('sees the newer request although the app key was rotated in between', function (): void {
    rightsApp();
    $ada = makeUser();
    $old = postErasure($ada)['body']['erasure']['id'];
    config([
        'fancy-compliance.data_rights.erasure.key' => OTHER_ERASURE_KEY,
        'app.previous_keys' => [config('app.key')],
        'app.key' => 'base64:'.base64_encode(str_repeat('q', 32)),
    ]);

    $new = postErasure($ada)['body']['erasure']['id'];

    expect(fn () => DataRights::executeErasure($old))->toThrow(ErasureHeld::class, $new);
});

it('does not hold one person\'s request because another person made one', function (): void {
    rightsApp();
    postErasure(makeUser('Ada'));
    Carbon::setTestNow('2026-11-06 12:00:00');
    postErasure(makeUser('Bob'));
    Carbon::setTestNow('2026-12-07 00:00:00');

    expect(runErasureDue()[0])->toBe(0)
        ->and(DB::table(REQUESTS)->pluck('status')->all())->toBe(['executed', 'executed']);
});

it('keeps no second hash of the person once a request is over', function (): void {
    rightsApp();
    $ada = makeUser();
    $id = postErasure($ada)['body']['erasure']['id'];
    $open = DB::table(REQUESTS)->value('subject_hash');
    expect($open)->toMatch('/^[0-9a-f]{64}$/')
        ->and($open)->not->toBe(pseudonymOf($ada));

    http('POST', "/fancy-compliance/erasure/{$id}/cancel", [], [], $ada);
    config(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    postErasure($ada);
    config(['fancy-compliance.data_rights.erasure.grace_days' => 30]);
    closeErasure(postErasure($ada)['body']['erasure']['id'], 'A test.');

    expect(DB::table(REQUESTS)->orderBy('status')->pluck('subject_hash', 'status')->all())->toBe(['cancelled' => null, 'closed' => null, 'executed' => null]);
});
