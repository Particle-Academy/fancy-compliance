<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use Closure;
use FancyCompliance\DataRights\Registrants\ExportRecordsRegistrant;
use FancyCompliance\Events\ErasureCancelled;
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
 * `executing` -> `executed` | `partially_executed`.
 *
 * - The subject, its keys and the registrants expected to answer are fixed when
 *   the request is made. The first two are held encrypted on the request only
 *   while it may still run, and cleared once it is executed or cancelled.
 *   Everywhere else, and in the append-only audit trail, the subject is its
 *   HMAC pseudonym.
 * - One unfinished request per subject, enforced by a unique column.
 * - Every state change is a conditional update, so of a cancel and an
 *   execution, or of two workers, exactly one wins. A worker holds a claim, and
 *   a claim with no progress for `erasure.stale_minutes` can be taken over.
 * - Each registrant runs in its own transaction, together with its saved result
 *   and its audit row. A failure rolls that one back, is recorded, and leaves
 *   the request `partially_executed`; the others still run. Running the request
 *   again skips the registrants already done.
 * - An executed or cancelled request never runs again.
 */
final class ErasureService
{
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

        $this->refuseIfActive($pseudonym);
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

        try {
            $request = $this->db()->transaction(function () use ($target, $keys, $pseudonym, $now, $grace): ErasureRequest {
                $request = ErasureRequest::query()->create([
                    'id' => Pseudonyms::id(),
                    'pseudonym' => $pseudonym,
                    'active_key' => $pseudonym,
                    'subject' => $this->encrypter()->encryptString(json_encode(
                        ['type' => $target->type, 'id' => $target->id, 'keys' => $keys->all()],
                        JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
                    )),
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
            $this->refuseIfActive($pseudonym);
            throw $e;
        }
        $this->rights->erasureRequested($target, $request->id);
        $this->events->dispatch(new ErasureRequested($target, $request->id, $pseudonym, $request->due_at));

        if ($grace === 0) {
            return $this->execute($request->id) ?? $request;
        }

        return $request;
    }

    /** @throws DataRightsRefused */
    public function cancel(DataSubject $target, mixed $id): ErasureRequest
    {
        $request = $this->find($target, $id) ?? throw new DataRightsRefused('not_found', 404);
        $cancelled = $this->db()->transaction(function () use ($request): bool {
            $won = $this->row($request->id)->where('status', ErasureRequest::PENDING)->update([
                'status' => ErasureRequest::CANCELLED,
                'cancelled_at' => Carbon::now(),
                'subject' => null,
                'active_key' => null,
            ]) === 1;
            if ($won) {
                $this->audit($request, 'cancelled');
            }

            return $won;
        });
        $request->refresh();
        if (! $cancelled) {
            throw new DataRightsRefused('not_cancellable', 409, ['erasure' => $this->view($request)]);
        }
        $this->events->dispatch(new ErasureCancelled($target, $request->id, $request->pseudonym));

        return $request;
    }

    public function find(DataSubject $target, mixed $id): ?ErasureRequest
    {
        if (! Pseudonyms::isId($id)) {
            return null;
        }
        $request = ErasureRequest::query()->find($id);

        return $request !== null && hash_equals($request->pseudonym, $this->pseudonym($target)) ? $request : null;
    }

    /** The unfinished request when there is one, otherwise the newest. */
    public function latest(DataSubject $target): ?ErasureRequest
    {
        $pseudonym = $this->pseudonym($target);

        return $this->active($pseudonym)
            ?? ErasureRequest::query()->where('pseudonym', $pseudonym)->orderByDesc('requested_at')->first();
    }

    /**
     * Runs a request whose grace period has ended (or any runnable one, with
     * `$force`). Pending-but-not-due, cancelled and executed requests are
     * returned untouched, and so are one the host blocks and one another
     * worker is running. Null for an unknown id.
     *
     * @throws ErasureHeld when the erasure key is missing or has changed since the request was made
     */
    public function execute(string $id, bool $force = false): ?ErasureRequest
    {
        $request = ErasureRequest::query()->find($id);
        if ($request === null || in_array($request->status, [ErasureRequest::CANCELLED, ErasureRequest::EXECUTED], true)) {
            return $request;
        }
        if ($request->status === ErasureRequest::PENDING && ! $force && $request->due_at->greaterThan(Carbon::now())) {
            return $request;
        }
        if ($request->subject === null) {
            return $request;
        }
        $keys = $this->keysOf($request);
        $subject = $keys->subject() ?? throw new ErasureHeld('The request names no subject.');
        $this->assertSameKey($request, $subject);
        if ($request->status === ErasureRequest::PENDING && $this->rights->erasureBlock($subject)[0]) {
            return $request;
        }

        $claim = $this->claim($request);
        if ($claim === null) {
            return $request->refresh();
        }

        try {
            foreach ($this->runOrder() as $registrant) {
                if (($this->results($request)[$registrant->key()]['status'] ?? null) !== 'done') {
                    $this->runRegistrant($request, $claim, $registrant, $keys);
                }
            }
            $this->failMissing($request, $claim);
            $status = $this->finish($request, $claim);
        } catch (ClaimLost) {
            return $request->refresh();
        }
        $this->events->dispatch(new ErasureExecuted($subject, $request->id, $request->pseudonym, $status, $this->registrantViews($request)));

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
        $keys = $this->keysOf($request);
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
            'registrants' => $this->registrantViews($request),
        ];
    }

    /** @throws DataRightsRefused when no usable erasure key is set */
    public function pseudonym(DataSubject $subject): string
    {
        $key = $this->rights->config()->erasureKey() ?? throw new DataRightsRefused('erasure_not_configured', 503);

        return Pseudonyms::erasure($subject, $key);
    }

    private function active(string $pseudonym): ?ErasureRequest
    {
        return ErasureRequest::query()->where('active_key', $pseudonym)->first();
    }

    /** @throws DataRightsRefused */
    private function refuseIfActive(string $pseudonym): void
    {
        $active = $this->active($pseudonym);
        if ($active !== null) {
            throw new DataRightsRefused('erasure_pending', 409, ['erasure' => $this->view($active)]);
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

    /** Takes the request for this worker, or returns null when a cancel or another worker got there first. */
    private function claim(ErasureRequest $request): ?string
    {
        $claim = Pseudonyms::id();
        $won = $this->db()->transaction(function () use ($request, $claim): bool {
            $won = $this->row($request->id)
                ->where(fn (Builder $q) => $q->where('status', ErasureRequest::PENDING)->orWhere(fn (Builder $r) => $this->whereResumable($r)))
                ->update(['status' => ErasureRequest::EXECUTING, 'claim' => $claim, 'claimed_at' => Carbon::now()]) === 1;
            if ($won) {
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
            $version = substr($registrant->version(), 0, 64);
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
            $this->audit($request, 'registrant_failed', $key, $version, null, $error);

            return [$key => ['status' => 'failed', 'version' => $version, 'deleted' => [], 'anonymised' => [], 'retained' => []]];
        });
    }

    private function finish(ErasureRequest $request, string $claim): string
    {
        $results = $this->results($request);
        $expected = array_unique([...($request->registrants ?? []), ...$this->registeredKeys()]);
        $complete = array_filter($expected, static fn (string $key): bool => ($results[$key]['status'] ?? null) !== 'done') === [];
        $status = $complete ? ErasureRequest::EXECUTED : ErasureRequest::PARTIALLY_EXECUTED;
        $this->underClaim($request, $claim, function () use ($request, $status): array {
            $this->audit($request, $status);

            return [];
        }, [
            'status' => $status,
            'executed_at' => Carbon::now(),
            'claim' => null,
            ...($complete ? ['subject' => null, 'active_key' => null] : []),
        ]);

        return $status;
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
        $live = $request->status === ErasureRequest::EXECUTED ? [] : $this->registeredKeys();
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
    private function audit(ErasureRequest $request, string $event, ?string $registrant = null, ?string $version = null, ?array $counts = null, ?string $error = null): void
    {
        ErasureRecord::query()->create([
            'request_id' => $request->id,
            'pseudonym' => $request->pseudonym,
            'event' => $event,
            'registrant' => $registrant,
            'registrant_version' => $version,
            'counts' => $counts,
            'error' => $error,
        ]);
    }

    /** The keys as they were when the request was made, carrying the subject. */
    private function keysOf(ErasureRequest $request): SubjectKeys
    {
        $data = json_decode($this->encrypter()->decryptString((string) $request->subject), true, flags: JSON_THROW_ON_ERROR);

        return SubjectKeys::of((array) $data['keys'])->forSubject(DataSubject::of((string) $data['type'], (string) $data['id']));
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
