# PulseOps Testing Guide

PulseOps separates fast **SQLite in-memory** unit/feature tests from isolated **MariaDB** application, multi-process concurrency, and runtime tests, plus standalone **SDK** and **frontend JavaScript** suites.

> **Safety Warning:** Never run automated database, concurrency, or runtime tests against a development or production database. MariaDB tests require the dedicated isolated `pulseops_testing` database and restricted `pulseops_test` account enforced by `MariaDbTestSafetyGuard`.

---

## Test Suites & Commands

### 1. Default Application Suite (SQLite In-Memory)
Uses `phpunit.xml` with isolated SQLite in-memory storage:

```bash
php artisan test
```

### 2. Isolated MariaDB Suites (`phpunit.mariadb.xml`)
Requires:
- Ignored local `.env.testing` pointing to `pulseops_testing` (`127.0.0.1:3306`) with restricted account `pulseops_test` (no privileges on `pulseops`).
- Explicit opt-in environment variable: `PULSEOPS_MARIADB_TESTING=1`.

On Windows PowerShell:

```powershell
$env:PULSEOPS_MARIADB_TESTING = '1'
vendor/bin/phpunit -c phpunit.mariadb.xml --testsuite Unit,Feature
vendor/bin/phpunit -c phpunit.mariadb.xml --testsuite Concurrency
vendor/bin/phpunit -c phpunit.mariadb.xml --testsuite Runtime
```

On Bash:

```bash
PULSEOPS_MARIADB_TESTING=1 vendor/bin/phpunit -c phpunit.mariadb.xml --testsuite Unit,Feature
PULSEOPS_MARIADB_TESTING=1 vendor/bin/phpunit -c phpunit.mariadb.xml --testsuite Concurrency
PULSEOPS_MARIADB_TESTING=1 vendor/bin/phpunit -c phpunit.mariadb.xml --testsuite Runtime
```

> Run these suites **sequentially** rather than in parallel to avoid cross-suite CPU/IO contention.

### 3. Standalone Laravel SDK Suite

```bash
cd packages/pulseops/laravel-sdk
vendor/bin/phpunit
```

### 4. Frontend JavaScript Tests (Node Built-in Test Runner)

```bash
node --test tests/Frontend/*.test.mjs
```

Covers:
- `realtimeClient.test.mjs` (verified-user gating, reference-counted subscriptions, stale entry isolation, idempotent logout teardown)
- `realtimeScheduler.test.mjs` (debouncing, coalescing, throttling, visibility deferral, global form protection)
- `dashboardDataAdapter.test.mjs` (`Hourly`/`Daily` granularity formatting and period normalization)

### 5. Build & Patch Hygiene Checks

```bash
npm run build
git diff --check
```

---

## Database Safety Guard (`MariaDbTestSafetyGuard`)

Before migrations, fixtures, or multi-process workers execute against MariaDB, `MariaDbTestSafetyGuard::assertCliSafe()` verifies fail-closed that:
1. `APP_ENV` is `testing`.
2. `PULSEOPS_MARIADB_TESTING=1` is explicitly set.
3. Database driver is `mysql`, host/port match `127.0.0.1:3306`, and no `DB_URL`/socket override bypasses isolation.
4. Actual connected PDO database is `pulseops_testing` and connected account matches `pulseops_test`.
5. The test account has no access to the development `pulseops` database.

---

## Dated Acceptance Snapshot (PHASE-7E.7 — 2026-12-26)

This snapshot reflects the exact sequential V1 acceptance run executed on PHP `8.2.12` / MariaDB `10.4.32` / Laravel `12.x`:

| Suite | Result | Assertions / Notes |
| --- | :---: | --- |
| SQLite Application (`php artisan test`) | `228 passed` (`0 failed`, `0 skipped`) | `1,813` assertions (`9.39s`) |
| MariaDB Unit & Feature (`phpunit.mariadb.xml`) | `228 passed` (`0 failed`, `0 skipped`) | `1,813` assertions (`15.77s`) |
| MariaDB Concurrency (`phpunit.mariadb.xml`) | `5 passed` (`0 failed`, `0 skipped`) | `1,655` assertions, `90/90` synchronized races (`01:07.06`) |
| MariaDB Runtime (`phpunit.mariadb.xml`) | `6 passed` (`0 failed`, `0 skipped`) | `143` assertions (`20.57s`) |
| Standalone Laravel SDK (`vendor/bin/phpunit`) | `32 passed` (`0 failed`, `0 skipped`) | `179` assertions (`0.71s`) |
| Frontend Node Tests (`tests/Frontend/*.test.mjs`) | `19 passed` (`0 failed`, `0 skipped`) | `2.08s` |
| Production Build (`npm run build`) | **PASS** | `8.59s` (Rollup >500 kB info notice on `Dashboard`) |
| Patch Integrity (`git diff --check`) | **PASS** | Exit `0` |

- **Distinct automated tests:** `290`
- **Total executions across SQLite + MariaDB engines:** `518`

*Note: These figures are a dated acceptance snapshot, not a permanently guaranteed count.*

---

## Automated vs. Controlled Runtime / Browser Acceptance

In addition to automated PHPUnit/Node suites, V1 acceptance exercised:
- **Live SDK HTTP integration:** An independent Laravel `12.78.0` HTTP consumer (`running_in_console: false`) sending real HTTP exceptions with allowlisted headers and synthetic secrets to `pulseops_testing`.
- **Live Browser & Reverb acceptance:** Real Chromium sessions covering authentication, email verification, project/key lifecycle, error tracking & scrubbing, monitor state transitions, incident lifecycle, notifications, dashboard analytics, Reverb disconnect/reconnect reconciliation, dirty-form protection during outage, responsive viewports (`1440x900`, `768x1024`, `390x844`), and simultaneous two-account isolation.

Controlled/mocked boundaries:
- Email verification and alerts used `MAIL_MAILER=log` (no live external SMTP).
- Uptime checks and webhook deliveries used controlled transports / mocked targets (no probes to third-party public endpoints).

---

## Final Release Smoke & Owner Browser Storage Verification (PHASE-7F.5-C — 2026-12-26)

Following dependency reconciliation (`React 18.3.1`, `@inertiajs/react 2.3.29`, `inertiajs/inertia-laravel 2.0.28`, `axios 1.23.0`, `npm audit`: `0` vulnerabilities, MIT License):
- **Automated smoke check (`pulseops_testing` + Reverb):** Login, authenticated Reverb connection (`POST /broadcasting/auth` → `200`, green `Live` badge), project creation, API key reveal/consume/rotate, reload/Back/Forward non-reexposure, dashboard filters (`24h`/`7d`/`30d` + project), and clean logout passed with `0` console errors, `0` WebSocket errors, and `0` HTTP `>= 400` responses.
- **Owner-performed manual DevTools storage verification:** Passed across all 6 scenarios (creation/consumption, rotation/consumption, reload, Back, Forward, logout/login). No plaintext `plx_live_` prefix was detected in `localStorage`, `sessionStorage`, or `window.history.state`. *(This verifies those specific browser storage/history surfaces only; it does not claim exhaustive protection against all possible secret-leakage mechanisms.)*
