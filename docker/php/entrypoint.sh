#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html

if [ ! -f .env ]; then
  cp .env.example .env
fi

if [ -z "${APP_KEY:-}" ] || [ "${APP_KEY}" = "" ]; then
  # generate only if missing; in docker compose we pass APP_KEY
  php artisan key:generate --force --no-interaction || true
fi

echo "[entrypoint] Waiting for PostgreSQL at ${DB_HOST:-postgres}:${DB_PORT:-5432}..."
until pg_isready -h "${DB_HOST:-postgres}" -p "${DB_PORT:-5432}" -U "${DB_USERNAME:-scheduler}" >/dev/null 2>&1; do
  sleep 1
done

echo "[entrypoint] Waiting for Redis at ${REDIS_HOST:-redis}:${REDIS_PORT:-6379}..."
until php -r "
try {
  \$r = new Redis();
  \$r->connect(getenv('REDIS_HOST') ?: 'redis', (int)(getenv('REDIS_PORT') ?: 6379), 2);
  echo \$r->ping();
  exit(0);
} catch (Throwable \$e) { exit(1); }
" >/dev/null 2>&1; do
  sleep 1
done

php artisan config:clear >/dev/null 2>&1 || true
php artisan route:clear >/dev/null 2>&1 || true
php artisan view:clear >/dev/null 2>&1 || true

# Only one node should run migrations to avoid races; app-1 acts as migration leader.
if [ "${APP_NODE_ID:-}" = "app-1" ]; then
  echo "[entrypoint] Running migrations (leader node)..."
  php artisan migrate --force --no-interaction
else
  echo "[entrypoint] Waiting for migrations to be applied by leader..."
  for i in $(seq 1 60); do
    if php artisan migrate:status --no-interaction >/dev/null 2>&1; then
      break
    fi
    sleep 1
  done
fi

php artisan config:cache >/dev/null 2>&1 || true

echo "[entrypoint] Starting supervisord as ${APP_NODE_ID:-unknown}..."
exec "$@"
