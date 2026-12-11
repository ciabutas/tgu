# syntax=docker/dockerfile:1

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --optimize-autoloader \
    --no-scripts \
    --ignore-platform-reqs

FROM php:8.3-fpm-bookworm

ARG YTDLP_VERSION=2026.12.06

LABEL org.opencontainers.image.title="TG Uploader" \
      org.opencontainers.image.description="Self-hosted Telegram uploader using MadelineProto" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.source="https://github.com/ciabutas/tgu"

# Container-specific paths and binaries. These deliberately take precedence over
# host paths in an existing /data/.env.
# API_ID, API_HASH and BOT_TOKEN are intentionally not baked into the image:
# pass them as container environment variables (see docker-compose.yml /
# deploy/casaos-compose.yml, empty by default). Non-empty values take
# precedence over /data/.env and are synced into it by the entrypoint, so
# when all three are set the Setup wizard can be skipped; empty values never
# shadow values saved by the wizard.
# ALLOWED_LOCAL_ROOTS is intentionally not set here: customize it in /data/.env
# when mounting watched folders.
ENV TGAPP_RUNTIME=/data \
    SESSION_PATH=/data/sessions/bot.madeline \
    DB_PATH=/data/db/queue.sqlite \
    LOG_DIR=/data/logs \
    TMP_DIR=/data/tmp \
    CHUNK_DIR=/data/chunks \
    DOWNLOAD_DIR=/data/downloads \
    WEB_SESSION_DIR=/data/web-sessions \
    YTDLP_BIN=/usr/local/bin/yt-dlp \
    FFMPEG_BIN=/usr/bin/ffmpeg \
    FFPROBE_BIN=/usr/bin/ffprobe

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        ffmpeg \
        gosu \
        libgmp-dev \
        nginx \
        python3 \
        python3-venv \
        sqlite3 \
        supervisor \
    && docker-php-ext-install gmp pcntl \
    && rm -rf /var/lib/apt/lists/* \
    && php -m | grep -qx pdo_sqlite \
    && php -m | grep -qx pcntl \
    && php -m | grep -qx sqlite3 \
    && php -m | grep -qx mbstring \
    && php -m | grep -qx curl \
    && php -m | grep -qx gmp

# yt-dlp via pip (in a venv) with the default extras plus curl-cffi, which
# enables TLS impersonation targets that help with YouTube bot checks.
# YTDLP_VERSION pins the release (or "latest" for the newest on PyPI).
RUN python3 -m venv /opt/yt-dlp \
    && if [ "$YTDLP_VERSION" = "latest" ]; then \
        spec='yt-dlp[default,curl-cffi]'; \
    else \
        spec="yt-dlp[default,curl-cffi]==${YTDLP_VERSION}"; \
    fi \
    && /opt/yt-dlp/bin/pip install --no-cache-dir --upgrade pip \
    && /opt/yt-dlp/bin/pip install --no-cache-dir "$spec" \
    && ln -s /opt/yt-dlp/bin/yt-dlp /usr/local/bin/yt-dlp \
    && /usr/local/bin/yt-dlp --version \
    && /opt/yt-dlp/bin/python -c "import curl_cffi; print('curl_cffi', curl_cffi.__version__)" \
    && /usr/local/bin/yt-dlp --list-impersonate-targets >/dev/null

RUN rm -f /etc/nginx/sites-enabled/default \
    && sed -ri 's/^listen = .*/listen = 127.0.0.1:9000/' /usr/local/etc/php-fpm.d/www.conf \
    && sed -ri 's/^;?clear_env = .*/clear_env = no/' /usr/local/etc/php-fpm.d/www.conf \
    && install -d -m 0700 /data

COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/99-tgapp.ini
COPY docker/supervisord.conf /etc/supervisor/conf.d/tgapp-web.conf
COPY docker/entrypoint.sh /usr/local/bin/tgapp-entrypoint
RUN chmod 0755 /usr/local/bin/tgapp-entrypoint \
    && sh -n /usr/local/bin/tgapp-entrypoint \
    && nginx -t \
    && php-fpm -t

WORKDIR /var/www/html/tg
COPY --from=vendor /app/vendor ./vendor
COPY index.php composer.json composer.lock .env.example ./
COPY assets ./assets
COPY bin ./bin
COPY bot ./bot
COPY src ./src

RUN chown -R root:root /var/www/html/tg \
    && find /var/www/html/tg -type d -exec chmod 0755 {} + \
    && find /var/www/html/tg -type f -exec chmod 0644 {} +

EXPOSE 80

ENTRYPOINT ["/usr/local/bin/tgapp-entrypoint"]
CMD ["web"]
