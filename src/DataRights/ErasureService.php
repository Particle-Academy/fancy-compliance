<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use Closure;
use FancyCompliance\DataRights\Registrants\ExportRecordsRegistrant;
use FancyCompliance\Events\ErasureCancelled;
use FancyCompliance\Events\ErasureClosed;
use FancyCompliance\Events\ErasureExecuted;
use FancyCompliance\Events\ErasureRequested;
use FancyCompliance\Models\ErasureRecord;
use FancyCompliance\Models\ErasureRequest;
use FancyCompliance\Support\Reporter;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Staged deletion: `pending` (the grace period) -> `cancelled`, or
 * `executing` -> `executed` | `partially_executed`. An operator can end one
 * that cannot finish: `closed`, which is not `executed`.
 *
 * - The subject, its keys and the registrants expected to answer are fixed when
 *   the request is made. The first two are held encrypted on the request only
 *   while it may still run, and cleared once it is executed, cancelled or
 *   closed. Each run asks the host again for keys that were missing, and only
 *   for those: a stored value is never replaced, and when one of them differs
 *   now, the id may be somebody else's and nothing is added.
 *   Everywhere else, and in the append-only audit trail, the subject is its
 *   HMAC pseudonym.
 * - One unfinished request per subject, enforced by a unique column. When the
 *   erasure key changed and the person asked again, the older request is held
 *   for good (`superseded_by`): the newer one is what they last decided. The
 *   person finds and cancels their requests under any erasure key, by
 *   `subject_hash`, and a cancel ends every one that is waiting.
 * - Every state change is a conditional update, so of a cancel and an
 *   execution, or of two workers, exactly one wins. A worker holds a claim, and
 *   a claim with no progress for `erasure.stale_minutes` can be taken over.
 * - Each registrant runs in its own transaction, together with its saved result
 *   and its audit row. A failure rolls that one back, is recorded, and leaves
 *   the request `partially_executed`; the others still run. Running the request
 *   again skips the registrants already done, and adds to the audit trail and
 *   dispatches `ErasureExecuted` only when something changed.
 * - An executed, cancelled or closed request never runs again.
 */
final class ErasureService
{
    /** What a request forgets when it is over: who it was for. Its pseudonym stays. */
    private const OVER = ['subject' => null, 'subject_hash' => null, 'superseded_by' => null, 'active_key' => null];

    /**
     * A closed one keeps `subject_hash` until an erasure of the person is executed: they are still here, and
     * must be able to see that it ended, though the erasure key is lost. Not one that was superseded: the newer
     * request is the one to see, and may have erased them already.
     */
    private const CLOSED = ['subject' => null, 'active_key' => null];

    private const UNFINISHED = [ErasureRequest::PENDING, ErasureRequest::EXECUTING, ErasureRequest::PARTIALLY_EXECUTED];

    public function __construct(
        private readonly Container $app,
        private readonly DataRightsManager $rights,
        private readonly Events $events,
    ) {}

