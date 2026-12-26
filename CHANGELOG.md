# Changelog

Notable changes to `particle-academy/fancy-compliance`.

**Pre-1.0: breaking changes land in MINOR releases.** Read those entries before upgrading.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

---

## [Unreleased]

### Changed

- **Docs:** the re-authentication section says to invalidate the session at sign-out, because
  `auth()->logout()` alone keeps Laravel's password confirmation for the next person in that
  browser. No code changed. **What to do:** check your sign-out calls
  `$request->session()->invalidate()`; Laravel's starter kits already do.

## [0.2.0] - 2026-12-25

Council change **CC-fancy-0038**, phases 1 to 4 (consent history, retention, export, staged deletion), approved by
the owner. These are mechanisms that can support a host's obligations; they promise no
compliance with any law. Have it reviewed by a lawyer before relying on it.

**Upgrading from 0.1.x.** Your consent rows and your code keep working, and nothing new is
served until you register a subject resolver. What to do:

1. Run `php artisan migrate`. It adds three tables and does not touch the consent ledger. SQL
   Server is not supported for them: its unique indexes allow only one null.
2. If you published the consent migration and `migrate` has been failing since with "table
   already exists", delete your copy: the package's own had already made the table. Any other
   copy can stay; it is used in place of the package's. **A copy is known by its file name**
   after the date, in `database/migrations`. One you renamed completely, or moved (to
   `database/migrations/tenant`, say), is not seen, and the package's own migration then runs
   as well: "table already exists" where your copy ran first, or the tables made in the central
   database. Rename the copy back to `..._create_fancy_compliance_consents_table.php`, or delete
   it. In a multi-tenant app, delete it and add the package's folder,
   `vendor/particle-academy/fancy-compliance/database/migrations`, to the paths your tenancy
   package migrates each tenant from.
3. If the people who give consent do not sign in on your default guard, set
   `fancy-compliance.guard`. If token users come from a `database` provider or another model
   class, set `fancy-compliance.guard`.
4. To turn exports and erasures on, in this order: register `DataRights::subjects()`, and
   `resolveFor()` if your consent rows are not under the same id; register a registrant for
   every table of yours that holds personal data; set `FANCY_COMPLIANCE_ERASURE_KEY` and back
   it up; schedule `fancy-compliance:erasure-due --retry` hourly; put `password.confirm` or
   your own check in front of the two requests; add a throttle to `routes.middleware`.

### Added

- **Consent history.** `Consent::history($request = null, $limit = null, $before = null)`
  returns a `ConsentHistoryPage` of `ConsentHistoryEntry` (id, action, granted, refused,
  policy version, source, time, and `linked` for a login link), newest first, with a
  `nextBefore` cursor. `Consent::historyFor(Subject $subject, ...)` reads any ledger subject.
  The subject key and the guest hash are never in an entry.
- **`GET {prefix}/history`** (`fancy-compliance.history`): the same, over HTTP, through the
  host's resolvers. **It answers 404 until the host registers a subject resolver**, so
  installing this release serves nothing new by itself. `401` with no subject and no guest
  cookie, `403` when the authoriser refuses, `422` for malformed `limit`, `before`,
  `subject_type` or `subject_id`; responses are `Cache-Control: no-store`.
- **`DataRights` facade** (`DataRights\DataRightsManager`): `subjects()` (who is asking),
  `authorize()` (actor, target, right; the default allows only actor equals target, so a
  staff path exists only when the host writes one) and `resolveFor()` (a subject's
  `SubjectKeys`). `DataSubject` is a host-named type and id, never assumed to be a `users`
  row. Guests read their own cookie's rows (`data_rights.history.guests`).
- Config `data_rights.history`: `enabled` (true), `guests` (true), `limit` (50),
  `max_limit` (100).
- **Retention registry.** `Retention::policy($key, days:, prune:, count:)` registers a
  one-window policy; `Retention::register(RetentionPolicy)` takes a package's own
  multi-window policy. `days` is read when the policy runs; anything other than a whole
  number of days, 1 or more, or null fails that policy rather than keeping or deleting
  everything.
