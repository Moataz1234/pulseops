# PulseOps — Architecture & Engineering Specification

## 1. Overview & Architectural Style

**PulseOps** is a self-hosted Application Reliability Platform implemented as a **Laravel 12 modular monolith** with an **Inertia.js + React 18** frontend and a standalone companion Laravel SDK (`packages/pulseops/laravel-sdk/`).

### Approved V1 Stack
- **Backend:** PHP `^8.2` (verified on `8.2.12`), Laravel `12.x`, session-based auth via Inertia.js server adapter (`inertiajs/inertia-laravel` `2.0.28`).
- **Frontend:** React `18.3.1` (**pure JavaScript `.jsx` only — no TypeScript**), Inertia React client adapter (`@inertiajs/react` `2.3.29`), Tailwind CSS, Lucide React, Recharts `3.x`, Vite `7.x`.
- **Database:** MySQL / MariaDB (`10.4.32` verified locally). All primary domain IDs use ULIDs (`char(26)`) or UUIDs (`notifications.id`) and standard Laravel `json` columns without engine-specific extensions.
- **Queues, Cache & Sessions (V1 MVP):** `database` drivers (`QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`).
  - `laravel/horizon` (`^5.52`) is installed for future Linux/Redis scaling but remains inactive during local database-queue operation.
- **Real-Time Broadcasting:** Laravel Reverb (`^1.14`) + Laravel Echo (`^2.6.3`) + `pusher-js` (`^8.6.0`).
- **Notifications:** In-App (`database` notifications), Email (`IncidentAlertMail`), and HMAC-signed Webhooks (`SecureWebhookSender`). *(External channels such as Telegram/Slack are deferred to V2.)*

---

## 2. High-Level System Architecture

```mermaid
flowchart TB
    subgraph External["Monitored Applications"]
        SDK["pulseops/laravel-sdk"]
    end

    subgraph Web["PulseOps HTTP & WebSocket Layer"]
        ING["POST /api/v1/ingest<br/>(IngestController)"]
        WEB["Web Controllers<br/>(Inertia.js Responses)"]
        AUTH["POST /broadcasting/auth<br/>(routes/channels.php)"]
        REV["Laravel Reverb<br/>(Port 8080)"]
    end

    subgraph Workers["Background Processing"]
        SCH["Laravel Scheduler<br/>(routes/console.php)"]
        Q["Database Queue Worker<br/>(queue:work database)"]
    end

    subgraph Services["Domain Services"]
        SCR["SensitiveDataScrubber"]
        MON["SecureHttpMonitorExecutor<br/>+ SsrfProtectionService"]
        INC["IncidentCorrelationService<br/>+ IncidentLifecycleService"]
        NOTIF["NotificationDispatcherService<br/>+ NotificationDeliveryService"]
        RT["RealtimeBroadcaster<br/>(After-Commit + Circuit Breaker)"]
        RET["DataRetentionPruner"]
    end

    DB[("MySQL / MariaDB<br/>(Domain, Jobs, Cache, Sessions)")]
    UI["React 18 Browser Client<br/>(useRealtimeReload + Echo)"]

    SDK -->|X-PulseOps-Key| ING
    ING --> SCR --> DB
    WEB <--> DB
    UI <-->|Session + CSRF| WEB
    UI <-->|Private Channels| REV
    REV --> AUTH

    SCH --> DB
    Q <--> DB
    Q --> MON
    Q --> INC
    Q --> NOTIF
    MON --> INC
    INC --> NOTIF
    INC --> RT
    MON --> RT
    NOTIF --> RT
    SCH --> RET --> DB
    RT -.->|Bounded HTTP| REV
```

---

## 3. Core Engineering Designs & Trade-Offs

