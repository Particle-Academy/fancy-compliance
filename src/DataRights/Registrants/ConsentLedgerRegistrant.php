<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights\Registrants;

use FancyCompliance\ConsentHistoryEntry;
use FancyCompliance\DataRights\DataRegistrant;
use FancyCompliance\DataRights\DataRightsConfig;
use FancyCompliance\DataRights\ErasurePlan;
use FancyCompliance\DataRights\ExportWriter;
use FancyCompliance\DataRights\MissingSubjectKey;
use FancyCompliance\DataRights\SubjectKeys;
use FancyCompliance\Models\ConsentRecord;
use FancyCompliance\Subject;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;

/**
 * The consent ledger, `fancy-compliance.consents`. Reads the subject's `user`
 * rows under {@see SubjectKeys::CONSENT_USER}, plus the guest rows a login
 * linked to them and to nobody else. It throws without that key, so an erasure
 * that could not look is never reported as done; a host whose subject has no
 * such account says so with an empty list, `'user' => []`.
 *
 * - **Export:** every row, newest first, in the history entry shape: no
 *   subject key and no guest hash. `not_included` counts the guest rows of a
 *   shared browser, with the reason the erasure gives for keeping them.
 * - **Erasure** (`data_rights.erasure.consents`): by default the rows are
 *   KEPT as evidence of consent and re-keyed to the erasure pseudonym
 *   (`subject_type` `erased`); the guest hashes that linked them are replaced
 *   too, so a guest cookie no longer leads to the person. `delete` removes
 *   them instead. Both go through the query builder, which bypasses the
 *   model's append-only guard on purpose: erasure and retention are the only
 *   sanctioned writes.
 */
final class ConsentLedgerRegistrant implements DataRegistrant
{
    public const KEY = 'fancy-compliance.consents';

    public const ERASED = 'erased';

    /** In `linked_from` of a guest row: accounts shared this browser, and one of them was erased. It names nobody. */
    public const SHARED = 'shared';

    public const RETAIN_REASON = 'Evidence of consent: the rows are kept, with the person replaced by a keyed-hash pseudonym.';

    public const SHARED_REASON = 'Decisions made while signed out that cannot be tied to one person.';

    public function __construct(private readonly Container $app) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function version(): string
    {
        return PackageVersion::get();
    }

    public function export(SubjectKeys $keys, ExportWriter $writer): void
    {
        $user = $this->user($keys);
        if ($user === null) {
            $writer->json('consents', []);

            return;
        }
        ['own' => $guests, 'shared' => $shared] = $this->linkedGuests($user);
        $rows = ConsentRecord::query()
            ->where(fn ($both) => $both
                ->where(fn ($q) => $q->where('subject_type', Subject::USER)->where('subject_id', $user))
                ->orWhere(fn ($q) => $q->where('subject_type', Subject::GUEST)->whereIn('subject_id', $guests)))
            ->lazyByIdDesc(500);
        $writer->rows('consents', (static function () use ($rows): iterable {
            foreach ($rows as $row) {
                yield ConsentHistoryEntry::fromRecord($row)->toArray();
            }
        })());
        $left = $this->guestRows($shared)->count();
        if ($left > 0) {
            $writer->json('not_included', [['table' => $this->table(), 'rows' => $left, 'reason' => self::SHARED_REASON]]);
        }
    }

    public function erase(SubjectKeys $keys, ErasurePlan $plan): void
    {
        $mode = (new DataRightsConfig($this->app->make('config')))->consentsMode();
        $user = $this->user($keys);
        if ($user === null) {
            return;
        }
        ['own' => $guests, 'shared' => $shared] = $this->linkedGuests($user);
        $table = $this->table();
        $plan->retain($table, $this->guestRows($shared)->count(), self::SHARED_REASON);
        // created_at is written back as it is: on MySQL before 8.0.2 and MariaDB before 10.10 the
        // column updates itself with the row otherwise, and the time of the decision is the evidence.
        $keepTime = ['created_at' => $this->db()->raw('created_at')];
        // Once this person's rows are gone, only the mark says these are not simply the other one's.
        if ($shared !== []) {
            $this->guestRows($shared)->update(['linked_from' => self::SHARED, ...$keepTime]);
        }

        if ($mode === DataRightsConfig::CONSENTS_DELETE) {
            $rows = $this->userRows($user)->delete() + $this->guestRows($guests)->delete();
            $plan->delete($table, $rows);

            return;
        }

        $pseudonym = $plan->pseudonym();
        $rekey = ['subject_type' => self::ERASED, 'subject_id' => $pseudonym, ...$keepTime];
        $rows = $this->guestRows($guests)->update($rekey) + $this->userRows($user)->update($rekey);
        // A linked row keeps saying it was linked, but no longer says from which cookie.
        $this->db()->table($table)->where('subject_type', self::ERASED)->where('subject_id', $pseudonym)
            ->whereNotNull('linked_from')->update(['linked_from' => $pseudonym, ...$keepTime]);
        $plan->retain($table, $rows, self::RETAIN_REASON, rekeyed: true);
    }

    public function holds(SubjectKeys $keys): int
    {
        $user = $this->user($keys);

        return $user === null ? 0 : $this->userRows($user)->count() + $this->guestRows($this->linkedGuests($user)['own'])->count();
    }

    /** Null only when the host says, with an empty list, that this person never had an account consent is recorded for. */
    private function user(SubjectKeys $keys): ?string
    {
        $id = $keys->require(SubjectKeys::CONSENT_USER);
        if ($id === []) {
            return null;
        }
        if (! is_string($id) && ! is_int($id)) {
            throw new MissingSubjectKey('The ['.SubjectKeys::CONSENT_USER.'] key must be the auth identifier consent rows are recorded under.');
        }

        return (string) $id;
    }

    /**
     * The guest cookies a login linked to this user: `own`, and `shared` when
     * another user was linked from the same one (a shared browser), or was
     * until they were erased, whose rows cannot be said to be this person's.
     *
     * @return array{own: list<string>, shared: list<string>}
     */
    private function linkedGuests(string $user): array
    {
        $all = $this->userRows($user)->whereNotNull('linked_from')->distinct()->pluck('linked_from')->map(fn ($v) => (string) $v)->all();
        $others = $this->db()->table($this->table())->where('subject_type', Subject::USER)->where('subject_id', '!=', $user)
            ->whereIn('linked_from', $all)->distinct()->pluck('linked_from');
        $marked = $this->guestRows($all)->where('linked_from', self::SHARED)->distinct()->pluck('subject_id');
        $shared = $others->concat($marked)->map(fn ($v) => (string) $v)->unique()->values()->all();

        return ['own' => array_values(array_diff($all, $shared)), 'shared' => $shared];
    }

    private function userRows(string $user): Builder
    {
        return $this->db()->table($this->table())->where('subject_type', Subject::USER)->where('subject_id', $user);
    }

    /** @param list<string> $hashes */
    private function guestRows(array $hashes): Builder
    {
        return $this->db()->table($this->table())->where('subject_type', Subject::GUEST)->whereIn('subject_id', $hashes);
    }

    private function table(): string
    {
        return (string) $this->app->make('config')->get('fancy-compliance.table', 'fancy_compliance_consents');
    }

    private function db(): \Illuminate\Database\ConnectionInterface
    {
        return $this->app->make('db')->connection();
    }
}