- **`fancy-compliance:retention`** runs every policy: `--dry-run` (calls `count`, never
  `prune`; a policy without `count` is skipped), `--only=<key>`. A failing policy is reported,
  the others still run, and the exit code is non-zero. An unknown `--only` key runs nothing.
- `Events\RetentionPruned` (key, rows deleted per class), after every real run.

- **Self-service export** (phase 3). `GET|POST {prefix}/exports`, `GET {prefix}/exports/{id}`
  and `GET {prefix}/exports/{id}/download?token=`, contract in `docs/data-rights-protocol.md`.
  JSON always; ZIP (manifest with SHA-256 per file, attached files) when `ext-zip` is
  loaded. A download needs the authenticated subject AND a single-use token; there is no
  unauthenticated link. Files are encrypted with the app key and stop being downloadable after
  `exports.ttl_hours` (24). **Expired files are deleted by `fancy-compliance:erasure-due` or
  `fancy-compliance:retention`, or when the person next reads their exports; schedule one of
  the two.** One pending export per subject, `exports.per_day` (3), `max_bytes` (20 MB, which
  works at a `memory_limit` of 128M), `max_files`, `list_limit` (10); optional queue
  (`Jobs\BuildExport`). One pending longer than `pending_minutes` (60) counts as failed, and
  plaintext temporary files a killed build left are deleted after the same time. No
  export is made while the person is being erased. Events `ExportRequested`, `ExportReady`,
  `ExportFailed`, `ExportDownloaded`.
- **Staged deletion** (phase 4). `GET|POST {prefix}/erasure`, `GET {prefix}/erasure/{id}`,
  `POST {prefix}/erasure/{id}/cancel`. A grace period (`erasure.grace_days`, 30, 0 allowed),
  cancel until then, then each registrant deletes, anonymises or retains with a reason, each
  in its own transaction together with its saved result; a failure, or a registrant that is no
  longer registered, leaves the request `partially_executed`. **Schedule
  `fancy-compliance:erasure-due --retry`**, which runs the due ones and resumes those. One
  unfinished request per subject; a request stopped for `erasure.stale_minutes` (60) is picked
  up again. A key name that was missing when the person asked is added on a later run, unless a
  key it does have now has another value; a stored value is never replaced. **Never give the id of
  a deleted account to a new one.** The person sees and cancels a request whatever the erasure key
  is now, and cancelling one cancels every one of theirs that is waiting. Hooks `DataRights::blockErasure()` (asked again just before executing) and
  `onErasureRequested()`; events `ErasureRequested`, `ErasureCancelled`, `ErasureClosed` and
  `ErasureExecuted`, which carries what each registrant did. `ErasureExecuted` and the audit trail speak only when
  the status or a result changed, so act on `status` `executed`, in a queued listener.
- **`fancy-compliance:erasure-close {id} --reason=`** ends one request that can never finish (a
  lost erasure or app key, a registrant gone for good). The request becomes `closed`, never
  `executed`; it erases nothing and records the reason. One that can still run needs `--force`.
- **An old request is never run after a newer one.** When the erasure key changed and the person
  asked again, the older request is held, even if its key comes back, until you close it.
- **`fancy_compliance_erasures`**, an append-only audit trail naming the subject only by an
  HMAC pseudonym keyed with **`FANCY_COMPLIANCE_ERASURE_KEY`** (32 bytes or more). Without
  the key, erasure answers 503 and records nothing; with a different one, open requests are
  held until the old key is back. Failures are recorded as a class and SQLSTATE, never the
  message. Request state is in
  `fancy_compliance_erasure_requests`, export requests in `fancy_compliance_exports`.
- **Registrants.** `DataRights::register(DataRegistrant)`: each package's (and the host's)
  exporter and anonymiser. This package registers `fancy-compliance.consents` and
  `fancy-compliance.exports` first. **Read identifiers with `SubjectKeys::require()`**, which
  throws for a missing key; a null from `get()` in a query matches other people's rows. Large
  tables go through `ExportWriter::rows()`, one row at a time. On erasure the consent ledger is, by default, kept as
  evidence and re-keyed to the pseudonym, along with the guest rows a login linked
  (`erasure.consents` = `pseudonymise`); `delete` removes it instead. The export holds the same
  rows. Guest rows of a browser two accounts signed in from are kept and listed as kept; the
  export counts them in `not_included`, with the reason, also after one of the two was erased.
