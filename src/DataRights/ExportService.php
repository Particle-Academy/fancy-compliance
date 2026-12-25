<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use FancyCompliance\Events\ExportDownloaded;
use FancyCompliance\Events\ExportFailed;
use FancyCompliance\Events\ExportReady;
use FancyCompliance\Events\ExportRequested;
use FancyCompliance\Jobs\BuildExport;
use FancyCompliance\Models\DataExport;
use FancyCompliance\Support\Reporter;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Export requests: limits, building, storage and the single-use download.
 *
 * - The subject is stored as a keyed hash; the subject itself is kept
 *   encrypted only until the export is built.
 * - One pending export per subject, enforced by a unique column. A pending one
 *   older than `exports.pending_minutes` counts as failed.
 * - The file is encrypted with the app key on the host's disk and deleted at
 *   its time to live (or after the first download, when the host says so). A
 *   file that could not be deleted keeps its path, so the next run retries.
 * - A download needs the authenticated subject AND a single-use token. Reading
 *   an export returns the same token until a download spends it.
 * - No export is made while an erasure of the subject runs, and one that was
 *   being built when its record was erased leaves no file.
 */
final class ExportService
{
    public function __construct(
        private readonly Container $app,
        private readonly DataRightsManager $rights,
        private readonly Events $events,
    ) {}

    /** @throws DataRightsRefused */
    public function request(DataSubject $target, string $format): DataExport
    {
        $config = $this->rights->config();
        if (! in_array($format, $config->exportFormats(), true)) {
            throw new DataRightsRefused('invalid_input', 422);
        }
        $this->refuseIfErasing($target);
        $now = Carbon::now();

        $this->refuseIfPending($target);
        $recent = $this->ofSubject($target)->where('created_at', '>', $now->copy()->subDay())->orderBy('created_at')->get();
        if ($recent->count() >= $config->exportsPerDay()) {
            $retry = $recent->first()->created_at->copy()->addDay()->getTimestamp() - $now->getTimestamp();
            throw new DataRightsRefused('rate_limited', 429, ['retryAfter' => max(1, $retry)]);
        }

        $hash = $this->hash($target);
        try {
            // In a transaction of its own, so losing the race does not break one the host has open.
            $export = $this->app->make('db')->connection()->transaction(fn (): DataExport => DataExport::query()->create([
                'id' => Pseudonyms::id(),
                'subject_hash' => $hash,
                'active_key' => $hash,
                'subject' => $this->encrypter()->encryptString(json_encode(['type' => $target->type, 'id' => $target->id], JSON_THROW_ON_ERROR)),
                'format' => $format,
                'status' => DataExport::PENDING,
                'created_at' => $now,
            ]));
        } catch (UniqueConstraintViolationException $e) {
            $this->refuseIfPending($target);
            throw $e;
        }
        $this->events->dispatch(new ExportRequested($target, $export->id, $format));

        if ($config->queueEnabled()) {
            $job = new BuildExport($export->id);
            $job->connection = $config->queueConnection();
            $job->queue = $config->queueName();
            $this->app->make(Bus::class)->dispatch($job);
        } else {
            $this->build($export->id);
        }
        $this->refuseIfErased($export);

        return $export->refresh();
    }

