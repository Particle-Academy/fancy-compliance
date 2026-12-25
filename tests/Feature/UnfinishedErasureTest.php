<?php

declare(strict_types=1);

use FancyCompliance\Console\ErasureCloseCommand;
use FancyCompliance\DataRights\DataRightsManager;
use FancyCompliance\DataRights\DataSubject;
use FancyCompliance\DataRights\ErasureHeld;
use FancyCompliance\DataRights\ErasurePlan;
use FancyCompliance\DataRights\MissingSubjectKey;
use FancyCompliance\DataRights\SubjectKeys;
use FancyCompliance\Events\ErasureCancelled;
use FancyCompliance\Events\ErasureClosed;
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

function closeErasure(?string $id, ?string $reason, bool $force = false): array
{
    return runCommand(ErasureCloseCommand::class, ['id' => $id] + ($reason === null ? [] : ['--reason' => $reason]) + ($force ? ['--force' => true] : []));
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

it('adds nothing when the host now says another person has that id', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    hostNotes();
    DB::table('notes')->insert(['owner' => 'crm-bob', 'kind' => 'crm']);
    DataRights::register(registrant('app.crm', erase: fn (SubjectKeys $k, ErasurePlan $p) => $p->delete('notes', DB::table('notes')->where('owner', $k->require('crm'))->delete())));
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => $s->id, 'email' => 'ada@example.com']));
    $id = postErasure(makeUser())['body']['erasure']['id'];

    // Ada's account is gone, and Bob was given its id.
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => (int) $s->id, 'email' => 'bob@example.com', 'crm' => 'crm-bob']));
    [$code] = runErasureDue(['--retry' => true]);

    expect($code)->toBe(1)
        ->and(DB::table('notes')->where('owner', 'crm-bob')->count())->toBe(1)
        ->and(storedKeys($id))->not->toHaveKey('crm');
});

it('takes the same id as a number and as text for the same id', function (): void {
    rightsApp();
    postErasure(makeUser());
    $seen = null;
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => (int) $s->id, 'courier' => 'c-9']));
    DataRights::register(registrant('app.reads', erase: function (SubjectKeys $k) use (&$seen): void {
        $seen = $k->all();
    }));
    Carbon::setTestNow('2026-12-06 00:00:00');
    runErasureDue();

    expect($seen)->toBe(['user' => '1', 'courier' => 'c-9']);
});

it('fills a key that was stored as an empty string', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $ada = makeUser();
    seedConsents($ada);
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['member' => 7, 'user' => '']));
    postErasure($ada);
    expect(auditErrors())->toBe(['fancy-compliance.consents' => MissingSubjectKey::class]);

    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['member' => 7, 'user' => $s->id]));
    [$code] = runErasureDue(['--retry' => true]);

    expect($code)->toBe(0)->and(rekeyedRows())->toBe(2);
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

    expect($seen)->toBe(['user' => (string) $ada->id, 'phones' => [], 'member' => 0]);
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

it('closes a request that can still run only when told twice', function (): void {
    rightsApp();
    $id = postErasure(makeUser())['body']['erasure']['id'];

    [$code, $output] = closeErasure($id, 'The wrong one.');
    expect($code)->toBe(1)
        ->and($output)->toContain('pending')->toContain('2026-12-05T12:00:00Z')->toContain('--force')
        ->and(DB::table(REQUESTS)->value('status'))->toBe('pending');

    expect(closeErasure($id, 'They asked us by phone.', force: true)[0])->toBe(0)
        ->and(DB::table(REQUESTS)->value('status'))->toBe('closed');
});

it('closes one that is held or cannot be decrypted without being told twice', function (Closure $break): void {
    rightsApp();
    $id = postErasure(makeUser())['body']['erasure']['id'];
    $break();

    expect(closeErasure($id, 'It can never run.')[0])->toBe(0);
})->with([
    'another erasure key' => [fn () => config(['fancy-compliance.data_rights.erasure.key' => OTHER_ERASURE_KEY])],
    'no erasure key' => [fn () => config(['fancy-compliance.data_rights.erasure.key' => null])],
    'another app key' => [fn () => app()->instance('encrypter', new Encrypter(str_repeat('q', 32), 'AES-256-CBC'))],
]);

it('tells the host when a request is closed, with the person while they can still be read', function (bool $readable): void {
    rightsApp();
    $ada = makeUser();
    $id = postErasure($ada)['body']['erasure']['id'];
    $heard = [];
    app('events')->listen(ErasureClosed::class, function (ErasureClosed $e) use (&$heard): void {
        $heard[] = $e;
    });
    config(['fancy-compliance.data_rights.erasure.key' => OTHER_ERASURE_KEY]);
    if (! $readable) {
        app()->instance('encrypter', new Encrypter(str_repeat('q', 32), 'AES-256-CBC'));
    }

    closeErasure($id, 'The erasure key was lost.');

    expect($heard)->toHaveCount(1)
        ->and($heard[0]->requestId)->toBe($id)
        ->and($heard[0]->pseudonym)->toBe(pseudonymOf($ada))
        ->and($heard[0]->reason)->toBe('The erasure key was lost.')
        ->and($heard[0]->subject?->id)->toBe($readable ? (string) $ada->id : null)
        ->and(array_column($heard[0]->results, 'status', 'key')['fancy-compliance.consents'])->toBe('waiting');
})->with(['readable' => [true], 'the app key is lost too' => [false]]);

