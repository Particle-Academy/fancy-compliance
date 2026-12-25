<?php

declare(strict_types=1);

use FancyCompliance\DataRights\DataSubject;
use FancyCompliance\DataRights\Pseudonyms;
use FancyCompliance\Facades\DataRights;
use FancyCompliance\Tests\Support\User;
use Illuminate\Auth\AuthServiceProvider;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Hashing\HashServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Requesting an export or an erasure needs a recent re-authentication: a
 * host setting, ON by default (owner decision 4). The default check reads
 * Laravel's own `password.confirm` timestamp; a host can supply any other
 * (a passkey step-up, for example).
 */

/** A POST from `$user`'s own session, so the default check has something to read. */
function postWithSession(string $uri, User $user, ?int $confirmedAt): int
{
    return postAs($uri, ['web' => $user], $confirmedAt);
}

/**
 * A POST through Laravel's own guards, as a browser or an API client sends it.
 *
 * @param  array<string, User>  $signedIn  who the session says is signed in, by session guard
 * @param  array<string, string>  $headers  a token, if any
 * @param  string  $during  the guard an `auth:` middleware made the default
 */
function postAs(string $uri, array $signedIn, ?int $confirmedAt, array $headers = [], string $during = 'web', ?Closure $also = null): int
{
    $session = app('session')->driver();
    $session->flush();
    if ($confirmedAt !== null) {
        $session->put('auth.password_confirmed_at', $confirmedAt);
    }
    $request = makeRequest('POST', $uri, [], null, $headers, '{}');
    $request->setLaravelSession($session);
    app()->forgetInstance('auth');
    Auth::clearResolvedInstance('auth');
    // What Sanctum's guard does: the session guards it is told to read, then the token.
    Auth::viaRequest('sanctum', function (Request $r): ?User {
        foreach (config('sanctum.guard') as $name) {
            if ($user = Auth::guard($name)->user()) {
                return $user;
            }
        }

        return userOfToken($r->bearerToken());
    });
    Auth::viaRequest('header', fn (Request $r): ?User => userOfToken($r->header('X-Token')));
    foreach ($signedIn as $guard => $user) {
        $session->put(Auth::guard($guard)->getName(), $user->id);
    }
    $request->setUserResolver(fn (?string $guard = null) => Auth::guard($guard)->user());
    Auth::shouldUse($during);
    $also?->__invoke();

    return app('router')->dispatch($request)->getStatusCode();
}

/** Token `m1` is member 1, `s1` is staff 1. */
function userOfToken(?string $token): ?User
{
    return match ($token[0] ?? null) {
        'm' => User::query()->find((int) substr($token, 1)),
        's' => StaffUser::query()->find((int) substr($token, 1)),
        default => null,
    };
}

final class StaffUser extends User
{
    protected $table = 'staff';
}

function strictApp(array $config = []): void
{
    rightsApp(['fancy-compliance.data_rights.reauth.required' => true, ...$config]);
}

