#!/bin/bash
set -e

cd /app

echo "=> Deployment Type: ${DEPLOYMENT_TYPE:-web}"

# PHP upload ceiling, editable per deployment through the environment. Written
# to conf.d (loaded after custom-php.ini) before any PHP process starts, so a
# changed limit only needs a container restart, never an image rebuild.
: "${PHP_UPLOAD_MAX_FILESIZE:=128M}"
: "${PHP_POST_MAX_SIZE:=130M}"
if [[ ! "$PHP_UPLOAD_MAX_FILESIZE" =~ ^[0-9]+[KMGkmg]?$ ]] || [[ ! "$PHP_POST_MAX_SIZE" =~ ^[0-9]+[KMGkmg]?$ ]]; then
  echo "=> Invalid PHP_UPLOAD_MAX_FILESIZE ('${PHP_UPLOAD_MAX_FILESIZE}') or PHP_POST_MAX_SIZE ('${PHP_POST_MAX_SIZE}')." >&2
  echo "   Expected a size such as 128M, 1G or 134217728." >&2
  exit 1
fi
printf 'upload_max_filesize = %s\npost_max_size = %s\n' \
  "$PHP_UPLOAD_MAX_FILESIZE" "$PHP_POST_MAX_SIZE" \
  > /usr/local/etc/php/conf.d/zzz-upload-limits.ini
echo "=> PHP upload ceiling: upload_max_filesize=${PHP_UPLOAD_MAX_FILESIZE} post_max_size=${PHP_POST_MAX_SIZE}"

# 1. Wait for Database & Redis connectivity
if [ -n "$DB_HOST" ]; then
  echo "=> Waiting for Database (${DB_HOST}:${DB_PORT:-5432})..."
  until timeout 1 bash -c "cat < /dev/null > /dev/tcp/${DB_HOST}/${DB_PORT:-5432}" 2>/dev/null; do
    sleep 1
  done
  echo "=> Database reachable."
fi

if [ -n "$REDIS_HOST" ]; then
  echo "=> Waiting for Redis (${REDIS_HOST}:${REDIS_PORT:-6379})..."
  until timeout 1 bash -c "cat < /dev/null > /dev/tcp/${REDIS_HOST}/${REDIS_PORT:-6379}" 2>/dev/null; do
    sleep 1
  done
  echo "=> Redis reachable."
fi

# 2. Worker Container Boot (Horizon + Scheduler)
if [ "$DEPLOYMENT_TYPE" = "worker" ]; then
    echo "=> Preparing Horizon Worker Node..."
    php artisan config:clear
    php artisan config:cache
    php artisan horizon:purge || true
    echo "=> Starting Supervisor (Horizon + Scheduler)..."
    exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord-worker.conf
fi

# 3. Web Container Boot (Migrations, Cache, Permissions)
echo "=> Running Migrations & Permission Sync..."
php artisan migrate --force
php artisan permissions:sync --guard=staff || true
php artisan permissions:sync --guard=user || true

echo "=> Warming caches..."
php artisan config:clear
php artisan cache:clear || true
php artisan config:cache
php artisan route:cache
php artisan storage:link --force || true

# 4. Start Web Server (FrankenPHP Safe Mode - fresh PHP state per request)
echo "=> Starting FrankenPHP in Standard Safe Mode (Fresh PHP state per request)..."
exec frankenphp run --config /etc/caddy/Caddyfile