it('does not close a request that is running, but does once its worker has gone silent', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $during = null;
    DataRights::register(registrant('app.slow', erase: function () use (&$during): void {
        $during ??= closeErasure(DB::table(REQUESTS)->value('id'), 'Too slow.', force: true);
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

it('shows the person their request, and lets them cancel it, when the erasure key was lost', function (mixed $key): void {
    rightsApp();
    $ada = makeUser();
    $id = postErasure($ada)['body']['erasure']['id'];
    config(['fancy-compliance.data_rights.erasure.key' => $key]);
    $bob = makeUser('Bob');

    expect(http('GET', '/fancy-compliance/erasure', null, [], $ada)['body']['erasure'])->toMatchArray(['id' => $id, 'status' => 'pending'])
        ->and(http('GET', "/fancy-compliance/erasure/{$id}", null, [], $ada)['status'])->toBe(200)
        // Nobody else.
        ->and(http('GET', "/fancy-compliance/erasure/{$id}", null, [], $bob)['body'])->toBe(['error' => $key === null ? 'erasure_not_configured' : 'not_found'])
        ->and(http('POST', "/fancy-compliance/erasure/{$id}/cancel", [], [], $bob)['status'])->toBe($key === null ? 503 : 404)
        ->and(http('POST', "/fancy-compliance/erasure/{$id}/cancel", [], [], $ada)['body']['erasure']['status'])->toBe('cancelled');
})->with(['another key' => [OTHER_ERASURE_KEY], 'no key' => [null]]);

it('shows the person that a request was closed though its erasure key was lost, until they are erased', function (): void {
    rightsApp();
    $ada = makeUser();
    $id = postErasure($ada)['body']['erasure']['id'];
    config(['fancy-compliance.data_rights.erasure.key' => OTHER_ERASURE_KEY]);
    closeErasure($id, 'The erasure key was lost.');

    expect(http('GET', '/fancy-compliance/erasure', null, [], $ada)['body']['erasure'])->toMatchArray(['id' => $id, 'status' => 'closed'])
        ->and(http('GET', "/fancy-compliance/erasure/{$id}", null, [], $ada)['body']['erasure']['status'])->toBe('closed');

    config(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    expect(postErasure($ada)['body']['erasure']['status'])->toBe('executed')
        ->and(DB::table(REQUESTS)->whereNotNull('subject_hash')->count())->toBe(0);
});

it('forgets the person of a superseded request when it is closed after the newer one erased them', function (): void {
    rightsApp();
    $ada = makeUser();
    [$old, $new] = twoRequestsUnderTwoKeys($ada);
    Carbon::setTestNow('2027-01-10 00:00:00');
    runErasureDue();
    expect(DB::table(REQUESTS)->where('id', $new)->value('status'))->toBe('executed');

    expect(closeErasure($old, 'Replaced by a newer request.')[0])->toBe(0);

    $row = DB::table(REQUESTS)->where('id', $old)->first();
    expect($row->status)->toBe('closed')
        ->and($row->subject_hash)->toBeNull()
        ->and($row->superseded_by)->toBeNull();
});

it('never shows a waiting request that a newer one replaced', function (): void {
    rightsApp();
    $ada = makeUser();
    twoRequestsUnderTwoKeys($ada);
    Carbon::setTestNow('2027-01-10 00:00:00');
    runErasureDue();
    // The newer one is done, and is known only under its own key.
    config(['fancy-compliance.data_rights.erasure.key' => ERASURE_KEY]);

    expect(http('GET', '/fancy-compliance/erasure', null, [], $ada)['body']['erasure'])->toBeNull();
});

it('shows the partly executed request that keeps the person from asking again', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    DataRights::register(registrant('app.down', erase: fn () => throw new RuntimeException('down')));
    $ada = makeUser();
    $old = postErasure($ada)['body']['erasure']['id'];
    config(['fancy-compliance.data_rights.erasure.key' => OTHER_ERASURE_KEY, 'fancy-compliance.data_rights.erasure.grace_days' => 30]);
    Carbon::setTestNow('2026-11-06 12:00:00');
    $new = postErasure($ada)['body']['erasure']['id'];
    http('POST', "/fancy-compliance/erasure/{$new}/cancel", [], [], $ada);
    $shown = fn (): ?array => http('GET', '/fancy-compliance/erasure', null, [], $ada)['body']['erasure'];
    // Under the newer key nothing stands in the way, so it is what they did last.
    expect($shown())->toMatchArray(['id' => $new, 'status' => 'cancelled']);

    config(['fancy-compliance.data_rights.erasure.key' => ERASURE_KEY]);

    expect($shown())->toMatchArray(['id' => $old, 'status' => 'partially_executed'])
        ->and(postErasure($ada)['body']['erasure']['id'])->toBe($old)
        // They cancelled, so it still does not run.
        ->and(runErasureDue(['--retry' => true])[1])->toContain('not run');
});

it('cancels every waiting request of the person, whatever key it was made under', function (string $cancelUnder): void {
    rightsApp();
    hostNotes();
    $ada = makeUser();
    $bob = makeUser('Bob');
    seedNotes($ada);
    [$old, $new] = twoRequestsUnderTwoKeys($ada);
    $bobs = postErasure($bob)['body']['erasure']['id'];
    $heard = [];
    app('events')->listen(ErasureCancelled::class, function (ErasureCancelled $e) use (&$heard): void {
        $heard[] = $e->requestId;
    });
    config(['fancy-compliance.data_rights.erasure.key' => $cancelUnder]);

    // What they see is the newer one, and asking again points at it.
    expect(http('GET', '/fancy-compliance/erasure', null, [], $ada)['body']['erasure'])->toMatchArray(['id' => $new, 'status' => 'pending'])
        ->and(postErasure($ada)['body'])->toMatchArray(['error' => 'erasure_pending'])
        ->and(postErasure($ada)['body']['erasure']['id'])->toBe($new);
    $answer = http('POST', "/fancy-compliance/erasure/{$new}/cancel", [], [], $ada);
    expect($answer['status'])->toBe(200)
        ->and($answer['body']['erasure'])->toMatchArray(['id' => $new, 'status' => 'cancelled'])
        ->and($heard)->toEqualCanonicalizing([$old, $new])
        ->and(DB::table(REQUESTS)->where('id', $bobs)->value('status'))->toBe('pending');
    DB::table(REQUESTS)->where('id', $bobs)->delete();

    Carbon::setTestNow('2027-01-10 00:00:00');
    foreach ([ERASURE_KEY, OTHER_ERASURE_KEY] as $key) {
        config(['fancy-compliance.data_rights.erasure.key' => $key]);
        expect(runErasureDue(['--retry' => true])[0])->toBe(0);
    }
    expect(DB::table('notes')->count())->toBe(3)
        ->and(DB::table(REQUESTS)->pluck('status')->all())->toBe(['cancelled', 'cancelled'])
        ->and(array_count_values(erasureEvents())['cancelled'])->toBe(2);
})->with(['the first key, restored' => [ERASURE_KEY], 'the second key' => [OTHER_ERASURE_KEY]]);

it('writes one line in the trail when a request is superseded', function (): void {
    rightsApp();
    $ada = makeUser();
    [$old] = twoRequestsUnderTwoKeys($ada);
    config(['fancy-compliance.data_rights.erasure.key' => str_repeat('y', 32)]);
    postErasure($ada);

    $rows = DB::table('fancy_compliance_erasures')->where('event', 'superseded')->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->request_id)->toBe($old)
        ->and($rows[0]->pseudonym)->toBe(pseudonymOf($ada));
});

it('does not run a request that is superseded just after it was read', function (): void {
    rightsApp();
    hostNotes();
    $ada = makeUser();
    seedNotes($ada);
    $id = postErasure($ada)['body']['erasure']['id'];
    // The host is asked for its keys after the request is read and before it is claimed.
    DataRights::resolveFor(function (DataSubject $s): SubjectKeys {
        DB::table(REQUESTS)->update(['superseded_by' => str_repeat('b', 32)]);

        return SubjectKeys::defaultFor($s);
    });
    Carbon::setTestNow('2026-12-06 00:00:00');

    runErasureDue();

    expect(DB::table(REQUESTS)->where('id', $id)->value('status'))->toBe('pending')
        ->and(DB::table('notes')->count())->toBe(3);
});

it('updates no other request when a person asks for the first time', function (): void {
    rightsApp();
    $updates = [];
    DB::listen(function ($query) use (&$updates): void {
        if (preg_match('/^update .fancy_compliance_erasure_requests/', $query->sql) === 1) {
            $updates[] = $query->sql;
        }
    });
    postErasure(makeUser());

    expect($updates)->toBe([]);
});

it('does not run an old request when its key comes back after the person made a newer one', function (): void {
    rightsApp();
    hostNotes();
    $ada = makeUser();
    seedNotes($ada);
    [$old, $new] = twoRequestsUnderTwoKeys($ada);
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
});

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

it('keeps no second hash of the person once a request is over, except on one that was closed', function (): void {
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
    closeErasure(postErasure($ada)['body']['erasure']['id'], 'A test.', force: true);

    expect(DB::table(REQUESTS)->orderBy('status')->pluck('subject_hash', 'status')->all())->toBe(['cancelled' => null, 'closed' => $open, 'executed' => null]);
});
