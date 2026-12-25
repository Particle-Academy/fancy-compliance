<?php

declare(strict_types=1);

use FancyCompliance\Console\RetentionCommand;
use FancyCompliance\DataRights\DataSubject;
use FancyCompliance\Facades\DataRights;
use FancyCompliance\Retention\InvalidRetentionPolicy;
use FancyCompliance\Tests\Support\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
 * Who is asking, and from where: only the guard whose user is the subject, and
 * only a request the host's own CSRF protection let through.
 */

/** A request where each guard has its own person, as `$request->user($guard)` answers in an app. */
function guardedHttp(string $method, string $uri, array $guards): array
{
    $request = makeRequest($method, $uri, [], null, [], $method === 'GET' ? '' : '{}');
    $request->setUserResolver(fn (?string $guard = null): ?User => $guards[$guard ?? config('auth.defaults.guard')] ?? null);
    $response = app('router')->dispatch($request);

    return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
}

it('never answers an admin with the data of the member who has the same id', function (array $config, string $during): void {
    rightsApp($config);
    $member = makeUser('Ada');
    seedConsents($member);
    postExport($member);
    $admin = $member->replicate()->forceFill(['id' => $member->id, 'name' => 'Admin']);
    // An admin panel switches the default guard while it handles a request.
    config(['auth.defaults.guard' => $during]);
    $only = ['admin' => $admin];

    foreach (['history', 'exports', 'erasure'] as $route) {
        expect(guardedHttp('GET', '/fancy-compliance/'.$route, $only)['status'])->toBe(401);
    }
    expect(guardedHttp('POST', '/fancy-compliance/erasure', $only)['status'])->toBe(401)
        ->and(guardedHttp('POST', '/fancy-compliance/exports', $only)['status'])->toBe(401)
        ->and(DB::table('fancy_compliance_erasure_requests')->count())->toBe(0)
        ->and(DB::table('fancy_compliance_exports')->count())->toBe(1)
        // The member, signed in beside the admin, still reaches their own.
        ->and(guardedHttp('GET', '/fancy-compliance/history', ['web' => $member] + $only)['body']['entries'])->toHaveCount(2);
})->with([
    'default guard switched to admin' => [['auth.defaults.guard' => 'web'], 'admin'],
    'guard set in the config' => [['auth.defaults.guard' => 'admin', 'fancy-compliance.guard' => 'web'], 'admin'],
]);

it('lets a member who calls with an API token export and erase, and nobody else with that id', function (string $who, array $config, bool $allowed): void {
    rightsApp([...twoKindsOfUser(), ...$config]);
    $member = makeUser('Ada');
    seedConsents($member);
    // `auth:sanctum` makes the token guard the default; nobody is signed in on `web`.
    config(['auth.defaults.guard' => 'sanctum']);
    $token = ['sanctum' => $who === 'member' ? $member : staffMember($member->id)];

    expect(guardedHttp('GET', '/fancy-compliance/history', $token)['status'])->toBe($allowed ? 200 : 401)
        ->and(consent()->allows('analytics'))->toBeFalse()
        ->and(consent()->subject(app('request'))?->id)->toBe($allowed ? (string) $member->id : null);
    $export = guardedHttp('POST', '/fancy-compliance/exports', $token);
    $erasure = guardedHttp('POST', '/fancy-compliance/erasure', $token);

    expect([$export['status'], $erasure['status']])->toBe($allowed ? [202, 202] : [401, 401])
        ->and(DB::table('fancy_compliance_exports')->count())->toBe($allowed ? 1 : 0)
        ->and(DB::table('fancy_compliance_erasure_requests')->count())->toBe($allowed ? 1 : 0);
})->with([
    'a member' => ['member', [], true],
    'staff with a table of their own' => ['staff', [], false],
    'a member, when another guard is named' => ['member', ['fancy-compliance.guard' => 'web'], false],
]);

it('asks the re-authentication check about the member, not the staff on the switched guard', function (): void {
    rightsApp([...twoKindsOfUser(), 'fancy-compliance.data_rights.reauth.required' => true]);
    $member = makeUser('Ada');
    $asked = [];
    DataRights::confirmRecent(function (Request $r) use (&$asked): bool {
        $asked[] = $r->user();

        return true;
    });
    config(['auth.defaults.guard' => 'admin']);
    guardedHttp('POST', '/fancy-compliance/erasure', ['web' => $member, 'admin' => staffMember($member->id)]);

    expect($asked)->toBe([$member]);
});

it('reads the consent guard in Consent::history(), not a switched default', function (): void {
    complianceApp(['auth.defaults.guard' => 'web']);
    $ada = makeUser();
    seedConsents($ada);
    config(['auth.defaults.guard' => 'admin']);
    $request = makeRequest('GET', '/');
    $request->setUserResolver(fn (?string $guard = null): ?User => ($guard ?? config('auth.defaults.guard')) === 'admin' ? $ada : null);

    expect(consent()->history()->entries)->toBe([]);
});

it('takes no export, erasure or cancel without the session\'s CSRF token', function (): void {
    complianceApp(['fancy-compliance.data_rights.reauth.required' => false], 'production');
    DataRights::subjects(fn (Request $r): ?DataSubject => $r->user() === null ? null : DataSubject::of('user', $r->user()->getAuthIdentifier()));
    $ada = makeUser();
    $id = postErasure($ada)['body']['erasure']['id'];
    app('router')->middlewareGroup('web', [StartSession::class, ValidateCsrfToken::class]);

    foreach (['exports', 'erasure', "erasure/{$id}/cancel"] as $route) {
        expect(fn () => http('POST', '/fancy-compliance/'.$route, [], [], $ada))->toThrow(TokenMismatchException::class);
    }
    expect(DB::table('fancy_compliance_exports')->count())->toBe(0)
        ->and(DB::table('fancy_compliance_erasure_requests')->pluck('status')->all())->toBe(['pending']);

    // With it, the same request goes through.
    Route::middleware('web')->get('/token', fn () => response()->json(['token' => csrf_token()]));
    $first = http('GET', '/token');
    $cookies = ['test_session' => $first['cookies']['test_session']->getValue()];
    expect(http('POST', "/fancy-compliance/erasure/{$id}/cancel", [], $cookies, $ada, ['HTTP_X_CSRF_TOKEN' => $first['body']['token']])['status'])->toBe(200);
});

it('fails a policy whose days overflow, rather than reading them as some other number', function (string $days): void {
    complianceApp(['fancy-compliance.retention.days' => $days]);
    makeRequest('POST', '/', [], makeUser());
    consent()->record([], 'banner');
    consent()->record(['analytics'], 'banner');
    $reported = reportedErrors();

    [$code, $output] = runCommand(RetentionCommand::class);

    expect($code)->toBe(1)
        ->and($output)->toContain('fancy-compliance.ledger: FAILED: '.InvalidRetentionPolicy::class)
        ->and($reported[0]->getMessage())->toContain('365000')
        ->and(ledgerRows())->toHaveCount(2);
})->with([str_repeat('9', 20), str_repeat('9', 400), '365001']);