### 3.1 Project Ownership & Authorization
- All web routes in `routes/web.php` use session authentication (`auth`), with `/dashboard` additionally enforcing `verified` (`App\Models\User` implements `MustVerifyEmail`).
- `ProjectPolicy` and `IncidentPolicy` enforce strict per-user project ownership on reads, mutations, key rotation/consumption, monitor management, incident actions, and alert settings.
- Dashboard filtering (`DashboardController`) rejects unauthorized or unknown `project_id` query parameters with `404` to avoid revealing resource existence.
- Direct route-model-bound foreign resources return `403` via policy checks; foreign notification mark-as-read queries scope to the authenticated user and return `404`.

### 3.2 API Key Lifecycle
- `CreateProjectService` and `RotateProjectApiKeyService` generate cryptographically random keys prefixed with `plx_live_`.
- Only `api_key_hash` (SHA-256) and `api_key_prefix` are stored in `projects`. Plaintext keys are never persisted or logged.
- Plaintext keys are exposed once via a session flash delivery flow and explicitly cleared via `POST /projects/{project}/consume-key`. Rotating a key atomically replaces `api_key_hash`, immediately invalidating the previous key (`401`).

### 3.3 Error Ingestion, Fingerprinting & Idempotency
```mermaid
sequenceDiagram
    participant App as External Laravel App
    participant SDK as PulseOps Laravel SDK
    participant API as IngestController
    participant Scrub as SensitiveDataScrubber
    participant Queue as jobs Table / Worker
    participant DB as MariaDB
    participant Inc as IncidentCorrelationService

    App->>SDK: Unhandled / Captured Throwable
    SDK->>SDK: WeakMap dedup + ClientScrubber + <=240 KiB cap
    SDK->>API: POST /api/v1/ingest (X-PulseOps-Key)
    API->>API: Lookup api_key_hash, check <=256 KiB & rate limit
    API->>Scrub: Recursive scrubbing ([SCRUBBED])
    API->>Queue: Dispatch ProcessIngestedErrorJob (server ingested_at)
    API-->>SDK: 202 Accepted (event_id)
    Queue->>DB: Atomic error_issues upsert + error_events insert
    DB->>Inc: Check rolling-window spike threshold
    Inc->>DB: Open/reopen incident + idempotent timeline event
```

- **Fingerprint Formula:** `hash('sha256', $projectId . '|' . $exceptionClass . '|' . $file . '|' . (int) $line)` enforced by unique index `(project_id, fingerprint)`.
- **Idempotency:** `error_events.id` uses the server-generated ULID from ingestion so replayed jobs cannot double-count `error_issues.occurrences_count`.
- **Trusted Ingestion Timestamp:** `IngestController` assigns a server-side `ingested_at` timestamp so client clock skew or queue backlog does not distort spike detection or analytics.
- **Resolved Issue Regression:** New occurrences matching a `resolved` issue transition it back to `unresolved`.
- **Queue Trade-Off:** The `database` queue avoids Redis/Docker dependencies for single-node MVP deployments. Under high sustained burst traffic, row locking on `jobs` becomes a bottleneck; switching to Redis + `laravel/horizon` is the recommended scaling path.

### 3.4 Uptime Monitoring & SSRF Protection
- `monitors` support `GET` and `HEAD` methods (default `GET`), default `interval_minutes` of `5`, default `timeout_seconds` of `10`, and statuses `pending`, `healthy`, `degraded`, `down`, and `paused`.
- Scheduled command `monitors:check-due` runs every minute (`withoutOverlapping()`), discovers due active monitors, sets `claimed_at`, and dispatches `CheckMonitorJob` (`$tries = 1`, `$timeout = 65`).
- **SSRF Controls (`MonitorUrlValidator` + `SsrfProtectionService` + `SecureHttpMonitorExecutor`):**
  - Permits `http` and `https` only; rejects embedded credentials and non-standard ports (MVP allows ports `80`/`443`).
  - Resolves hostnames prior to connecting and rejects private, loopback, link-local, CGNAT, multicast, unspecified, and cloud metadata IPv4/IPv6 ranges.
  - Pins the validated destination IP in `CurlHttpCheckTransport` to mitigate DNS rebinding and disables automatic redirects.
