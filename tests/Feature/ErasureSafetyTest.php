<?php

declare(strict_types=1);

use FancyCompliance\DataRights\DataRightsManager;
use FancyCompliance\DataRights\DataSubject;
use FancyCompliance\DataRights\ErasurePlan;
use FancyCompliance\DataRights\ExportWriter;
use FancyCompliance\DataRights\MissingSubjectKey;
use FancyCompliance\DataRights\SubjectKeys;
use FancyCompliance\Events\ErasureExecuted;
use FancyCompliance\Facades\DataRights;
use FancyCompliance\Tests\Support\TestApp;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * What can go wrong between asking for an erasure and finishing it: a changed
 * account, key, deploy or mind, and a failure that must not leak.
 */

// Keys.

it('retries with the keys it had when the person asked, though the account is gone by then', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    hostNotes();
    $ada = makeUser();
    seedNotes($ada);
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => DB::table('users')->where('id', $s->id)->value('id')]));
    DataRights::register(registrant('app.users', erase: fn (SubjectKeys $k, ErasurePlan $p) => $p->delete('users', DB::table('users')->where('id', $k->get('user'))->delete())));
    $down = true;
    DB::table('notes')->insert(['owner' => (string) $ada->id, 'kind' => 'mail']);
    DataRights::register(registrant('app.mail', erase: function (SubjectKeys $k, ErasurePlan $p) use (&$down): void {
        if ($down) {
            throw new RuntimeException('mail service down');
        }
        $user = $k->get('user');
        if ($user !== null) { // the shape that hid it: no key, nothing to do, done
            $p->delete('notes', DB::table('notes')->where('owner', (string) $user)->where('kind', 'mail')->delete());
        }
    }));

    expect(postErasure($ada)['body']['erasure']['status'])->toBe('partially_executed')
        ->and(DB::table('users')->count())->toBe(0);
    $down = false;
    [$code] = runErasureDue(['--retry' => true]);

    expect($code)->toBe(0)
        ->and(DB::table('fancy_compliance_erasure_requests')->value('status'))->toBe('executed')
        ->and(DB::table('notes')->where('kind', 'mail')->count())->toBe(0);
});

it('erases the ledger though the account row went during the grace period', function (): void {
    rightsApp();
    $ada = makeUser();
    seedConsents($ada);
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => DB::table('users')->where('id', $s->id)->value('id')]));
    postErasure($ada);
    DB::table('users')->delete();
    Carbon::setTestNow('2026-12-06 00:00:00');

    runErasureDue();

    expect(rekeyedRows())->toBe(2)
        ->and(DB::table('fancy_compliance_consents')->where('subject_type', 'user')->count())->toBe(0);
});

it('keeps the stored keys encrypted, and clears them when the erasure is finished or cancelled', function (): void {
    rightsApp();
    $ada = makeUser();
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => $s->id, 'email' => 'ada@example.com']));
    $id = postErasure($ada)['body']['erasure']['id'];
    $stored = (string) DB::table('fancy_compliance_erasure_requests')->value('subject');

    expect(json_encode(DB::table('fancy_compliance_erasure_requests')->first()))->not->toContain('ada@example.com')
        ->and(app('encrypter')->decryptString($stored))->toContain('ada@example.com');
    http('POST', "/fancy-compliance/erasure/{$id}/cancel", [], [], $ada);
    expect(DB::table('fancy_compliance_erasure_requests')->value('subject'))->toBeNull();
});

it('reports the ledger as failed, not done, when it has no key to look under', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => null, 'member' => 7]));

    $view = postErasure(makeUser())['body']['erasure'];

    expect($view['status'])->toBe('partially_executed')
        ->and(array_column($view['registrants'], 'status', 'key')['fancy-compliance.consents'])->toBe('failed')
        ->and(auditErrors())->toBe(['fancy-compliance.consents' => MissingSubjectKey::class]);
});

it('takes an empty list as the host saying there is no consent account', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => [], 'member' => 7]));

    expect(postErasure(makeUser())['body']['erasure']['status'])->toBe('executed');
});

