# PulseOps Database Schema Reference

PulseOps targets **MySQL / MariaDB** (verified on MariaDB `10.4.32`) and uses **SQLite in-memory** for unit/feature tests. Domain entities use **ULID** (`char(26)`) primary keys (except `notifications.id` which uses UUID, and high-volume append tables which use auto-increment `bigint`), standard Laravel `json` columns, and explicit unique constraints for concurrency safety and idempotency.

---

## Domain ER Diagrams

### 1. Projects, Error Tracking & Uptime Monitoring

```mermaid
erDiagram
    USERS ||--o{ PROJECTS : owns
    PROJECTS ||--o{ ERROR_ISSUES : tracks
    ERROR_ISSUES ||--o{ ERROR_EVENTS : aggregates
    PROJECTS ||--o{ MONITORS : monitors
    MONITORS ||--o{ MONITOR_CHECKS : records

    USERS {
        bigint id PK
        string email UK
        timestamp email_verified_at
    }
    PROJECTS {
        ulid id PK
        bigint user_id FK
        string name
        string slug UK
        char_64 api_key_hash UK
        string api_key_prefix
    }
    ERROR_ISSUES {
        ulid id PK
        ulid project_id FK
        char_64 fingerprint
        string exception_class
        string status
        bigint occurrences_count
        timestamp last_seen_at
    }
    ERROR_EVENTS {
        ulid id PK
        ulid error_issue_id FK
        json stack_trace
        json request_data
        json user_context
        string environment
        timestamp occurred_at
        timestamp ingested_at
    }
    MONITORS {
        ulid id PK
        ulid project_id FK
        string url
        string method
        int interval_minutes
        int timeout_seconds
        string status
        boolean is_active
        timestamp claimed_at
        timestamp next_check_at
    }
    MONITOR_CHECKS {
        bigint id PK
        ulid monitor_id FK
        int status_code
        int response_time_ms
        boolean is_up
        timestamp checked_at
    }
```

### 2. Incidents & Alerting

```mermaid
erDiagram
    PROJECTS ||--o{ INCIDENTS : experiences
    INCIDENTS ||--o{ INCIDENT_SOURCES : correlates
    INCIDENTS ||--o{ INCIDENT_TIMELINE_EVENTS : audits
    USERS ||--o{ INCIDENTS : acknowledges_or_resolves
    USERS ||--o{ INCIDENT_TIMELINE_EVENTS : authors
    PROJECTS ||--|| PROJECT_NOTIFICATION_SETTINGS : configures
    PROJECTS ||--o{ NOTIFICATION_DELIVERIES : tracks
    INCIDENTS ||--o{ NOTIFICATION_DELIVERIES : triggers
    INCIDENT_TIMELINE_EVENTS ||--o{ NOTIFICATION_DELIVERIES : outbox_source

    INCIDENTS {
        ulid id PK
        ulid project_id FK
        string dedup_key UK
        string severity
        string status
        string resolution_type
        bigint acknowledged_by_user_id FK
        bigint resolved_by_user_id FK
        timestamp started_at
        timestamp resolved_at
    }
    INCIDENT_SOURCES {
        bigint id PK
        ulid incident_id FK
        string source_type
        string source_id
        string status
        timestamp triggered_at
        timestamp recovered_at
    }
    INCIDENT_TIMELINE_EVENTS {
        bigint id PK
        ulid incident_id FK
        bigint actor_user_id FK
        string type
        string idempotency_key
        json metadata
        timestamp created_at
    }
    PROJECT_NOTIFICATION_SETTINGS {
        ulid id PK
        ulid project_id FK UK
        boolean in_app_enabled
        boolean email_enabled
        boolean webhook_enabled
        text webhook_secret
        int webhook_config_revision
    }
    NOTIFICATION_DELIVERIES {
        ulid id PK
        ulid project_id FK
        ulid incident_id FK
        bigint timeline_event_id FK
        string channel
        string status
        tinyint attempts
        string claim_token UK
    }
```

---

## Core Domain Tables