- **Re-authentication before requesting an export or an erasure, on by default**
  (`data_rights.reauth.required`, `window_minutes` 10). The default reads Laravel's
  `password.confirm` timestamp, only from a session the person asking is signed in to and never
  with an API token; `DataRights::confirmRecent()` takes the host's own check.
- `DataRights::holdings()`, `export()`, `requestErasure()`, `cancelErasure()`,
  `executeErasure()` for PHP callers. `SubjectKeys::subject()`.
- Retention policy `fancy-compliance.exports` (expired files; records older than
  `exports.record_days`, 30).
- `ext-zip` in `suggest`.

### Changed

- **The migrations are no longer published** (the `fancy-compliance-migrations` tag is gone).
  They ran from the package and could be published as well, and a published copy gets a new
  date, so `migrate` created the table twice and failed. **Consumer action:** none, unless your
  own scripts call `vendor:publish --tag=fancy-compliance-migrations`: remove that line. A copy
  you already have is used in place of the package's.
- **`fancy-compliance:retention` and `:prune` print a failed policy as its class and SQLSTATE
  only.** The message can hold a person's data, so the whole exception goes to your error
  reporter instead. **Consumer action:** none, unless you read the command's output for the
  message: read your error log.
- **Retention days above 365000 fail the policy** instead of overflowing. **Consumer action:**
  none, unless you wrote a huge number to mean "forever": use null.
- **`fancy-compliance:retention` also runs `fancy-compliance.exports`.** **Consumer action:**
  run the new migration (`php artisan migrate`). Nothing else: the policy only touches the
  new exports table.
- **The consent ledger's prune is now the registered policy `fancy-compliance.ledger`.**
  `fancy-compliance:prune` stays as an alias that runs only that policy, and gains
  `--dry-run`. **Consumer action:** none. A host that scheduled `fancy-compliance:prune`
  keeps exactly the same behaviour; schedule `fancy-compliance:retention` instead once other
  packages register policies.
- **Docs:** `AGENTS.md` is now the guide to using this package (install, its entries on the Fancy MCP catalog server, API essentials, traps). The contributor notes it held moved to `CONTRIBUTING.md`, and `CLAUDE.md` is now a symlink to it. The README points to the MCP server and to `AGENTS.md`. No code changed; nothing to do.
- CI: re-pin org third-party allowlist to 2614224
- CI: the test suite also runs on PostgreSQL 17 and MySQL 8.4. No code for consumers.
- **Fewer users of another guard count as the same person.** One must also have the same auth
  identifier column as your members, and one that is not an Eloquent model must be of exactly
  the same class. **Consumer action:** none, unless you have such users: set
  `fancy-compliance.guard`.

### Fixed

- **A default guard that a later service provider sets is now used** when an earlier one had
  already called this package while the app booted.

## [0.1.3] - 2026-12-25

### Security

- **Somebody signed in on another guard could read and change a different person's consent.**
  In an app with several guards, say `web` for members and `admin` for staff, admin 1 was
  taken for member 1 in two places:
  - **On sign-in.** A guest's decision is linked to the person who signs in, and that happened
    for every guard. Admin 1 signing in could turn member 1's refusal into a consent.
  - **On a page behind `auth:admin`.** With `fancy-compliance.guard` null, the consent check
    followed the guard the middleware switched to. Admin 1 got member 1's consent, and a
    decision recorded there went into member 1's ledger.

  Consent now belongs to the user of one guard: `fancy-compliance.guard`, or the default guard
  your app boots with when that is null. With it null, people signed in another way, such as
  by API token, still count when they come from the same user table.

  **Consumer action:** update. If all your users are in one table, nothing else, with or
  without API tokens. Otherwise:
  - If the people who give consent sign in on a guard that is not your default, set
    `fancy-compliance.guard` to it. Until you do, they are treated as guests.
  - If you name a Sanctum guard, everybody it signs in must be the same kind of user: with two
    kinds, or with a staff guard in `sanctum.guard`, equal ids are still mixed up.
  - If middleware changes your default guard, per tenant for example, set
    `fancy-compliance.guard` in the same place.
  - If you had several guards, look in the ledger for rows whose user did not decide or sign
    in at that time. Sign-in links have the action `link`.