it('throws from require() for a missing, null or empty key, and returns a present one', function (): void {
    $keys = SubjectKeys::of(['user' => 7, 'none' => null, 'blank' => '', 'zero' => 0]);

    expect($keys->require('user'))->toBe(7)
        ->and($keys->require('zero'))->toBe(0)
        ->and(fn () => $keys->require('none'))->toThrow(MissingSubjectKey::class)
        ->and(fn () => $keys->require('blank'))->toThrow(MissingSubjectKey::class)
        ->and(fn () => $keys->require('absent'))->toThrow(MissingSubjectKey::class);
});

it('refuses a key that could not be stored and read back as it was', function (): void {
    expect(fn () => SubjectKeys::of(['user' => new ArrayObject]))->toThrow(InvalidArgumentException::class, 'cast objects');
});

it('touches nobody else\'s rows through the README\'s registrant when the host gives no key', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    hostNotes();
    DB::table('notes')->insert(['owner' => null, 'kind' => 'a stranger, 12 Elm St']);
    DataRights::resolveFor(fn (DataSubject $s): SubjectKeys => SubjectKeys::of(['user' => $s->id, 'customer' => null]));
    DataRights::register(registrant('app.orders',
        export: fn (SubjectKeys $k, ExportWriter $w) => $w->rows('orders', DB::table('notes')->where('owner', $k->require('customer'))->lazyById()),
        erase: fn (SubjectKeys $k, ErasurePlan $p) => $p->delete('notes', DB::table('notes')->where('owner', $k->require('customer'))->delete()),
    ));
    $ada = makeUser();

    expect(postExport($ada)['body']['export'])->toMatchArray(['status' => 'failed', 'error' => 'registrant_failed'])
        ->and(postErasure($ada)['body']['erasure']['status'])->toBe('partially_executed')
        ->and(DB::table('notes')->count())->toBe(1);

    // The guide must show the safe call, and no other.
    foreach (['README.md', 'AGENTS.md'] as $doc) {
        expect((string) file_get_contents(dirname(__DIR__, 2).'/'.$doc))->not->toMatch('/where\([^)]*\$k->get\(/');
    }
});

// Registrants.

it('is partially executed, and says so, when a registrant is gone after a deploy', function (): void {
    rightsApp();
    hostNotes();
    $ada = makeUser();
    seedNotes($ada);
    $id = postErasure($ada)['body']['erasure']['id'];
    $manager = app(DataRightsManager::class);
    $property = new ReflectionProperty($manager, 'registrants');
    $registered = $property->getValue($manager);
    $property->setValue($manager, array_diff_key($registered, ['app.notes' => true]));
    Carbon::setTestNow('2026-12-06 00:00:00');

    [, $dry] = runErasureDue(['--dry-run' => true]);
    [$code, $output] = runErasureDue();

    $view = http('GET', "/fancy-compliance/erasure/{$id}", null, [], $ada)['body']['erasure'];
    expect($dry)->toContain('app.notes: not registered')
        ->and($code)->toBe(1)
        ->and($output)->toContain('[app.notes] is not registered')
        ->and($view['status'])->toBe('partially_executed')
        ->and(array_column($view['registrants'], 'status', 'key')['app.notes'])->toBe('failed')
        ->and(auditErrors())->toBe(['app.notes' => 'registrant_not_registered'])
        ->and(DB::table('fancy_compliance_erasure_requests')->value('subject'))->not->toBeNull();

    $property->setValue($manager, $registered);
    expect(runErasureDue(['--retry' => true])[0])->toBe(0)
        ->and(DB::table('notes')->where('kind', 'private')->count())->toBe(0);
});

it('runs the export records last, after every other registrant', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    hostNotes();
    postErasure(makeUser());

    expect(DB::table('fancy_compliance_erasures')->where('event', 'registrant_executed')->orderBy('id')->pluck('registrant')->all())
        ->toBe(['fancy-compliance.consents', 'app.notes', 'fancy-compliance.exports']);
});

