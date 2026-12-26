# PulseOps Local Installation Guide

This guide describes a reproducible local setup for PulseOps V1 using PHP, Composer, Node.js, and MySQL/MariaDB.

---

## Requirements

- **PHP:** `^8.2` (verified on `8.2.12`) with standard Laravel extensions (`ctype`, `curl`, `dom`, `fileinfo`, `filter`, `hash`, `json`, `mbstring`, `openssl`, `pcre`, `pdo`, `pdo_mysql`, `pdo_sqlite`, `session`, `tokenizer`, `xml`).
- **Composer:** `2.x`
- **Node.js & npm:** Node `20+` recommended (used for Vite `7.x` and built-in `node --test`)
- **Database:** MySQL `8+` or MariaDB `10.4+` (e.g., via XAMPP on Windows or native service on Linux/macOS)

> Redis, Docker, and PostgreSQL are **not** required for local V1 development.

---

## 1. Fresh Installation

### Install Dependencies

```bash
composer install
npm install
```

### Configure Environment

Copy `.env.example` to `.env` and generate an application key:

```bash
cp .env.example .env
php artisan key:generate
```

Update `.env` with safe local values:

```dotenv
APP_NAME=PulseOps
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=pulseops
DB_USERNAME=your_db_user
DB_PASSWORD=your_db_password

QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=database

MAIL_MAILER=log

BROADCAST_CONNECTION=reverb
REVERB_APP_ID=local-app-id
REVERB_APP_KEY=local-app-key
REVERB_APP_SECRET=local-app-secret
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080
REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http
REVERB_ALLOWED_ORIGINS=localhost,127.0.0.1
REVERB_CLIENT_CONNECT_TIMEOUT=0.5
REVERB_CLIENT_TIMEOUT=1.0

VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST="${REVERB_HOST}"
VITE_REVERB_PORT="${REVERB_PORT}"
VITE_REVERB_SCHEME="${REVERB_SCHEME}"

RETENTION_ENABLED=false
```

### Create Database & Run Migrations

Create the dedicated empty database in MySQL/MariaDB:

```sql
CREATE DATABASE pulseops CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Run migrations:

```bash
php artisan migrate
```

### Build Frontend Assets

For development (hot reload):

```bash
npm run dev
```

For production/static assets:

```bash
npm run build
```

---

## 2. Updating an Existing Database

When pulling changes into an existing PulseOps database:

1. Back up the database first (e.g., `mysqldump -u <user> -p pulseops > backup.sql`).
2. Inspect pending migrations:
   ```bash
   php artisan migrate:status
   ```
3. Apply migrations safely:
   ```bash
   php artisan migrate
   ```
4. Rebuild frontend assets if JS/CSS files changed:
   ```bash
   npm run build
   ```

> Never run `php artisan migrate:fresh` or `db:wipe` on a database containing real data.

---

## 3. Running Required Runtime Processes

Open separate terminals for each process:

```bash
# HTTP server
php artisan serve --host=127.0.0.1 --port=8000

# Database queue worker (processes ingested errors, monitor checks, notifications)
php artisan queue:work database --sleep=1 --tries=3 --timeout=75

# Local scheduler (runs monitors:check-due and notifications:process-pending every minute)
php artisan schedule:work

# WebSocket server (for real-time updates)
php artisan reverb:start --host=127.0.0.1 --port=8080
```

In production Linux environments, replace `php artisan serve` and `schedule:work` with a proper web server (Nginx/Apache + PHP-FPM), a 1-minute cron entry (`* * * * * php artisan schedule:run`), and a process supervisor (e.g., Supervisor/systemd) for `queue:work` and `reverb:start`.

---

## 4. Local Email Verification (`MAIL_MAILER=log`)

With `MAIL_MAILER=log`, newly registered users receive verification links inside `storage/logs/laravel.log`. Open the log file, locate the latest signed `/verify-email/...` URL, and visit it in the browser while logged in as that user.

---

## 5. Troubleshooting

- **Reverb dot stays `Offline` or `Reconnecting`:** Confirm `reverb:start` is running, `BROADCAST_CONNECTION=reverb`, `REVERB_ALLOWED_ORIGINS` includes your exact browser hostname (e.g. `localhost` or `127.0.0.1`), and `npm run build` (or `npm run dev`) was re-run after changing `VITE_REVERB_*`.
- **Ingested errors or monitor checks stay queued:** Ensure `php artisan queue:work database` is running and inspect `failed_jobs` if errors occur.
- **Unverified user redirected from `/dashboard`:** Expected behavior (`MustVerifyEmail`). Complete email verification using the signed URL in `storage/logs/laravel.log`.
- **Config changes do not take effect:** Run `php artisan config:clear`.
- **Windows `pcntl`/`posix` errors:** `composer.json` pins `ext-pcntl`/`ext-posix` platform hints solely so `laravel/horizon` can remain installed; do not run `php artisan horizon` on Windows without Redis.
