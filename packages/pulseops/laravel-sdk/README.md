# PulseOps Laravel SDK (`pulseops/laravel-sdk`)

Lightweight, fail-safe Laravel SDK for reporting exceptions to a self-hosted **PulseOps** server via `POST /api/v1/ingest`.

> **Distribution Status:** This package is currently intended for **local Composer path installation** from `packages/pulseops/laravel-sdk/`. It has **not** been published to Packagist, and namespace availability on Packagist is not assumed.

---

## Compatibility

| Requirement | Declared Range | Verified Here |
|---|---|---|
| PHP | `^8.2` | PHP `8.2.12` |
| Laravel (`illuminate/*`) | `^10.0 \| ^11.0 \| ^12.0` | Laravel 12 (via Orchestra Testbench) |
| Guzzle | `^7.5` | Installed via Composer lock |

Only versions explicitly run in CI/local verification should be treated as verified.

---

## Local Installation (Path Repository)

Add the local path repository to your monitored Laravel application's `composer.json`:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../pulseops/packages/pulseops/laravel-sdk"
        }
    ],
    "require": {
        "pulseops/laravel-sdk": "@dev"
    }
}
```

Then run:

```bash
composer update pulseops/laravel-sdk
```

Laravel package auto-discovery automatically registers `PulseOps\LaravelSdk\PulseOpsServiceProvider` and the `PulseOps` facade alias.

---

## Configuration

Publish the configuration file:

```bash
php artisan vendor:publish --tag=pulseops-config
```

Add the required environment variables to `.env`:

```dotenv
PULSEOPS_ENABLED=true
PULSEOPS_ENDPOINT=https://pulseops.example.com
PULSEOPS_API_KEY=plx_live_your_project_api_key
PULSEOPS_ENVIRONMENT=production
```

### Environment Variable Reference

| Variable | Default | Notes |
|---|---|---|
| `PULSEOPS_ENABLED` | `false` | Must be explicitly enabled. |
| `PULSEOPS_ENDPOINT` | `null` | HTTPS base URL or full `/api/v1/ingest` URL. |
| `PULSEOPS_API_KEY` | `null` | Sent via `X-PulseOps-Key` header. Never committed or logged. |
| `PULSEOPS_ENVIRONMENT` | `APP_ENV` (`production`) | Truncated to 50 chars. |
| `PULSEOPS_CONNECTION_TIMEOUT` | `1.0` | Seconds, clamped to `[0.1, 5.0]`. |
| `PULSEOPS_REQUEST_TIMEOUT` | `2.0` | Seconds, clamped to `[0.1, 10.0]`. |
| `PULSEOPS_ALLOW_INSECURE_LOCAL_HTTP` | `false` | Permits `http://` **only** for loopback hosts (`localhost`, `127.0.0.1`, `::1`). |
| `PULSEOPS_SEND_DEFAULT_PII` | `false` | Opt-in for IP address, user agent, and authenticated user ID. |
| `PULSEOPS_MAX_STACK_FRAMES` | `50` | Clamped to `[1, 200]` to match server validation. |

All config reads use `config('pulseops.*')` and are compatible with `php artisan config:cache`.

---

## Automatic & Manual Reporting

### Automatic Capture
Once enabled, the SDK attaches a single non-stopping `reportable()` callback to Laravel's `ExceptionHandler`. It respects Laravel's built-in `dontReport` rules, preserves existing logging and HTTP responses, and ignores classes listed in `config('pulseops.excluded_exceptions')`.

### Manual Capture
```php
use PulseOps\LaravelSdk\Facades\PulseOps;

try {
    $this->processPayment();
} catch (\Throwable $e) {
    $eventId = PulseOps::captureException($e, [
        'order_id' => 1234,
    ]);
    throw $e; // Automatic reporting deduplicates this exact exception instance via WeakMap
}
```

- Returns the accepted server `event_id` on HTTP `202 Accepted`. *(Note: `202 Accepted` confirms the payload was accepted for background ingestion, not that the server-side job has finished persisting.)*
- Returns `null` when disabled, excluded, deduplicated, rate-limited, or unsuccessful.
- Once an outbound attempt is made for a `Throwable` instance, it is recorded in the `WeakMap` regardless of outcome so manual capture followed by automatic reporting (e.g. rethrowing during a PulseOps outage) never produces duplicate outbound attempts or compounded timeout latency. Failed attempts on the same `Throwable` instance are therefore not eligible for another capture.
- `captureMessage()` is intentionally not implemented in V1 because the ingestion API requires an exception class and message.

---

## Privacy & Security Defaults

Client-side scrubbing runs **before** transmission (defense in depth alongside server-side scrubbing):

- **Excluded by default:** raw request bodies, query strings, cookies, session data, `Authorization` / `Referer` headers, CLI arguments, IP addresses, user agents, user IDs, email addresses, and stack trace frame `args`/`object` references.
- **Allowlisted HTTP context:** `method`, sanitized `url` (no query string/fragment/credentials), and safe headers (`accept`, `content-type`, `x-request-id`, `x-correlation-id`).
- **Scrubbed patterns:** passwords, tokens, API keys, secrets, cookies, session IDs, private key blocks, payment card numbers, URL credentials, and `plx_live_*` keys.
- **Path limitation:** URL paths can occasionally contain sensitive identifiers (e.g. reset tokens in path segments); avoid putting secrets in route paths.
- **Payload size cap:** Enforces `<= 240 KiB` encoded UTF-8 JSON (server limit is `256 KiB`) by progressively dropping optional context, request/user metadata, extra stack frames, and trimming message length.
- **Response size cap:** `BoundedResponseSink` aborts oversized HTTP responses during reception at `16 KiB` (`16,384` bytes).
- **HTTPS requirement:** Production endpoints **must** use HTTPS with TLS certificate verification enabled. Redirects are disabled so `X-PulseOps-Key` is never forwarded.
- **API key protection:** Masked as `[REDACTED]` in `__debugInfo()`.

---

## Delivery Guarantees & Limitations

- **Synchronous best-effort:** Zero automatic retries, no local disk buffer, and no queue worker dependency in the monitored application.
- **Failure isolation:** SDK exceptions, timeouts, invalid JSON, and transport errors are caught internally and never crash or log recursively into the monitored application.
- **Process-local rate-limit cooldown:** On HTTP `429`, outbound requests pause in-memory for `Retry-After` (capped at 300s) without sleeping. This cooldown is process-local, not distributed.
- **Fatal crashes:** Hard process crashes (`SIGKILL`) or exhausted memory limits may not be reportable in-process.
- **Latency trade-off:** Adds up to `request_timeout` (default `2.0s`) on unhandled exception paths if PulseOps is unreachable.

---

## Running Package Tests

```bash
cd packages/pulseops/laravel-sdk
composer install
composer test
```

---

## Troubleshooting

- **Nothing is sent:** Confirm `PULSEOPS_ENABLED=true`, valid `PULSEOPS_ENDPOINT`, and non-empty `PULSEOPS_API_KEY`. Run `php artisan config:clear` if config is cached.
- **Local `http://127.0.0.1:8000` rejected:** Set `PULSEOPS_ALLOW_INSECURE_LOCAL_HTTP=true` for local loopback testing only. Remote `http://` URLs are always rejected.
- **Rate limited (429):** The server allows 120 ingested requests/minute per project; the SDK pauses outbound sends in-memory during `Retry-After` (max 300s).

---

## Future Publishing

To publish as a standalone package later, split `packages/pulseops/laravel-sdk/` into its own Git repository, verify an available Composer vendor namespace, tag a semver release, and register it on Packagist or as a VCS Composer repository.
