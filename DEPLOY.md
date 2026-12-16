# CampusConnect deployment (Render + Vercel + TiDB Cloud)

## Architecture

| Layer | Platform | Notes |
|-------|----------|-------|
| API | Render (Docker, Singapore, free) | Laravel 11, Apache, PHP 8.3 |
| DB | TiDB Cloud | MySQL-compatible, port `4000`, TLS |
| Web | Vercel | Flutter Web release build |

## 1. TiDB Cloud

1. Create a cluster and a database named `campusconnect`.
2. Create a user and note host, username, and password.
3. Require TLS (TiDB Cloud default). Laravel uses:

```text
DB_CONNECTION=mysql
DB_PORT=4000
DB_DATABASE=campusconnect
MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt
MYSQL_ATTR_SSL_VERIFY_SERVER_CERT=true
```

## 2. Render (API)

1. Connect the GitHub repo `laurlaurence/campusconnect-kumongs`.
2. Use Blueprint with `render.yaml` (Docker, Singapore, free).
3. Set **sync: false** secrets in the Render dashboard:

| Variable | Example / how to set |
|----------|----------------------|
| `APP_KEY` | Run locally: `php artisan key:generate --show` and paste the `base64:...` value once (do not regenerate every deploy) |
| `APP_URL` | `https://campusconnect-api.onrender.com` (your Render URL) |
| `DB_HOST` | TiDB gateway host |
| `DB_USERNAME` | TiDB username |
| `DB_PASSWORD` | TiDB password |
| `FRONTEND_URL` | `https://your-app.vercel.app` (no trailing slash) |

Pre-set by `render.yaml` (no action needed unless you change them):

| Variable | Value |
|----------|-------|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `DB_CONNECTION` | `mysql` |
| `DB_PORT` | `4000` |
| `DB_DATABASE` | `campusconnect` |
| `MYSQL_ATTR_SSL_CA` | `/etc/ssl/certs/ca-certificates.crt` |
| `MYSQL_ATTR_SSL_VERIFY_SERVER_CERT` | `true` |
| `SESSION_DRIVER` / `CACHE_STORE` / `QUEUE_CONNECTION` | `database` |

4. Health check path: `/api/v1/health`
5. On start, `deploy/start.sh` validates env, runs `php artisan migrate --force` (never `migrate:fresh`), then starts Apache on `$PORT`.

## 3. Vercel (Flutter Web)

1. Import the same GitHub repo.
2. Set **Root Directory** to `campusconnect_mobile`.
3. Framework preset: Other. Build/output come from `vercel.json`.
4. Environment variables:

| Variable | Value |
|----------|-------|
| `BASE_URL` | `https://<your-render-service>.onrender.com/api/v1` |

`vercel-build.sh` installs Flutter, rejects localhost `BASE_URL`, and runs:

```bash
flutter build web --release --dart-define=BASE_URL=$BASE_URL
```

Output directory: `build/web` (SPA rewrites configured).

5. After the Vercel URL is known, set Render `FRONTEND_URL` to that origin and redeploy the API if needed.

## 4. Local development

Keep your existing `.env` MySQL settings (`127.0.0.1:3306`, local database name). Do not commit `.env`. Production defaults only apply when `APP_ENV=production`.

## 5. One-time TiDB seeding (manual, not on deploy)

Render runs **migrations only**. Seed demo data once from your laptop:

1. Copy `.env.tidb.example` → `.env.tidb` and fill TiDB + `SEED_*` passwords (gitignored).
2. Dry-run (no writes):

```bash
php artisan campusconnect:seed-tidb --dry-run
```

3. When authorized, write idempotently (`firstOrCreate` only; no password/role overwrites):

```bash
php artisan campusconnect:seed-tidb --force
```

Order: users → announcements → events/RSVPs → schedules → notifications → students.

## 6. Security checklist

- Never commit `.env`, `.env.tidb`, TiDB passwords, `SEED_*`, or `APP_KEY` into git.
- Do not run `migrate:fresh`, `db:wipe`, or seeders on Render.
- `deploy/start.sh` never seeds; use `campusconnect:seed-tidb` once when needed.