### `projects`
- **Migration:** `2026_11_20_000001_create_projects_table.php`
- **Primary Key:** `id` (`ulid`)
- **Foreign Keys:** `user_id` → `users.id` (`cascadeOnDelete`)
- **Unique Constraints:** `slug`, `api_key_hash` (`char(64)` SHA-256)
- **Notes:** Plaintext API keys are never stored. `api_key_prefix` holds a non-sensitive display prefix (e.g. `plx_live_`).

### `error_issues`
- **Migration:** `2026_11_20_000002_create_error_issues_table.php`
- **Primary Key:** `id` (`ulid`)
- **Foreign Keys:** `project_id` → `projects.id` (`cascadeOnDelete`)
- **Unique Constraints:** `unique_project_fingerprint` on `(project_id, fingerprint)`
- **Indexes:** `idx_error_issues_project_status` `(project_id, status)`, `idx_error_issues_project_last_seen` `(project_id, last_seen_at)`, `last_seen_at`
- **Notes:** `status` values: `unresolved`, `resolved`, `ignored`. `occurrences_count` is `unsignedBigInteger` defaulting to `1`.

### `error_events`
- **Migrations:** `2026_11_20_000003_create_error_events_table.php`, `2026_12_03_000004_add_ingested_at_to_error_events_table.php`
- **Primary Key:** `id` (`ulid`) — server-generated at ingestion time for job replay idempotency.
- **Foreign Keys:** `error_issue_id` → `error_issues.id` (`cascadeOnDelete`)
- **JSON Columns:** `stack_trace`, `request_data` (nullable), `user_context` (nullable)
- **Indexes:** `occurred_at`, `idx_error_events_issue_occurred` `(error_issue_id, occurred_at)`, plus additive `ingested_at` index for spike/analytics queries.
- **Retention:** Intentionally **deferred** in V1 because deleting rows removes `ErrorEvent.id` replay protection.

### `monitors`
- **Migrations:** `2026_11_21_000001_create_monitors_table.php`, `2026_11_21_000003_add_claimed_at_to_monitors_table.php`
- **Primary Key:** `id` (`ulid`)
- **Foreign Keys:** `project_id` → `projects.id` (`cascadeOnDelete`)
- **Columns of Note:** `url` (`varchar(2048)`), `method` (`GET`/`HEAD`, default `GET`), `interval_minutes` (default `5`), `timeout_seconds` (default `10`), `status` (`pending`/`healthy`/`degraded`/`down`/`paused`), `is_active`, `consecutive_failures`, `consecutive_successes`, `claimed_at`, `last_checked_at`, `next_check_at`, `last_response_time_ms`, `last_status_code`, `ssl_expires_at`.
- **Indexes:** `idx_monitors_project_status` `(project_id, status)`, `idx_monitors_scheduling` `(is_active, status, next_check_at)`.

### `monitor_checks`
- **Migration:** `2026_11_21_000002_create_monitor_checks_table.php`
- **Primary Key:** `id` (`bigint` auto-increment)
- **Foreign Keys:** `monitor_id` → `monitors.id` (`cascadeOnDelete`)
- **Indexes:** `checked_at`, `idx_monitor_checks_monitor_checked` `(monitor_id, checked_at)`.
- **Retention:** Eligible for V1 pruning when `RETENTION_ENABLED=true` (`checked_at < now - 90 days` UTC, hard minimum `35` days).

### `incidents`
- **Migration:** `2026_12_03_000001_create_incidents_table.php`
- **Primary Key:** `id` (`ulid`)
- **Foreign Keys:** `project_id` → `projects.id` (`cascadeOnDelete`); `acknowledged_by_user_id` and `resolved_by_user_id` → `users.id` (`nullOnDelete`)
- **Unique Constraints:** `unique_incidents_dedup_key` on `dedup_key` (nullable) — prevents duplicate active incidents for the same source.
- **Indexes:** `idx_incidents_project_status` `(project_id, status)`, `idx_incidents_project_started` `(project_id, started_at)`, `idx_incidents_project_resolved` `(project_id, resolved_at)`.
- **Values:** `severity` (`warning`/`critical`), `status` (`open`/`acknowledged`/`resolved`), `resolution_type` (`auto`/`manual`/null).

