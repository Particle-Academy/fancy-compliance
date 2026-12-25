<?php

declare(strict_types=1);

use FancyCompliance\ComplianceServiceProvider;
use FancyCompliance\Tests\Support\TestApp;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\MigrationServiceProvider;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

/*
 * Installing and upgrading, through Laravel's own migrator: a new app, an app
 * that published the migrations under 0.1, and a real 0.1.2 database.
 */

const CONSENTS_MIGRATION = '2026_11_05_000000_create_fancy_compliance_consents_table';
const RIGHTS_MIGRATION = '2026_11_15_000000_create_fancy_compliance_data_rights_tables';

/** An app with an empty database and Laravel's migrator, as `php artisan migrate` has it. */
function migratingApp(?string $published = null): Migrator
{
    $dir = sys_get_temp_dir().'/fancy-compliance-tests/database/migrations';
    is_dir($dir) || mkdir($dir, 0777, true);
    array_map('unlink', glob($dir.'/*.php') ?: []);
    if ($published !== null) {
        // What 0.1's publish tag did: the same file under a new date (or, with that setting off, the same name).
        copy(dirname(__DIR__, 2).'/database/migrations/'.CONSENTS_MIGRATION.'.php', $dir.'/'.$published.'.php');
    }
    rightsApp(['database.migrations' => ['table' => 'migrations', 'update_date_on_publish' => true]]);
    Schema::dropAllTables();
    app()->register(MigrationServiceProvider::class);

    return app('migrator');
}

/** `php artisan migrate`. @return list<string> the migrations that ran, by name */
function migrate(Migrator $migrator): array
{
    if (! $migrator->repositoryExists()) {
        $migrator->getRepository()->createRepository();
    }
    $ran = $migrator->run([...$migrator->paths(), database_path('migrations')]);

    return array_map(fn (string $file): string => basename($file, '.php'), array_values($ran));
}

/**
 * The database release 0.1.2 left: its dump on SQLite. The other two get the
 * same rows in tables made by 0.1.2's own migration, which has not changed since.
 */
function loadRelease012(Migrator $migrator): void
{
    $dump = (string) file_get_contents(dirname(__DIR__).'/Fixtures/database-0.1.2.sql');
    if (TestApp::driver() === 'sqlite') {
        DB::unprepared($dump);

        return;
    }
    (require dirname(__DIR__, 2).'/database/migrations/'.CONSENTS_MIGRATION.'.php')->up();
    $migrator->getRepository()->createRepository();
    Schema::create('users', function ($table): void {
        $table->id();
        $table->string('name');
    });
    foreach (preg_grep('/^insert into /', explode("\n", $dump)) as $insert) {
        DB::unprepared($insert);
    }
    if (TestApp::driver() === 'pgsql') {
        // The rows name their ids; the release itself would have drawn them from the sequence.
        foreach (['users', 'migrations', 'fancy_compliance_consents'] as $table) {
            DB::select("select setval(pg_get_serial_sequence('{$table}', 'id'), (select max(id) from {$table}))");
        }
    }
}

afterEach(function (): void {
    array_map('unlink', glob(sys_get_temp_dir().'/fancy-compliance-tests/database/migrations/*.php') ?: []);
});

it('migrates a new app', function (): void {
    expect(migrate(migratingApp()))->toBe([CONSENTS_MIGRATION, RIGHTS_MIGRATION])
        ->and(Schema::hasTable('fancy_compliance_erasure_requests'))->toBeTrue();
});

it('migrates an app that published the consent migration, using its copy', function (string $copy): void {
    $ran = migrate(migratingApp($copy));

    expect($ran)->toHaveCount(2)
        ->and($ran)->toContain($copy, RIGHTS_MIGRATION)
        ->and(Schema::hasTable('fancy_compliance_consents'))->toBeTrue()
        ->and(Schema::hasTable('fancy_compliance_exports'))->toBeTrue();
})->with([
    'under a new date' => ['2026_12_25_101010_create_fancy_compliance_consents_table'],
    'under its own name' => [CONSENTS_MIGRATION],
]);

it('publishes no migrations: they run from the package', function (): void {
    complianceApp();

    expect(ServiceProvider::pathsToPublish(ComplianceServiceProvider::class, 'fancy-compliance-migrations'))->toBe([]);
});

it('upgrades a real 0.1.2 database and keeps every row', function (?string $published): void {
    $migrator = migratingApp($published);
    loadRelease012($migrator);
    $before = ledgerRows();
    expect($before)->toHaveCount(4);

    expect(migrate($migrator))->toBe([RIGHTS_MIGRATION])
        ->and(ledgerRows())->toEqual($before);

    // And the new features work on the old rows.
    Carbon::setTestNow('2026-12-26 12:00:00');
    $ada = FancyCompliance\Tests\Support\User::query()->find(1);
    $history = http('GET', '/fancy-compliance/history', null, [], $ada)['body']['entries'];
    $export = json_decode(rawHttp('GET', downloadPath(postExport($ada)['body']['export']), $ada)['content'], true);
    config(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $erasure = postErasure($ada)['body']['erasure'];

    expect(array_column($history, 'action'))->toBe(['withdrawal', 'link'])
        ->and($export['sections']['fancy-compliance.consents']['consents'])->toHaveCount(3) // hers, and the guest decision she was linked from
        ->and($erasure['status'])->toBe('executed')
        ->and(DB::table('fancy_compliance_consents')->where('subject_type', 'erased')->count())->toBe(3)
        ->and(DB::table('fancy_compliance_consents')->orderBy('id')->pluck('created_at')->all())->toBe(array_column($before, 'created_at'))
        ->and(DB::table('fancy_compliance_consents')->where('subject_id', '2')->count())->toBe(1);
})->with(['as installed' => [null], 'with a published copy of the same name' => [CONSENTS_MIGRATION]]);

it('deletes the export files when the tables that list them are rolled back', function (): void {
    $migrator = migratingApp();
    migrate($migrator);
    Schema::create('users', function ($table): void {
        $table->id();
        $table->string('name');
    });
    postExport(makeUser());
    expect(diskFiles())->toHaveCount(1);

    $migrator->rollback($migrator->paths());

    expect(diskFiles())->toBe([])
        ->and(Schema::hasTable('fancy_compliance_exports'))->toBeFalse();
});

it('gives no data-rights time column a self-updating default on an old MySQL or MariaDB', function (): void {
    complianceApp();
    $connection = new class(fn () => throw new RuntimeException('no database here'), 'd', '', ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'name' => 'old', 'driver' => 'mysql']) extends MySqlConnection {};
    $connection->useDefaultSchemaGrammar();
    app('db')->extend('old', fn (): Connection => $connection);
    config(['database.connections.old' => ['driver' => 'mysql'], 'database.default' => 'old']);
    Facade::clearResolvedInstances();
    $migration = require dirname(__DIR__, 2).'/database/migrations/'.RIGHTS_MIGRATION.'.php';

    $sql = implode("\n", array_column($connection->pretend(fn () => $migration->up()), 'query'));

    expect($sql)->toContain('`requested_at` datetime not null')
        // Encrypted keys grow: TEXT stops at 64 KB, and MySQL outside strict mode cuts what does not fit.
        ->and(substr_count($sql, '`subject` mediumtext null'))->toBe(2)
        ->and($sql)->not->toMatch('/` timestamp/');
});
