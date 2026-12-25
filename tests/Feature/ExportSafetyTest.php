<?php

declare(strict_types=1);

use FancyCompliance\Console\PruneCommand;
use FancyCompliance\Console\RetentionCommand;
use FancyCompliance\DataRights\DataSubject;
use FancyCompliance\DataRights\ErasurePlan;
use FancyCompliance\DataRights\ExportService;
use FancyCompliance\DataRights\ExportWriter;
use FancyCompliance\DataRights\SubjectKeys;
use FancyCompliance\Facades\DataRights;
use FancyCompliance\Jobs\BuildExport;
use FancyCompliance\Tests\Support\NullBus;
use FancyCompliance\Tests\Support\TestApp;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * What can go wrong between asking for an export and its file being gone: an
 * erasure, a build that dies, and a disk that says false instead of throwing.
 */

/** The export disk, able to refuse a write or a delete the way Laravel's disks do: by returning false. */
function flakyDisk(): object
{
    $local = app('filesystem')->disk('local');
    $disk = new class($local->getDriver(), $local->getAdapter(), ['throw' => false]) extends FilesystemAdapter
    {
        public bool $writes = true;

        public bool $deletes = true;

        public function put($path, $contents, $options = [])
        {
            return $this->writes ? parent::put($path, $contents, $options) : false;
        }

        public function delete($paths)
        {
            return $this->deletes ? parent::delete($paths) : false;
        }
    };
    app('filesystem')->set('local', $disk);

    return $disk;
}

function exportOf(FancyCompliance\Tests\Support\User $user): array
{
    return json_decode(rawHttp('GET', downloadPath(postExport($user)['body']['export']), $user)['content'], true, flags: JSON_THROW_ON_ERROR);
}

// Erasures.

it('refuses an export while the person is being erased, and while that is unfinished', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    hostNotes();
    $ada = makeUser();
    $during = null;
    DataRights::register(registrant('app.slow', erase: function () use (&$during, $ada): void {
        $during = postExport($ada);
        throw new RuntimeException('not finished');
    }));

    postErasure($ada);
    $after = postExport($ada);

    expect($during['status'])->toBe(409)
        ->and($during['body'])->toBe(['error' => 'erasure_in_progress'])
        ->and($after['status'])->toBe(409)
        ->and(diskFiles())->toBe([])
        ->and(DB::table('fancy_compliance_exports')->count())->toBe(0);
});

it('still makes an export while an erasure only waits out its grace period', function (): void {
    rightsApp();
    $ada = makeUser();
    postErasure($ada);

    expect(postExport($ada)['body']['export']['status'])->toBe('ready');
});

it('drops an export that was queued before the erasure started', function (): void {
    rightsApp(['fancy-compliance.data_rights.exports.queue.enabled' => true, 'fancy-compliance.data_rights.erasure.grace_days' => 0]);
    app()->instance(Dispatcher::class, $bus = new NullBus);
    $ada = makeUser();
    postExport($ada);
    $built = false;
    // The queue reaches the job while another registrant is still erasing.
    DataRights::register(registrant('app.slow', erase: function () use ($bus, &$built): void {
        $bus->jobs[0]->handle(app(ExportService::class));
        $built = true;
        throw new RuntimeException('not finished');
    }));

    postErasure($ada);

    expect($built)->toBeTrue()
        ->and(diskFiles())->toBe([])
        ->and(DB::table('fancy_compliance_exports')->count())->toBe(0);
});

// A build that dies.

it('counts an export pending past the limit as failed, so the person can ask again', function (): void {
    rightsApp(['fancy-compliance.data_rights.exports.queue.enabled' => true, 'fancy-compliance.data_rights.exports.pending_minutes' => 30]);
    app()->instance(Dispatcher::class, new NullBus);
    $ada = makeUser();
    $id = postExport($ada)['body']['export']['id'];

    Carbon::setTestNow('2026-11-05 12:29:59');
    expect(postExport($ada)['status'])->toBe(409);

    Carbon::setTestNow('2026-11-05 12:30:00');
    $again = postExport($ada);
    $old = http('GET', '/fancy-compliance/exports/'.$id, null, [], $ada)['body']['export'];

    expect($again['status'])->toBe(202)
        ->and($old['status'])->toBe('failed')
        ->and($old['error'])->toBe('timed_out')
        ->and($old['expiresAt'])->toBeNull()
        ->and(DB::table('fancy_compliance_exports')->where('id', $id)->value('subject'))->toBeNull();

    // A job that turns up late builds nothing.
    (new BuildExport($id))->handle(app(ExportService::class));
    expect(diskFiles())->toBe([]);
});

