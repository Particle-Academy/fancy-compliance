# Changelog

Notable changes to `particle-academy/fancy-compliance`.

**Pre-1.0: breaking changes land in MINOR releases.** Read those entries before upgrading.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

---

## [Unreleased]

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
