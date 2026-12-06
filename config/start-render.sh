#!/usr/bin/env bash
set -euo pipefail

: "${APP_KEY:?Copy the existing application key into the host environment}"
: "${APP_URL:?Set the public HTTPS URL}"
: "${DB_HOST:?Set the existing Supabase session-pooler host}"
: "${DB_PASSWORD:?Set the existing database password}"
if [[ "${APP_ENV:-}" != production || "${APP_DEBUG:-false}" != false || "${HOSTED_ARTIFACTS_ENABLED:-}" != false ]]; then
    echo 'Use production mode, APP_DEBUG=false and HOSTED_ARTIFACTS_ENABLED=false for this demo.' >&2
    exit 1
fi
if [[ "${MAIL_MAILER:-}" != smtp || "${MAIL_REQUIRE_TLS:-}" != true ]]; then
    echo 'Configure encrypted SMTP before starting the public demo.' >&2
    exit 1
fi
: "${MAIL_HOST:?Set the email provider host}"
: "${MAIL_USERNAME:?Set the SMTP login}"
: "${MAIL_PASSWORD:?Set the SMTP key}"
: "${MAIL_FROM_ADDRESS:?Set a verified sender address}"
case "$APP_URL" in https://*) ;; *) echo 'APP_URL must use HTTPS.' >&2; exit 1;; esac
port="${PORT:-10000}"
if ! [[ "$port" =~ ^[0-9]+$ ]] || ((port < 1024 || port > 65535)); then
    echo 'Invalid listening port.' >&2
    exit 1
fi
sed -i "s/^Listen .*/Listen $port/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:[0-9]*>/<VirtualHost *:$port>/" /etc/apache2/sites-available/000-default.conf
php artisan config:cache --no-interaction
php artisan view:cache --no-interaction
chown -R www-data:www-data storage bootstrap/cache
exec supervisord -c /etc/supervisor/conf.d/pfms.conf
