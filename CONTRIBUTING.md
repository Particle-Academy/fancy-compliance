# Contributing to particle-academy/fancy-compliance

Notes for anyone, human or agent, working ON this package's code. How to USE the
package is in [AGENTS.md](./AGENTS.md); what it is, is in [README.md](./README.md).
`CLAUDE.md` is a symlink to this file, so Claude Code reads these notes when it
works in this repo.

## Code map

`FancyCompliance\` is a PHP 8.4 library for Laravel 13: consent categories, an
append-only consent ledger, and a server gate. Its UI is
`@particle-academy/fancy-compliance-ui`; the props below are the contract between them.

## Where things are

- `Categories` / `Category`: the host's categories from `fancy-compliance.categories`.
  `necessary` is added when missing and is ALWAYS required, whatever the config says.
  Keys match `^[a-z][a-z0-9_-]{0,31}$`, at most 32 categories.
- `ConsentManager` (singleton, also bound as `Contracts\ConsentGate`, facade `Consent`):
  `allows`, `state`, `record`, `withdraw`, `linkGuestToUser`, `props`, `propsScript`,
  `pendingGuestCookie`.
- `ConsentState`: the latest row read against the current policy version.
- `Models\ConsentRecord`: one ledger row. Updating or deleting through the model throws
  `LedgerIsAppendOnly`.
- `Http\ConsentController`: `GET|POST {prefix}/consent`, `POST {prefix}/consent/withdraw`,
  named `fancy-compliance.show|record|withdraw`, in the host's `web` group.
- `Http\RequireConsent`: middleware alias `consent:<category>[,drop]` (403, or 204 with `drop`).
- `Console\PruneCommand`: `fancy-compliance:prune`, an alias that runs only the
  `fancy-compliance.ledger` retention policy; a no-op while `retention.days` is null.
- `ConsentManager::history` / `historyFor`: `ConsentHistoryPage` of `ConsentHistoryEntry`,
  newest first, `nextBefore` cursor, capped at `data_rights.history.max_limit`.
- `DataRights\DataRightsManager` (facade `DataRights`): the host's `subjects`, `authorize`,
  `resolveFor`. `DataSubject` is `{type, id}` named by the host; `SubjectKeys::CONSENT_USER`
  (`user`) is the key the ledger reads.
- `Http\HistoryController`: `GET {prefix}/history`, `fancy-compliance.history`.
- `Retention\RetentionRegistry` (facade `Retention`), `CutoffPolicy`, `RetentionPolicy`,
  `RetentionOutcome`, `RetentionRunner`, `LedgerRetention` (registered first, in the
  singleton). `Console\RetentionCommand`: `fancy-compliance:retention --dry-run --only=*`.
- Data rights, phases 3 and 4 (contract: `docs/data-rights-protocol.md`):
  - `DataRights\DataRegistrant` (key, version, export, erase, holds); `DataRightsManager`
    holds the registry (`register`; `registerFirstParty` for this package's own, which own the
    `fancy-compliance.` prefix), `confirmRecent`, `blockErasure`, `onErasureRequested`,
    `holdings`. `SubjectKeys::subject()` is the subject the keys were resolved for.
    `SubjectKeys::require()` throws `MissingSubjectKey`; every registrant here uses it.
  - `Registrants\ConsentLedgerRegistrant` (`fancy-compliance.consents`) and
    `ExportRecordsRegistrant` (`fancy-compliance.exports`), registered in the singleton, first.
  - `ExportService` + `ExportBundle` / `ExportWriter` / `ExportLimitExceeded`; `Jobs\BuildExport`.
    `ExportBundle` writes to a `TemporaryFile`; `ExportCipher` encrypts it a chunk at a time.
    `Http\ExportController`: `{prefix}/exports[/{id}[/download]]`.
  - `ErasureService` + `ErasurePlan`; `ErasureHeld` (the key is not the request's, or a newer request replaced it), `ErasureNotClosed`, `ClaimLost`
    (another worker took over), `FailureCode` (what may be stored or printed of an exception); `Http\ErasureController`: `{prefix}/erasure[/{id}[/cancel]]`;
    `Console\ErasureDueCommand` (`fancy-compliance:erasure-due --dry-run --retry`),
    `Console\ErasureCloseCommand` (`fancy-compliance:erasure-close {id} --reason=`).
  - `Http\DataRightsResponses`: the shared order (404 not configured, 401, 422, 403, 423) and
    error bodies. `DataRightsConfig` reads every setting with defaults; a present but invalid
    value throws (500), never "no limit". `Pseudonyms`: erasure HMAC, export subject hash, ids.
  - Models `DataExport`, `ErasureRequest` (mutable state), `ErasureRecord` (the append-only
    audit trail, `fancy_compliance_erasures`). `Retention\ExportRetention`.
- `ComplianceServiceProvider`: routes, middleware alias, `@consent` / `@fancyComplianceProps`,
  `Inertia::share('fancyCompliance', ...)` only when `Inertia\Inertia` exists, and the
  `Login` listener that links a guest's decision to the user.
- `Http\ShareInertiaProps`: added to `web`; re-shares the Inertia prop on every request.
  A boot-time share alone is lost under Octane, which flushes Inertia's shared props
  between requests. Added through the HTTP kernel (`appendMiddlewareToGroup`), not the
  router: the kernel's `syncMiddlewareToRouter()` replaces the router's groups and drops a
  router-only push. Router only when there is no kernel with a `web` group.

## Invariants a change must keep

- **Append-only.** Every decision, withdrawal and login link is a new row. The current state
  is the latest row per subject by id. Two sanctioned writes only, both through the query
  builder: `prune` deletes (never a subject's latest row), and an executed erasure re-keys
  (or, when the host chose `delete`, deletes) that subject's rows.
- **`necessary` can never be refused**, not by config, input or withdrawal.
- **No IP address, no user agent, no fingerprint** in the ledger, raw or hashed. A test scans
  every column value for both.
- **A guest is a random 43-character token** in an HttpOnly cookie, set only after the first
  decision. The ledger stores its SHA-256. Anything not matching the token shape is ignored.
- **Unknown categories fail closed** in `allows`, and are a 422 on input.
- **Input is bounded before the manager**: lists of at most 32 strings of at most 32 chars.
- **A new `policy_version` makes every earlier decision non-current**: only required
  categories are allowed until the person decides again.
- The `props()` shape is a cross-package contract with the UI: change it only additively.
- **Data rights fail closed.** No subject resolver: the history route is a 404. The default
  authoriser allows only actor equals target, and it is asked for the subject's own history
  too. Nothing reads `users`, assumes `App\Models\User`, an `id` column or a Gate ability.
- **History output never carries the subject key or a guest hash** (`linked` is a bool).
- **A retention dry run never calls `prune`.** Invalid days fail the policy; they never mean
  "keep everything" or "delete everything". One failing policy does not stop the rest, and
  the command exits non-zero.
- **The ledger entry `ConsentHistoryEntry::toArray()` shape** is a contract with the UI's
  `ConsentHistoryEntry` type: change it only additively.
- **No unauthenticated path to an export or an erasure.** A download needs the authenticated
  subject AND a single-use token. The token is an HMAC of the id and `download_generation`,
  never stored; a download moves the generation on with a conditional update, so of two at once
  one wins. Reading must not change it. Never add a signed-URL-only or emailed link.
- **Re-authentication before requesting an export or an erasure is on by default** and is
  checked after the authoriser. Status, download and cancel never ask for it. The default check
  trusts the session only when its own login entry is the asking person's
  (`ConsentManager::sessionIsOf()`): a stolen token can travel with somebody else's session.
- **No raw subject at rest in the data-rights tables.** Exports store a keyed hash and hold
  the subject encrypted only until built; erasure requests hold it encrypted only while they
  can still run, with a hash of it under the app key (`ErasureService::OVER` clears both, and
  `superseded_by`, on executed and cancelled; a closed one keeps the hash until an erasure of the
  person is executed, so that they can see it was closed); the audit trail only ever has the erasure pseudonym. No exception message is stored or printed anywhere: `FailureCode::of()` only.
- **Erasure without `FANCY_COMPLIANCE_ERASURE_KEY` (32+ bytes) records nothing (503).**
- **Every state change is a conditional update whose affected rows decide who won**, never a
  read followed by a save. An erasure is run only under a claim (`claim`, `claimed_at`);
  `underClaim()` checks it before and after the work. On MySQL an update that changes nothing
  counts 0 rows, so 0 alone is not a lost claim.
- **One active request per person is a unique `active_key`**, null once the request is over. The
  checks before the insert only give the better answer.
- **No update or locking read searches a secondary index of the erasure requests inside a
  transaction that also inserts there.** MySQL locks the gaps it searched, and two people asking
  at once would deadlock. Read the ids first, then update by id.
- **Each registrant erases in one transaction with its saved result and its audit row**; a
  failure leaves the request `partially_executed`, and a resume skips registrants already
  `done`. Executed, cancelled and closed requests never run again. Cancelling and closing touch
  no data. `closed` is never reported as `executed`, and closing decrypts nothing.
- **A retry that changes nothing is silent**: no audit row and no `ErasureExecuted`. A changed
  status, result or failure code is not.
- **An erasure runs on what was fixed when it was requested**: the subject, its keys and the
  registrants expected. A run may add a key name that was absent or empty, and only when every
  key in both sets still has the same value (a reused id is another person); it never replaces a
  stored value, and a resolver that fails is not a failure of the run. A registrant gone since is a
  failure. The erasure key must still give the stored pseudonym, or the request is held; one
  with `superseded_by` is held whatever the key.
- **The export records' registrant runs last**, and an export is made ready only if its row is
  still pending; otherwise its file is deleted.
- **A short read is not a damaged file.** Only a file read to its full size, or a whole piece
  that does not decrypt, is damaged and deleted; anything else is a 503 that keeps it.
- **Plaintext temporary files are named `fancy-compliance-export-<32 hex>`**, on Windows too,
  because `TemporaryFile::sweep()` deletes old ones by exactly that name.
- **A person's requests are found by pseudonym or by `subject_hash`** (`ofPerson()`), so a lost
  erasure key hides nothing from them, and a cancel ends every pending one.
- **`linked_from` = `shared` on a guest row** means accounts shared that browser and one was
  erased. It names nobody, and it is what keeps the rows out of the other one's export.
- **A disk call that returns false is a failure** (Laravel's disks do that by default). A file
  that could not be deleted keeps its `path`, so the next run tries again.
- **`ConsentManager::user()` is the only answer to "who is signed in here".** The host's
  callbacks get a request pinned to it (`pinToConsentUser()`); never read `$request->user()`.
- **Migrations are loaded, never published**, one file at a time, skipping any the host has a
  copy of under the same name after the date. Time columns are `dateTime`, not `timestamp`: an
  old MySQL or MariaDB gives the first `timestamp` of a table an ON UPDATE. The consents table
  predates that rule, so an update of it writes `created_at` back.
- **The consent ledger is re-keyed or deleted only by `ConsentLedgerRegistrant`, through the
  query builder.** The model guard stays; erasure and retention are the only sanctioned writes.
- **Limits are counted from the tables** (pending, per day), so they hold across cache flushes.
- Export and erasure view shapes are a contract with the UI's types: change them only
  additively, and change `docs/data-rights-protocol.md` in the same commit.

## Tests

Pest 5 on a hand-built kernel (`tests/Support/TestApp.php`, no testbench), in-memory SQLite.
`tests/Stubs/Inertia/Inertia.php` stands in for inertia-laravel's facade (autoload-dev only).
`php tests/lint.php` lints every PHP file.

- **Races use two real processes on one database** (`RaceTest`): a query listener in the test
  starts `tests/Support/worker.php` at the exact point between a read and a write.
- **CI runs the suite on PostgreSQL 17 and MySQL 8.4 too**, through `COMPLIANCE_TEST_DRIVER`
  (`pgsql` or `mysql`), `_HOST`, `_PORT`, `_DATABASE`, `_USERNAME` and `_PASSWORD`. **The tests
  drop every table there**, so `TestApp` takes only a database named `fancy_compliance_test_ci`.
  Without those settings everything runs on SQLite, which has one writer and no row locks: look at
  the two database jobs before you trust a change to a lock or a conditional update.
- Write tests that hold on all three: order a read by a column, do not compare the key order of a
  JSON column (MySQL sorts it), and do not quote identifiers in an expected query.
- `ExportMemoryTest` builds real exports in a process with `memory_limit=128M`. Keep it passing
  when you change the default `max_bytes`.
- `tests/Fixtures/database-0.1.2.sql` was written by running release 0.1.2, not by hand. Do not
  edit it; an upgrade test on a database we made up proves nothing.

```bash
composer test     # Pest 5, hand-built Laravel kernel, in-memory SQLite unless COMPLIANCE_TEST_* says otherwise
composer lint
```
