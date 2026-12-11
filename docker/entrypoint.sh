#!/bin/sh
set -eu
umask 0077

APP_DIR="${APP_DIR:-/var/www/html/tg}"
RUNTIME="${TGAPP_RUNTIME:-/data}"

log() {
    printf '%s\n' "[tgapp] $*"
}

if [ ! -d "$RUNTIME" ]; then
    mkdir -p "$RUNTIME"
fi

# By default, run as the owner of the mounted /data directory. This keeps a
# bind-mounted ./data writable by the host user without a separate PUID setting.
# If Docker created /data as root, fall back to the image's www-data UID/GID.
if [ -z "${PUID:-}" ]; then
    PUID="$(stat -c '%u' "$RUNTIME" 2>/dev/null || printf '0')"
fi
if [ -z "${PGID:-}" ]; then
    PGID="$(stat -c '%g' "$RUNTIME" 2>/dev/null || printf '0')"
fi
if [ "$PUID" = "0" ]; then
    PUID=33
fi
if [ "$PGID" = "0" ]; then
    PGID=33
fi

case "$PUID" in
    ''|*[!0-9]*) log "PUID must be numeric"; exit 1 ;;
esac
case "$PGID" in
    ''|*[!0-9]*) log "PGID must be numeric"; exit 1 ;;
esac

run_as_app() {
    if [ "$(id -u)" = "0" ]; then
        gosu www-data "$@"
    else
        "$@"
    fi
}

if [ "$(id -u)" = "0" ]; then
    if [ "$(id -g www-data)" != "$PGID" ]; then
        groupmod -o -g "$PGID" www-data
    fi
    if [ "$(id -u www-data)" != "$PUID" ]; then
        usermod -o -u "$PUID" www-data
    fi

    install -d -m 0700 -o www-data -g www-data "$RUNTIME"
    for dir in sessions db logs tmp chunks downloads web-sessions; do
        install -d -m 0700 -o www-data -g www-data "$RUNTIME/$dir"
    done
    chown -R www-data:www-data "$RUNTIME"
    chmod 0700 "$RUNTIME"
    for dir in sessions db logs tmp chunks downloads web-sessions; do
        chmod 0700 "$RUNTIME/$dir"
    done
    [ ! -f "$RUNTIME/.env" ] || chmod 0600 "$RUNTIME/.env"
    [ ! -f "$RUNTIME/SECRETS.txt" ] || chmod 0600 "$RUNTIME/SECRETS.txt"
fi

# MadelineProto can build a default logger that writes MadelineProto.log to the
# app directory, for example in its internal cleanup path. That directory is
# read-only for the app user, so link the name to the writable log directory.
ln -sfn "$RUNTIME/logs/MadelineProto.log" "$APP_DIR/MadelineProto.log" 2>/dev/null || true

# bin/setup.php is idempotent: it creates .env on first run and, when
# API_ID/API_HASH/BOT_TOKEN are provided as (non-empty) environment
# variables, syncs those three values into an existing .env. Running it on
# every start lets credentials added to the container environment later
# take effect, and when all three are set the Setup wizard can be skipped.
exec 9>"$RUNTIME/.setup.lock"
flock 9
if [ ! -f "$RUNTIME/.env" ]; then
    log "No $RUNTIME/.env found; creating it with bin/setup.php"
else
    log "Checking runtime configuration with bin/setup.php"
fi
(
    APP_URL="${APP_URL:-http://localhost:8080/tg}"
    ALLOWED_LOCAL_ROOTS="${ALLOWED_LOCAL_ROOTS:-/data}"
    API_ID="${API_ID:-}"
    API_HASH="${API_HASH:-}"
    BOT_TOKEN="${BOT_TOKEN:-}"
    export APP_URL ALLOWED_LOCAL_ROOTS API_ID API_HASH BOT_TOKEN
    run_as_app php "$APP_DIR/bin/setup.php"
) || true
flock -u 9
exec 9>&-
rm -f "$RUNTIME/.setup.lock"

if [ ! -f "$RUNTIME/.env" ]; then
    log "Setup did not create $RUNTIME/.env; check permissions and the build log."
    exit 1
fi

CONFIG_CHECK="require '${APP_DIR}/vendor/autoload.php'; \\TgApp\\Config::instance()->requireTelegram();"

case "${1:-web}" in
    web)
        log "Starting web container (nginx + php-fpm)"
        exec /usr/bin/supervisord -n -c /etc/supervisor/supervisord.conf
        ;;
    worker)
        log "Waiting for Telegram credentials in $RUNTIME/.env"
        last_reason=""
        while true; do
            if check_output="$(run_as_app php -r "$CONFIG_CHECK" 2>&1)"; then
                break
            fi
            reason="$(printf '%s\n' "$check_output" | head -n 1)"
            if [ "$reason" != "$last_reason" ]; then
                log "Worker not ready: ${reason:-unknown error}"
                last_reason="$reason"
            fi
            sleep 10
        done
        log "Starting Telegram daemon/worker"
        if [ "$(id -u)" = "0" ]; then
            exec gosu www-data php "$APP_DIR/bin/daemon.php"
        else
            exec php "$APP_DIR/bin/daemon.php"
        fi
        ;;
    *)
        log "Running command: $*"
        if [ "$(id -u)" = "0" ]; then
            exec gosu www-data "$@"
        else
            exec "$@"
        fi
        ;;
esac
