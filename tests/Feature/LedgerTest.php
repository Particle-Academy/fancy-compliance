<?php

declare(strict_types=1);

use FancyCompliance\Facades\DataRights;
use FancyCompliance\InvalidConsentInput;
use FancyCompliance\LedgerIsAppendOnly;
use FancyCompliance\Models\ConsentRecord;
use FancyCompliance\Tests\Support\TestApp;
use FancyCompliance\Tests\Support\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

beforeEach(fn () => complianceApp());

it('asks a first-time guest for consent and allows only the necessary category', function (): void {
    makeRequest();

    $state = consent()->state();

    expect($state->needsConsent())->toBeTrue()
        ->and(consent()->allows('necessary'))->toBeTrue()
        ->and(consent()->allows('analytics'))->toBeFalse()
        ->and(ledgerRows())->toBe([]);
});

it('records one row per decision with the granted and the refused categories, the policy version and the source', function (): void {
    makeRequest('POST');

    $state = consent()->record(['analytics'], 'banner');

    $rows = ledgerRows();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->subject_type)->toBe('guest')
        ->and(json_decode($rows[0]->granted, true))->toBe(['necessary', 'analytics'])
        ->and(json_decode($rows[0]->refused, true))->toBe(['marketing'])
        ->and($rows[0]->policy_version)->toBe('1')
        ->and($rows[0]->source)->toBe('banner')
        ->and($rows[0]->action)->toBe('decision')
        ->and($rows[0]->created_at)->toBe('2026-11-05 12:00:00')
        ->and($state->allows('analytics'))->toBeTrue()
        ->and($state->allows('marketing'))->toBeFalse()
        ->and($state->needsConsent())->toBeFalse();
});

it('identifies a guest by a random first-party cookie and stores only its hash', function (): void {
    $request = makeRequest('POST');
    consent()->record([], 'banner');

    $cookie = consent()->pendingGuestCookie($request);
    expect($cookie)->not->toBeNull()
        ->and($cookie->getName())->toBe(GUEST_COOKIE)
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getValue())->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and(ledgerRows()[0]->subject_id)->toBe(hash('sha256', $cookie->getValue()))
        ->and(ledgerRows()[0]->subject_id)->not->toBe($cookie->getValue());

    // The same browser, next request: the cookie finds the decision.
    makeRequest('GET', '/', [GUEST_COOKIE => $cookie->getValue()]);
    expect(consent()->state()->needsConsent())->toBeFalse();
});

it('does not set a cookie before the guest decides', function (): void {
    $request = makeRequest();
    consent()->state();

    expect(consent()->pendingGuestCookie($request))->toBeNull();
});

it('withdraws by appending a new row and never edits the earlier one', function (): void {
    makeRequest('POST');
    consent()->record(['analytics', 'marketing'], 'banner');
    $before = ledgerRows()[0];
    $token = consent()->pendingGuestCookie(app('request'))->getValue();

    Carbon::setTestNow('2026-11-06 09:30:00');
    makeRequest('POST', '/', [GUEST_COOKIE => $token]);
    $state = consent()->withdraw(['analytics'], 'preferences');

    $rows = ledgerRows();
    expect($rows)->toHaveCount(2)
        ->and((array) $rows[0])->toBe((array) $before)
        ->and($rows[1]->action)->toBe('withdrawal')
        ->and($rows[1]->source)->toBe('preferences')
        ->and(json_decode($rows[1]->granted, true))->toBe(['necessary', 'marketing'])
        ->and(json_decode($rows[1]->refused, true))->toBe(['analytics'])
        ->and($rows[1]->created_at)->toBe('2026-11-06 09:30:00')
        ->and($state->allows('analytics'))->toBeFalse()
        ->and($state->allows('marketing'))->toBeTrue();
});

it('withdraws every optional category when none is named', function (): void {
    makeRequest('POST');
    consent()->record(['analytics', 'marketing'], 'banner');

    $state = consent()->withdraw(null, 'preferences');

    expect($state->granted)->toBe(['necessary'])
        ->and($state->refused)->toBe(['analytics', 'marketing'])
        ->and(ledgerRows())->toHaveCount(2);
});

it('takes the current state from the latest row of each subject only', function (): void {
    makeRequest('POST');
    consent()->record(['analytics'], 'banner');
    $first = consent()->pendingGuestCookie(app('request'))->getValue();

    makeRequest('POST');
    consent()->record([], 'banner');
    $second = consent()->pendingGuestCookie(app('request'))->getValue();

    makeRequest('POST', '/', [GUEST_COOKIE => $first]);
    consent()->record(['marketing'], 'preferences');

    makeRequest('GET', '/', [GUEST_COOKIE => $first]);
    expect(consent()->state()->granted)->toBe(['necessary', 'marketing']);
    makeRequest('GET', '/', [GUEST_COOKIE => $second]);
    expect(consent()->state()->granted)->toBe(['necessary']);
});