    /** Builds a pending export, once. Anything else is left alone, so a repeated job is harmless. */
    public function build(string $id): void
    {
        $export = DataExport::query()->find($id);
        if ($export === null || $export->status !== DataExport::PENDING || $export->subject === null || $this->failIfStale($export)) {
            return;
        }
        $config = $this->rights->config();
        TemporaryFile::sweep($config->exportPendingMinutes());
        $subject = $this->subjectOf($export);
        if ($this->app->make(ErasureService::class)->running($subject)) {
            // The erasure may already have been past the export records, so this one is removed here.
            $this->deleteRecords(DataExport::query()->where('id', $export->id));
            $this->events->dispatch(new ExportFailed($subject, $export->id, 'erasure_in_progress', null));

            return;
        }
        // The path is on the record before the file exists, so a build that dies leaves nothing unaccounted for.
        $path = $config->exportDirectory().'/'.$export->id.'.'.$export->format.'.enc';
        if ($this->pending($export)->whereNull('path')->update(['path' => $path]) !== 1) {
            return;
        }
        $export->refresh();
        $failedRegistrant = null;

        try {
            $bundle = new ExportBundle($config->exportMaxBytes(), $config->exportMaxFiles());
            $keys = $this->rights->keysFor($subject);
            foreach ($this->rights->registrants() as $registrant) {
                $failedRegistrant = $registrant->key();
                try {
                    $registrant->export($keys, $bundle->writerFor($registrant->key()));
                } catch (ExportLimitExceeded $e) {
                    throw $e;
                } catch (Throwable $e) {
                    Reporter::report($this->app, $e);
                    $this->fail($export, $subject, 'registrant_failed', $registrant->key());

                    return;
                }
            }
            $failedRegistrant = null;
            $plain = $bundle->render($export->format, ['type' => $subject->type, 'id' => $subject->id], (string) self::iso(Carbon::now()));
            $bytes = $plain->bytes();
            $this->store($path, $this->cipher()->encrypt($export->id, $plain));
        } catch (ExportLimitExceeded $e) {
            $this->fail($export, $subject, $e->errorCode, null);

            return;
        } catch (Throwable $e) {
            Reporter::report($this->app, $e);
            $this->fail($export, $subject, 'build_failed', $failedRegistrant);

            return;
        }

        $now = Carbon::now();
        $ready = $this->pending($export)->update([
            'status' => DataExport::READY,
            'subject' => null,
            'active_key' => null,
            'bytes' => $bytes,
            'ready_at' => $now,
            'expires_at' => $now->copy()->addHours($config->exportTtlHours()),
        ]) === 1;
        if (! $ready) {
            // Erased, or timed out, while it was being built.
            if (! $this->deleteFile($path)) {
                throw new RuntimeException('An export file was written after its record was removed, and could not be deleted from the disk.');
            }

            return;
        }
        $this->events->dispatch(new ExportReady($subject, $export->id, $export->format, $bytes));
    }

    /** @return list<DataExport> newest first, at most `exports.list_limit` */
    public function list(DataSubject $target): array
    {
        return $this->ofSubject($target)->orderByDesc('created_at')
            ->limit($this->rights->config()->exportListLimit())->get()->all();
    }

    /** @return array{perDay: int, remainingToday: int} */
    public function limits(DataSubject $target): array
    {
        $perDay = $this->rights->config()->exportsPerDay();
        $used = $this->ofSubject($target)->where('created_at', '>', Carbon::now()->subDay())->count();

        return ['perDay' => $perDay, 'remainingToday' => max(0, $perDay - $used)];
    }

    public function find(DataSubject $target, mixed $id): ?DataExport
    {
        return Pseudonyms::isId($id) ? $this->ofSubject($target)->where('id', $id)->first() : null;
    }

    /**
     * The protocol's ExportView. With `$withDownload`, a ready export carries
     * its download URL. `$named` is the target when the caller is acting for
     * somebody else; the URL then names them, as every other route needs.
     *
     * @return array<string, mixed>
     */
    public function view(DataExport $export, bool $withDownload, ?DataSubject $named = null): array
    {
        $this->settle($export);
        $download = null;
        if ($withDownload && $export->status === DataExport::READY) {
            $prefix = trim((string) $this->app->make('config')->get('fancy-compliance.routes.prefix', 'fancy-compliance'), '/');
            $query = ['token' => $this->token($export)];
            if ($named !== null) {
                $query += ['subject_type' => $named->type, 'subject_id' => $named->id];
            }
            $download = ['url' => '/'.($prefix === '' ? '' : $prefix.'/').'exports/'.$export->id.'/download?'.http_build_query($query)];
        }

        return [
            'id' => $export->id,
            'format' => $export->format,
            'status' => $export->status,
            'requestedAt' => self::iso($export->created_at),
            'readyAt' => self::iso($export->ready_at),
            'expiresAt' => self::iso($export->expires_at),
            'bytes' => $export->bytes,
            'error' => $export->error,
            'download' => $download,
        ];
    }