it('saves each registrant\'s result as it finishes', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    hostNotes();
    $seen = null;
    DataRights::register(registrant('app.second', erase: function () use (&$seen): void {
        $seen = array_keys(json_decode((string) DB::table('fancy_compliance_erasure_requests')->value('results'), true));
    }));

    postErasure(makeUser());

    // In any order: MySQL sorts the keys of a JSON object.
    expect($seen)->toEqualCanonicalizing(['fancy-compliance.consents', 'app.notes']);
});

it('rolls a registrant\'s work back when its result cannot be saved, so a retry counts it', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $ada = makeUser();
    seedConsents($ada);
    // The process dies as the audit row of the first registrant is written.
    $row = "new.event = 'registrant_executed' and new.registrant = 'fancy-compliance.consents'";
    foreach (match (TestApp::driver()) {
        'pgsql' => [
            "create or replace function die() returns trigger language plpgsql as 'begin raise exception ''killed''; end'",
            "create trigger die before insert on fancy_compliance_erasures for each row when ({$row}) execute function die()",
        ],
        'mysql' => ["create trigger die before insert on fancy_compliance_erasures for each row begin if {$row} then signal sqlstate '45000' set message_text = 'killed'; end if; end"],
        default => ["create trigger die before insert on fancy_compliance_erasures when {$row} begin select raise(abort, 'killed'); end"],
    } as $sql) {
        DB::unprepared($sql);
    }
    try {
        postErasure($ada);
    } catch (Throwable) {
    }
    expect(rekeyedRows())->toBe(0);
    DB::unprepared('drop trigger die'.(TestApp::driver() === 'pgsql' ? ' on fancy_compliance_erasures' : ''));

    Carbon::setTestNow('2026-11-05 14:00:00');
    runErasureDue(['--retry' => true]);

    $view = http('GET', '/fancy-compliance/erasure', null, [], $ada)['body']['erasure'];
    expect($view['status'])->toBe('executed')
        ->and(array_column($view['registrants'], 'retained', 'key')['fancy-compliance.consents'][0]['rows'])->toBe(2);
});

// The erasure key.

it('holds a due request whose erasure key changed or is gone, and says so', function (mixed $key): void {
    rightsApp();
    hostNotes();
    $ada = makeUser();
    seedNotes($ada);
    $good = config('fancy-compliance.data_rights.erasure.key');
    $id = postErasure($ada)['body']['erasure']['id'];
    config(['fancy-compliance.data_rights.erasure.key' => $key]);
    Carbon::setTestNow('2026-12-06 00:00:00');

    [$code, $output] = runErasureDue();

    expect($code)->toBe(1)
        ->and($output)->toContain($id)->toContain('FANCY_COMPLIANCE_ERASURE_KEY')
        ->and(DB::table('fancy_compliance_erasure_requests')->value('status'))->toBe('pending')
        ->and(DB::table('notes')->where('kind', 'private')->count())->toBe(1);

    // With the key back, the person can still cancel.
    config(['fancy-compliance.data_rights.erasure.key' => $good]);
    expect(http('POST', "/fancy-compliance/erasure/{$id}/cancel", [], [], $ada)['status'])->toBe(200);
})->with(['changed' => [str_repeat('z', 32)], 'removed' => [null]]);

// The host's say, and one bad request among many.

it('asks the host again just before executing, and leaves a blocked request pending', function (): void {
    rightsApp();
    hostNotes();
    $ada = makeUser();
    seedNotes($ada);
    $reason = null;
    DataRights::blockErasure(function () use (&$reason): ?string {
        return $reason;
    });
    postErasure($ada);
    $reason = 'Open dispute.';
    Carbon::setTestNow('2026-12-06 00:00:00');

    [$code, $output] = runErasureDue();

    expect($code)->toBe(0)
        ->and($output)->toContain('blocked by the host')
        ->and(DB::table('fancy_compliance_erasure_requests')->value('status'))->toBe('pending')
        ->and(DB::table('notes')->where('kind', 'private')->count())->toBe(1);

    $reason = null;
    runErasureDue();
    expect(DB::table('fancy_compliance_erasure_requests')->value('status'))->toBe('executed');
});

