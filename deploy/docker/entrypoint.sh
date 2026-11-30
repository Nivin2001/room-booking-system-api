#!/bin/sh
set -eu

cd /var/www/html

port="${PORT:-10000}"
case "$port" in
    ''|*[!0-9]*) echo 'PORT must be a numeric TCP port.' >&2; exit 1 ;;
esac
if [ "$port" -lt 1 ] || [ "$port" -gt 65535 ]; then
    echo 'PORT is outside the valid TCP port range.' >&2
    exit 1
fi

export PORT="$port"
envsubst '${PORT}' \
    < /etc/nginx/templates/room-booking.conf.template \
    > /etc/nginx/conf.d/default.conf

mkdir -p \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

if [ ! -e public/storage ] && [ ! -L public/storage ]; then
    php artisan storage:link
fi

chown -R www-data:www-data storage bootstrap/cache
chmod -R u+rwX,g+rwX storage bootstrap/cache

if [ "${QUEUE_WORKER_ENABLED:-false}" = 'true' ]; then
    if [ "${QUEUE_CONNECTION:-}" != 'redis' ]; then
        echo 'QUEUE_WORKER_ENABLED requires QUEUE_CONNECTION=redis.' >&2
        exit 1
    fi

    retry_after="${REDIS_QUEUE_RETRY_AFTER:-90}"
    case "$retry_after" in
        ''|*[!0-9]*) echo 'REDIS_QUEUE_RETRY_AFTER must be numeric.' >&2; exit 1 ;;
    esac
    if [ "$retry_after" -le 120 ]; then
        echo 'REDIS_QUEUE_RETRY_AFTER must exceed the worker timeout of 120 seconds.' >&2
        exit 1
    fi

    cat > /etc/supervisor/conf.d/queue-worker.conf <<'SUPERVISOR_QUEUE'
[program:room-booking-queue-worker]
command=/usr/local/bin/php /var/www/html/artisan queue:work redis --queue=default --sleep=3 --tries=5 --timeout=120 --memory=96 --max-time=3600 --max-jobs=500
directory=/var/www/html
user=www-data
numprocs=1
autostart=true
autorestart=true
startsecs=2
startretries=3
stopasgroup=true
killasgroup=true
stopwaitsecs=130
redirect_stderr=true
stdout_logfile=/dev/fd/1
stdout_logfile_maxbytes=0
SUPERVISOR_QUEUE
fi

exec /usr/bin/supervisord -n -c /etc/supervisor/supervisord.conf