it('never lets the necessary category be refused', function (): void {
    makeRequest('POST');
    $state = consent()->record([], 'banner');

    expect($state->allows('necessary'))->toBeTrue()
        ->and($state->granted)->toBe(['necessary'])
        ->and($state->refused)->not->toContain('necessary');

    expect(fn () => consent()->withdraw(['necessary'], 'preferences'))
        ->toThrow(InvalidConsentInput::class, 'necessary_not_refusable');
    expect(ledgerRows())->toHaveCount(1);
});

it('refuses unknown categories and sources', function (): void {
    makeRequest('POST');

    expect(fn () => consent()->record(['adtech'], 'banner'))->toThrow(InvalidConsentInput::class, 'unknown_category')
        ->and(fn () => consent()->record([], 'carrier-pigeon'))->toThrow(InvalidConsentInput::class, 'invalid_source')
        ->and(fn () => consent()->withdraw(['adtech'], 'preferences'))->toThrow(InvalidConsentInput::class, 'unknown_category')
        ->and(ledgerRows())->toBe([]);
});

it('fails closed for a category the host never configured', function (): void {
    makeRequest('POST');
    consent()->record(['analytics', 'marketing'], 'banner');

    expect(consent()->allows('adtech'))->toBeFalse();
});

it('refuses to update or delete a ledger row through the model', function (): void {
    makeRequest('POST');
    consent()->record(['analytics'], 'banner');
    $row = ConsentRecord::query()->firstOrFail();

    expect(fn () => $row->forceFill(['source' => 'api'])->save())->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $row->delete())->toThrow(LedgerIsAppendOnly::class)
        ->and(ledgerRows()[0]->source)->toBe('banner');
});

it('asks again when the policy version changes', function (): void {
    makeRequest('POST');
    consent()->record(['analytics'], 'banner');
    $token = consent()->pendingGuestCookie(app('request'))->getValue();

    config()->set('fancy-compliance.policy_version', '2');
    makeRequest('GET', '/', [GUEST_COOKIE => $token]);
    $state = consent()->state();

    expect($state->needsConsent())->toBeTrue()
        ->and($state->current)->toBeFalse()
        ->and($state->allows('analytics'))->toBeFalse()
        ->and($state->allows('necessary'))->toBeTrue();

    consent()->record(['analytics'], 'banner');
    expect(consent()->state()->needsConsent())->toBeFalse()
        ->and(ledgerRows()[1]->policy_version)->toBe('2');
});

it('never stores the raw IP address or the user agent', function (): void {
    makeRequest('POST');
    consent()->record(['analytics'], 'banner');
    consent()->withdraw(null, 'preferences');

    $columns = Schema::getColumnListing('fancy_compliance_consents');
    foreach ($columns as $column) {
        expect(strtolower($column))->not->toContain('ip')
            ->and(strtolower($column))->not->toContain('agent');
    }
    foreach (ledgerRows() as $row) {
        foreach ((array) $row as $value) {
            expect((string) $value)->not->toContain('203.0.113.7')
                ->and((string) $value)->not->toContain('fingerprint-canary')
                ->and((string) $value)->not->toContain(hash('sha256', '203.0.113.7'));
        }
    }
});

it('records a signed-in person against their user id and sets no guest cookie', function (): void {
    $user = makeUser();
    $request = makeRequest('POST', '/', [], $user);

    consent()->record(['analytics'], 'banner');

    expect(ledgerRows()[0]->subject_type)->toBe('user')
        ->and(ledgerRows()[0]->subject_id)->toBe((string) $user->id)
        ->and(consent()->pendingGuestCookie($request))->toBeNull();
});

it('links a guest decision to the user on login, by appending', function (): void {
    makeRequest('POST');
    consent()->record(['analytics'], 'banner');
    $token = consent()->pendingGuestCookie(app('request'))->getValue();
    $guestRow = ledgerRows()[0];

    $user = makeUser();
    Carbon::setTestNow('2026-11-05 12:05:00');
    makeRequest('POST', '/login', [GUEST_COOKIE => $token], $user);
    event(new Login('web', $user, false));

    $rows = ledgerRows();
    expect($rows)->toHaveCount(2)
        ->and((array) $rows[0])->toBe((array) $guestRow)
        ->and($rows[1]->subject_type)->toBe('user')
        ->and($rows[1]->subject_id)->toBe((string) $user->id)
        ->and($rows[1]->action)->toBe('link')
        ->and($rows[1]->source)->toBe('login')
        ->and($rows[1]->linked_from)->toBe($guestRow->subject_id)
        ->and(json_decode($rows[1]->granted, true))->toBe(['necessary', 'analytics'])
        ->and(consent()->allows('analytics'))->toBeTrue();
});