/** The same, with Laravel's guards: members on `web`, staff in a table of their own on `admin`, and two token guards. */
function guardedApp(array $config = []): void
{
    strictApp([
        'sanctum.guard' => ['web'],
        'auth' => [
            'defaults' => ['guard' => 'web'],
            'guards' => [
                'web' => ['driver' => 'session', 'provider' => 'users'],
                'admin' => ['driver' => 'session', 'provider' => 'staff'],
                'sanctum' => ['driver' => 'sanctum', 'provider' => null],
                'device' => ['driver' => 'header'],
            ],
            'providers' => ['users' => ['driver' => 'eloquent', 'model' => User::class], 'staff' => ['driver' => 'eloquent', 'model' => StaffUser::class]],
        ],
        ...$config,
    ]);
    app()->register(AuthServiceProvider::class);
    app()->register(HashServiceProvider::class);
    Schema::create('staff', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
}

it('is on by default', function (): void {
    complianceApp();

    expect(config('fancy-compliance.data_rights.reauth.required'))->toBeTrue()
        ->and(config('fancy-compliance.data_rights.reauth.window_minutes'))->toBe(10);
});

it('refuses an export or an erasure without a recent re-authentication, and writes nothing', function (string $uri): void {
    strictApp();
    $ada = makeUser();

    $response = http('POST', $uri, [], [], $ada);

    expect($response['status'])->toBe(423)
        ->and($response['body'])->toBe(['error' => 'reauth_required'])
        ->and(DB::table('fancy_compliance_exports')->count())->toBe(0)
        ->and(DB::table('fancy_compliance_erasure_requests')->count())->toBe(0);
})->with(['export' => ['/fancy-compliance/exports'], 'erasure' => ['/fancy-compliance/erasure']]);

it('accepts Laravel\'s password confirmation within the window, and not after it', function (): void {
    guardedApp();
    $ada = makeUser();
    $now = Carbon::now()->getTimestamp();

    expect(postWithSession('/fancy-compliance/exports', $ada, null))->toBe(423)
        ->and(postWithSession('/fancy-compliance/exports', $ada, $now - 11 * 60))->toBe(423)
        ->and(postWithSession('/fancy-compliance/exports', $ada, $now + 60))->toBe(423) // a time that has not come yet proves nothing
        ->and(postWithSession('/fancy-compliance/exports', $ada, $now - 9 * 60))->toBe(202);
});

it('takes a confirmation only from the session of the person who asks', function (?string $guard, string $case, ?int $status): void {
    // A Sanctum guard that is named must sign in one kind of user (README, "Several guards").
    guardedApp(['fancy-compliance.guard' => $guard, 'sanctum.guard' => $guard === null ? ['web', 'admin'] : ['web']]);
    $ada = makeUser('Ada');
    $bob = makeUser('Bob');
    $staff = StaffUser::query()->create(['name' => 'Staff']);
    expect($staff->id)->toBe($ada->id);
    $bearer = ['HTTP_AUTHORIZATION' => 'Bearer m1'];
    [$signedIn, $headers, $during, $also] = match ($case) {
        'her own session' => [['web' => $ada], [], 'web', null],
        'her own session, on an API route' => [['web' => $ada], [], 'sanctum', null],
        'her token, no session of anybody' => [[], $bearer, 'sanctum', null],
        'her token, in her own session' => [['web' => $ada], $bearer, 'sanctum', null],
        'her token, in the session of staff with her id' => [['admin' => $staff], $bearer, 'sanctum', null],
        'her token, in the session of another member' => [['web' => $bob], $bearer, 'sanctum', null],
        'her token in another header, in the session of another member' => [['web' => $bob], ['HTTP_X_TOKEN' => 'm1'], 'device', null],
        'her token in another header, in the session of staff' => [['admin' => $staff], ['HTTP_X_TOKEN' => 'm1'], 'device', null],
        // A host's own middleware that signs a token's person in for one request.
        'signed in once, in the session of another member' => [['web' => $bob], [], 'web', fn () => Auth::guard('web')->setUser($ada)],
        'signed in once, in a session of nobody' => [[], [], 'web', fn () => Auth::guard('web')->setUser($ada)],
    };
    foreach (['exports', 'erasure'] as $route) {
        $answer = postAs('/fancy-compliance/'.$route, $signedIn, Carbon::now()->getTimestamp(), $headers, $during, $also);
        // Under some settings the person of the session is the one who asks, or nobody is: never Ada unconfirmed.
        $adas = DB::table($route === 'exports' ? 'fancy_compliance_exports' : 'fancy_compliance_erasure_requests')
            ->when($route === 'exports', fn ($q) => $q->where('subject_hash', Pseudonyms::exportSubject(DataSubject::of('user', (string) $ada->id), config('app.key'))))
            ->when($route === 'erasure', fn ($q) => $q->where('pseudonym', pseudonymOf($ada)))->count();
        expect($adas)->toBe($status === 202 ? 1 : 0);
        if ($status !== null) {
            expect($answer)->toBe($status);
        }
    }
})->with([
    'no guard named' => [null],
    'the Sanctum guard named' => ['sanctum'],
])->with([
    'her own session' => ['her own session', 202],
    'her own session, on an API route' => ['her own session, on an API route', 202],
    'her token, no session of anybody' => ['her token, no session of anybody', 423],
    'her token, her own session' => ['her token, in her own session', 423],
    'her token, staff session' => ['her token, in the session of staff with her id', null],
    'her token, another member\'s session' => ['her token, in the session of another member', null],
    'another header, another member\'s session' => ['her token in another header, in the session of another member', null],
    'another header, staff session' => ['her token in another header, in the session of staff', null],
    'signed in once, another member\'s session' => ['signed in once, in the session of another member', 423],
    'signed in once, nobody\'s session' => ['signed in once, in a session of nobody', 423],
]);

it('takes no confirmation from another\'s session for a token its own guard reads', function (string $session): void {
    guardedApp(['fancy-compliance.guard' => 'device']);
    $ada = makeUser('Ada');
    $signedIn = $session === 'staff' ? ['admin' => StaffUser::query()->create(['name' => 'Staff'])] : ['web' => makeUser('Bob')];

    expect(postAs('/fancy-compliance/exports', $signedIn, Carbon::now()->getTimestamp(), ['HTTP_X_TOKEN' => 'm1'], 'device'))->toBe(423)
        ->and(DB::table('fancy_compliance_exports')->count())->toBe(0);
})->with(['staff', 'another member']);

it('tells people of two tables apart when they are not models', function (): void {
    guardedApp(['fancy-compliance.guard' => 'device', 'auth.providers' => ['users' => ['driver' => 'database', 'table' => 'users'], 'staff' => ['driver' => 'database', 'table' => 'staff']]]);
    DB::table('users')->insert(['name' => 'Ada']);
    DB::table('staff')->insert(['name' => 'Staff']);
    $member = new GenericUser(['id' => 1]);
    $post = function (string $sessionGuard) use ($member): bool {
        postAs('/nowhere', [], Carbon::now()->getTimestamp());
        app('session')->driver()->put(Auth::guard($sessionGuard)->getName(), 1);

        return consent()->sessionIsOf(app('request'), $member);
    };
    app('router')->post('/nowhere', fn () => 'ok');

    expect($post('admin'))->toBeFalse();
    config(['fancy-compliance.guard' => 'web']);
    expect($post('web'))->toBeTrue()->and($post('admin'))->toBeFalse();
});

it('uses the configured window', function (): void {
    guardedApp(['fancy-compliance.data_rights.reauth.window_minutes' => 30]);
    $ada = makeUser();

    expect(postWithSession('/fancy-compliance/erasure', $ada, Carbon::now()->getTimestamp() - 20 * 60))->toBe(202);
});

it('uses the host\'s own check when it supplies one', function (): void {
    strictApp();
    $asked = [];
    DataRights::confirmRecent(function (Request $request) use (&$asked): bool {
        $asked[] = $request->path();

        return $request->header('X-Step-Up') === 'passkey-ok';
    });
    $ada = makeUser();

    expect(http('POST', '/fancy-compliance/exports', [], [], $ada)['status'])->toBe(423)
        ->and(http('POST', '/fancy-compliance/exports', [], [], $ada, ['HTTP_X_STEP_UP' => 'passkey-ok'])['status'])->toBe(202)
        ->and($asked)->toBe(['fancy-compliance/exports', 'fancy-compliance/exports']);
});

it('does not ask for it to read status, download, or cancel', function (): void {
    rightsApp();
    $ada = makeUser();
    http('POST', '/fancy-compliance/exports', [], [], $ada);
    $erasure = http('POST', '/fancy-compliance/erasure', [], [], $ada)['body']['erasure'];
    config(['fancy-compliance.data_rights.reauth.required' => true]);

    $list = http('GET', '/fancy-compliance/exports', null, [], $ada);
    expect($list['status'])->toBe(200)
        ->and(rawHttp('GET', $list['body']['exports'][0]['download']['url'], $ada)['status'])->toBe(200)
        ->and(http('POST', '/fancy-compliance/erasure/'.$erasure['id'].'/cancel', [], [], $ada)['status'])->toBe(200);
});

it('authenticates before it asks for re-authentication: no subject is 401, not 423', function (): void {
    strictApp();

    expect(http('POST', '/fancy-compliance/exports', [])['status'])->toBe(401);
});
