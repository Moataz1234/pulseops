<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Enable PulseOps Exception Reporting
    |--------------------------------------------------------------------------
    |
    | Disabled by default. Set PULSEOPS_ENABLED=true along with a valid
    | endpoint and API key to begin reporting exceptions.
    |
    */
    'enabled' => (bool) env('PULSEOPS_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | PulseOps Server Endpoint
    |--------------------------------------------------------------------------
    |
    | Provide either your PulseOps HTTPS base URL (e.g. https://ops.example.com)
    | or the full ingestion URL (https://ops.example.com/api/v1/ingest).
    |
    */
    'endpoint' => env('PULSEOPS_ENDPOINT'),

    /*
    |--------------------------------------------------------------------------
    | Project API Key
    |--------------------------------------------------------------------------
    |
    | Sent via the X-PulseOps-Key header. Never commit plaintext keys to VCS.
    |
    */
    'api_key' => env('PULSEOPS_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    */
    'environment' => env('PULSEOPS_ENVIRONMENT', env('APP_ENV', 'production')),

    /*
    |--------------------------------------------------------------------------
    | HTTP Timeouts (Seconds)
    |--------------------------------------------------------------------------
    |
    | Tight bounds keep exception reporting from stalling monitored requests.
    | Upper bounds are enforced internally (connect <= 5s, request <= 10s).
    |
    */
    'connection_timeout' => (float) env('PULSEOPS_CONNECTION_TIMEOUT', 1.0),
    'request_timeout' => (float) env('PULSEOPS_REQUEST_TIMEOUT', 2.0),

    /*
    |--------------------------------------------------------------------------
    | Allow Insecure Local HTTP (Loopback Only)
    |--------------------------------------------------------------------------
    |
    | Permits http:// ONLY for loopback hosts (localhost, 127.0.0.1, ::1)
    | during local development. Remote non-HTTPS URLs are always rejected.
    |
    */
    'allow_insecure_local_http' => (bool) env('PULSEOPS_ALLOW_INSECURE_LOCAL_HTTP', false),

    /*
    |--------------------------------------------------------------------------
    | Default PII Collection
    |--------------------------------------------------------------------------
    |
    | Disabled by default: IP addresses, user identifiers, user agents,
    | query parameters, and raw request bodies are excluded unless opted in.
    |
    */
    'send_default_pii' => (bool) env('PULSEOPS_SEND_DEFAULT_PII', false),

    /*
    |--------------------------------------------------------------------------
    | Excluded Exception Classes
    |--------------------------------------------------------------------------
    |
    | Additional exception class names (or parent classes) to ignore beyond
    | Laravel's built-in dontReport configuration.
    |
    */
    'excluded_exceptions' => [
        // App\Exceptions\NonCriticalException::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Sensitive Field Patterns (Client-Side Scrubbing)
    |--------------------------------------------------------------------------
    |
    | Matched case-insensitively and separator-insensitively before sending.
    |
    */
    'sensitive_fields' => [
        'password',
        'password_confirmation',
        'token',
        'secret',
        'authorization',
        'cookie',
        'cookies',
        'credit_card',
        'card_number',
        'cvv',
        'cvc',
        'ssn',
        'api_key',
        'access_token',
        'refresh_token',
        'set_cookie',
        'bearer',
        'private_key',
        'x_pulseops_key',
        'php_auth_pw',
        'session',
        'session_id',
        'csrf',
        'xsrf',
    ],

    /*
    |--------------------------------------------------------------------------
    | Stack Trace Limits
    |--------------------------------------------------------------------------
    |
    | Hard-capped at 200 frames to match the PulseOps ingestion API limit.
    |
    */
    'stack_trace_limits' => [
        'max_frames' => (int) env('PULSEOPS_MAX_STACK_FRAMES', 50),
    ],
];
