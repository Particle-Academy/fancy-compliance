<?php

declare(strict_types=1);

use FancyCompliance\Tests\Support\TestApp;

/*
 * On a server the suite drops every table, so it must refuse any database but
 * the one CI makes for it. Nothing here connects to anything.
 */

/** @param array<string, string> $settings */
function withTestDatabase(array $settings, Closure $do): void
{
    $names = ['COMPLIANCE_TEST_DRIVER', 'COMPLIANCE_TEST_DATABASE'];
    $before = array_map(getenv(...), array_combine($names, $names));
    try {
        foreach ($names as $name) {
            putenv(isset($settings[$name]) ? "{$name}={$settings[$name]}" : $name);
        }
        $do();
    } finally {
        foreach ($before as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
}

it('refuses to boot on any database but the one CI makes', function (string $driver, ?string $database): void {
    withTestDatabase(['COMPLIANCE_TEST_DRIVER' => $driver] + ($database === null ? [] : ['COMPLIANCE_TEST_DATABASE' => $database]), function (): void {
        expect(fn () => TestApp::boot())->toThrow(RuntimeException::class, 'drop every table');
    });
})->with(['pgsql', 'mysql'])->with([
    'none' => [null],
    'an app\'s' => ['app'],
    'the server\'s own' => ['postgres'],
    'one that begins the same' => ['fancy_compliance_test_ci_2'],
    'one that ends the same' => ['my_fancy_compliance_test_ci'],
    'another case' => ['FANCY_COMPLIANCE_TEST_CI'],
    'a line break after it' => ["fancy_compliance_test_ci\n"],
]);

it('refuses a driver it does not know, and is on SQLite in memory when nothing is set', function (): void {
    withTestDatabase(['COMPLIANCE_TEST_DRIVER' => 'sqlsrv', 'COMPLIANCE_TEST_DATABASE' => TestApp::DATABASE], function (): void {
        expect(fn () => TestApp::boot())->toThrow(RuntimeException::class, 'sqlite, pgsql or mysql');
    });
    withTestDatabase([], function (): void {
        expect(TestApp::connection())->toMatchArray(['driver' => 'sqlite', 'database' => ':memory:']);
    });
});