    /** @throws DataRightsRefused */
    public function request(DataSubject $target): ErasureRequest
    {
        $config = $this->rights->config();
        $pseudonym = $this->pseudonym($target);
        $grace = $config->graceDays();
        $now = Carbon::now();

        $this->refuseIfActive($target, $pseudonym);
        $recent = ErasureRequest::query()->where('pseudonym', $pseudonym)->where('requested_at', '>', $now->copy()->subDay())->orderBy('requested_at')->get();
        if ($recent->count() >= $config->erasuresPerDay()) {
            $retry = $recent->first()->requested_at->copy()->addDay()->getTimestamp() - $now->getTimestamp();
            throw new DataRightsRefused('rate_limited', 429, ['retryAfter' => max(1, $retry)]);
        }
        [$blocked, $reason] = $this->rights->erasureBlock($target);
        if ($blocked) {
            throw new DataRightsRefused('erasure_blocked', 409, ['reason' => $reason]);
        }
        // Resolved now, because the account these are read from may be gone by the time a retry runs.
        $keys = $this->rights->keysFor($target);

        $hashes = $this->openHashes($target);
        // Unfinished, and not found above: made under an erasure key that is not the one set now. Read first and
        // updated by id: an update that searched the index would lock its gaps on MySQL, and two people asking at
        // once would wait for each other until one failed.
        $older = ErasureRequest::query()->whereIn('subject_hash', $hashes)->whereIn('status', self::UNFINISHED)->whereNull('superseded_by')->get();

        try {
            $request = $this->db()->transaction(function () use ($target, $keys, $pseudonym, $now, $grace, $hashes, $older): ErasureRequest {
                $id = Pseudonyms::id();
                foreach ($older as $one) {
                    if ($this->row($one->id)->whereIn('status', self::UNFINISHED)->whereNull('superseded_by')->update(['superseded_by' => $id]) === 1) {
                        $this->audit($one, 'superseded');
                    }
                }
                $request = ErasureRequest::query()->create([
                    'id' => $id,
                    'pseudonym' => $pseudonym,
                    'active_key' => $pseudonym,
                    'subject' => $this->seal($target, $keys),
                    'subject_hash' => $hashes[0],
                    'registrants' => $this->registeredKeys(),
                    'status' => ErasureRequest::PENDING,
                    'results' => [],
                    'requested_at' => $now,
                    'due_at' => $now->copy()->addDays($grace),
                ]);
                $this->audit($request, 'requested');

                return $request;
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->refuseIfActive($target, $pseudonym);
            throw $e;
        }
        $this->rights->erasureRequested($target, $request->id);
        $this->events->dispatch(new ErasureRequested($target, $request->id, $pseudonym, $request->due_at));

        if ($grace === 0) {
            return $this->execute($request->id) ?? $request;
        }

        return $request;
    }

    /**
     * Cancels this request and every other one of the person's that is waiting,
     * whatever erasure key it was made under: none of them may run later.
     *
     * @throws DataRightsRefused
     */
    public function cancel(DataSubject $target, mixed $id): ErasureRequest
    {
        $request = $this->find($target, $id) ?? throw new DataRightsRefused('not_found', 404);
        $others = ErasureRequest::query()->whereIn('subject_hash', $this->openHashes($target))
            ->where('status', ErasureRequest::PENDING)->where('id', '!=', $request->id)->orderBy('id')->get()->all();
        $cancelled = $this->db()->transaction(function () use ($request, $others): array {
            $done = [];
            foreach ([$request, ...$others] as $one) {
                $won = $this->row($one->id)->where('status', ErasureRequest::PENDING)->update([
                    'status' => ErasureRequest::CANCELLED,
                    'cancelled_at' => Carbon::now(),
                    ...self::OVER,
                ]) === 1;
                if ($won) {
                    $this->audit($one, 'cancelled');
                    $done[] = $one;
                } elseif ($one === $request) {
                    return [];
                }
            }

            return $done;
        });
        $request->refresh();
        if ($cancelled === []) {
            throw new DataRightsRefused('not_cancellable', 409, ['erasure' => $this->view($request)]);
        }
        foreach ($cancelled as $one) {
            $this->events->dispatch(new ErasureCancelled($target, $one->id, $one->pseudonym));
        }

        return $request;
    }

    /**
     * Ends a request that cannot finish: its erasure key or the app key is
     * lost, a registrant is gone for good, or a newer request replaced it.
     * No key is needed. What its registrants already did stays done, and the
     * rest is NOT erased. One that is running now is left alone, and one that
     * is only waiting for its day needs `$force`.
     *
     * @param  string  $reason kept in the audit trail: say why, and do not name the person
     * @param  bool  $force  end a pending request that can still run
     *
     * @throws ErasureNotClosed
     */
    public function close(string $id, string $reason, bool $force = false): ErasureRequest
    {
        $reason = trim($reason);
        $max = $this->rights->config()->reasonMaxLength();
        if ($reason === '' || mb_strlen($reason) > $max) {
            throw new ErasureNotClosed("Give a --reason of 1 to {$max} characters. It is kept in the audit trail, so do not name the person in it.");
        }
        $request = Pseudonyms::isId($id) ? ErasureRequest::query()->find($id) : null;
        if ($request === null) {
            throw new ErasureNotClosed('There is no erasure request with that id.');
        }
        $subject = $this->subjectOf($request);
        if (! $force && $request->status === ErasureRequest::PENDING && $this->canRun($request, $subject)) {
            throw new ErasureNotClosed('This request is pending, due '.self::iso($request->due_at).', and can still run. To end it all the same, add --force.');
        }
        $closed = $this->db()->transaction(function () use ($request, $reason): bool {
            $won = $this->row($request->id)
                ->where(fn (Builder $q) => $q->where('status', ErasureRequest::PENDING)->orWhere(fn (Builder $r) => $this->whereResumable($r)))
                ->update(['status' => ErasureRequest::CLOSED, 'closed_at' => Carbon::now(), 'claim' => null, ...self::CLOSED]) === 1;
            if ($won) {
                $this->row($request->id)->whereNotNull('superseded_by')->update(self::OVER);
                $this->audit($request, 'closed', reason: $reason);
            }

            return $won;
        });
        $request->refresh();
        if (! $closed) {
            throw new ErasureNotClosed($request->status === ErasureRequest::EXECUTING
                ? 'A worker is running this request now. Try again when it has stopped.'
                : "This request is already {$request->status}.");
        }
        $this->events->dispatch(new ErasureClosed($subject, $request->id, $request->pseudonym, $reason, $this->registrantViews($request)));

        return $request;
    }

    public function find(DataSubject $target, mixed $id): ?ErasureRequest
    {
        if (! Pseudonyms::isId($id)) {
            return null;
        }

        return $this->ofPerson($target, static fn (Builder $q) => $q->where('id', $id)->first());
    }

    /**
     * The unfinished request when there is one, otherwise the newest. One that
     * a newer request replaced is shown only when it had started and still
     * keeps the person from asking again.
     */
    public function latest(DataSubject $target): ?ErasureRequest
    {
        $key = $this->rights->config()->erasureKey();
        $started = $key === null ? null : ErasureRequest::query()->where('active_key', Pseudonyms::erasure($target, $key))
            ->whereNotNull('superseded_by')->whereIn('status', [ErasureRequest::EXECUTING, ErasureRequest::PARTIALLY_EXECUTED])->first();

        return $this->ofPerson($target, static fn (Builder $q) => (clone $q)->whereNull('superseded_by')->whereIn('status', self::UNFINISHED)->orderByDesc('requested_at')->first()
            ?? $started
            ?? $q->whereNull('superseded_by')->orderByDesc('requested_at')->first());
    }

    /**
     * Runs a request whose grace period has ended (or any runnable one, with
     * `$force`). Pending-but-not-due, cancelled, executed and closed requests
     * are returned untouched, and so are one the host blocks and one another
     * worker is running. Null for an unknown id.
     *
     * @throws ErasureHeld when the erasure key is missing or has changed since the request was made, or the person made a newer request
     */
    public function execute(string $id, bool $force = false): ?ErasureRequest
    {
        $request = ErasureRequest::query()->find($id);
        if ($request === null || in_array($request->status, [ErasureRequest::CANCELLED, ErasureRequest::EXECUTED, ErasureRequest::CLOSED], true)) {
            return $request;
        }
        if ($request->status === ErasureRequest::PENDING && ! $force && $request->due_at->greaterThan(Carbon::now())) {
            return $request;
        }
        if ($request->subject === null) {
            return $request;
        }
        $this->assertNotSuperseded($request);
        $keys = $this->keysOf($request);
        $subject = $keys->subject() ?? throw new ErasureHeld('The request names no subject.');
        $this->assertSameKey($request, $subject);
        if ($request->status === ErasureRequest::PENDING && $this->rights->erasureBlock($subject)[0]) {
            return $request;
        }

        [$keys, $sealed] = $this->withMissingKeys($keys, $subject);
        $was = $request->status;
        $claim = $this->claim($request, $sealed);
        if ($claim === null) {
            return $request->refresh();
        }
        $before = self::outcome($this->results($request));

        try {
            foreach ($this->runOrder() as $registrant) {
                if (($this->results($request)[$registrant->key()]['status'] ?? null) !== 'done') {
                    $this->runRegistrant($request, $claim, $registrant, $keys);
                }
            }
            $this->failMissing($request, $claim);
            [$status, $changed] = $this->finish($request, $claim, $was, $before, $subject);
        } catch (ClaimLost) {
            return $request->refresh();
        }
        if ($changed) {
            $this->events->dispatch(new ErasureExecuted($subject, $request->id, $request->pseudonym, $status, $this->registrantViews($request)));
        }

        return $request;
    }

    /** @return list<ErasureRequest> pending requests whose grace period has ended */
    public function due(): array
    {
        return ErasureRequest::query()->where('status', ErasureRequest::PENDING)
            ->where('due_at', '<=', Carbon::now())->orderBy('due_at')->get()->all();
    }

    /**
     * @return list<ErasureRequest> requests that stopped part-way: partially executed, or executing with
     *                              no progress for `erasure.stale_minutes`. One that is running now is not here.
     */
    public function unfinished(): array
    {
        return ErasureRequest::query()->where(fn (Builder $q) => $this->whereResumable($q))->orderBy('requested_at')->get()->all();
    }

    /**
     * Registrants the request was made with that are not registered now, and
     * have not finished: data nobody will erase.
     *
     * @return list<string>
     */
    public function missingRegistrants(ErasureRequest $request): array
    {
        $results = $this->results($request);
        $expected = array_diff($request->registrants ?? [], $this->registeredKeys());

        return array_values(array_filter($expected, static fn (string $key): bool => ($results[$key]['status'] ?? null) !== 'done'));
    }

    /** @return array<string, int> */
    public function holdingsFor(ErasureRequest $request): array
    {
        if ($request->subject === null) {
            return [];
        }
        $this->assertNotSuperseded($request);
        $keys = $this->keysOf($request);
        [$keys] = $this->withMissingKeys($keys, $keys->subject());
        $out = [];
        foreach ($this->rights->registrants() as $registrant) {
            $out[$registrant->key()] = $registrant->holds($keys);
        }

        return $out;
    }

    /**
     * Whether an erasure for the subject has started and not finished. While it
     * has, a new export would copy what is being removed.
     */
    public function running(DataSubject $subject): bool
    {
        $key = $this->rights->config()->erasureKey();

        return $key !== null && ErasureRequest::query()->where('active_key', Pseudonyms::erasure($subject, $key))
            ->whereIn('status', [ErasureRequest::EXECUTING, ErasureRequest::PARTIALLY_EXECUTED])->exists();
    }

    /**
     * The protocol's ErasureView. A failure's detail stays in the audit trail.
     *
     * @return array<string, mixed>
     */
    public function view(ErasureRequest $request): array
    {
        return [
            'id' => $request->id,
            'status' => $request->status,
            'requestedAt' => self::iso($request->requested_at),
            'dueAt' => self::iso($request->due_at),
            'cancelledAt' => self::iso($request->cancelled_at),
            'executedAt' => in_array($request->status, [ErasureRequest::EXECUTED, ErasureRequest::PARTIALLY_EXECUTED], true) ? self::iso($request->executed_at) : null,
            'closedAt' => self::iso($request->closed_at),
            'registrants' => $this->registrantViews($request),
        ];
    }

    /** @throws DataRightsRefused when no usable erasure key is set */
    public function pseudonym(DataSubject $subject): string
    {
        $key = $this->rights->config()->erasureKey() ?? throw new DataRightsRefused('erasure_not_configured', 503);

        return Pseudonyms::erasure($subject, $key);
    }

    /**
     * Asks `$find` among the person's requests: by pseudonym, and by the keyed
     * hash that does not depend on the erasure key.
     *
     * @param  Closure(Builder<ErasureRequest>): ?ErasureRequest  $find
     *
     * @throws DataRightsRefused when there is none and, with no erasure key set, that cannot be known
     */
    private function ofPerson(DataSubject $target, Closure $find): ?ErasureRequest
    {
        $key = $this->rights->config()->erasureKey();
        $hashes = $this->openHashes($target);
        $found = $find(ErasureRequest::query()->where(fn (Builder $q) => $q->whereIn('subject_hash', $hashes)
            ->when($key !== null, fn (Builder $r) => $r->orWhere('pseudonym', Pseudonyms::erasure($target, (string) $key)))));
        if ($found === null && $key === null) {
            throw new DataRightsRefused('erasure_not_configured', 503);
        }

        return $found;
    }

    /** @throws DataRightsRefused */
    private function refuseIfActive(DataSubject $target, string $pseudonym): void
    {
        $active = ErasureRequest::query()->where('active_key', $pseudonym)->first();
        if ($active === null) {
            return;
        }
        // An old one whose key came back: the one that counts is the newer.
        $shown = $active->superseded_by === null ? $active : $this->latest($target) ?? $active;
        throw new DataRightsRefused('erasure_pending', 409, ['erasure' => $this->view($shown)]);
    }

    /** Null when it is gone or cannot be decrypted. */
    private function subjectOf(ErasureRequest $request): ?DataSubject
    {
        try {
            return $request->subject === null ? null : $this->keysOf($request)->subject();
        } catch (Throwable) {
            return null;
        }
    }

    private function canRun(ErasureRequest $request, ?DataSubject $subject): bool
    {
        if ($subject === null) {
            return false;
        }
        try {
            $this->assertNotSuperseded($request);
            $this->assertSameKey($request, $subject);

            return true;
        } catch (ErasureHeld) {
            return false;
        }
    }

    /** Their last decision is the newer request, even when they cancelled that one. */
    private function assertNotSuperseded(ErasureRequest $request): void
    {
        if ($request->superseded_by !== null) {
            throw new ErasureHeld("The person made a newer request, {$request->superseded_by}, while this one could not run. Close this one: php artisan fancy-compliance:erasure-close {$request->id} --reason=\"...\"");
        }
    }

    private function assertSameKey(ErasureRequest $request, DataSubject $subject): void
    {
        $key = $this->rights->config()->erasureKey();
        if ($key === null) {
            throw new ErasureHeld('No erasure key is set (FANCY_COMPLIANCE_ERASURE_KEY).');
        }
        if (! hash_equals($request->pseudonym, Pseudonyms::erasure($subject, $key))) {
            throw new ErasureHeld('The erasure key is not the one this request was made with. Restore it (FANCY_COMPLIANCE_ERASURE_KEY).');
        }
    }

    /**
     * Takes the request for this worker, or returns null when a cancel, a newer request or another worker got there first.
     *
     * @param  string|null  $sealed  the subject with keys that were missing, to store with it
     */
    private function claim(ErasureRequest $request, ?string $sealed): ?string
    {
        $claim = Pseudonyms::id();
        $won = $this->db()->transaction(function () use ($request, $claim, $sealed): bool {
            $won = $this->row($request->id)->whereNull('superseded_by')
                ->where(fn (Builder $q) => $q->where('status', ErasureRequest::PENDING)->orWhere(fn (Builder $r) => $this->whereResumable($r)))
                ->update(['status' => ErasureRequest::EXECUTING, 'claim' => $claim, 'claimed_at' => Carbon::now(), ...($sealed === null ? [] : ['subject' => $sealed])]) === 1;
            // Once: a retry that gets nowhere leaves no row, or an hourly one would fill the trail.
            if ($won && $request->status === ErasureRequest::PENDING) {
                $this->audit($request, 'executing');
            }

            return $won;
        });
        if (! $won) {
            return null;
        }
        // The results another worker saved before it stopped, not the ones read before the claim.
        $request->refresh();

        return $claim;
    }

    private function whereResumable(Builder $query): void
    {
        $stale = Carbon::now()->subMinutes($this->rights->config()->erasureStaleMinutes());
        $query->where('status', ErasureRequest::PARTIALLY_EXECUTED)
            ->orWhere(fn (Builder $q) => $q->where('status', ErasureRequest::EXECUTING)->where('claimed_at', '<=', $stale));
    }

    private function runRegistrant(ErasureRequest $request, string $claim, DataRegistrant $registrant, SubjectKeys $keys): void
    {
        $key = $registrant->key();
        $version = null;
        try {
            $version = mb_substr($registrant->version(), 0, 64);
            $plan = new ErasurePlan($request->pseudonym, $this->rights->config()->reasonMaxLength());
            // One transaction for the work, the result and the audit row: a crash leaves all three or none.
            $this->underClaim($request, $claim, function () use ($request, $registrant, $keys, $plan, $key, $version): array {
                $registrant->erase($keys, $plan);
                $this->audit($request, 'registrant_executed', $key, $version, $plan->toArray());

                return [$key => ['status' => 'done', 'version' => $version, ...$plan->toArray()]];
            });
        } catch (ClaimLost $e) {
            throw $e;
        } catch (Throwable $e) {
            Reporter::report($this->app, $e);
            $this->recordFailure($request, $claim, $key, $version, FailureCode::of($e));
        }
    }

    /** A package that was there when the person asked, and is not now: its data is still there. */
    private function failMissing(ErasureRequest $request, string $claim): void
    {
        foreach ($this->missingRegistrants($request) as $key) {
            $this->recordFailure($request, $claim, $key, null, 'registrant_not_registered');
        }
    }

    private function recordFailure(ErasureRequest $request, string $claim, string $key, ?string $version, string $error): void
    {
        $this->underClaim($request, $claim, function () use ($request, $key, $version, $error): array {
            $last = $this->results($request)[$key] ?? null;
            if (($last['status'] ?? null) !== 'failed' || ($last['error'] ?? null) !== $error) {
                $this->audit($request, 'registrant_failed', $key, $version, null, $error);
            }

            return [$key => ['status' => 'failed', 'version' => $version, 'error' => $error, 'deleted' => [], 'anonymised' => [], 'retained' => []]];
        });
    }

    /**
     * @param  string  $was  the status before this run
     * @param  array<string, array<string, mixed>>  $before  the outcome before this run
     * @return array{0: string, 1: bool} the status, and whether this run changed it or any result
     */
    private function finish(ErasureRequest $request, string $claim, string $was, array $before, DataSubject $subject): array
    {
        $results = $this->results($request);
        $expected = array_unique([...($request->registrants ?? []), ...$this->registeredKeys()]);
        $complete = array_filter($expected, static fn (string $key): bool => ($results[$key]['status'] ?? null) !== 'done') === [];
        $status = $complete ? ErasureRequest::EXECUTED : ErasureRequest::PARTIALLY_EXECUTED;
        // Loosely: the same keys and values. The order the database returns JSON keys in is its own.
        $changed = $status !== $was || self::outcome($results) != $before;
        // The person is erased now: a request of theirs that was closed forgets them too.
        $closed = $complete
            ? ErasureRequest::query()->whereIn('subject_hash', $this->openHashes($subject))->where('status', ErasureRequest::CLOSED)->pluck('id')->all()
            : [];
        $this->underClaim($request, $claim, function () use ($request, $status, $changed, $closed): array {
            if ($closed !== []) {
                ErasureRequest::query()->whereIn('id', $closed)->update(self::OVER);
            }
            if ($changed) {
                $this->audit($request, $status);
            }

            return [];
        }, [
            'status' => $status,
            'executed_at' => Carbon::now(),
            'claim' => null,
            ...($complete ? self::OVER : []),
        ]);

        return [$status, $changed];
    }

    /**
     * What each registrant came to. Not the version: a new release that fails the same way changed nothing.
     *
     * @param  array<string, array<string, mixed>>  $results
     * @return array<string, array<string, mixed>>
     */
    private static function outcome(array $results): array
    {
        return array_map(static fn (array $result): array => array_diff_key($result, ['version' => true]), $results);
    }

    /**
     * Runs `$work` and saves what it returns, in one transaction, while this
     * worker holds the claim. The row is locked for its duration (where the
     * database has row locks), so a takeover waits and then finds progress.
     *
     * @param  Closure(): array<string, array<string, mixed>>  $work  returns results to merge
     * @param  array<string, mixed>  $changes
     */
    private function underClaim(ErasureRequest $request, string $claim, Closure $work, array $changes = []): void
    {
        $this->db()->transaction(function () use ($request, $claim, $work, $changes): void {
            if ($this->row($request->id)->where('claim', $claim)->lockForUpdate()->first(['id']) === null) {
                throw new ClaimLost('Another worker took this erasure over.');
            }
            $results = [...$this->results($request), ...$work()];
            // Checked again as it is written, for a database without row locks. MySQL counts only rows
            // that changed, so 0 is a lost claim only when the claim is gone.
            $saved = $this->row($request->id)->where('claim', $claim)->update([
                'results' => json_encode($results, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'claimed_at' => Carbon::now(),
                ...$changes,
            ]);
            if ($saved !== 1 && ! $this->row($request->id)->where('claim', $claim)->exists()) {
                throw new ClaimLost('Another worker took this erasure over.');
            }
        });
        $request->refresh();
    }

    /** @return list<DataRegistrant> this package's export records last: an export may still be in flight while the others run */
    private function runOrder(): array
    {
        $registrants = $this->rights->registrants();
        usort($registrants, static fn (DataRegistrant $a, DataRegistrant $b): int => ($a->key() === ExportRecordsRegistrant::KEY) <=> ($b->key() === ExportRecordsRegistrant::KEY));

        return $registrants;
    }

    /** @return list<string> */
    private function registeredKeys(): array
    {
        return array_map(static fn (DataRegistrant $r): string => $r->key(), $this->rights->registrants());
    }

    /** @return array<string, array<string, mixed>> */
    private function results(ErasureRequest $request): array
    {
        return $request->results ?? [];
    }

    /** @return list<array<string, mixed>> */
    private function registrantViews(ErasureRequest $request): array
    {
        $results = $this->results($request);
        $views = [];
        // What the request was made with; a finished one lists only what ran for it.
        $live = in_array($request->status, [ErasureRequest::EXECUTED, ErasureRequest::CLOSED], true) ? [] : $this->registeredKeys();
        foreach (array_values(array_unique([...$live, ...($request->registrants ?? []), ...array_keys($results)])) as $key) {
            $result = $results[$key] ?? null;
            $views[] = [
                'key' => $key,
                'status' => $result['status'] ?? 'waiting',
                'deleted' => (object) ($result['deleted'] ?? []),
                'anonymised' => (object) ($result['anonymised'] ?? []),
                'retained' => array_values($result['retained'] ?? []),
            ];
        }

        return $views;
    }

    /** @param array<string, mixed>|null $counts */
    private function audit(ErasureRequest $request, string $event, ?string $registrant = null, ?string $version = null, ?array $counts = null, ?string $error = null, ?string $reason = null): void
    {
        ErasureRecord::query()->create([
            'request_id' => $request->id,
            'pseudonym' => $request->pseudonym,
            'event' => $event,
            'registrant' => $registrant,
            'registrant_version' => $version,
            'counts' => $counts,
            'error' => $error,
            'reason' => $reason,
        ]);
    }

    /** The keys as they were when the request was made, carrying the subject. */
    private function keysOf(ErasureRequest $request): SubjectKeys
    {
        $data = json_decode($this->encrypter()->decryptString((string) $request->subject), true, flags: JSON_THROW_ON_ERROR);

        return SubjectKeys::of((array) $data['keys'])->forSubject(DataSubject::of((string) $data['type'], (string) $data['id']));
    }

    /**
     * The stored keys plus any the host names now and did not then: a resolver
     * added or fixed since, or a package installed during the grace period. An
     * empty string counts as missing. When a name in both has another value now,
     * the id may have been given to somebody else, so nothing is added. A host
     * that cannot answer (the account is often gone by now) changes nothing.
     *
     * @return array{0: SubjectKeys, 1: string|null} the keys, and what to store when there are more
     */
    private function withMissingKeys(SubjectKeys $stored, DataSubject $subject): array
    {
        try {
            $had = $stored->present();
            $now = $this->rights->keysFor($subject)->present();
            $more = array_diff_key($now, $had);
            if ($more === []) {
                return [$stored, null];
            }
            foreach (array_intersect_key($now, $had) as $name => $value) {
                if (self::plain($value) !== self::plain($had[$name])) {
                    return [$stored, null];
                }
            }
            $keys = SubjectKeys::of([...$had, ...$more])->forSubject($subject);

            return [$keys, $this->seal($subject, $keys)];
        } catch (Throwable $e) {
            Reporter::report($this->app, $e);

            return [$stored, null];
        }
    }

    /** A key's value with numbers as text: a host may give an id as either. */
    private static function plain(mixed $value): mixed
    {
        return is_array($value) ? array_map(self::plain(...), $value) : (is_int($value) || is_float($value) ? (string) $value : $value);
    }

    private function seal(DataSubject $subject, SubjectKeys $keys): string
    {
        return $this->encrypter()->encryptString(json_encode(
            ['type' => $subject->type, 'id' => $subject->id, 'keys' => $keys->all()],
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    /** @return non-empty-list<string> under the app key, then under each earlier one the host still lists */
    private function openHashes(DataSubject $subject): array
    {
        $config = $this->app->make('config');
        $hashes = [Pseudonyms::openErasure($subject, $config->get('app.key'))];
        foreach ((array) $config->get('app.previous_keys', []) as $key) {
            if (is_string($key) && $key !== '') {
                $hashes[] = Pseudonyms::openErasure($subject, $key);
            }
        }

        return $hashes;
    }

    /** @return Builder<ErasureRequest> */
    private function row(string $id): Builder
    {
        return ErasureRequest::query()->where('id', $id);
    }

    private function db(): ConnectionInterface
    {
        return $this->app->make('db')->connection();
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