it('does not link a guest decision to a user when somebody signs in on another guard', function (array $config, string $guard, bool $linked): void {
    complianceApp($config);
    $user = makeUser();
    makeRequest('POST', '/', [], $user);
    consent()->record([], 'preferences');

    // Another person's browser: a guest there accepts everything, then signs in with the same id.
    Carbon::setTestNow('2026-11-05 12:10:00');
    makeRequest('POST');
    consent()->record(['analytics', 'marketing'], 'banner');
    $token = consent()->pendingGuestCookie(app('request'))->getValue();
    // An admin panel may switch the default guard while it handles a request.
    config()->set('auth.defaults.guard', $guard);
    makeRequest('POST', '/login', [GUEST_COOKIE => $token], $user);
    event(new Login($guard, $user, false));

    makeRequest('GET', '/', [], $user);
    expect(consent()->allows('analytics'))->toBe($linked)
        ->and(ledgerRows())->toHaveCount($linked ? 3 : 2);
})->with([
    'another guard than the default' => [['auth.defaults.guard' => 'web'], 'admin', false],
    'another guard than the configured one' => [['auth.defaults.guard' => 'admin', 'fancy-compliance.guard' => 'web'], 'admin', false],
    'the default guard' => [['auth.defaults.guard' => 'web'], 'web', true],
    'the configured guard' => [['auth.defaults.guard' => 'web', 'fancy-compliance.guard' => 'members'], 'members', true],
    'the session guard behind a Sanctum guard' => [['fancy-compliance.guard' => 'sanctum', 'auth.guards.sanctum.driver' => 'sanctum', 'sanctum.guard' => ['members']], 'members', true],
    'Sanctum without its config file' => [['fancy-compliance.guard' => 'sanctum', 'auth.guards.sanctum.driver' => 'sanctum'], 'web', true],
    'a guard Sanctum does not read' => [['fancy-compliance.guard' => 'sanctum', 'auth.guards.sanctum.driver' => 'sanctum', 'sanctum.guard' => ['members']], 'admin', false],
    'a listed sign-in guard' => [['fancy-compliance.guard' => 'token', 'fancy-compliance.login_guards' => ['web']], 'web', true],
    'a guard that is not listed' => [['fancy-compliance.guard' => 'token', 'fancy-compliance.login_guards' => ['web']], 'admin', false],
]);

it('reads and records only the consent of the person on its own guard, even on a page behind another one', function (array $config): void {
    complianceApp(['auth.defaults.guard' => 'web', ...$config]);
    $member = makeUser();
    makeRequest('POST', '/', [], $member);
    consent()->record(['analytics'], 'banner');

    // `auth:admin` makes `admin` the default guard for the request, and admin 1 has the same id.
    config()->set('auth.defaults.guard', 'admin');
    makeRequest('POST', '/admin')->setUserResolver(fn (?string $guard = null) => ($guard ?? config('auth.defaults.guard')) === 'admin' ? $member : null);
    expect(consent()->allows('analytics'))->toBeFalse()
        ->and(consent()->state()->needsConsent())->toBeTrue();
    consent()->record([], 'preferences');

    makeRequest('GET', '/', [], $member);
    expect(consent()->allows('analytics'))->toBeTrue()
        ->and(ledgerRows())->toHaveCount(2)
        ->and(ledgerRows()[1]->subject_type)->toBe('guest');
})->with([
    'with the default guard' => [[]],
    'with the guard named' => [['fancy-compliance.guard' => 'web']],
]);

it('knows a member who calls with an API token, and does not take staff for one', function (): void {
    complianceApp(twoKindsOfUser());
    $member = makeUser();
    makeRequest('POST', '/', [], $member);
    consent()->record(['analytics'], 'banner');

    // `auth:sanctum` or `auth:api`: nobody on `web`, somebody on the guard that is now the default.
    $token = fn (User $user) => makeRequest('POST', '/api')->setUserResolver(fn (?string $guard = null) => $guard === null ? $user : null);
    $token($member);
    expect(consent()->allows('analytics'))->toBeTrue();
    consent()->withdraw();
    expect(ledgerRows())->toHaveCount(2)->and(ledgerRows()[1]->subject_type)->toBe('user');

    makeRequest('GET', '/', [], $member);
    expect(consent()->allows('analytics'))->toBeFalse();

    consent()->record(['analytics'], 'preferences');
    $token(staffMember($member->id));
    expect(consent()->allows('analytics'))->toBeFalse()->and(consent()->state()->needsConsent())->toBeTrue();
});

