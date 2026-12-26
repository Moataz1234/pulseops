<p>
  <img src="docs/assets/pulseops-logo.svg" alt="PulseOps" height="44" />
</p>

# PulseOps

PulseOps is a self-hosted Application Reliability Platform built as a Laravel 12 modular monolith with an Inertia.js + React 18 frontend and a companion Laravel SDK. It unifies **error tracking**, **uptime monitoring**, **incident correlation**, **multi-channel alerting**, and **operational analytics** without relying on paid SaaS dependencies.

![PulseOps Dashboard Overview](docs/screenshots/01-dashboard.png)

---

## Problem Statement

Small engineering teams and self-hosted deployments frequently scatter reliability signals across disconnected tools: exception logs in one place, HTTP uptime checks in another, and manual outage notes elsewhere. PulseOps brings those signals into a single owner-scoped database and correlates repeated exceptions and monitor failures into a shared incident lifecycle with real-time UI updates.

---

## Key Features

- **Project & API Key Management** — ULID-based projects with session authentication, email verification (`MustVerifyEmail`), ownership policies, SHA-256 hashed API keys, one-time plaintext reveal/consumption, and atomic key rotation.
- **Error Tracking & Ingestion** — Authenticated `POST /api/v1/ingest` endpoint with 256 KiB payload limit, recursive sensitive-data scrubbing, async database-queue processing, deterministic SHA-256 fingerprinting, atomic issue grouping, and issue detail views with stack traces and request context.
- **Uptime Monitoring** — Scheduled `GET`/`HEAD` HTTP/HTTPS checks with SSRF protection (private/loopback/link-local/metadata IP blocking, DNS pre-resolution, IP pinning, disabled redirects), check history, response-time tracking, pause/resume controls, and 2-failure hysteresis (`pending` → `degraded` → `down` → `healthy`).
- **Incident Correlation & Management** — Multi-source incidents (`monitor` and `error_issue`), rolling-window exception spike detection, idempotent timeline events, manual acknowledgement, notes, manual resolution, and automatic monitor recovery resolution.
- **Alerting & Notifications** — Transactional notification outbox with claim tokens, retry backoff, and delivery history across **In-App**, **Email**, and **HMAC-signed Webhooks** (with SSRF protection and encrypted secrets).
- **Dashboard & Analytics** — Owner-scoped overview with project and period filters (`24h`, `7d`, `30d`), UTC hourly/daily granularity, current-state vs. period metrics, MTTR, observed check success rate, average successful-check latency, project health table, and recent activity feed.
- **Real-Time WebSockets** — Laravel Reverb + Laravel Echo private channels (`user.{userId}`, `project.{projectId}`) with multi-tab synchronization, automatic reconnect reconciliation, and dirty-form reload protection.
- **Standalone Laravel SDK** — Local Composer package (`packages/pulseops/laravel-sdk/`) for automatic and manual exception capture with client-side scrubbing, strict allowlisted HTTP context, bounded response reception, and failure isolation.
- **Conservative Data Retention** — Opt-in UTC pruning command (`pulseops:prune`, disabled by default) with dry-run reporting and bounded batch deletions.

---

## Technology Stack

| Layer | Technology |
| --- | --- |
| Backend | PHP `^8.2` (verified on `8.2.12`), Laravel `12.x` |
| Auth & Authorization | Laravel Breeze (session auth, `MustVerifyEmail`), Laravel Policies |
| Frontend | Inertia.js (server adapter `inertiajs/inertia-laravel` `2.0.28`, React client adapter `@inertiajs/react` `2.3.29`), React `18.3.1` (pure `.jsx`, no TypeScript), Tailwind CSS, Lucide React, Recharts `3.x` |
| Database | MySQL / MariaDB (`10.4.32` verified locally); SQLite in-memory supported for unit/feature tests |
| Queue / Cache / Session | Laravel `database` driver (MVP default; `laravel/horizon` is installed but dormant without Redis) |
| Real-Time | Laravel Reverb (`^1.14`), Laravel Echo (`^2.6.3`), `pusher-js` (`^8.6.0`) |
| Companion SDK | `pulseops/laravel-sdk` (`packages/pulseops/laravel-sdk/`, local Composer path package) |
| Build Tooling | Vite `7.x`, `laravel-vite-plugin`, Axios `1.23.0` (`npm audit`: `0` vulnerabilities) |

---

## Screenshots

### Analytics Trends

![PulseOps Dashboard Analytics Trends](docs/screenshots/13-dashboard-analytics.png)

| Error Tracking | Error Details (Scrubbed Context & Stack Trace) |
| --- | --- |
| ![Error Tracking](docs/screenshots/03-error-tracking.png) | ![Error Details](docs/screenshots/04-error-details.png) |