it('runs the other due requests when one throws, and exits non-zero without printing what it threw', function (): void {
    rightsApp();
    $ada = makeUser('Ada');
    $bob = makeUser('Bob');
    postErasure($ada);
    Carbon::setTestNow('2026-11-05 12:00:01');
    postErasure($bob);
    DataRights::blockErasure(function (DataSubject $s) use ($ada): ?string {
        if ($s->id === (string) $ada->id) {
            throw new RuntimeException('no dispute service for ada@example.com');
        }

        return null;
    });
    Carbon::setTestNow('2026-12-07 00:00:00');

    [$code, $output] = runErasureDue();

    expect($code)->toBe(1)
        ->and($output)->toContain('RuntimeException')
        ->and($output)->not->toContain('ada@example.com')
        ->and(DB::table('fancy_compliance_erasure_requests')->orderBy('requested_at')->pluck('status')->all())->toBe(['pending', 'executed']);
});

// The trail.

it('records a failure as its class and SQLSTATE, never the message, which holds the person\'s data', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    DataRights::register(registrant('app.mail', erase: fn (SubjectKeys $k, ErasurePlan $p) => $p->delete('subscribers', DB::table('subscribers')->where('email', 'ada@example.com')->delete())));
    DataRights::register(registrant('app.anonymous', erase: fn () => throw new class('ada@example.com') extends RuntimeException {}));

    postErasure(makeUser());

    expect(auditErrors())->toBe([
        'app.mail' => QueryException::class.' SQLSTATE['.noTableState().']',
        'app.anonymous' => 'RuntimeException@anonymous',
    ])->and(json_encode(DB::table('fancy_compliance_erasures')->get()))->not->toContain('ada@example.com');
});

it('tells listeners what was deleted and kept, for a host whose person can no longer sign in to read it', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $events = [];
    app('events')->listen(ErasureExecuted::class, function (ErasureExecuted $e) use (&$events): void {
        $events[] = $e;
    });
    $ada = makeUser();
    seedConsents($ada);

    $view = postErasure($ada)['body']['erasure'];

    expect(json_decode((string) json_encode($events[0]->results), true))->toBe($view['registrants'])
        ->and(array_column($events[0]->results, 'retained', 'key')['fancy-compliance.consents'][0]['rows'])->toBe(2);
});

// One at a time.

it('refuses a second request while the first is partially executed', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    DataRights::register(registrant('app.down', erase: fn () => throw new RuntimeException('down')));
    $ada = makeUser();
    $first = postErasure($ada)['body']['erasure'];

    $second = postErasure($ada);

    expect($second['status'])->toBe(409)
        ->and($second['body']['error'])->toBe('erasure_pending')
        ->and($second['body']['erasure']['id'])->toBe($first['id'])
        ->and($second['body']['erasure']['status'])->toBe('partially_executed');
});

it('takes a new request after an executed or a cancelled one', function (): void {
    rightsApp();
    $ada = makeUser();
    $id = postErasure($ada)['body']['erasure']['id'];
    http('POST', "/fancy-compliance/erasure/{$id}/cancel", [], [], $ada);
    config(['fancy-compliance.data_rights.erasure.grace_days' => 0]);

    expect(postErasure($ada)['body']['erasure']['status'])->toBe('executed')
        ->and(postErasure($ada)['status'])->toBe(202)
        ->and(DB::table('fancy_compliance_erasure_requests')->count())->toBe(3);
});

// Shared browsers, and the ledger's times.

it('leaves the guest decisions of a browser two accounts used, and exports them to neither', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $ada = makeUser('Ada');
    $bob = makeUser('Bob');
    $guest = http('POST', '/fancy-compliance/consent', ['granted' => ['analytics'], 'source' => 'banner']);
    $token = $guest['cookies'][GUEST_COOKIE]->getValue();
    foreach ([$ada, $bob] as $user) {
        makeRequest('POST', '/', [GUEST_COOKIE => $token], $user);
        consent()->linkGuestToUser(app('request'), $user);
    }
    $export = json_decode(rawHttp('GET', downloadPath(postExport($ada)['body']['export']), $ada)['content'], true);

    $view = postErasure($ada)['body']['erasure'];

    // The browser keeps its decision, and Bob keeps the row it was linked to.
    expect(http('GET', '/fancy-compliance/consent', null, [GUEST_COOKIE => $token])['body']['consent']['granted'])->toContain('analytics')
        ->and(DB::table('fancy_compliance_consents')->where('subject_type', 'user')->where('subject_id', (string) $bob->id)->count())->toBe(1)
        ->and(DB::table('fancy_compliance_consents')->where('subject_type', 'erased')->value('linked_from'))->toBe(pseudonymOf($ada))
        // And Ada is told that something was left.
        ->and($export['sections']['fancy-compliance.consents']['consents'])->toHaveCount(1)
        ->and(array_column($view['registrants'], 'retained', 'key')['fancy-compliance.consents'])->toHaveCount(2);
});