it('accepts only the named guard when one is named', function (): void {
    complianceApp([...twoKindsOfUser(), 'fancy-compliance.guard' => 'web']);
    $member = makeUser();
    makeRequest('POST', '/', [], $member);
    consent()->record(['analytics'], 'banner');

    makeRequest('GET', '/api')->setUserResolver(fn (?string $guard = null) => $guard === null ? $member : null);
    expect(consent()->allows('analytics'))->toBeFalse();
});

it('links a sign-in on another guard only when its people share the user table', function (string $guard, bool $isStaff, bool $linked): void {
    complianceApp(twoKindsOfUser());
    $member = makeUser();
    makeRequest('POST');
    consent()->record(['analytics'], 'banner');
    $cookie = consent()->pendingGuestCookie(app('request'))->getValue();

    makeRequest('POST', '/login', [GUEST_COOKIE => $cookie]);
    event(new Login($guard, $isStaff ? staffMember($member->id) : $member, false));

    expect(ledgerRows())->toHaveCount($linked ? 2 : 1);
})->with([
    'staff with their own table' => ['admin', true, false],
    'a second guard over the member table' => ['portal', false, true],
]);

it('takes a user of the same table for a member only when their ids mean the same', function (Closure $users, bool $same): void {
    [$model, $user] = $users();
    complianceApp([...twoKindsOfUser(), 'auth.providers.users.model' => $model]);
    makeRequest('GET', '/api')->setUserResolver(fn (?string $guard = null) => $guard === null ? $user : null);

    expect(consent()->user(app('request')))->toBe($same ? $user : null)
        ->and(consent()->linksLogin('portal', $user))->toBe($same);
})->with([
    'the member model' => [fn () => [User::class, new User(['id' => 1])], true],
    'a subclass with the same table and id column' => [fn () => [User::class, new class(['id' => 1]) extends User
    {
        protected $table = 'users';
    }], true],
    'a subclass that signs in by another column' => [fn () => [User::class, new class(['id' => 7, 'number' => 1]) extends User
    {
        protected $table = 'users';

        public function getAuthIdentifierName(): string
        {
            return 'number';
        }
    }], false],
    'the exact class, not a model' => [fn () => [GenericUser::class, new GenericUser(['id' => 1])], true],
    'a subclass that is not a model' => [fn () => [GenericUser::class, new class(['id' => 1]) extends GenericUser {}], false],
]);

it('takes the default guard another provider sets while the app boots, and not one set later', function (): void {
    TestApp::boot(['auth.defaults.guard' => 'web'], providers: [new class(app()) extends ServiceProvider
    {
        public function boot(): void
        {
            // Registering a resolver in a provider makes the consent manager before the app has booted.
            DataRights::subjects(fn () => null);
            config()->set('auth.defaults.guard', 'members');
        }
    }]);
    config()->set('auth.defaults.guard', 'admin');

    expect(consent()->guard())->toBe('members');
});

it('does not let an older guest decision overwrite a newer one the user made', function (): void {
    makeRequest('POST');
    consent()->record(['analytics', 'marketing'], 'banner');
    $token = consent()->pendingGuestCookie(app('request'))->getValue();

    $user = makeUser();
    Carbon::setTestNow('2026-11-05 12:10:00');
    makeRequest('POST', '/', [], $user);
    consent()->record([], 'preferences');

    Carbon::setTestNow('2026-11-05 12:20:00');
    makeRequest('POST', '/login', [GUEST_COOKIE => $token], $user);
    event(new Login('web', $user, false));

    expect(ledgerRows())->toHaveCount(2)
        ->and(consent()->allows('analytics'))->toBeFalse();
});

it('ignores a guest cookie that is not a token this package could have issued', function (string $value): void {
    makeRequest('GET', '/', [GUEST_COOKIE => $value]);

    expect(consent()->subject(app('request')))->toBeNull()
        ->and(consent()->state()->needsConsent())->toBeTrue();
})->with([
    'short' => 'abc',
    'long' => str_repeat('a', 4096),
    'bad characters' => str_repeat('a', 42).'/',
]);
