<?php

declare(strict_types=1);

use FancyCompliance\ConsentManager;
use FancyCompliance\Console\ErasureDueCommand;
use FancyCompliance\Console\PruneCommand;
use FancyCompliance\DataRights\ErasurePlan;
use FancyCompliance\DataRights\SubjectKeys;
use FancyCompliance\Facades\DataRights;
use FancyCompliance\Tests\Support\TestApp;
use FancyCompliance\Tests\Support\User;
use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\Component;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Cookie;

require_once __DIR__.'/registrant.php';

// Every test boots its own kernel; drop it afterwards so no container, facade,
// in-memory database or frozen clock leaks into the next test.
uses()->beforeEach(function (): void {
    Carbon::setTestNow('2026-11-05 12:00:00');
    Inertia\Inertia::$shared = [];
    Inertia\Inertia::$shareCalls = [];
})->afterEach(function (): void {
    Carbon::setTestNow();
    TestApp::close();
    // Blade::render() caches its view names statically, against the previous kernel's view factory.
    Component::flushCache();
    Component::forgetFactory();
    Facade::clearResolvedInstances();
    Container::setInstance(null);
})->in(__DIR__);

const GUEST_COOKIE = 'fancy_compliance_subject';

/** The three categories most tests use: the required one plus two optional. */
function defaultCategories(): array
{
    return [
        'necessary' => ['label' => 'fancy-compliance::categories.necessary.label', 'description' => 'fancy-compliance::categories.necessary.description', 'purposes' => ['fancy-compliance::categories.necessary.purposes.session']],
        'analytics' => ['label' => 'fancy-compliance::categories.analytics.label', 'description' => 'fancy-compliance::categories.analytics.description', 'purposes' => ['fancy-compliance::categories.analytics.purposes.usage']],
        'marketing' => ['label' => 'fancy-compliance::categories.marketing.label', 'description' => 'fancy-compliance::categories.marketing.description', 'purposes' => ['fancy-compliance::categories.marketing.purposes.ads']],
    ];
}

/** @param array<string, list<string>>|null $kernelGroups when given, a real HTTP kernel owns the middleware groups */
function complianceApp(array $config = [], string $env = 'testing', ?array $kernelGroups = null): Application
{
    return TestApp::boot(['fancy-compliance.categories' => defaultCategories(), ...$config], $env, $kernelGroups);
}

function consent(): ConsentManager
{
    return app(ConsentManager::class);
}

/** A request as the browser would send it, bound as the current request. */
function makeRequest(string $method = 'GET', string $uri = '/', array $cookies = [], ?User $user = null, array $server = [], string $content = ''): Request
{
    $request = Request::create($uri, $method, [], $cookies, [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'REMOTE_ADDR' => '203.0.113.7',
        'HTTP_USER_AGENT' => 'FancyTestAgent/1.0 (fingerprint-canary)',
        ...$server,
    ], $content);
    $request->setUserResolver(fn () => $user);
    app()->instance('request', $request);

    return $request;
}

/**
 * One request through the real router.
 *
 * @return array{status: int, body: array, raw: string, cookies: array<string, Cookie>}
 */
function http(string $method, string $uri, ?array $body = null, array $cookies = [], ?User $user = null, array $server = []): array
{
    $content = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);
    $request = makeRequest($method, $uri, $cookies, $user, $server, $content);
    $response = app('router')->dispatch($request);
    $set = [];
    foreach ($response->headers->getCookies() as $cookie) {
        $set[$cookie->getName()] = $cookie;
    }

    return [
        'status' => $response->getStatusCode(),
        'body' => json_decode((string) $response->getContent(), true) ?? [],
        'raw' => (string) $response->getContent(),
        'cookies' => $set,
    ];
}

/** @return list<object> every ledger row, oldest first */
function ledgerRows(): array
{
    return DB::table('fancy_compliance_consents')->orderBy('id')->get()->all();
}

/** Runs the prune command the way artisan would, and returns its exit code. */
function runPrune(): int
{
    $command = app(PruneCommand::class);
    $command->setLaravel(app());

    return $command->run(new ArrayInput([]), new BufferedOutput);
}

function makeUser(string $name = 'Ada'): User
{
    return User::query()->create(['name' => $name]);
}

/**
 * A kernel with data rights wired the way most hosts will: the signed-in user
 * is the subject. Re-authentication is off unless a test turns it back on,
 * because these tests are about what follows it; ReauthTest covers the gate.
 */
function rightsApp(array $config = []): Application
{
    $app = complianceApp(['fancy-compliance.data_rights.reauth.required' => false, ...$config]);
    FancyCompliance\Facades\DataRights::subjects(fn (Request $r): ?FancyCompliance\DataRights\DataSubject => $r->user() === null
        ? null
        : FancyCompliance\DataRights\DataSubject::of('user', $r->user()->getAuthIdentifier()));

    return $app;
}

/** Ledger rows for $user: a decision, then a withdrawal. */
function seedConsents(User $user): void
{
    makeRequest('POST', '/', [], $user);
    consent()->record(['analytics'], 'banner');
    makeRequest('POST', '/', [], $user);
    consent()->withdraw(['analytics'], 'preferences');
}