### `incident_sources`
- **Migration:** `2026_12_03_000002_create_incident_sources_table.php`
- **Primary Key:** `id` (`bigint` auto-increment)
- **Foreign Keys:** `incident_id` → `incidents.id` (`cascadeOnDelete`)
- **Unique Constraints:** `unique_incident_source` on `(incident_id, source_type, source_id)`
- **Indexes:** `idx_incident_sources_lookup` `(source_type, source_id, status)`
- **Values:** `source_type` (`monitor`/`error_issue`), `source_id` (`varchar(36)` storing ULIDs), `status` (`active`/`recovered`/`dismissed`).

### `incident_timeline_events`
- **Migrations:** `2026_12_03_000003_create_incident_timeline_events_table.php`, `2026_12_20_000001_add_type_created_index_to_incident_timeline_events_table.php`
- **Primary Key:** `id` (`bigint` auto-increment)
- **Foreign Keys:** `incident_id` → `incidents.id` (`cascadeOnDelete`), `actor_user_id` → `users.id` (`nullOnDelete`)
- **Unique Constraints:** `unique_incident_timeline_idempotency` on `(incident_id, idempotency_key)`
- **Indexes:** `idx_timeline_incident_chronology` `(incident_id, created_at, id)`, plus `(type, created_at)` index for MTTR/analytics queries.

### `notifications`
- **Migrations:** `2026_12_03_000005_create_notifications_table.php`, `2026_12_24_000001_add_read_at_index_to_notifications_table.php` *(pending on existing dev database; verified on isolated MariaDB)*
- **Primary Key:** `id` (`uuid`)
- **Columns:** standard Laravel polymorphic `notifiable`, `type`, `data`, `read_at`, timestamps.
- **Indexes:** `idx_notifications_notifiable_read` `(notifiable_type, notifiable_id, read_at)`, plus additive `idx_notifications_read_at` (`read_at`).
- **Retention:** Only rows where `read_at IS NOT NULL AND read_at < now - 90 days` UTC are eligible (hard minimum `7` days). Unread alerts are never deleted.

### `project_notification_settings`
- **Migration:** `2026_12_03_000006_create_project_notification_settings_table.php`
- **Primary Key:** `id` (`ulid`)
- **Foreign Keys:** `project_id` → `projects.id` (`cascadeOnDelete`, unique `unique_notification_settings_project`)
- **Security:** `webhook_secret` is encrypted at rest via Laravel model cast; `webhook_config_revision` guards queued deliveries against stale config updates.

### `notification_deliveries`
- **Migration:** `2026_12_03_000007_create_notification_deliveries_table.php`
- **Primary Key:** `id` (`ulid`)
- **Foreign Keys:** `project_id` → `projects.id`, `incident_id` → `incidents.id`, `timeline_event_id` → `incident_timeline_events.id` (`cascadeOnDelete`)
- **Unique Constraints:**
  - `unique_delivery_event_channel` on `(timeline_event_id, channel)` — prevents duplicate outbox rows.
  - `unique_delivery_claim_token` on `claim_token` — prevents concurrent worker double-delivery.
- **Indexes:** `idx_deliveries_project_created` `(project_id, created_at)`, `idx_deliveries_status_retry` `(status, next_retry_at)`, `idx_deliveries_status_stale` `(status, processing_started_at)`.
- **Retention:** Intentionally **deferred** in V1 to preserve outbox uniqueness and Dashboard `recent_activity` history.

---

## Standard Laravel Infrastructure Tables

- **`users`**, **`password_reset_tokens`**, **`sessions`** (`0001_01_01_000000_create_users_table.php`)
- **`cache`**, **`cache_locks`** (`0001_01_01_000001_create_cache_table.php`) — `expired_cache` pruning removes expired `cache` entries only and never deletes `cache_locks`.
- **`jobs`**, **`job_batches`**, **`failed_jobs`** (`0001_01_01_000002_create_jobs_table.php`) — `failed_jobs` pruning is deferred in V1 for operational recovery.

---

## Pending Migration Note

Migration `2026_12_24_000001_add_read_at_index_to_notifications_table.php` (`idx_notifications_read_at`) has been verified forward (`up`) and backward (`down`) on isolated MariaDB `pulseops_testing` and remains **pending** on existing development installations until manually applied after a database backup.