it('removes the file a build left when it timed out as it finished', function (): void {
    rightsApp();
    $ada = makeUser();
    DataRights::register(registrant('app.slow', export: function (): void {
        Carbon::setTestNow('2026-11-05 13:00:01');
        app(ExportService::class)->expireFiles(false);
    }));

    $view = postExport($ada)['body']['export'];

    expect($view['status'])->toBe('failed')
        ->and($view['error'])->toBe('timed_out')
        ->and(diskFiles())->toBe([]);
});

it('builds an export once when the queue delivers the job twice', function (): void {
    rightsApp(['fancy-compliance.data_rights.exports.queue.enabled' => true]);
    app()->instance(Dispatcher::class, $bus = new NullBus);
    $ada = makeUser();
    $built = 0;
    DataRights::register(registrant('app.count', export: function () use (&$built, $bus): void {
        if (++$built === 1) {
            $bus->jobs[0]->handle(app(ExportService::class));
        }
    }));
    postExport($ada);

    $bus->jobs[0]->handle(app(ExportService::class));

    expect($built)->toBe(1)
        ->and(rawHttp('GET', http('GET', '/fancy-compliance/exports', null, [], $ada)['body']['exports'][0]['download']['url'], $ada)['status'])->toBe(200);
});

// The disk.

it('fails an export whose file could not be written', function (): void {
    rightsApp();
    flakyDisk()->writes = false;

    $view = postExport(makeUser())['body']['export'];

    expect($view['status'])->toBe('failed')
        ->and($view['error'])->toBe('build_failed')
        ->and($view['download'])->toBeNull();
});

it('does not call an erasure done while an export file is still on the disk', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $disk = flakyDisk();
    $ada = makeUser();
    postExport($ada);
    $disk->deletes = false;

    $view = postErasure($ada)['body']['erasure'];

    expect($view['status'])->toBe('partially_executed')
        ->and(DB::table('fancy_compliance_exports')->count())->toBe(1);

    $disk->deletes = true;
    runErasureDue(['--retry' => true]);
    expect(diskFiles())->toBe([])
        ->and(DB::table('fancy_compliance_exports')->count())->toBe(0)
        ->and(DB::table('fancy_compliance_erasure_requests')->value('status'))->toBe('executed');
});

it('keeps trying to delete an expired file, and fails the run until it is gone', function (): void {
    rightsApp();
    $disk = flakyDisk();
    $ada = makeUser();
    $url = downloadPath(postExport($ada)['body']['export']);
    $disk->deletes = false;
    Carbon::setTestNow('2027-01-01 00:00:00'); // past the file's life and the record's

    expect(rawHttp('GET', $url, $ada)['status'])->toBe(410)
        ->and(runCommand(RetentionCommand::class)[0])->toBe(1)
        ->and(runErasureDue()[0])->toBe(1)
        ->and(diskFiles())->toHaveCount(1)
        ->and(DB::table('fancy_compliance_exports')->value('path'))->not->toBeNull();

    $disk->deletes = true;
    expect(runCommand(RetentionCommand::class)[0])->toBe(0)
        ->and(diskFiles())->toBe([])
        ->and(DB::table('fancy_compliance_exports')->count())->toBe(0);
});

it('answers 410 when the file is missing or was tampered with, not a server error', function (Closure $damage): void {
    rightsApp();
    $ada = makeUser();
    $view = postExport($ada)['body']['export'];
    $damage(TestApp::storagePath().'/'.diskFiles()[0]);

    $answer = rawHttp('GET', downloadPath($view), $ada);

    expect($answer['status'])->toBe(410)
        ->and(json_decode($answer['content'], true))->toBe(['error' => 'expired'])
        ->and(http('GET', '/fancy-compliance/exports/'.$view['id'], null, [], $ada)['body']['export']['status'])->toBe('expired')
        ->and(diskFiles())->toBe([]);
})->with([
    'missing' => [fn (string $file) => unlink($file)],
    'changed' => [fn (string $file) => file_put_contents($file, 'x'.file_get_contents($file))],
    'emptied' => [fn (string $file) => file_put_contents($file, '')],
]);

it('notices a file that was cut short or put together from another', function (): void {
    rightsApp();
    $ada = makeUser();
    DataRights::register(registrant('app.big', export: fn (SubjectKeys $k, ExportWriter $w) => $w->json('blob', random_bytes(1) === '' ? '' : str_repeat('x', 600_000))));
    $view = postExport($ada)['body']['export'];
    $file = TestApp::storagePath().'/'.diskFiles()[0];
    $lines = file($file);
    expect(count($lines))->toBeGreaterThan(2);
    array_pop($lines); // every remaining chunk is genuine
    file_put_contents($file, implode('', $lines));

    expect(rawHttp('GET', downloadPath($view), $ada)['status'])->toBe(410);
});

