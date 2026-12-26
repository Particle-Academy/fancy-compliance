# Using particle-academy/fancy-compliance — guide for agents

How an agent installs and uses this package in a consumer app. What the package
is, is in [README.md](./README.md). Notes for working ON this repo's code are in
[CONTRIBUTING.md](./CONTRIBUTING.md).

## Install

```bash
composer require particle-academy/fancy-compliance
php artisan migrate
php artisan vendor:publish --tag=fancy-compliance-config   # optional
php artisan vendor:publish --tag=fancy-compliance-lang     # optional, to translate
```

- The migrations run from the package and are not publishable. Do not copy them into the app;
  an app that published one under 0.1 keeps its copy.
- PHP `^8.4`, Laravel 13. The service provider and the `Consent` facade are
  auto-discovered.
- Inertia is optional: the props are shared as `fancyCompliance` when
  `inertiajs/inertia-laravel` is installed.
- The UI is the npm package `@particle-academy/fancy-compliance-ui`.

## Find it on the Fancy MCP server

The catalog server is `https://ui.particle.academy/mcp` (streamable HTTP, no API
key; MCP id `fancy-ui`). This package is the registry entry `fancy-compliance`;
find it with `search-backend-packages` (stack `php`). The UI half is
`fancy-compliance-ui` (plus `consent-banner`, `consent-gate`,
`consent-preferences`), found with `search-components`.

## API essentials

- Categories are the host's, in `config/fancy-compliance.php`. `necessary` is
  always required.
- Gate: `Consent::allows('analytics')`; middleware `consent:analytics` (403) or
  `consent:analytics,drop` (204); Blade `@consent('analytics') ... @endconsent`.
- Other packages type-hint `FancyCompliance\Contracts\ConsentGate`, a read-only
  one-method interface.
- `Consent::props()` is what the UI renders from; Blade pages print it with
  `@fancyComplianceProps`.
- Routes (in the host's `web` group): `GET|POST /fancy-compliance/consent`,
  `POST /fancy-compliance/consent/withdraw`.
- Data rights: export and staged deletion through the `DataRights` facade and
  registrants; see the README sections on data rights.

## Traps

- **An unknown category is `false`** (fail closed) and a 422 on input.
- **The guest cookie must be readable where you gate.** Outside the `web` group,
  add `fancy_compliance_subject` to EncryptCookies' exceptions, or every guest
  reads as undecided.
- **Inertia pages outside `web`** need `ShareInertiaProps::class` added to their
  group, or the prop is missing after the first request under Octane.
- **Rate limiting is the host's.** The routes add no throttle; add one in
  `routes.middleware`.
- **Erasure needs `FANCY_COMPLIANCE_ERASURE_KEY`** (32+ bytes); without it nothing
  is recorded (503).
- **Schedule `fancy-compliance:erasure-due --retry`.** It runs due erasures, resumes the ones
  that stopped, and deletes expired export files. Without `--retry` a partly finished erasure
  stays that way.
- **In a registrant, read keys with `$k->require('user')`, not `$k->get('user')`.** A null in a
  `where()` matches other people's rows.
- **Changing the erasure key holds every open request** until the old key is back. If the person
  asked again meanwhile, the old request is never run: close it. Cancelling one cancels every
  waiting request of that person.
- **Never reuse the id of a deleted account.** An erasure that is still open could be given the
  new person's keys.
- **A request that can never finish** is ended by a person who operates the app, with
  `php artisan fancy-compliance:erasure-close <id> --reason="..."`. It erases nothing and is not
  `executed`. Do not run it to make a warning go away: first fix the cause and retry. One that
  can still run is refused without `--force`; never add that for an agent's own reasons.
- **`Events\ErasureExecuted` can come more than once** for one request. Act on `status`
  `executed`, in a queued listener.
- **SQL Server is not supported**: its unique indexes allow one null.
- **Large tables:** write them with `$w->rows('orders', $query->lazyById())`. `max_bytes` is
  20 MB, which works at a `memory_limit` of 128M.
- **Several guards:** if the people who consent do not sign in on the default guard, set
  `fancy-compliance.guard`. API-token users from the same user table count without it.
  If token users come from a `database` provider or another model class, set
  `fancy-compliance.guard`.
  In a resolver use `$r->user()`, never `Auth::user()`.
- **The default re-authentication check needs the person's own session.** With an API token an
  export or erasure request answers 423: register `DataRights::confirmRecent()`. In a test, use
  `auth()->login($user)`, not `actingAs()`.
- **Sign-out must call `$request->session()->invalidate()`.** `auth()->logout()` alone keeps the
  password confirmation, and the next person to sign in in that browser would inherit it.
- **On MySQL, string ids that differ only by case or accent match each other** under the default
  collation. Use numbers or UUIDs, or a binary collation on `subject_id`.
- Re-authentication before an export or erasure request is on by default; without
  it the routes answer `423 {"error":"reauth_required"}`.

## Agents

An agent may read consent state (`Consent::allows`, `Consent::state`, the props). **An agent
must never record or withdraw consent on a person's behalf**: consent is the person's own
act, and a choice someone else made for them is not consent. The record routes are for the
person's own browser or app. This package ships no agent tool that writes, and any bridge
built on it must be read-only.

### Data rights

An agent may read export and erasure status. **An agent must never request an erasure or
download an export for a person**: the UI fences those controls, and nothing here offers an
agent tool that does either.