- **Hysteresis & State Transitions:**

```mermaid
stateDiagram-v2
    [*] --> pending
    pending --> healthy: HTTP 2xx-3xx (is_up=true)
    pending --> degraded: Failure 1
    degraded --> down: Failure 2+ (Opens Critical Incident)
    degraded --> healthy: HTTP 2xx-3xx
    down --> down: Subsequent failures (No duplicate incident)
    down --> healthy: HTTP 2xx-3xx (Auto-resolves Incident)
    healthy --> degraded: Failure 1
    healthy --> paused: Manual pause
    degraded --> paused: Manual pause
    down --> paused: Manual pause
    pending --> paused: Manual pause
    paused --> pending: Manual resume
```

- **Stale Job Protection:** Before persisting results inside a row-locked transaction, `CheckMonitorJob` re-verifies the monitor is active/unpaused and discards checks older than `last_checked_at`.

### 3.5 Incident Correlation & Lifecycle
- Incidents support **multiple sources** via the `incident_sources` join table (`source_type`: `monitor` or `error_issue`), rather than coupling an incident row to a single foreign key.
- Statuses are `open`, `acknowledged`, and `resolved` (`resolution_type`: `auto` or `manual`).
- Unique `incidents.dedup_key` prevents duplicate active incidents for the same source.
- `incident_timeline_events` record `actor_user_id`, `type`, `description`, `metadata` (JSON), and optional unique `(incident_id, idempotency_key)` for idempotent audit entries.
- **Concurrency & Deadlock Mitigation:** Both `ProcessIngestedErrorJob` and `IncidentCorrelationService` / `IncidentLifecycleService` were hardened against InnoDB `1213` deadlocks under MariaDB `REPEATABLE READ` (verified across `90/90` synchronized multi-process races).

### 3.6 Notification Outbox, Claim Tokens & Retry Lifecycle
```mermaid
flowchart LR
    INC["Incident Transition<br/>(opened / reopened / resolved)"] --> DISP["NotificationDispatcherService<br/>(Same DB Transaction)"]
    DISP -->|Unique timeline_event_id + channel| OUT[("notification_deliveries<br/>status = pending")]
    OUT --> SWEEP["notifications:process-pending<br/>(Every Minute)"]
    OUT --> JOB["DeliverNotificationJob<br/>(Claim Token Lock)"]
    SWEEP --> JOB
    JOB -->|In-App| INAPP[("notifications Table")]
    JOB -->|Email| MAIL["IncidentAlertMail"]
    JOB -->|Webhook| WH["SecureWebhookSender<br/>(SSRF + HMAC Signature)"]
    JOB -->|Success| SENT["status = sent"]
    JOB -->|Retryable Failure| RETRY["attempts < max_attempts<br/>next_retry_at backoff"]
    RETRY --> SWEEP
    JOB -->|Exhausted / Permanent| FAIL["status = failed"]
```

- **Transactional Outbox:** `NotificationDispatcherService` inserts `notification_deliveries` rows atomically with the qualifying `incident_timeline_events` row (`opened`, `reopened`, `resolved`).
- **Claim Token Protection:** Concurrent workers acquire a unique `claim_token` and `processing_started_at` timestamp before executing external side effects, preventing duplicate deliveries and enabling stale-claim recovery.
- **Webhook Security:** `WebhookUrlValidator` and `SecureWebhookSender` enforce SSRF protection, IP pinning, and disabled redirects. `project_notification_settings.webhook_secret` is encrypted at rest and tracks `webhook_config_revision` so stale queued deliveries do not send with superseded configurations.