it('still leaves them out for the one who stays after the other was erased, with no trace of that one', function (string $mode): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0, 'fancy-compliance.data_rights.erasure.consents' => $mode]);
    $ada = makeUser('Ada');
    $bob = makeUser('Bob');
    $guest = http('POST', '/fancy-compliance/consent', ['granted' => ['analytics'], 'source' => 'banner']);
    $token = $guest['cookies'][GUEST_COOKIE]->getValue();
    foreach ([$ada, $bob] as $user) {
        makeRequest('POST', '/', [GUEST_COOKIE => $token], $user);
        consent()->linkGuestToUser(app('request'), $user);
    }
    $before = DB::table('fancy_compliance_consents')->where('subject_type', 'guest')->first();
    $bobs = exportOf($bob)['sections']['fancy-compliance.consents'];
    expect($bobs)->toHaveKey('not_included');

    postErasure($ada);

    $after = DB::table('fancy_compliance_consents')->where('subject_type', 'guest')->first();
    expect(exportOf($bob)['sections']['fancy-compliance.consents'])->toBe($bobs)
        ->and(array_diff_assoc((array) $after, (array) $before))->toBe(['linked_from' => 'shared'])
        // The browser's own history does not change.
        ->and(array_column(http('GET', '/fancy-compliance/history', null, [GUEST_COOKIE => $token])['body']['entries'], 'linked'))->toBe([false]);

    // And they are not taken for Bob's when Bob goes.
    postErasure($bob);
    expect(DB::table('fancy_compliance_consents')->where('subject_type', 'guest')->count())->toBe(1);
})->with(['pseudonymise', 'delete']);

it('writes created_at back when it re-keys, for a column that updates itself', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $ada = makeUser();
    seedConsents($ada);
    $updates = [];
    DB::listen(function ($query) use (&$updates): void {
        $sql = strtr($query->sql, '`', '"');
        if (str_starts_with($sql, 'update "fancy_compliance_consents"')) {
            $updates[] = $sql;
        }
    });

    postErasure($ada);

    expect($updates)->not->toBe([]);
    foreach ($updates as $sql) {
        expect($sql)->toContain('"created_at" = created_at');
    }
});

// Limits that were constants.

it('takes the longest reason from the settings', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0, 'fancy-compliance.data_rights.erasure.reason_max_length' => 1000]);
    $long = str_repeat('x', 900);
    $blocking = false;
    DataRights::blockErasure(function () use (&$blocking, $long): ?string {
        return $blocking ? $long : null;
    });
    DataRights::register(registrant('app.wordy', erase: fn (SubjectKeys $k, ErasurePlan $p) => $p->retain('t', 1, $long)));

    expect(array_column(postErasure(makeUser('Ada'))['body']['erasure']['registrants'], 'retained', 'key')['app.wordy'][0]['reason'])->toBe($long);
    $blocking = true;
    expect(postErasure(makeUser('Bob'))['body']['reason'])->toBe($long);
});

it('has no text that promises to meet a law', function (): void {
    $root = dirname(__DIR__, 2);
    foreach ([$root.'/README.md', $root.'/AGENTS.md', $root.'/CHANGELOG.md', $root.'/docs/data-rights-protocol.md', $root.'/config/fancy-compliance.php'] as $file) {
        expect((string) file_get_contents($file))->not->toMatch('/\b(GDPR|CCPA|UK GDPR|LGPD)[- ]compliant\b|\b(ensures?|guarantees?) (legal )?compliance\b/i');
    }
});
