#!/usr/bin/env bash
set -euo pipefail

ROLE="${CONTAINER_ROLE:-app}"
APP_DIR="/var/www/app"

cd "$APP_DIR"

mkdir -p \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache \
    public/storage

if [ "$ROLE" = "app" ] && [ -d "/var/www/public-dist" ]; then
    echo "[entrypoint] Syncing compiled public assets..."
    cp -a /var/www/public-dist/. "$APP_DIR/public/"
fi

chown -R www-data:www-data storage bootstrap/cache public/storage || true
chmod -R ug+rwX storage bootstrap/cache public/storage || true

if [ ! -f "$APP_DIR/vendor/autoload.php" ]; then
    if [ "$ROLE" = "app" ]; then
        echo "[entrypoint] vendor/autoload.php not found; running composer install..."
        composer install --no-interaction --prefer-dist
        chown -R www-data:www-data vendor || true
    else
        echo "[entrypoint] Waiting for app container to finish composer install..."
        until [ -f "$APP_DIR/vendor/autoload.php" ]; do
            sleep 3
        done
    fi
fi

wait_for_db() {
    local host="${DB_HOST:-db}"
    local port="${DB_PORT:-3306}"
    echo "[entrypoint] Waiting for database at ${host}:${port}..."
    for i in $(seq 1 60); do
        if php -r "try { new PDO('mysql:host=${host};port=${port}', '${DB_USERNAME:-ninja}', '${DB_PASSWORD:-ninja}'); exit(0); } catch (Throwable \$e) { exit(1); }" 2>/dev/null; then
            echo "[entrypoint] Database is ready."
            return 0
        fi
        sleep 2
    done
    echo "[entrypoint] WARNING: Database did not become ready in time."
    return 1
}

if [ "$ROLE" = "app" ]; then
    if [ "${AUTO_MIGRATE:-false}" = "true" ]; then
        wait_for_db
        echo "[entrypoint] Running database migrations..."
        runuser -u www-data -- php artisan migrate --force
        if [ "${APP_ENV:-local}" = "production" ]; then
            echo "[entrypoint] Caching Laravel config/routes/views..."
            runuser -u www-data -- php artisan optimize
        else
            runuser -u www-data -- php artisan optimize:clear || true
        fi
    fi

    echo "[entrypoint] Starting PHP-FPM..."
    exec php-fpm
elif [ "$ROLE" = "worker" ]; then
    wait_for_db
    echo "[entrypoint] Starting Laravel queue worker..."
    exec runuser -u www-data -- php artisan queue:work --sleep=3 --tries=3 --max-time=3600
elif [ "$ROLE" = "scheduler" ]; then
    wait_for_db
    echo "[entrypoint] Starting Laravel scheduler..."
    exec runuser -u www-data -- php artisan schedule:work
else
    echo "[entrypoint] Running custom command: $*"
    exec "$@"
fi
