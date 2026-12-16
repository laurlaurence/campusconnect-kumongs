#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html

echo "[deploy] Validating production configuration..."

require_env() {
  local name="$1"
  if [[ -z "${!name:-}" ]]; then
    echo "[deploy] ERROR: Required environment variable ${name} is not set." >&2
    exit 1
  fi
}

require_env APP_KEY
require_env APP_URL
require_env DB_HOST
require_env DB_USERNAME
require_env DB_PASSWORD
require_env DB_DATABASE

if [[ "${APP_ENV:-}" != "production" ]]; then
  echo "[deploy] WARNING: APP_ENV is '${APP_ENV:-unset}' (expected production)."
fi

# Refuse localhost / loopback database hosts in production containers
case "${DB_HOST}" in
  localhost|127.0.0.1|0.0.0.0|::1)
    echo "[deploy] ERROR: DB_HOST must not be localhost in production. Use your TiDB Cloud host." >&2
    exit 1
    ;;
esac

export DB_CONNECTION="${DB_CONNECTION:-mysql}"
export DB_PORT="${DB_PORT:-4000}"
export DB_DATABASE="${DB_DATABASE:-campusconnect}"
export MYSQL_ATTR_SSL_CA="${MYSQL_ATTR_SSL_CA:-/etc/ssl/certs/ca-certificates.crt}"
export MYSQL_ATTR_SSL_VERIFY_SERVER_CERT="${MYSQL_ATTR_SSL_VERIFY_SERVER_CERT:-true}"

if [[ -z "${FRONTEND_URL:-}" ]]; then
  echo "[deploy] WARNING: FRONTEND_URL is unset; CORS will deny browser origins until it is set."
fi

# Ensure Laravel writable paths exist
mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache || true
chmod -R ug+rwx storage bootstrap/cache || true

echo "[deploy] Clearing and caching Laravel config..."
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

echo "[deploy] Running pending migrations (php artisan migrate --force)..."
# Only forward migrations. Do not refresh, wipe, or seed the database here.
php artisan migrate --force --no-interaction

# Bind Apache to Render's assigned PORT
PORT="${PORT:-80}"
echo "[deploy] Configuring Apache to listen on PORT=${PORT}..."

sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf

if grep -q "<VirtualHost \\*:80>" /etc/apache2/sites-available/000-default.conf; then
  sed -i "s/<VirtualHost \\*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf
elif grep -q "<VirtualHost \\*:" /etc/apache2/sites-available/000-default.conf; then
  sed -i "s/<VirtualHost \\*:[0-9]*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf
fi

echo "[deploy] Starting Apache..."
exec apache2-foreground
