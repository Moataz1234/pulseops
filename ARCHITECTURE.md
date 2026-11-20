# PulseOps — Architecture & Engineering Specification

## 1. Project Overview
**PulseOps** is a 100% self-hosted, zero-subscription Application Reliability Platform. It unifies **Application Error Tracking**, **Uptime Monitoring**, and **Incident Management** by correlating exceptions and downtime into a single unified Incident Timeline.

---

## 2. Tech Stack & Environment Alignment

### Approved Stack
- **Framework & Backend:** PHP 8.2.12+, Laravel 12 (Monolith, session-based auth via Inertia).
- **Frontend:** Inertia.js + React 19 (**Pure JavaScript `.jsx` ONLY — Strictly NO TypeScript**), Tailwind CSS, shadcn/ui, Lucide Icons, Recharts.
- **Database:** MySQL / MariaDB (via XAMPP for local development; standard MySQL 8+ / MariaDB 10.4+ in production).
- **Queue & Cache Drivers (MVP):** 
  - Queue: `database` (`QUEUE_CONNECTION=database`).
  - Cache: `database` (`CACHE_STORE=database`).
  - *Note on Laravel Horizon:* `laravel/horizon` package remains installed in the repository codebase for seamless transition to Redis in Linux/VPS production deployments. During local Windows/XAMPP development, Horizon remains dormant/inactive since it requires Redis and Linux-specific extensions (`pcntl`, `posix`).
- **Real-time WebSockets:** Laravel Reverb (`BROADCAST_CONNECTION=reverb`) + Laravel Echo (pure JavaScript client).
- **External Alerting:** Telegram Bot API (Optional free alerting alongside mandatory in-app real-time alerts).
- **Infrastructure Constraints:** Zero paid external services. Docker, Redis, and PostgreSQL are **not** mandatory for local development; the application runs self-contained on Windows/XAMPP and standard VPS environments.

---

## 3. Core Database Schema (MySQL/MariaDB & Laravel-Compatible)

All primary keys use string identifiers (`id` char(26) for ULID or char(36) for UUID). All JSON structures use Laravel's standard `json` column types, ensuring cross-database compatibility without vendor-specific extensions (e.g., PostgreSQL `jsonb`).

### Tables & Columns
- **`projects`**:
  - `id`: char(26) ULID or char(36) UUID, primary key.
  - `user_id`: foreign key referencing `users.id` (cascade on delete).
  - `name`: varchar(255).
  - `slug`: varchar(255), unique.
  - `api_key_hash`: varchar(64), unique, indexed (SHA-256 hash of API key for secure lookups; plain key shown only once upon generation).
  - `api_key_prefix`: varchar(16), indexed (for UI identification e.g. `plx_live_...`).
  - `created_at`, `updated_at`: timestamps.

- **`monitors`**:
  - `id`: char(26) ULID or char(36) UUID, primary key.
  - `project_id`: foreign key referencing `projects.id` (cascade on delete).
  - `name`: varchar(255).
  - `url`: text.
  - `method`: varchar(10) (GET/POST/HEAD, default GET).
  - `interval_minutes`: integer (default 1).
  - `timeout_seconds`: integer (default 10).
  - `consecutive_failures`: integer (default 0).
  - `status`: varchar(20) (healthy/degraded/down/paused, default healthy).
  - `ssl_expires_at`: timestamp, nullable.
  - `last_checked_at`: timestamp, nullable, indexed.
  - `created_at`, `updated_at`: timestamps.

- **`monitor_checks`**:
  - `id`: bigInteger auto-increment, primary key.
  - `monitor_id`: foreign key referencing `monitors.id` (cascade on delete).
  - `status_code`: integer, nullable.
  - `response_time_ms`: integer.
  - `is_up`: boolean.
  - `error_message`: text, nullable.
  - `checked_at`: timestamp, indexed.
  - *(Pruned after 30 days via scheduled model prune).*

- **`error_issues`**:
  - `id`: char(26) ULID or char(36) UUID, primary key.
  - `project_id`: foreign key referencing `projects.id` (cascade on delete).
  - `fingerprint`: varchar(64), indexed.
  - `exception_class`: varchar(255).
  - `message`: text.
  - `file`: text.
  - `line`: integer.
  - `status`: varchar(20) (unresolved/resolved/ignored, default unresolved).
  - `occurrences_count`: integer (default 1).
  - `first_seen_at`: timestamp.
  - `last_seen_at`: timestamp, indexed.
  - **Unique constraint:** `UNIQUE KEY unique_project_fingerprint (project_id, fingerprint)` for atomic upserts without race conditions.

- **`error_events`**:
  - `id`: char(26) ULID or char(36) UUID, primary key.
  - `error_issue_id`: foreign key referencing `error_issues.id` (cascade on delete).
  - `stack_trace`: json.
  - `request_data`: json, nullable.
  - `user_context`: json, nullable.
  - `environment`: varchar(50) (default 'production').
  - `occurred_at`: timestamp, indexed.
  - *(Pruned after 30 days via scheduled model prune).*

