# particle-academy/fancy-compliance

Consent for Laravel apps: host-defined categories, an append-only consent ledger
per user and per guest, withdrawal, re-consent when your policy changes, and a
server gate other packages check before they collect anything.

The UI is [`@particle-academy/fancy-compliance-ui`](https://github.com/Particle-Academy/fancy-compliance-ui):
a banner, a preferences dialog and script gating, built from react-fancy.

**Scope: consent, consent history, retention, self-service data export and
staged deletion.** These are mechanisms that can support your obligations, not
a promise that you meet them: that depends on your jurisdiction, your data and
your processes. Have it reviewed by a lawyer before relying on it.

- PHP `^8.4`, Laravel 13.
- No dependencies beyond the Laravel components it integrates with.
- Inertia is optional: the props are shared when `inertiajs/inertia-laravel` is installed.

<!-- fancy-agents-note:start -->
> **For agents.** This package is listed on the Fancy MCP catalog server at
> `https://ui.particle.academy/mcp` (streamable HTTP, no API key; MCP id `fancy-ui`),
> with install commands and docs, alongside the rest of the kit. How an agent
> installs and uses this package is in [AGENTS.md](https://github.com/Particle-Academy/fancy-compliance/blob/main/AGENTS.md).
<!-- fancy-agents-note:end -->

## Install

```bash
composer require particle-academy/fancy-compliance
php artisan migrate
php artisan vendor:publish --tag=fancy-compliance-config   # optional
php artisan vendor:publish --tag=fancy-compliance-lang     # optional, to translate
```

The migrations run from the package; there is nothing to publish. An app that published the
consent migration under 0.1 keeps its copy, and that copy is the one that counts.

SQL Server is not supported: its unique indexes allow only one null, and the tables rely on
many (one open export and one open erasure per person).

The service provider and the `Consent` facade are auto-discovered.

## Categories

Categories are yours, in `config/fancy-compliance.php`:

```php
'categories' => [
    'necessary' => ['label' => 'fancy-compliance::categories.necessary.label', 'description' => '...', 'purposes' => ['...']],
    'analytics' => ['label' => 'consent.analytics.label', 'description' => 'consent.analytics.description', 'purposes' => ['consent.analytics.usage']],
],
```

- A key is a short lowercase identifier (`^[a-z][a-z0-9_-]{0,31}$`), at most 32 categories.
- `label`, `description` and every purpose are **translation keys**. The server resolves
  them for the current locale and sends both the key and the text; the UI uses your
  messages first, then the server's text, then its own English.
- **`necessary` always exists and can never be refused.** It is added if you leave it out,
  and a config that marks it optional is overruled. Keep it to what the site cannot work
  without, which includes the consent cookie itself.

## The ledger

One row per decision in `fancy_compliance_consents`:

| column | what |
|---|---|
| `subject_type`, `subject_id` | `user` + the auth identifier, or `guest` + the SHA-256 of the guest token |
| `action` | `decision`, `withdrawal`, or `link` (a guest's decision carried over at login) |
| `granted`, `refused` | JSON lists of category keys; every optional category is in one of the two |
| `policy_version` | the version the person was shown |
| `source` | `banner`, `preferences`, `api`, or `login` (for `link` rows) |
| `linked_from` | for `link` rows, the guest subject the decision came from; `shared` on a guest row of a browser two accounts used, once one of them was erased |
| `created_at` | when |

- **Append-only.** A withdrawal is a new row, never an edit. The model refuses `save()`
  on an existing row and `delete()`.
- **Current state is the latest row per subject.**
- **No IP address and no user agent are stored**, raw or hashed. Neither is needed to show
  what someone chose, and both are personal data.
- **Guests** get a random token in a first-party, HttpOnly cookie
  (`fancy_compliance_subject`), set only once they decide. The cookie exists to remember
  the decision, including a refusal, so it is strictly necessary and needs no consent of
  its own. The ledger stores only the token's hash.
- **On login**, a guest's decision is appended to the user as a `link` row, unless the user
  already has a newer decision of their own. The guest rows are left as they are.
- **A new policy version requires re-consent.** Change `policy_version` (or
  `FANCY_COMPLIANCE_POLICY_VERSION`) and every earlier decision stops being current: the
  banner shows again and only `necessary` is allowed until the person decides.

### Retention: kept by default, on purpose

`retention.days` is `null`, which keeps every row. A consent record is your evidence that
you had consent, and of what the person was told; delete it and you can no longer show
either. If your counsel sets a period, set the days and schedule the command:

```php
Schedule::command('fancy-compliance:prune')->daily();
```

Pruning never deletes a subject's latest row, because that row is their current state.

## The server gate

```php
use FancyCompliance\Facades\Consent;

if (Consent::allows('analytics')) {
    // collect
}
```

- `Consent::allows($category, $request = null)`: `necessary` is always true; an unknown
  category is **false** (fail closed); anything else needs a current decision granting it.
- Middleware: `consent:analytics` answers `403 {"error":"consent_required"}` until consent;
  `consent:analytics,drop` answers `204` instead, for beacons and batches.
- Blade: `@consent('analytics') <script src="..."></script> @endconsent`.
- Other packages should type-hint `FancyCompliance\Contracts\ConsentGate`, a read-only
  interface with one method, so they can bind their own fallback when this package is not
  installed.

**The guest cookie must be readable where you gate.** In the `web` group, EncryptCookies
decrypts it. On a route outside that group, add `fancy_compliance_subject` to
EncryptCookies' exceptions, or every guest reads as undecided and is refused. That fails
closed, but collects nothing.

## For the UI

`Consent::props()` is what the UI renders from:

```json
{
  "policyVersion": "1",
  "categories": [{ "key": "analytics", "label": "...", "labelText": "Analytics", "description": "...", "descriptionText": "...", "purposes": [{ "key": "...", "text": "..." }], "required": false }],
  "consent": { "granted": ["necessary", "analytics"], "refused": ["marketing"], "policyVersion": "1", "decidedAt": "2026-11-05T12:00:00Z", "source": "banner", "current": true },
  "needsConsent": false,
  "routes": { "show": "/fancy-compliance/consent", "record": "/fancy-compliance/consent", "withdraw": "/fancy-compliance/consent/withdraw" }
}
```

- **Inertia:** shared as `fancyCompliance` (`inertia.key`, or `inertia.share => false`).
  It is shared on every request by `FancyCompliance\Http\ShareInertiaProps`, which the
  package pushes onto your `web` group.
  - **Octane and other long-lived processes** (an in-process Pest browser server, say)
    serve many requests from one booted app and flush Inertia's shared props between them,
    so a share made once at boot is gone from the second request. The middleware is what
    keeps the prop there. If your Inertia pages are served from a group other than `web`,
    add `ShareInertiaProps::class` to that group yourself.
  - The package adds it through the HTTP kernel, so it survives the kernel re-syncing its
    groups onto the router. To declare it yourself instead (Laravel 11+, `bootstrap/app.php`):

    ```php
    ->withMiddleware(fn ($m) => $m->web(append: [\FancyCompliance\Http\ShareInertiaProps::class]))
    ```

    Declaring it as well is harmless: the kernel keeps one entry, and a second run in the same
    request only re-shares the same closure.
- **Blade pages:** `@fancyComplianceProps` prints it as
  `<script type="application/json" id="fancy-compliance-props">`, with every `<`, `>`, `&`
  and quote escaped.
- **Routes**, in your `web` group so your CSRF protection applies:
  - `GET  /fancy-compliance/consent`: the props.
  - `POST /fancy-compliance/consent` `{"granted": ["analytics"], "source": "banner"}`: a
    decision. Every optional category not in `granted` is recorded as refused.
  - `POST /fancy-compliance/consent/withdraw` `{"categories": ["analytics"], "source": "preferences"}`:
    a withdrawal (all optional categories when `categories` is absent).
  - Bad input is a `422 {"error": "<code>"}` and nothing is written: `invalid_input`
    (not a list, more than 32 entries, an entry over 32 characters), `unknown_category`,
    `invalid_source`, `necessary_not_refusable`.

**Rate limiting is yours.** The routes add no throttle, because the right limit depends on
your traffic. Add one in `routes.middleware`, for example `['web', 'throttle:30,1']`.

## Agents

Agents may read consent state but never record or withdraw consent for a person; this
package ships no agent tool that writes. The rule for agents is in [AGENTS.md](./AGENTS.md).

## Several guards

One guard says whose consent this is: `fancy-compliance.guard`, or the default guard your app
boots with when that is null. With it null, people signed in another way, such as by API token,
count too when they come from the same user table. Consent, history, exports and erasures all
use the same answer, also on a page behind `auth:admin`. Staff with a table of their own are
guests here, even with the same id as a member.

- If the people who give consent sign in on a guard that is not your default, set
  `fancy-compliance.guard` to it. Then only that guard counts.
- If token users come from a `database` provider or another model class, set
  `fancy-compliance.guard`.
- Name a Sanctum guard only if everybody it signs in is the same kind of user.
- A guest's decision is carried over when they sign in on that guard, on a session guard in
  `sanctum.guard` when it is a Sanctum guard, or on any guard with the same user table. For a
  guard the package cannot place, list the guards in `fancy-compliance.login_guards`.
- A request with an API token never passes the default re-authentication check: an export or
  erasure request answers 423. Give your own with `DataRights::confirmRecent()`.

## Consent history

A person can see every decision they made: `GET /fancy-compliance/history` (route name
`fancy-compliance.history`), or `Consent::history()` in PHP. The UI package's
`ConsentHistory` renders it.

**Nothing is served until you say who is asking.** Without a subject resolver the route
answers `404 {"error":"data_rights_not_configured"}`. Register one in a service provider;
nothing here assumes a `users` table, an `id` column or a Gate ability:

```php
use FancyCompliance\DataRights\DataSubject;
use FancyCompliance\DataRights\SubjectKeys;
use FancyCompliance\Facades\DataRights;

// Who is asking. Return null when nobody is signed in.
DataRights::subjects(fn (Request $r) => $r->user()
    ? DataSubject::of('user', $r->user()->getAuthIdentifier())
    : null);

// Optional. Who may read whose history. The default allows only a subject acting
// for itself, so support staff get access only when you write this.
DataRights::authorize(fn (DataSubject $actor, DataSubject $target, string $right): bool =>
    $actor->equals($target) || ($right === 'history' && Staff::canSupport($actor)));

// Optional. Where a subject's data lives. The ledger reads the `user` key: the auth
// identifier its rows were recorded under. Without this, a subject's keys are
// [type => id], so a `user` subject reads its own rows.
DataRights::resolveFor(fn (DataSubject $s) => SubjectKeys::of(['user' => Member::find($s->id)?->auth_id]));
```

- **Several guards:** `$r->user()` in your resolver is the person consent is recorded for,
  whatever guard a middleware switched to; see [Several guards](#several-guards). Use it, not
  `Auth::user()`, which can be an admin with the same id as a member.
- **String ids on MySQL.** A case-insensitive collation (`utf8mb4_unicode_ci`, Laravel's
  default) also ignores accents, so ids that differ only by case or accent match each other: one
  person would read, and erase, the other's rows.
  Use ids that are unique without case and accents (numbers, UUIDs), or give `subject_id` in the
  consents table a binary collation such as `utf8mb4_bin`.
- **Subject keys** are strings, numbers, booleans or arrays of them; cast a UUID object to a
  string. A null key is the same as no key. When a person has no consent account at all, say
  `'user' => []`; a missing `user` key makes the ledger report a failure, because it cannot
  tell "no account" from "could not find it".

- **Own history:** `GET /fancy-compliance/history`. The authoriser is asked even then, with
  the right `history`.
- **Someone else's:** `?subject_type=user&subject_id=42`, allowed only when your authoriser
  says so; otherwise `403`.
- **Guests** read the rows of their own consent cookie and cannot name anyone else
  (`data_rights.history.guests`, on by default). No subject and no cookie is `401`.
- **Paging:** `?limit=` (default `data_rights.history.limit`, 50, capped at `max_limit`, 100)
  and `?before=<id>`. The response is `{"entries": [...], "nextBefore": 12}`; pass
  `nextBefore` as `before` for the next, older page. It is `null` on the last page.
- **Each entry:** `id`, `action`, `granted`, `refused`, `policyVersion`, `source`, `at`
  (ISO 8601 UTC), and `linked` for a guest decision carried over at login. **The subject key
  and the guest hash are never in the output.**
- Malformed `limit`, `before` or subject input is a `422`. Responses are `Cache-Control:
  no-store`. The route sits in `routes.middleware`: add your throttle there.

## Retention

One registry of retention policies and one command that runs them all:

```php
Schedule::command('fancy-compliance:retention')->daily();
```

- `--dry-run` counts and deletes nothing; `--only=<key>` (repeatable) runs some of them. An
  unknown key fails and runs nothing.
- A failing policy is reported, the others still run, and the command exits non-zero.
- **The consent ledger is the policy `fancy-compliance.ledger`**, off while
  `retention.days` is null (the default). `fancy-compliance:prune` still works: it runs that
  one policy and nothing else, exactly as before.
- `FancyCompliance\Events\RetentionPruned` (key, rows deleted per class) is dispatched after
  each real run, never after a dry run.

Register your own tables, in a service provider:

```php
use FancyCompliance\Facades\Retention;

Retention::policy('app.login-attempts',
    days: fn () => config('app.login_attempts_days'),   // read when it runs; null keeps everything
    prune: fn (CarbonImmutable $before): int => LoginAttempt::where('created_at', '<', $before)->delete(),
    count: fn (CarbonImmutable $before): int => LoginAttempt::where('created_at', '<', $before)->count(),
);
```

Days must be a whole number, 1 to 365000, or null; anything else fails the run rather than
keeping or deleting everything. A policy without `count` is skipped on a dry run, so a dry run
can never delete. A package with several windows of its own implements
`FancyCompliance\Retention\RetentionPolicy` and calls `Retention::register()`.

**These are mechanisms, not legal advice.** They can support your obligations; whether you
meet them depends on your jurisdiction, your data and your processes. Choosing a retention
period is a legal decision. Have it reviewed by a lawyer before relying on it.

## Data rights: export and staged deletion

A signed-in person can download their data and ask for it to be erased. The HTTP contract
is [`docs/data-rights-protocol.md`](docs/data-rights-protocol.md), and the UI package's
`DataExportPanel` and `AccountDeletionPanel` render it. Like history, **nothing is served
until you register a subject resolver** (see [Consent history](#consent-history)); the same
authoriser is asked, with the right `export` or `erase`.

### Where the data is: registrants

Each package that holds personal data registers a `DataRegistrant`: what to export, and how
to erase it. This package registers two of its own, first: `fancy-compliance.consents` (the
ledger) and `fancy-compliance.exports` (export records). Register your own tables the same
way, in a service provider:

```php
use FancyCompliance\DataRights\{DataRegistrant, ErasurePlan, ExportWriter, SubjectKeys};
use FancyCompliance\Facades\DataRights;

DataRights::register(new class implements DataRegistrant {
    public function key(): string { return 'app.orders'; }
    public function version(): string { return '1'; }
    public function export(SubjectKeys $k, ExportWriter $w): void {
        $id = $k->require('user');
        $w->rows('orders', Order::where('customer_id', $id)->lazyById());   // one row at a time
        $w->json('profile', ['name' => Member::findOrFail($id)->name]);
        $w->file('invoice-17.pdf', Storage::readStream('invoices/17.pdf')); // ZIP only
    }
    public function erase(SubjectKeys $k, ErasurePlan $p): void {
        $id = $k->require('user');
        $p->delete('carts', Cart::where('customer_id', $id)->delete());
        $p->anonymise('reviews', Review::where('customer_id', $id)->update(['customer_id' => null]));
        $p->retain('orders', Order::where('customer_id', $id)->count(), 'Kept for tax records.');
    }
    public function holds(SubjectKeys $k): int { return Order::where('customer_id', $k->require('user'))->count(); }
});
```

- **Read identifiers with `$k->require('...')`, never `$k->get('...')`, in a query.** `get()`
  returns null for a missing key, and `where('customer_id', null)` means `customer_id IS NULL`:
  every row that belongs to nobody in particular. `require()` throws instead, and that
  registrant is reported as failed.
- The keys are resolved when the person asks, and stored encrypted with the request. A run or
  a retry weeks later uses the same ones, so it does not matter that the account row they came
  from is gone by then. Each run asks `resolveFor()` once more and adds only names that were
  **missing** (you had not written it yet, or added a package that needs another key; an empty
  string counts as missing). A stored value is never replaced, and if your resolver fails the run
  goes on with what is stored. If any key now has another value than the stored one, the id may
  belong to somebody else by now, and nothing is added.
- **Never give the id of a deleted account to a new one.** When the id is the only key both sets
  have, this package cannot tell the two people apart, and a run could add the new person's keys
  to the old person's erasure.
  Never derive one key from another.
- Never export secrets (key material, token or OTP hashes) or other people's data.
- `erase()` runs in a transaction on the default connection, together with its saved result, so
  it happens wholly or not at all. Work outside that connection (files, another database, an
  API) does not roll back, so it must be safe to repeat. Say what you did on the plan; a `retain()` needs a reason, which the person sees. Pass
  `rekeyed: true` when the rows stay but the person was replaced by `$p->pseudonym()`.
- A hash-chained log cannot be rewritten without breaking its verification: `retain()` it,
  unchanged, with that reason.
- A package registers only when this one is installed:
  `if (class_exists(DataRegistrant::class)) { ... }`.

### Export

- `POST /fancy-compliance/exports` with `{"format": "json"}` or `"zip"` (ZIP only with
  `ext-zip`). The response is the export's status, including a `download.url` once it is ready.
- **A download needs the signed-in person AND the single-use token in that URL.** The token
  stays the same until a download spends it; reading the export after that gives the next one.
  There is no link that works without signing in, so when you tell someone their export is
  ready (`Events\ExportReady`), tell them to sign in.
- Files are encrypted with your app key on `data_rights.exports.disk` (default `local`; keep
  it private) and can no longer be downloaded after `ttl_hours` (24), or after the first
  download with `delete_after_download`. **An expired file is deleted when something runs:**
  `fancy-compliance:erasure-due`, `fancy-compliance:retention`, or the person reading their
  exports. **Schedule at least one of the two commands**, or files stay on the disk. Retention
  also deletes records older than `record_days` (30).
- If you rotate the app key, list the old one in `app.previous_keys` (`APP_PREVIOUS_KEYS`):
  exports made under it are still found, served and erased.
- Limits, all settings: one pending export per person, `per_day` (3), `max_bytes` (20 MB),
  `max_files` (1000), `list_limit` (10, how many the person is shown). A registrant that
  throws, or an export past a cap, fails the export with an `error` code; nothing half-built
  is kept.
- **Memory.** An export is written to a temporary file and encrypted in pieces. The default cap
  works at PHP's `memory_limit` of 128M even for a registrant that hands over all its rows as
  one array. For more, use `$w->rows()` with a lazy query and raise `max_bytes`; the temporary
  files need about three times the export's size of free disk space.
- **Those temporary files are not encrypted** and are deleted when the build ends. A build that
  is killed (`kill -9`, out of memory at the system's level) cannot do that, so the next build,
  and `fancy-compliance:erasure-due`, delete this package's own files
  (`fancy-compliance-export-` and 32 hex characters, in PHP's temp folder) once they are older than `pending_minutes`.
  Run your web server, queue and scheduler as one user, or they cannot delete each other's.
- A download that the disk cuts short answers `503` and keeps the file and the token; a file
  that is damaged is deleted and answers `410`.
- Set `exports.queue.enabled` to build on your queue (`Jobs\BuildExport`, which carries
  only the export id). An export still pending after `pending_minutes` (60) counts as failed
  (`timed_out`) and the person can ask again; set it above the longest your queue may lag.
- No export is made while the person's erasure is running or unfinished
  (`409 erasure_in_progress`). During the grace period exports work as usual.
- Events: `ExportRequested`, `ExportReady`, `ExportFailed`, `ExportDownloaded`.

### Staged deletion

- `POST /fancy-compliance/erasure` records a request that waits out `erasure.grace_days`
  (30; **0 runs it at once**). `POST /fancy-compliance/erasure/{id}/cancel` cancels it until
  then, touching no data.
- **Set `FANCY_COMPLIANCE_ERASURE_KEY`** (32 bytes or more, `base64:` accepted). The
  person is named in the erasure tables only by an HMAC of them with this key. Without it,
  erasure answers `503` and records nothing. Keep it stable, and back it up: a request made
  under another key is **held**. It stays pending, is not run, and the command says so and exits
  non-zero, until that key is back.
- **If the person asks again while a request is held, the old one never runs**, even when its
  key comes back: the newer request is what they last decided. The command names both and exits
  non-zero until you close the old one (below). Keep the key the newest request was made with.
- **The person sees and cancels their request whatever the erasure key is now.** It is also found
  by a hash under the app key. **Cancelling one cancels every request of theirs that is waiting**,
  so none can run later when a key comes back.
- **Schedule the executor, with `--retry`:**
  `Schedule::command('fancy-compliance:erasure-due --retry')->hourly();`
  Each registrant runs in its own transaction, and its result is saved with it. If one fails,
  the request is `partially_executed`, the others still run, the command exits non-zero, and
  the next run with `--retry` repeats only the ones that did not finish. Without `--retry`
  nothing resumes them. One bad request does not stop the others. `--dry-run` lists what is
  due and what each registrant holds.
- Two workers never run one request, and a cancel and an execution never both win. A request
  whose worker died is picked up after `erasure.stale_minutes` (60) without progress; keep that
  above the longest any one registrant takes.
- **A registrant that was there when the person asked and is not registered any more** (a
  package removed in a deploy) leaves the request `partially_executed`, named by the command
  and in the audit trail. Register it again and the next retry finishes the job.
- **A request that can never finish** (the erasure key or the app key is lost, a registrant is
  gone for good, a newer request replaced it) is ended by you, one at a time:
  `php artisan fancy-compliance:erasure-close <id> --reason="The erasure key was lost."`
  It needs no key and **erases nothing**. The request becomes `closed`, never `executed`, what
  its registrants already did stays done, and the person sees that it was closed and can ask
  again. The reason is required and kept in the audit trail, so do not name the person in it. A
  request a worker is running now is refused, and so is one that is only waiting for its day: the
  command prints its status and due date, and `--force` ends it all the same. **Run it where the
  app's own environment is set:** in a shell without the erasure key, a healthy request looks as
  if it cannot run, and is closed without `--force`. A closed request keeps the hash that finds
  it until an erasure of that person is executed; one that a newer request replaced does not.
- **The consent ledger** (`erasure.consents`): by default its rows are kept as evidence of
  consent, re-keyed to the pseudonym (`subject_type` `erased`), along with the guest rows a
  login linked; `delete` removes them instead. Choosing is a legal decision. The export holds
  the same rows. **A browser two accounts signed in from:** its guest decisions cannot be tied
  to one of them, so they are kept and exported to neither. The erasure lists them as kept, and
  the export counts them under `not_included`, both with the reason. When one of the two is
  erased, these rows are marked `shared` in `linked_from`, which names nobody, so that they are
  not taken for the other's afterwards. No later erasure removes them. Retention removes the
  older ones and keeps the browser's latest row, as it does for everybody.
- `fancy_compliance_erasures` is the audit trail: append-only, one row per step (requested,
  superseded by a newer request, cancelled, executing, each registrant with its version and counts or its failure, executed or
  partially executed, closed with its reason), naming the person only by pseudonym. A retry that
  changes nothing adds no row. A failure is recorded as the exception's
  class and SQLSTATE, never its message, which can hold the person's data; the full exception
  goes to your error reporter. `fancy_compliance_erasure_requests` holds
  each request's state; the subject is stored encrypted there only while the request can
  still run.
- Your hooks: `DataRights::blockErasure(fn (DataSubject $s) => Dispute::openFor($s->id)
  ? 'Your account has an open dispute.' : null)` refuses with a reason the member sees. It is
  asked again just before the erasure runs: a request blocked then stays pending, the command
  prints that it is blocked, and it is asked again next run;
  `DataRights::onErasureRequested(fn (DataSubject $s, string $id) => ...)` is where you lock
  the account during the grace period, if you want to (the package does not assume it).
- Limits: one unfinished request per person (`partially_executed` counts), `erasure.per_day`
  (3), `erasure.reason_max_length` (500 characters).
- Events: `ErasureRequested`, `ErasureCancelled` (one for each request a cancel ended),
  `ErasureExecuted`, and `ErasureClosed` when you close one: its subject is null when it can no
  longer be decrypted, and `results` says what was done before. **`ErasureExecuted` can
  come more than once for one request:** after the first run, and after each retry that changed
  the status or a result. Act on `$event->status === 'executed'`, which comes once, and make the
  listener queued (`ShouldQueue`): it is called inside the run, so a slow or failing one would
  hold up or stop the requests after it.
- **If your own registrant deletes the account, the person cannot sign in to read what was
  kept.** `ErasureExecuted` carries the subject, the status and `results` (what each registrant
  deleted, anonymised and kept, and why): send it to them from a queued listener, on `executed`. If you need their
  address for that, note it before the account goes, and drop it once sent.

### Re-authentication

Requesting an export or an erasure needs a recent re-authentication. **On by default**
(`data_rights.reauth.required`); turning it off is your call. Without your own check it reads
`auth.password_confirmed_at` from the session, which Laravel's `password.confirm` middleware
writes, against `reauth.window_minutes` (10). It counts only when the person asking is signed in
to that same session through a guard with the `session` driver, and never for a request with a
bearer token. In a test, sign in with `auth()->login($user)`: `actingAs()` puts nobody in the
session. Supply your own, a passkey step-up for
example, with `DataRights::confirmRecent(fn (Request $r): bool => ...)`. Without one the
routes answer `423 {"error":"reauth_required"}`; reading status, downloading and cancelling
do not ask.

**Clear the session when someone signs out.** `auth()->logout()` alone leaves
`auth.password_confirmed_at` behind, so the next person to sign in in that browser would count as
just confirmed. Call `$request->session()->invalidate()` and then
`$request->session()->regenerateToken()` after it, as Laravel's own starter kits do.

### Agents

Agents may read export and erasure status but never request an erasure or download an
export for a person (see [AGENTS.md](./AGENTS.md)).

**These are mechanisms, not legal advice.** Whether an export is complete, how long a grace
period should be, and what must be kept are legal questions that depend on your
jurisdiction, your data and your processes. Have it reviewed by a lawyer before relying on it.

## What it does not do

- Exporters and anonymisers for other packages' data: each package ships its own, in its
  own release. Until it does, register one for its tables yourself.
- An export or erasure for a guest: both need a signed-in subject.
- Backups, logs, caches, search indexes and services you send data to: an erasure reaches only
  what a registrant erases.
- Block scripts by itself: the server gate covers what your server does; the UI package
  covers scripts loaded through it. Scripts you inject outside both are not blocked.
- Rate limits, and geo rules (which jurisdictions see a banner): both are the host's.

## Testing

`composer test` runs the Pest suite; see [CONTRIBUTING.md](./CONTRIBUTING.md).

## License

MIT