### Added

- `fancy-compliance.login_guards`: the guards whose sign-in links a guest's decision. Null
  works them out, so you only need it for a guard the package cannot place, such as a custom
  token guard without a user provider.

## [0.1.2] - 2026-11-07

### Fixed

- **The Inertia prop went missing again under Pest's in-process browser server.** 0.1.1
  pushed `ShareInertiaProps` onto the router's `web` group. In a Laravel 11+ app the HTTP
  kernel owns the groups, and its `syncMiddlewareToRouter()` rewrites the router's groups
  from its own, so the next sync dropped the middleware and the prop was absent from the
  second request on. The provider now adds it with the kernel's `appendMiddlewareToGroup()`
  when the kernel has a `web` group, and falls back to the router otherwise. The kernel
  skips a middleware the group already has, so a host that also declares it gets one entry.
  **Consumer action:** none. If you worked around 0.1.1 by declaring `ShareInertiaProps` in
  `bootstrap/app.php`, you can keep it or remove it.

## [0.1.1] - 2026-11-07

### Fixed

- **The Inertia prop is shared on every request, so Octane keeps it.** The provider shared
  `fancyCompliance` once, in `boot()`. Inertia's `ResponseFactory` is a singleton, and
  long-lived servers (Octane, an in-process Pest browser server) flush its shared props
  between requests, so from the second request the client got no prop and
  `useConsentController` threw on `undefined.routes`. A new middleware,
  `FancyCompliance\Http\ShareInertiaProps`, now shares it per request and is pushed onto
  the `web` group. The boot-time share stays for routes outside `web` on a classic server.
  **Nothing to do** unless your Inertia pages live outside the `web` group and you run
  Octane: then add `ShareInertiaProps::class` to that group. `inertia.share` and
  `inertia.key` work as before.

## [0.1.0] - 2026-11-05

### Added

- **Consent categories from config.** Keys, label and description translation keys, and
  purposes. `necessary` is always present and always required, whatever the config says.
  English text ships for the defaults (`necessary`, `analytics`, `marketing`).
- **An append-only consent ledger** (`fancy_compliance_consents`): one row per decision,
  withdrawal or login link, with the subject (user id, or the SHA-256 of a random guest
  token), granted and refused categories, policy version, source and time. The model
  refuses updates and deletes. No IP address or user agent is stored.
- **Guests** are identified by a random token in an HttpOnly first-party cookie, set only
  after their first decision. On login, a guest's decision is appended to the user unless
  the user has a newer one.
- **Re-consent on a new `policy_version`.**
- **The server gate:** `Consent::allows()`, the `ConsentGate` contract, the
  `consent:<category>[,drop]` middleware and the `@consent` Blade block. Unknown
  categories fail closed.
- **Props for the UI**, shared with Inertia as `fancyCompliance` when Inertia is installed,
  printed by `@fancyComplianceProps` on Blade pages, and served by
  `GET /fancy-compliance/consent`. `POST /fancy-compliance/consent` and
  `POST /fancy-compliance/consent/withdraw` record and withdraw, in the host's `web` group.
  Input is bounded and validated against the configured categories.
- **`fancy-compliance:prune`**, off by default: ledger rows are kept because they are the
  evidence of consent. Never removes a subject's latest row.
- Tests: Pest 5 on a hand-built Laravel 13 kernel, no testbench. `laravel/framework` is a
  dev dependency under the estate's carve-out for the framework a package integrates with.

**Consumer action:** new package. Install, migrate, and add a throttle to
`fancy-compliance.routes.middleware`; rate limiting is the host's.