- **`incidents`**:
  - `id`: char(26) ULID or char(36) UUID, primary key.
  - `project_id`: foreign key referencing `projects.id` (cascade on delete).
  - `monitor_id`: foreign key referencing `monitors.id`, nullable (cascade on delete).
  - `error_issue_id`: foreign key referencing `error_issues.id`, nullable (set null on delete).
  - `title`: varchar(255).
  - `severity`: varchar(20) (warning/critical).
  - `status`: varchar(20) (open/investigating/resolved, default open).
  - `started_at`: timestamp.
  - `resolved_at`: timestamp, nullable.
  - `created_at`, `updated_at`: timestamps.

- **`incident_timeline_events`**:
  - `id`: bigInteger auto-increment, primary key.
  - `incident_id`: foreign key referencing `incidents.id` (cascade on delete).
  - `type`: varchar(50) (monitor_down/exception_spike/alert_sent/monitor_recovered/manual_note).
  - `description`: text.
  - `metadata`: json, nullable.
  - `created_at`: timestamp.

- **`alert_channels`**:
  - `id`: char(26) ULID or char(36) UUID, primary key.
  - `project_id`: foreign key referencing `projects.id` (cascade on delete).
  - `type`: varchar(20) (in_app/telegram).
  - `config`: text (encrypted JSON using Laravel `encrypted:array` cast).
  - `is_active`: boolean (default true).
  - `created_at`, `updated_at`: timestamps.

---

## 4. Critical Engineering & Security Rules

### 1. Asynchronous Ingestion (`POST /api/v1/ingest`)
- **Authentication:** Validate API token using `X-PulseOps-Key` header against `hash('sha256', $plainKey)` in `projects.api_key_hash`.
- **Payload Validation:** Enforce strict payload size limit (max 256KB). Return `413 Payload Too Large` if exceeded.
- **Sensitive Data Scrubbing:** Recursively sanitize incoming parameters, headers, cookies, and environment snapshots prior to persistence. Mask blacklist keys (`password`, `password_confirmation`, `token`, `secret`, `authorization`, `cookie`, `credit_card`, `api_key`) with `[SCRUBBED]`.
- **Async Dispatch:** Push the sanitized payload to the database queue (`ProcessIngestedErrorJob`) and immediately return `202 Accepted` (target execution time: < 30ms).

### 2. Error Deduplication & Atomic Fingerprinting
- **Fingerprint Formula:**  
  `$fingerprint = hash('sha256', $projectId . '|' . $exceptionClass . '|' . $file . '|' . (int)$line);`
- **Race Condition Prevention:** Utilize the unique compound index `(project_id, fingerprint)` and execute atomic `upsert()` or `INSERT ... ON DUPLICATE KEY UPDATE` within database transactions.
- **State Transition:** If an incoming event matches a previously `resolved` issue, automatically transition the issue back to `unresolved` and mark `last_seen_at`.
- **Incident Spike Correlation:** If an error issue experiences a spike (> 10 events within 1 minute), correlate with or automatically generate a Warning/Critical Incident with a corresponding timeline event.

### 3. Uptime Checker & SSRF Protection
- **Pre-flight DNS & IP Filtering:** Before dispatching an HTTP request in `CheckMonitorJob`, resolve hostnames via `dns_get_record()` and strictly reject requests directed to:
  - Private ranges: `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`
  - Loopback: `127.0.0.0/8`, `::1`
  - Link-local / Cloud Metadata: `169.254.169.254`, `fe80::/10`
  - Carrier-grade NAT: `100.64.0.0/10`
- **Redirect Re-validation:** Disable automatic cURL redirects or intercept each redirect hop to re-verify the destination IP against the SSRF blacklist before following.
- **Hysteresis / Consecutive Failure Rule:** Require **2 consecutive failures** before transitioning a monitor to `down` and opening a Critical Incident, preventing false alarms due to transient network hiccups. On successful recovery, record `monitor_recovered` and automatically close/resolve the incident.

### 4. Queue Architecture & MVP Limitations
- **Database Queue (`QUEUE_CONNECTION=database`):** Ideal for single-node self-hosted MVP without Docker or Redis overhead.
- **Scalability Trade-off:** High-frequency error bursts will increase `jobs` table row locking and MySQL write load. For production environments handling high sustained throughput (> 100 errors/sec), switching to Redis + Laravel Horizon is recommended by updating `.env` credentials without architectural rewrites.

### 5. Real-time Broadcasting
- **Driver:** Laravel Reverb on port 8080.
- **Channels:** Authorize private channels via `routes/channels.php` (`private-project.{id}`). Verify user ownership of the project in channel authorization.
- **Client:** Laravel Echo + Pusher-js initialized once in `resources/js/echo.js` and loaded via `bootstrap.js`.

### 6. Frontend Conventions
- **Strict JavaScript:** Pure `.jsx` components only (no TypeScript).
- **UI Stack:** Tailwind CSS + shadcn/ui components, Lucide React icons, Recharts for timeline metrics.
- **State & Routing:** Inertia `useForm`, `router`, and props sharing via `HandleInertiaRequests`.