it('deletes expired files from erasure-due too, for a host that schedules only that', function (): void {
    rightsApp();
    $ada = makeUser();
    postExport($ada);
    Carbon::setTestNow('2026-11-06 12:00:01');

    runCommand(PruneCommand::class);
    [, $dry] = runErasureDue(['--dry-run' => true]);
    expect(diskFiles())->toHaveCount(1)
        ->and($dry)->toContain('Export files past their time to live: 1');

    [$code] = runErasureDue();
    expect($code)->toBe(0)
        ->and(diskFiles())->toBe([])
        ->and(DB::table('fancy_compliance_exports')->value('status'))->toBe('expired');
});

it('removes the file with the record when old records are pruned', function (): void {
    rightsApp(['fancy-compliance.data_rights.exports.record_days' => 1, 'fancy-compliance.data_rights.exports.ttl_hours' => 24 * 60]);
    postExport(makeUser());
    Carbon::setTestNow('2026-11-07 12:00:00');

    runCommand(RetentionCommand::class);

    expect(DB::table('fancy_compliance_exports')->count())->toBe(0)
        ->and(diskFiles())->toBe([]);
});

// Downloads.

it('does not spend the token or delete the file on a HEAD request', function (): void {
    rightsApp(['fancy-compliance.data_rights.exports.delete_after_download' => true]);
    $ada = makeUser();
    $view = postExport($ada)['body']['export'];

    $head = rawHttp('HEAD', downloadPath($view), $ada);
    $get = rawHttp('GET', downloadPath($view), $ada);

    expect($get['status'])->toBe(200)
        ->and($head['status'])->toBe(200)
        ->and($head['content'])->toBe('')
        ->and($head['headers']->get('Content-Length'))->toBe((string) $view['bytes'])
        ->and(strlen($get['content']))->toBe($view['bytes'])
        ->and(rawHttp('HEAD', downloadPath($view), $ada)['status'])->toBe(410);
});

it('keeps an open download link working when the list is read again', function (): void {
    rightsApp();
    $ada = makeUser();
    $url = downloadPath(postExport($ada)['body']['export']);

    http('GET', '/fancy-compliance/exports', null, [], $ada);

    expect(rawHttp('GET', $url, $ada)['status'])->toBe(200)
        ->and(rawHttp('GET', $url, $ada)['status'])->toBe(404);
});

it('gives staff a download link that works as it is, naming the person', function (): void {
    rightsApp();
    $ada = makeUser('Ada');
    $staff = makeUser('Staff');
    DataRights::authorize(fn (DataSubject $actor, DataSubject $target, string $right): bool => $actor->equals($target) || $actor->id === (string) $staff->id);
    $target = ['subject_type' => 'user', 'subject_id' => (string) $ada->id];
    $view = postExport($staff, $target)['body']['export'];
    $listed = http('GET', '/fancy-compliance/exports?'.http_build_query($target), null, [], $staff)['body']['exports'][0];

    expect(rawHttp('GET', downloadPath($view), $staff)['status'])->toBe(200)
        ->and(downloadPath($listed))->toContain('subject_id='.$ada->id)
        ->and(downloadPath(postExport($ada)['body']['export']))->not->toContain('subject_id');
});

// What is in it, and what is kept about it.

it('exports the guest decisions a login linked, the same rows an erasure takes', function (): void {
    rightsApp();
    $ada = makeUser();
    $guest = http('POST', '/fancy-compliance/consent', ['granted' => ['analytics'], 'source' => 'banner']);
    $token = $guest['cookies'][GUEST_COOKIE]->getValue();
    http('POST', '/fancy-compliance/consent', ['granted' => [], 'source' => 'banner'], [GUEST_COOKIE => $token]);
    makeRequest('POST', '/', [GUEST_COOKIE => $token], $ada);
    consent()->linkGuestToUser(app('request'), $ada);

    $rows = exportOf($ada)['sections']['fancy-compliance.consents']['consents'];

    expect($rows)->toHaveCount(3)
        ->and($rows)->toHaveCount(DataRights::holdings(DataSubject::of('user', $ada->id))['fancy-compliance.consents'])
        ->and(json_encode($rows))->not->toContain(hash('sha256', $token));
});

