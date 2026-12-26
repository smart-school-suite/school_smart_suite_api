#!/bin/sh
set -e
cd /var/www/html

chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true
chmod -R ug+rwx storage bootstrap/cache

if [ -z "$APP_KEY" ]; then
  echo "ERROR: APP_KEY must be set (e.g. base64:... from php artisan key:generate --show)" >&2
  exit 1
fi

php artisan package:discover --ansi >/dev/null 2>&1 || true

# Start from fresh configuration and caches on every start, so values written
# to .env by the deploy (from Infisical) are always the ones in use. The
# application cache lives in the database and would otherwise survive deploys.
php artisan config:clear
php artisan cache:clear || echo "WARNING: cache:clear failed (is the cache store reachable?)" >&2
php artisan clear-compiled >/dev/null 2>&1 || true

# Email is sent through Resend when MAIL_MAILER=resend; without a key every
# send fails ("Resend::client(): Argument #1 (\$apiKey) must be of type string").
if [ "$MAIL_MAILER" = "resend" ] && [ -z "$RESEND_API_KEY" ]; then
  echo "WARNING: MAIL_MAILER=resend but RESEND_API_KEY is empty; no email will be sent" >&2
fi

if [ "$RUN_MIGRATIONS" = "true" ] || [ "$RUN_MIGRATIONS" = "1" ]; then
  php artisan migrate --force
  # Seeders are idempotent: they only add or update reference data, never duplicate it.
  php artisan db:seed --force
  # ClickHouse has its own schema and must never keep the app from starting.
  if [ "$ANALYTICS_ENABLED" = "true" ] || [ "$ANALYTICS_ENABLED" = "1" ]; then
    php artisan analytics:clickhouse-install || echo "WARNING: the analytics tables could not be installed; events wait in Redis" >&2
  fi
fi

if [ "$APP_ENV" = "production" ]; then
  php artisan config:cache || true
  php artisan route:cache || true
  php artisan view:cache || true
fi

# Artisan commands above may create files as root (entrypoint runs as root).
# Ensure runtime (www-data) can always write logs/cache.
touch storage/logs/laravel.log 2>/dev/null || true
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true
chmod -R ug+rwx storage bootstrap/cache

# Run Laravel's scheduler in production (or when explicitly enabled).
# schedule:work invokes schedule:run every minute; baked into the image so deploys keep it.
if [ "$APP_ENV" = "production" ] || [ "$ENABLE_SCHEDULER" = "true" ] || [ "$ENABLE_SCHEDULER" = "1" ]; then
  cp /usr/local/etc/supervisor/laravel-scheduler.conf /etc/supervisor/conf.d/laravel-scheduler.program.conf
  echo "Laravel scheduler enabled (schedule:work)"
else
  rm -f /etc/supervisor/conf.d/laravel-scheduler.program.conf
  echo "Laravel scheduler disabled (APP_ENV=$APP_ENV)"
fi

# Run a queue worker unless jobs run synchronously or it is switched off.
# Emails (including login OTPs), notifications and imports are queued, so
# without a worker none of them is sent.
if [ "$QUEUE_CONNECTION" = "sync" ] || [ "$ENABLE_QUEUE_WORKER" = "false" ] || [ "$ENABLE_QUEUE_WORKER" = "0" ]; then
  rm -f /etc/supervisor/conf.d/laravel-queue-worker.program.conf
  echo "Queue worker disabled (QUEUE_CONNECTION=${QUEUE_CONNECTION:-unset}, ENABLE_QUEUE_WORKER=${ENABLE_QUEUE_WORKER:-unset})"
else
  cp /usr/local/etc/supervisor/laravel-queue-worker.conf /etc/supervisor/conf.d/laravel-queue-worker.program.conf
  echo "Queue worker enabled (queue:work)"
fi

# Analytics: a worker that sends events to ClickHouse and, when publishing is
# on, one that updates the dashboards through Ably (docs/analytics-operations.md).
if [ "$ANALYTICS_ENABLED" = "true" ] || [ "$ANALYTICS_ENABLED" = "1" ]; then
  cp /usr/local/etc/supervisor/laravel-analytics-worker.conf /etc/supervisor/conf.d/laravel-analytics-worker.program.conf
  echo "Analytics worker enabled (analytics:work)"
else
  rm -f /etc/supervisor/conf.d/laravel-analytics-worker.program.conf
fi
if { [ "$ANALYTICS_ENABLED" = "true" ] || [ "$ANALYTICS_ENABLED" = "1" ]; } && { [ "$ANALYTICS_PUBLISHING_ENABLED" = "true" ] || [ "$ANALYTICS_PUBLISHING_ENABLED" = "1" ]; }; then
  cp /usr/local/etc/supervisor/laravel-analytics-publisher.conf /etc/supervisor/conf.d/laravel-analytics-publisher.program.conf
  echo "Analytics publisher enabled (analytics:publish)"
else
  rm -f /etc/supervisor/conf.d/laravel-analytics-publisher.program.conf
fi

exec /usr/bin/supervisord -c /etc/supervisor/supervisord.conf