| Monitor Details & History | Correlated Incident Timeline |
| --- | --- |
| ![Monitor Details](docs/screenshots/06-monitor-details.png) | ![Incident Timeline](docs/screenshots/08-incident-timeline.png) |

**Mobile Views**

<p>
  <img src="docs/screenshots/11-mobile-dashboard.png" alt="Mobile Dashboard" width="240" />
  <img src="docs/screenshots/12-mobile-incidents.png" alt="Mobile Incidents" width="240" />
</p>

All 13 captured views are stored under [docs/screenshots/](docs/screenshots/) (including dashboard overview, analytics trends, projects, monitors list, incidents list, notifications, and notification settings).

---

## Architecture Overview

PulseOps runs as a single Laravel monolith with background processes for asynchronous telemetry processing, scheduled checks, and WebSocket broadcasting:

```mermaid
flowchart LR
    SDK["External Laravel App<br/>(pulseops/laravel-sdk)"] -->|POST /api/v1/ingest| API["IngestController"]
    API -->|Queue Job| DB[("MySQL / MariaDB<br/>(Data, Jobs, Cache, Sessions)")]
    SCH["Laravel Scheduler<br/>(schedule:run)"] -->|Every Minute / Daily| DB
    WRK["Queue Worker<br/>(queue:work database)"] <--> DB
    WRK -->|SSRF-Guarded HTTP| EXT["Monitored URLs &<br/>Webhook Receivers"]
    WRK -->|After-Commit Events| REV["Laravel Reverb<br/>(WebSocket Server)"]
    UI["React 18 + Inertia.js<br/>Browser Client"] <-->|HTTPS / Inertia| APP["PulseOps Web App"]
    APP <--> DB
    REV <-->|Private Channels| UI
```

See [ARCHITECTURE.md](ARCHITECTURE.md) for detailed component diagrams, transaction boundaries, security rules, and engineering trade-offs, and [docs/DATABASE.md](docs/DATABASE.md) for the complete schema and ER diagrams.

---

## Real-World Engineering Challenges Addressed

- **MariaDB Deadlock Remediation (`1213`)** — Resolved InnoDB gap-lock and secondary-index lock-ordering deadlocks during concurrent duplicate error ingestion and manual incident resolution racing monitor telemetry (verified across `90/90` synchronized multi-process MariaDB races).
- **Idempotency Across Retries** — Enforced at the database layer via `ErrorEvent.id` primary keys, unique `(project_id, fingerprint)`, unique `incidents.dedup_key`, unique `(incident_id, idempotency_key)` timeline events, unique `(timeline_event_id, channel)` delivery outbox rows, and unique `claim_token` locks.
- **SSRF Defense in Depth** — Both uptime checks and webhook deliveries block private, loopback, link-local, multicast, CGNAT, and cloud metadata IPv4/IPv6 ranges, resolve DNS before connecting, pin validated IPs at the transport layer, and disable automatic redirects.
- **Real-Time Safety & Dirty-Form Protection** — Broadcasts are dispatched strictly after outer database transactions commit, isolated behind a failure circuit breaker, and coordinated on the frontend with debounced partial Inertia reloads that pause while a user has unsaved form edits.
- **Clean WebSocket Logout Teardown** — Removed deferred `pusher-js` `leave()` calls immediately preceding `disconnect()` to eliminate `CLOSING/CLOSED` socket errors on logout.

---

## Quick Start

For full step-by-step instructions (including fresh setup vs. existing database updates and troubleshooting), see [docs/INSTALLATION.md](docs/INSTALLATION.md).

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm run build
```

Run the required runtime processes in separate terminals for full local functionality:

```bash
# 1. Web server
php artisan serve

# 2. Database queue worker
php artisan queue:work database --sleep=1 --tries=3 --timeout=75

# 3. Scheduler (local dev)
php artisan schedule:work

# 4. WebSocket server (when BROADCAST_CONNECTION=reverb)
php artisan reverb:start --host=127.0.0.1 --port=8080
```

Configure `DB_*`, `BROADCAST_CONNECTION=reverb`, `REVERB_*`, `VITE_REVERB_*`, and `MAIL_MAILER=log` in `.env` based on [.env.example](.env.example). Never commit `.env` or `.env.testing`.

---

## Laravel SDK Integration

`pulseops/laravel-sdk` is included as a local Composer path package inside [packages/pulseops/laravel-sdk/](packages/pulseops/laravel-sdk/) and has not been published to Packagist.

```php
use PulseOps\LaravelSdk\Facades\PulseOps;

