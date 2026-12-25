<?php

declare(strict_types=1);

namespace FancyCompliance;

use FancyCompliance\Console\ErasureCloseCommand;
use FancyCompliance\Console\ErasureDueCommand;
use FancyCompliance\Console\PruneCommand;
use FancyCompliance\Console\RetentionCommand;
use FancyCompliance\Contracts\ConsentGate;
use FancyCompliance\DataRights\DataRightsManager;
use FancyCompliance\DataRights\ErasureService;
use FancyCompliance\DataRights\ExportService;
use FancyCompliance\DataRights\Registrants\ConsentLedgerRegistrant;
use FancyCompliance\DataRights\Registrants\ExportRecordsRegistrant;
use FancyCompliance\Http\ConsentController;
use FancyCompliance\Http\ErasureController;
use FancyCompliance\Http\ExportController;
use FancyCompliance\Http\HistoryController;
use FancyCompliance\Http\RequireConsent;
use FancyCompliance\Http\ShareInertiaProps;
use FancyCompliance\Retention\ExportRetention;
use FancyCompliance\Retention\LedgerRetention;
use FancyCompliance\Retention\RetentionRegistry;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Inertia\Inertia;

final class ComplianceServiceProvider extends ServiceProvider
{
    /** Read once every provider has booted, because an admin panel or `auth:admin` switches the default while it handles a request. */
    private ?string $defaultGuard = null;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/fancy-compliance.php', 'fancy-compliance');
        $this->app->singleton(ConsentManager::class, fn ($app) => new ConsentManager($app, fn (): string => $this->defaultGuard ?? (string) $app->make('config')->get('auth.defaults.guard', 'web')));
        $this->app->alias(ConsentManager::class, ConsentGate::class);
        // This package's own registrants go first, so they always exist and run first.
        $this->app->singleton(DataRightsManager::class, function ($app): DataRightsManager {
            $rights = new DataRightsManager($app->make(ConsentManager::class), $app);
            $rights->registerFirstParty(new ConsentLedgerRegistrant($app));
            $rights->registerFirstParty(new ExportRecordsRegistrant($app));

            return $rights;
        });
        $this->app->singleton(ExportService::class);
        $this->app->singleton(ErasureService::class);
        // The ledger's own policy is registered first, so it always exists and runs first.
        $this->app->singleton(RetentionRegistry::class, function ($app): RetentionRegistry {
            $registry = new RetentionRegistry;
            LedgerRetention::register($registry, $app);
            $registry->register(new ExportRetention($app));

            return $registry;
        });
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            $this->defaultGuard = (string) $this->app->make('config')->get('auth.defaults.guard', 'web');
        });
        $this->loadMigrations();
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'fancy-compliance');
        $this->publishes([__DIR__.'/../config/fancy-compliance.php' => $this->app->configPath('fancy-compliance.php')], 'fancy-compliance-config');
        $this->publishes([__DIR__.'/../lang' => $this->app->langPath('vendor/fancy-compliance')], 'fancy-compliance-lang');

        $this->commands([PruneCommand::class, RetentionCommand::class, ErasureDueCommand::class, ErasureCloseCommand::class]);

        $config = $this->app->make('config');
        $router = $this->app->make('router');
        $router->aliasMiddleware('consent', RequireConsent::class);

        if ($config->get('fancy-compliance.routes.enabled', true)) {
            $router->group([
                'prefix' => (string) $config->get('fancy-compliance.routes.prefix', 'fancy-compliance'),
                'middleware' => (array) $config->get('fancy-compliance.routes.middleware', ['web']),
            ], function ($router) use ($config): void {
                $router->get('consent', [ConsentController::class, 'show'])->name('fancy-compliance.show');
                $router->post('consent', [ConsentController::class, 'record'])->name('fancy-compliance.record');
                $router->post('consent/withdraw', [ConsentController::class, 'withdraw'])->name('fancy-compliance.withdraw');
                if ($config->get('fancy-compliance.data_rights.history.enabled', true)) {
                    // Answers 404 until the host registers a subject resolver: fail closed.
                    $router->get('history', HistoryController::class)->name('fancy-compliance.history');
                }
                // Like history, both answer 404 until the host registers a subject resolver.
                if ($config->get('fancy-compliance.data_rights.exports.enabled', true) !== false) {
                    $router->get('exports', [ExportController::class, 'index'])->name('fancy-compliance.exports.index');
                    $router->post('exports', [ExportController::class, 'store'])->name('fancy-compliance.exports.store');
                    $router->get('exports/{export}', [ExportController::class, 'show'])->name('fancy-compliance.exports.show');
                    $router->get('exports/{export}/download', [ExportController::class, 'download'])->name('fancy-compliance.exports.download');
                }
                if ($config->get('fancy-compliance.data_rights.erasure.enabled', true) !== false) {
                    $router->get('erasure', [ErasureController::class, 'show'])->name('fancy-compliance.erasure.show');
                    $router->post('erasure', [ErasureController::class, 'store'])->name('fancy-compliance.erasure.store');
                    $router->get('erasure/{erasure}', [ErasureController::class, 'view'])->name('fancy-compliance.erasure.view');
                    $router->post('erasure/{erasure}/cancel', [ErasureController::class, 'cancel'])->name('fancy-compliance.erasure.cancel');
                }
            });
        }

        $this->callAfterResolving('blade.compiler', function (BladeCompiler $blade): void {
            $blade->if('consent', fn (string $category): bool => $this->app->make(ConsentManager::class)->allows($category));
            $blade->directive('fancyComplianceProps', fn (): string => '<?php echo app('.ConsentManager::class.'::class)->propsScript(); ?>');
        });

        // Inertia is optional: share only when the host has it. The boot-time share
        // covers a classic one-request-per-process server on any route; the `web`
        // middleware shares again per request, because Octane and other long-lived
        // servers flush Inertia's shared props between requests.
        if ($config->get('fancy-compliance.inertia.share', true) && class_exists(Inertia::class)) {
            $this->appendToWebGroup($router);
            Inertia::share(
                (string) $config->get('fancy-compliance.inertia.key', 'fancyCompliance'),
                fn (): array => $this->app->make(ConsentManager::class)->props(),
            );
        }

        // Only the guard whose user is the subject. A person on another guard is somebody else,
        // even with the same id.
        $this->app->make('events')->listen(Login::class, function (Login $event): void {
            $consent = $this->app->make(ConsentManager::class);
            if ($consent->linksLogin($event->guard, $event->user)) {
                $consent->linkGuestToUser($this->app->make('request'), $event->user);
            }
        });
    }

    /**
     * The migrations run from the package and are not published: 0.1 did both,
     * and a published copy gets a new date, so `migrate` ran each one twice and
     * failed. A copy a host already has is left in charge of its table: this
     * package's file of the same name is not loaded beside it.
     */
    private function loadMigrations(): void
    {
        $this->callAfterResolving('migrator', function (Migrator $migrator): void {
            foreach (glob(__DIR__.'/../database/migrations/*.php') ?: [] as $file) {
                $name = substr(basename($file), strlen('0000_00_00_000000'));
                if ((glob($this->app->databasePath('migrations').'/*'.$name) ?: []) === []) {
                    $migrator->path($file);
                }
            }
        });
    }

    /**
     * Adds ShareInertiaProps to `web` through the HTTP kernel when it owns the
     * groups (Laravel 11+). The kernel's syncMiddlewareToRouter() rewrites the
     * router's groups from its own, so a push onto the router alone is dropped
     * the next time it syncs (Pest's in-process browser server does). The
     * kernel skips a middleware the group already has, so a host that declares
     * it too gets it once. Without such a kernel, the router is the only list.
     */
    private function appendToWebGroup(Router $router): void
    {
        if ($this->app->bound(HttpKernel::class)) {
            $kernel = $this->app->make(HttpKernel::class);
            if (method_exists($kernel, 'appendMiddlewareToGroup') && method_exists($kernel, 'getMiddlewareGroups')
                && array_key_exists('web', $kernel->getMiddlewareGroups())) {
                $kernel->appendMiddlewareToGroup('web', ShareInertiaProps::class);

                return;
            }
        }

        $router->pushMiddlewareToGroup('web', ShareInertiaProps::class);
    }
}