### 3.7 Real-Time Broadcasting & Frontend Coordination
```mermaid
sequenceDiagram
    participant SVC as Domain Service / Job
    participant DB as MariaDB Transaction
    participant BRD as RealtimeBroadcaster
    participant REV as Laravel Reverb
    participant ECHO as realtimeClient.js (Echo)
    participant UI as useRealtimeReload + Inertia

    SVC->>DB: Commit state change
    DB-->>BRD: DB::afterCommit callback
    BRD->>BRD: Check circuit breaker + bounded HTTP timeouts
    BRD->>REV: Broadcast minimal invalidation payload
    REV-->>ECHO: Private channel event (user.{id} / project.{id})
    ECHO->>UI: Debounced / coalesced schedule
    alt Form is dirty (useFormProtection)
        UI->>UI: Defer reload until saved/discarded
    else Safe to reload
        UI->>UI: Partial Inertia reload (only affected props)
    end
```

- **Five Minimal Broadcast Events (`app/Events/Realtime/`):** `ErrorTrackingUpdated`, `MonitoringUpdated`, `IncidentUpdated`, `NotificationDeliveriesUpdated`, and `UserRealtimeSignal`.
- **Canonical Channel Authorization (`routes/channels.php`):** Requires verified email, strict canonical digit string comparison for `user.{userId}` / `App.Models.User.{id}`, ULID validation for `project.{projectId}`, and `ProjectPolicy::view`.
- **Origin Normalization:** `ReverbOriginNormalizer` validates explicit `REVERB_ALLOWED_ORIGINS` entries without falling back to unrestricted wildcards.
- **Failure Isolation:** `RealtimeBroadcaster` executes strictly after commit, uses bounded connection/request timeouts (`REVERB_CLIENT_CONNECT_TIMEOUT`, `REVERB_CLIENT_TIMEOUT`), and trips a cache-backed circuit breaker if Reverb is unreachable.
- **Logout Teardown:** `disconnectEcho()` clears local listener registries and calls `previousEcho.disconnect()` directly without queuing deferred `pusher-js` `leave()` frames against a closing socket.

### 3.8 Dashboard Analytics & Cache Invalidation
- `DashboardAnalyticsService` separates **current-state** metrics (independent of date range) from **period** metrics (`24h` hourly UTC, `7d`/`30d` daily UTC).
- Failed monitor checks are excluded from average successful-check latency, and `0` checks yield `null` (`N/A`) instead of `100%`.
- Legacy `error_events` with `null` `ingested_at` are excluded from period counts.
- Cached for `45` seconds per owner/filter key; urgent mutations (`dashboard_urgent` scope) invalidate affected owner cache keys immediately even if broadcasting fails.

### 3.9 Data Retention Policy (V1)
Configured in `config/retention.php` (all cutoffs in **UTC**; globally disabled by default via `RETENTION_ENABLED=false`):
- **`monitor_checks`:** Default `90` days (hard minimum `35` days).
- **`read_notifications`:** Default `90` days after `read_at` (hard minimum `7` days); unread alerts are never pruned.
- **`expired_cache`:** Default `300` seconds grace after expiration (hard minimum `60` seconds); `cache_locks` are never deleted.
- `php artisan pulseops:prune` defaults to read-only `--dry-run`. Executing deletions requires `--execute` **and** `RETENTION_ENABLED=true`. Runs daily at `03:15 UTC` via `routes/console.php` with `withoutOverlapping(30)` and an atomic cache lock.
- **Deferred from V1 pruning:** `error_events` (idempotency via ULID PK), `notification_deliveries` (outbox uniqueness and unwindowed Dashboard activity), and `failed_jobs` (operational recovery).

### 3.10 Standalone Laravel SDK (`pulseops/laravel-sdk`)
- Independently structured Composer package inside `packages/pulseops/laravel-sdk/` with zero dependency on PulseOps `App\*` namespaces.
- Enforces `WeakMap`-based per-instance deduplication, client-side scrubbing, strictly allowlisted HTTP headers (`accept`, `content-type`, `x-request-id`, `x-correlation-id`), query-string stripping, `<= 240 KiB` outbound payload cap, `BoundedResponseSink` (`16 KiB` reception limit), HTTPS-only production enforcement (loopback HTTP opt-in), disabled redirects, and complete failure isolation.