try {
    $this->processOrder();
} catch (\Throwable $e) {
    PulseOps::captureException($e, ['order_id' => 42]);
    throw $e; // WeakMap deduplicates this instance in automatic reporting
}
```

See [packages/pulseops/laravel-sdk/README.md](packages/pulseops/laravel-sdk/README.md) for installation, environment variables, scrubbing defaults, timeout bounds, and response-size protection.

---

## Testing Overview

PulseOps includes automated suites across SQLite, isolated MariaDB (`pulseops_testing` with `MariaDbTestSafetyGuard`), multi-process concurrency, runtime scheduling, the standalone SDK, and frontend JavaScript:

- **Snapshot (PHASE-7E.7 acceptance run):** `290` distinct automated tests (`518` executions across SQLite and MariaDB), `90/90` synchronized MariaDB concurrency races, live SDK HTTP web-request verification, and live browser + Reverb acceptance — all passing.

See [docs/TESTING.md](docs/TESTING.md) for exact commands, safety guards, and environment isolation requirements.

---

## Security & Privacy Considerations

- Plaintext project API keys are never persisted in the database; only SHA-256 hashes (`api_key_hash`) and public prefixes (`api_key_prefix`) are stored.
- Error payloads undergo recursive scrubbing (`SensitiveDataScrubber`) both on the SDK side (when used) and server-side prior to persistence, replacing sensitive keys with `[SCRUBBED]`.
- Webhook secrets are stored encrypted (`project_notification_settings.webhook_secret`) and payloads are HMAC-signed (`WebhookSignatureService`).
- Private Reverb channels enforce authenticated, email-verified canonical user ID matching and `ProjectPolicy` ownership checks.
- Outbound HTTP requests for uptime checks and webhooks enforce strict SSRF protections and disallow automatic redirects.

---

## Known Limitations

- **Single-node MVP infrastructure:** Uses database-backed queues, cache, and sessions. High sustained ingestion throughput requires migrating queues/cache to Redis (and optionally activating the already-installed `laravel/horizon` package on Linux).
- **SDK distribution:** Tested via local Composer path repository; not yet published to Packagist.
- **External integrations:** Automated and local acceptance tests use `MAIL_MAILER=log` and controlled HTTP transports. Live external SMTP delivery, public HTTPS webhook receivers, and public uptime target checks remain unverified against third-party hosts.
- **Browser storage inspection:** Manual DevTools verification confirmed zero plaintext `plx_live_` prefixes in `localStorage`, `sessionStorage`, or `window.history.state` across creation, consumption, rotation, reload, Back/Forward, and logout/login (scoped to those browser surfaces).
- **Conservative retention:** `RETENTION_ENABLED` defaults to `false`. Only `monitor_checks`, `read_notifications`, and `expired_cache` are prunable in V1; `error_events`, `notification_deliveries`, and `failed_jobs` are intentionally deferred to preserve idempotency and recovery.
- **Deferred minor items:** Form-time encoded IP host validation (`PO-7D-03`, mitigated by runtime SSRF blocking), concurrent project slug retry (`PO-7D-05`, protected by DB unique constraint), duplicate `package.json` keys (`PO-7D-06`), and Vite chunk-size notice on the Recharts `Dashboard` bundle (`549.68 kB` raw / `153.09 kB` gzip).
- **Theme:** V1 ships in dark theme only without a light/dark toggle.

---

## Documentation

- [ARCHITECTURE.md](ARCHITECTURE.md) — System design, data flows, Mermaid diagrams, security rules, and engineering trade-offs.
- [docs/DATABASE.md](docs/DATABASE.md) — Schema reference, constraints, indexes, retention notes, and ER diagrams.
- [docs/INSTALLATION.md](docs/INSTALLATION.md) — Reproducible local installation, process setup, and troubleshooting.
- [docs/TESTING.md](docs/TESTING.md) — Automated suites, MariaDB safety guard, concurrency testing, and acceptance snapshot.
- [packages/pulseops/laravel-sdk/README.md](packages/pulseops/laravel-sdk/README.md) — Companion Laravel SDK guide.

---

## Future Roadmap (V2 Candidates)

- Redis + Laravel Horizon activation for high-throughput queue workloads.
- Multi-user teams, organizations, and role-based access control.
- Additional notification channels (e.g., Telegram Bot API, Slack, Discord).
- Light/Dark theme toggle and Recharts code-splitting.
- Manual notification delivery retry and archival/idempotency ledgers enabling `error_events` retention.
- Publishing `pulseops/laravel-sdk` as a standalone repository / package.

---

## License

PulseOps is open-sourced software licensed under the [MIT License](LICENSE). Third-party packages retain their respective licenses.