/** @return array{status: int, headers: Symfony\Component\HttpFoundation\ResponseHeaderBag, content: string} */
function rawHttp(string $method, string $uri, ?User $user = null): array
{
    $request = makeRequest($method, $uri, [], $user);
    $response = app('router')->dispatch($request);
    $content = $response instanceof Symfony\Component\HttpFoundation\StreamedResponse ? (function () use ($response): string {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    })() : (string) $response->getContent();

    return ['status' => $response->getStatusCode(), 'headers' => $response->headers, 'content' => $content];
}

/** Every file under the test disk, relative paths. @return list<string> */
function diskFiles(): array
{
    $root = FancyCompliance\Tests\Support\TestApp::storagePath();
    if (! is_dir($root)) {
        return [];
    }
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile()) {
            $files[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
        }
    }
    sort($files);

    return $files;
}

/**
 * A console command, run the way artisan would.
 *
 * @param  class-string<Command>  $class
 * @return array{0: int, 1: string} exit code and output
 */
function runCommand(string $class, array $input = []): array
{
    $command = app($class);
    $command->setLaravel(app());
    $output = new BufferedOutput;
    $code = $command->run(new ArrayInput($input), $output);

    return [$code, $output->fetch()];
}

const ERASURE_KEY = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

function postErasure(User $user, array $body = []): array
{
    return http('POST', '/fancy-compliance/erasure', $body, [], $user);
}

/** @return array{0: int, 1: string} */
function runErasureDue(array $input = []): array
{
    return runCommand(ErasureDueCommand::class, $input);
}

function pseudonymOf(User $user): string
{
    return hash_hmac('sha256', 'user'."\x1F".$user->id, ERASURE_KEY);
}

/** A host table of its own, with a registrant that deletes, anonymises and retains. */
function hostNotes(): void
{
    Schema::create('notes', function (Blueprint $table): void {
        $table->id();
        $table->string('owner')->nullable();
        $table->string('kind');
    });
    DataRights::register(registrant('app.notes', erase: function (SubjectKeys $keys, ErasurePlan $plan): void {
        $owner = (string) $keys->get('user');
        $plan->delete('notes', DB::table('notes')->where('owner', $owner)->where('kind', 'private')->delete());
        $plan->anonymise('notes', DB::table('notes')->where('owner', $owner)->where('kind', 'public')->update(['owner' => null]));
        $plan->retain('notes', DB::table('notes')->where('owner', $owner)->where('kind', 'invoice')->count(), 'Invoices are kept for tax law.');
    }, holds: 3));
}

function seedNotes(User $user): void
{
    foreach (['private', 'public', 'invoice'] as $kind) {
        DB::table('notes')->insert(['owner' => (string) $user->id, 'kind' => $kind]);
    }
}

function postExport(User $user, array $body = []): array
{
    return http('POST', '/fancy-compliance/exports', $body, [], $user);
}

/** The download URL of a ready export view, as a path with its query. */
function downloadPath(array $view): string
{
    expect($view['download'])->toBeArray();

    return $view['download']['url'];
}

/** What reaches the host's error reporter from now on. @return ArrayObject<int, Throwable> */
function reportedErrors(): ArrayObject
{
    $reported = new ArrayObject;
    app()->instance(ExceptionHandler::class, new class($reported) implements ExceptionHandler
    {
        public function __construct(private ArrayObject $reported) {}

        public function report(Throwable $e): void
        {
            $this->reported->append($e);
        }

        public function shouldReport(Throwable $e): bool
        {
            return true;
        }

        public function render($request, Throwable $e): never
        {
            throw $e;
        }

        public function renderForConsole($output, Throwable $e): void {}
    });

    return $reported;
}

/** The SQLSTATE of a query on a table that does not exist. */
function noTableState(): string
{
    return ['pgsql' => '42P01', 'mysql' => '42S02'][TestApp::driver()] ?? 'HY000';
}

/** The recorded failure of each registrant. @return array<string, string> */
function auditErrors(): array
{
    return DB::table('fancy_compliance_erasures')->where('event', 'registrant_failed')->pluck('error', 'registrant')->all();
}

function rekeyedRows(): int
{
    return DB::table('fancy_compliance_consents')->where('subject_type', 'erased')->count();
}

/** A new export, downloaded and read. @return array<string, mixed> */
function exportOf(User $user): array
{
    return json_decode(rawHttp('GET', downloadPath(postExport($user)['body']['export']), $user)['content'], true, flags: JSON_THROW_ON_ERROR);
}

/** Members on `web` and `portal`, staff on `admin` with a table of their own. */
function twoKindsOfUser(): array
{
    return [
        'auth.defaults.guard' => 'web',
        'auth.guards' => ['web' => ['provider' => 'users'], 'portal' => ['provider' => 'users'], 'admin' => ['provider' => 'staff']],
        'auth.providers' => ['users' => ['model' => User::class], 'staff' => ['model' => User::class]],
    ];
}

/** Extends the member model but has its own table, so its ids are other people. */
function staffMember(int $id): User
{
    $staff = new class extends User
    {
        protected $table = 'staff';
    };
    $staff->id = $id;

    return $staff;
}
