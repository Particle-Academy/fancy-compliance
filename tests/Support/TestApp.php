<?php

declare(strict_types=1);

namespace FancyCompliance\Tests\Support;

use FancyCompliance\ComplianceServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Cookie\CookieServiceProvider;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\EncryptionServiceProvider;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Routing\RoutingServiceProvider;
use Illuminate\Session\SessionServiceProvider;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\View\ViewServiceProvider;
use Monolog\Handler\NullHandler;
use RuntimeException;

/**
 * A hand-built Laravel 13 kernel: the framework this package integrates with,
 * booted directly, with no orchestra/testbench (the estate's approach, as in
 * change-council and agent-flo).
 *
 * In-memory SQLite and the array session, so every test is hermetic. CI also
 * runs the suite on PostgreSQL and MySQL (COMPLIANCE_TEST_*): there each boot
 * DROPS EVERY TABLE, so it takes one database name only, the one CI makes. The `web`
 * middleware group starts EMPTY here; the CSRF test fills it with the real
 * StartSession + ValidateCsrfToken pair, because that is the group a host's
 * routes sit in and the package must not bypass it.
 */
final class TestApp
{
    /** The only database on a server these tests run on. Not a pattern: nobody's own database can match it by chance. */
    public const DATABASE = 'fancy_compliance_test_ci';

    private static ?Application $current = null;

    /**
     * @param  array<string, mixed>  $config  dotted keys merged over the defaults
     * @param  array<string, list<string>>|null  $kernelGroups  when given, a real HTTP kernel
     *                                                          owns the middleware groups, as in a Laravel 11+ app
     * @param  bool  $attach  join a database and disk another process made, instead of making fresh ones
     * @param  list<\Illuminate\Support\ServiceProvider>  $providers  the host's own, registered after this package's
     */
    public static function boot(array $config = [], string $env = 'testing', ?array $kernelGroups = null, bool $attach = false, array $providers = []): Application
    {
        $connection = self::connection();
        self::close();
        $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fancy-compliance-tests';
        foreach (['/config', '/views', '/compiled', '/lang'] as $dir) {
            if (! is_dir($base.$dir)) {
                mkdir($base.$dir, 0777, true);
            }
        }
        // A fresh private disk per boot, so no export file leaks between tests.
        $storage = self::storagePath();
        if (! $attach) {
            self::wipe($storage);
            mkdir($storage, 0777, true);
        }
        $app = self::$current = new Application($base);
        $app->useConfigPath($base.'/config');
        $app->useLangPath($base.'/lang');
        $app['env'] = $env;
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $repository = new Repository([
            'app' => ['key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'cipher' => 'AES-256-CBC', 'env' => $env, 'debug' => false, 'locale' => 'en', 'fallback_locale' => 'en'],
            'database' => ['default' => self::driver(), 'connections' => [self::driver() => $connection]],
            'session' => ['driver' => 'array', 'lifetime' => 120, 'expire_on_close' => false, 'encrypt' => false, 'cookie' => 'test_session', 'path' => '/', 'domain' => null, 'secure' => false, 'http_only' => true, 'same_site' => 'lax', 'lottery' => [0, 100]],
            'view' => ['paths' => [$base.'/views'], 'compiled' => $base.'/compiled'],
            'filesystems' => ['default' => 'local', 'disks' => ['local' => ['driver' => 'local', 'root' => $storage, 'throw' => false]]],
            'logging' => ['default' => 'null', 'channels' => ['null' => ['driver' => 'monolog', 'handler' => NullHandler::class]]],
        ]);
        foreach ($config as $key => $value) {
            $repository->set($key, $value);
        }
        $app->instance('config', $repository);

        foreach ([EventServiceProvider::class, FilesystemServiceProvider::class, DatabaseServiceProvider::class,
            EncryptionServiceProvider::class, CookieServiceProvider::class, SessionServiceProvider::class,
            TranslationServiceProvider::class, ViewServiceProvider::class, RoutingServiceProvider::class] as $provider) {
            $app->register($provider);
        }
        $app['router']->middlewareGroup('web', []);
        if ($kernelGroups !== null) {
            // Resolved before the providers boot, as public/index.php does; it
            // syncs its own groups onto the router, replacing the router's.
            $app->singleton(HttpKernelContract::class, HttpKernel::class);
            $app->make(HttpKernelContract::class)->setMiddlewareGroups($kernelGroups);
        }
        $app->register(ComplianceServiceProvider::class);
        // The package config is merged now (shallowly, under the host's keys), so
        // nested test settings go in after it: an erasure key, then the test's own
        // overrides again, which may set that key back to null.
        $repository->set('fancy-compliance.data_rights.erasure.key', 'base64:'.base64_encode(str_repeat('e', 32)));
        foreach ($config as $key => $value) {
            $repository->set($key, $value);
        }
        foreach ($providers as $provider) {
            $app->register($provider);
        }

        if (self::driver() !== 'sqlite') {
            // A wait nothing ends fails the test instead of the job.
            $app['db']->statement(self::driver() === 'mysql' ? 'set session innodb_lock_wait_timeout = 10' : "set lock_timeout = '10s'");
        }
        if (! $attach) {
            if (self::driver() !== 'sqlite') {
                Schema::dropAllTables();
            }
            self::migrate(dirname(__DIR__, 2).'/database/migrations');
            Schema::create('users', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
            });
        }
        $app->boot();

        return $app;
    }

    /** Closes the last app's connections: a server allows only so many, and an open transaction would keep its locks. */
    public static function close(): void
    {
        if (self::$current?->resolved('db')) {
            foreach (self::$current['db']->getConnections() as $connection) {
                $connection->disconnect();
            }
        }
        self::$current = null;
    }

    public static function driver(): string
    {
        return getenv('COMPLIANCE_TEST_DRIVER') ?: 'sqlite';
    }

    /** @return array<string, mixed> */
    public static function connection(): array
    {
        $driver = self::driver();
        if ($driver === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        }
        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException('COMPLIANCE_TEST_DRIVER is sqlite, pgsql or mysql.');
        }
        if (getenv('COMPLIANCE_TEST_DATABASE') !== self::DATABASE) {
            throw new RuntimeException('These tests drop every table. On a server they run only on a database named '.self::DATABASE.', made for them.');
        }

        return [
            'driver' => $driver,
            'host' => getenv('COMPLIANCE_TEST_HOST') ?: '127.0.0.1',
            'port' => getenv('COMPLIANCE_TEST_PORT') ?: ['pgsql' => 5432, 'mysql' => 3306][$driver],
            'database' => self::DATABASE,
            'username' => getenv('COMPLIANCE_TEST_USERNAME'),
            'password' => getenv('COMPLIANCE_TEST_PASSWORD'),
            'prefix' => '',
        ] + ($driver === 'pgsql'
            ? ['charset' => 'utf8', 'search_path' => 'public', 'sslmode' => 'prefer']
            : ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true]);
    }

    public static function storagePath(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'fancy-compliance-tests'.DIRECTORY_SEPARATOR.'storage';
    }

    private static function wipe(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private static function migrate(string $directory): void
    {
        $files = glob($directory.'/*.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            $migration = require $file;
            $migration->up();
        }
    }
}