    /**
     * The file, for an authenticated actor already allowed to export the
     * target. Spends the token, unless `$peek` (a HEAD request), which only
     * answers what a download would.
     *
     * @throws DataRightsRefused
     */
    public function download(DataSubject $actor, DataSubject $target, mixed $id, mixed $token, bool $peek = false): Response
    {
        $export = $this->find($target, $id);
        if ($export === null) {
            throw new DataRightsRefused('not_found', 404);
        }
        $this->settle($export);
        if (in_array($export->status, [DataExport::EXPIRED, DataExport::DOWNLOADED], true)) {
            throw new DataRightsRefused('expired', 410);
        }
        if ($export->status !== DataExport::READY || $export->path === null || ! is_string($token) || ! hash_equals($this->token($export), $token)) {
            throw new DataRightsRefused('not_found', 404);
        }
        $headers = [
            'Content-Type' => $export->format === 'zip' ? 'application/zip' : 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="data-export-'.$export->created_at->utc()->format('Y-m-d').'.'.$export->format.'"',
            'Content-Length' => (string) $export->bytes,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($peek) {
            return new Response('', 200, $headers);
        }

        // The whole file is decrypted and checked before anything is sent, or spent.
        $plain = $this->open($export);
        $deleting = $this->rights->config()->deleteAfterDownload();
        $spent = DataExport::query()->where('id', $export->id)->where('status', DataExport::READY)
            ->where('download_generation', $export->download_generation)
            ->update(['download_generation' => $export->download_generation + 1] + ($deleting ? ['status' => DataExport::DOWNLOADED] : [])) === 1;
        if (! $spent) {
            throw new DataRightsRefused('not_found', 404);
        }
        if ($deleting) {
            $this->dropFile($export);
        }
        $this->events->dispatch(new ExportDownloaded($actor, $export->id));

        return new StreamedResponse(static function () use ($plain): void {
            $in = $plain->reader();
            // In pieces: fpassthru() can hand an output buffer the whole file at once.
            while (($piece = fread($in, 65536)) !== false && $piece !== '') {
                echo $piece;
            }
            fclose($in);
        }, 200, $headers);
    }

    /**
     * Deletes every export record of the subject, files included. Returns the
     * rows deleted. Throws, and deletes no record, while a file is still there.
     */
    public function eraseFor(DataSubject $subject): int
    {
        return $this->deleteRecords($this->ofSubject($subject));
    }

    public function countFor(DataSubject $subject): int
    {
        return $this->ofSubject($subject)->count();
    }

    /**
     * Deletes files past their TTL and what killed builds left in the temp
     * folder, and fails exports that stayed pending too long. Returns how many files went (or would, on a dry run).
     *
     * @throws RuntimeException after trying them all, when a file could not be deleted
     */
    public function expireFiles(bool $dryRun): int
    {
        $due = DataExport::query()->whereNotNull('path')->where('expires_at', '<=', Carbon::now());
        if ($dryRun) {
            return $due->count();
        }
        TemporaryFile::sweep($this->rights->config()->exportPendingMinutes());
        $this->stale()->get()->each($this->failIfStale(...));
        $deleted = 0;
        $stuck = 0;
        foreach ($due->get() as $export) {
            $this->expire($export) ? $deleted++ : $stuck++;
        }
        if ($stuck > 0) {
            throw new RuntimeException("{$stuck} expired export file(s) could not be deleted from the disk. The next run tries them again.");
        }

        return $deleted;
    }

    /** Deletes records (and any file) created before the cutoff. */
    public function pruneRecords(Carbon $before, bool $dryRun): int
    {
        $old = DataExport::query()->where('created_at', '<', $before);

        return $dryRun ? $old->count() : $this->deleteRecords($old);
    }

    /** Deletes every export file, for when the table that lists them is about to go. */
    public function purge(): int
    {
        return $this->deleteRecords(DataExport::query());
    }

    public function hash(DataSubject $subject): string
    {
        return Pseudonyms::exportSubject($subject, $this->app->make('config')->get('app.key'));
    }

    /**
     * The subject's records, also those made under an earlier app key the host
     * still lists in `app.previous_keys`.
     *
     * @return Builder<DataExport>
     */
    private function ofSubject(DataSubject $subject): Builder
    {
        $hashes = [$this->hash($subject)];
        foreach ((array) $this->app->make('config')->get('app.previous_keys', []) as $key) {
            if (is_string($key) && $key !== '') {
                $hashes[] = Pseudonyms::exportSubject($subject, $key);
            }
        }

        return DataExport::query()->whereIn('subject_hash', $hashes);
    }

    /** @return Builder<DataExport> the export's own row, only while it is pending */
    private function pending(DataExport $export): Builder
    {
        return DataExport::query()->where('id', $export->id)->where('status', DataExport::PENDING);
    }

    /** @return Builder<DataExport> */
    private function stale(): Builder
    {
        return DataExport::query()->where('status', DataExport::PENDING)
            ->where('created_at', '<=', Carbon::now()->subMinutes($this->rights->config()->exportPendingMinutes()));
    }

    /** @throws DataRightsRefused */
    private function refuseIfErasing(DataSubject $target): void
    {
        if ($this->app->make(ErasureService::class)->running($target)) {
            throw new DataRightsRefused('erasure_in_progress', 409);
        }
    }

    /** @throws DataRightsRefused */
    private function refuseIfPending(DataSubject $target): void
    {
        foreach ($this->ofSubject($target)->where('status', DataExport::PENDING)->get() as $pending) {
            if (! $this->failIfStale($pending)) {
                throw new DataRightsRefused('export_in_progress', 409, ['export' => $this->view($pending, false)]);
            }
        }
    }

    /** @throws DataRightsRefused when an erasure removed the record while the export was built */
    private function refuseIfErased(DataExport $export): void
    {
        if (! DataExport::query()->where('id', $export->id)->exists()) {
            throw new DataRightsRefused('erasure_in_progress', 409);
        }
    }

    /** Brings a record read from the table up to date with the clock. */
    private function settle(DataExport $export): void
    {
        if ($export->status === DataExport::PENDING) {
            $this->failIfStale($export);
        } elseif ($export->status === DataExport::READY && $export->expires_at !== null && $export->expires_at->lessThanOrEqualTo(Carbon::now())) {
            $this->expire($export);
        }
    }

    /** A build that died (out of memory, a killed worker) never says so: age is the only sign. */
    private function failIfStale(DataExport $export): bool
    {
        if ($export->status !== DataExport::PENDING
            || $export->created_at->greaterThan(Carbon::now()->subMinutes($this->rights->config()->exportPendingMinutes()))) {
            return false;
        }
        try {
            $subject = $this->subjectOf($export);
        } catch (Throwable $e) {
            Reporter::report($this->app, $e);
            $subject = null;
        }
        $this->fail($export, $subject, 'timed_out', null);

        return true;
    }

    private function fail(DataExport $export, ?DataSubject $subject, string $error, ?string $registrant): void
    {
        $failed = $this->pending($export)->update([
            'status' => DataExport::FAILED,
            'error' => $error,
            'failed_registrant' => $registrant,
            'subject' => null,
            'active_key' => null,
        ]) === 1;
        if (! $this->dropFile($export)) {
            // Due at once, so the next expiry run retries it.
            DataExport::query()->where('id', $export->id)->update(['expires_at' => Carbon::now()]);
        }
        $export->forceFill($export->fresh()?->getAttributes() ?? [])->syncOriginal();
        if ($failed && $subject !== null) {
            $this->events->dispatch(new ExportFailed($subject, $export->id, $error, $registrant));
        }
    }

    /** False when the file is still on the disk. */
    private function expire(DataExport $export): bool
    {
        DataExport::query()->where('id', $export->id)->where('status', DataExport::READY)->update(['status' => DataExport::EXPIRED]);
        $dropped = $this->dropFile($export);
        $export->refresh();

        return $dropped;
    }

    /** Deletes the export's file, and forgets its path only once it is gone. */
    private function dropFile(DataExport $export): bool
    {
        if ($export->path === null) {
            return true;
        }
        if (! $this->deleteFile($export->path)) {
            return false;
        }
        DataExport::query()->where('id', $export->id)->update(['path' => null]);

        return true;
    }

    /** @param Builder<DataExport> $query */
    private function deleteRecords(Builder $query): int
    {
        $rows = $query->get();
        $gone = [];
        foreach ($rows as $row) {
            if ($row->path === null || $this->deleteFile($row->path)) {
                $gone[] = $row->id;
            }
        }
        $deleted = 0;
        foreach (array_chunk($gone, 500) as $ids) {
            $deleted += (int) DataExport::query()->whereIn('id', $ids)->delete();
        }
        if (count($gone) < $rows->count()) {
            throw new RuntimeException(($rows->count() - count($gone)).' export file(s) could not be deleted from the disk; their records are kept so it is tried again.');
        }

        return $deleted;
    }

    /** Whether the file is gone. Laravel's disks return false on failure unless `throw` is on. */
    private function deleteFile(string $path): bool
    {
        try {
            $disk = $this->disk();

            return $disk->delete($path) || ! $disk->exists($path);
        } catch (Throwable $e) {
            Reporter::report($this->app, $e);

            return false;
        }
    }

    private function store(string $path, TemporaryFile $file): void
    {
        $in = $file->reader();
        try {
            $stored = $this->disk()->put($path, $in);
        } finally {
            // Some adapters close the stream they are given.
            if (is_resource($in)) {
                fclose($in);
            }
        }
        if ($stored === false) {
            throw new RuntimeException('The export file could not be written to the disk.');
        }
    }

    /** @throws DataRightsRefused 410, and the export is expired, when the file is missing or damaged; 503 when the disk did not give all of it */
    private function open(DataExport $export): TemporaryFile
    {
        $in = null;
        try {
            $in = $this->disk()->readStream((string) $export->path);
            if (! is_resource($in)) {
                throw new RuntimeException('An export file is missing from the disk.');
            }

            return $this->cipher()->decrypt($export->id, $in);
        } catch (Throwable $e) {
            Reporter::report($this->app, $e);
            $damaged = $e instanceof DecryptException || ($e instanceof ExportCutShort && $this->storedBytes((string) $export->path) === $e->read);
            if ($damaged || ! $this->fileExists((string) $export->path)) {
                $this->expire($export);
                throw new DataRightsRefused('expired', 410);
            }
            // The disk is there but not answering: worth trying again, so the export stays ready.
            throw new DataRightsRefused('storage_unavailable', 503);
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }
    }

    /** Null when the disk does not say. */
    private function storedBytes(string $path): ?int
    {
        try {
            return (int) $this->disk()->size($path);
        } catch (Throwable $e) {
            Reporter::report($this->app, $e);

            return null;
        }
    }

    private function fileExists(string $path): bool
    {
        try {
            return $this->disk()->exists($path);
        } catch (Throwable) {
            return true;
        }
    }

    /** The export's current single-use token. Derived, never stored: a download moves the generation on. */
    private function token(DataExport $export): string
    {
        return Pseudonyms::downloadToken($export->id, $export->download_generation, $this->app->make('config')->get('app.key'));
    }

    private function subjectOf(DataExport $export): DataSubject
    {
        $data = json_decode($this->encrypter()->decryptString((string) $export->subject), true, flags: JSON_THROW_ON_ERROR);

        return DataSubject::of((string) $data['type'], (string) $data['id']);
    }

    private function disk(): Filesystem
    {
        return $this->app->make('filesystem')->disk($this->rights->config()->exportDisk());
    }

    private function cipher(): ExportCipher
    {
        return new ExportCipher($this->encrypter());
    }

    private function encrypter(): \Illuminate\Contracts\Encryption\StringEncrypter
    {
        return $this->app->make('encrypter');
    }

    private static function iso(?\DateTimeInterface $at): ?string
    {
        return $at === null ? null : Carbon::instance($at)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