it('clears the subject once an export is built, or has failed', function (): void {
    rightsApp(['fancy-compliance.data_rights.exports.queue.enabled' => true]);
    app()->instance(Dispatcher::class, $bus = new NullBus);
    $ada = makeUser('Ada');
    $bob = makeUser('Bob');
    postExport($ada);
    $held = (string) DB::table('fancy_compliance_exports')->value('subject');
    expect(json_decode(app('encrypter')->decryptString($held), true)['id'])->toBe((string) $ada->id);
    $bus->jobs[0]->handle(app(ExportService::class));
    DataRights::register(registrant('app.broken', export: fn () => throw new RuntimeException('down')));
    postExport($bob);
    $bus->jobs[1]->handle(app(ExportService::class));

    expect(DB::table('fancy_compliance_exports')->orderBy('created_at')->pluck('status')->sort()->values()->all())->toBe(['failed', 'ready'])
        ->and(DB::table('fancy_compliance_exports')->whereNotNull('subject')->count())->toBe(0);
});

it('hashes the subject with a key: a different app key gives a different hash', function (): void {
    rightsApp();
    $service = app(ExportService::class);
    $subject = DataSubject::of('user', 1);
    $hash = $service->hash($subject);
    config(['app.key' => 'base64:'.base64_encode(str_repeat('q', 32))]);

    expect($service->hash($subject))->not->toBe($hash)
        ->and($hash)->not->toBeIn([hash('sha256', 'user1'), hash('sha256', "user\x1F1")]);
});

it('still finds and erases exports made before the app key was rotated', function (): void {
    rightsApp(['fancy-compliance.data_rights.erasure.grace_days' => 0]);
    $ada = makeUser();
    postExport($ada);
    $old = config('app.key');
    config(['app.key' => 'base64:'.base64_encode(str_repeat('q', 32)), 'app.previous_keys' => [$old]]);

    expect(http('GET', '/fancy-compliance/exports', null, [], $ada)['body']['exports'])->toHaveCount(1);
    postErasure($ada);
    expect(DB::table('fancy_compliance_exports')->count())->toBe(0)
        ->and(diskFiles())->toBe([]);
});

it('lists as many exports as the setting says', function (): void {
    rightsApp(['fancy-compliance.data_rights.exports.list_limit' => 2, 'fancy-compliance.data_rights.exports.per_day' => 5]);
    $ada = makeUser();
    foreach ([1, 2, 3] as $n) {
        postExport($ada);
    }

    expect(http('GET', '/fancy-compliance/exports', null, [], $ada)['body']['exports'])->toHaveCount(2);
});

it('writes a lazy list and a stream, and leaves no temporary file', function (string $format): void {
    rightsApp();
    $left = fn (): int => count(glob(sys_get_temp_dir().'/fan*.tmp') ?: []) + count(glob(sys_get_temp_dir().'/fancy-compliance-export*') ?: []);
    $before = $left();
    DataRights::register(registrant('app.orders', export: function (SubjectKeys $k, ExportWriter $w): void {
        $w->rows('orders', (function (): iterable {
            yield ['id' => 1, 'total' => 9.0];
            yield ['id' => 2, 'total' => 1.5];
        })());
        $w->rows('none', []);
        $w->json('profile', ['name' => 'Ada']);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, '%PDF');
        rewind($stream);
        $w->file('a.pdf', $stream);
        $w->file('empty.txt', '');
        fclose($stream);
    }));
    $ada = makeUser();

    $content = rawHttp('GET', downloadPath(postExport($ada, ['format' => $format])['body']['export']), $ada)['content'];

    if ($format === 'json') {
        $sections = json_decode($content, true, flags: JSON_THROW_ON_ERROR)['sections']['app.orders'];
        $rows = 2;
    } else {
        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $content);
        $zip = new ZipArchive;
        $zip->open($path);
        $sections = [];
        foreach (['orders', 'none', 'profile'] as $name) {
            $sections[$name] = json_decode((string) $zip->getFromName("app.orders/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
        }
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $rows = array_column($manifest['files'], 'rows', 'path')['app.orders/orders.json'];
        expect($zip->getFromName('app.orders/files/a.pdf'))->toBe('%PDF')
            ->and($zip->getFromName('app.orders/files/empty.txt'))->toBe('');
        foreach ($manifest['files'] as $file) {
            expect(hash('sha256', (string) $zip->getFromName($file['path'])))->toBe($file['sha256']);
        }
        $zip->close();
        unlink($path);
    }
    expect($sections)->toBe(['orders' => [['id' => 1, 'total' => 9.0], ['id' => 2, 'total' => 1.5]], 'none' => [], 'profile' => ['name' => 'Ada']])
        ->and($rows)->toBe(2);
    gc_collect_cycles();
    expect($left())->toBe($before);
})->with(['json', 'zip']);
