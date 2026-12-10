# ---------------------------------------------------------------------------
# Stage 1 — Ziggy JS source. resources/js/app.js imports ../../vendor/tightenco/ziggy,
# so the Vite build needs that one package from vendor/. Fetched here (cached on
# composer.lock) so the frontend build works from a clean checkout.
# ---------------------------------------------------------------------------
FROM composer:2 AS ziggy-src
WORKDIR /app
COPY composer.json composer.lock ./
RUN COMPOSER_AUTH='{}' composer install --no-dev --no-scripts --no-autoloader \
    --ignore-platform-reqs --no-interaction --no-progress

# ---------------------------------------------------------------------------
# Stage 2 — Frontend build (Node lives ONLY in this stage; it never ships in the
# runtime image). Pinned to an exact patch release like the PHP base below;
# 24.22.1 (2026-10-21) carries the Oct 2026 security fixes (CVE-2026-111497 etc.).
# Bump deliberately; build with --pull.
# ---------------------------------------------------------------------------
FROM node:24.22.1-bookworm-slim AS frontend
WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci --prefer-offline 2>/dev/null || npm install

COPY . .
COPY --from=ziggy-src /app/vendor/tightenco/ziggy ./vendor/tightenco/ziggy

# Production VITE env vars injected as build args.
# All ARG values have safe defaults for local builds; CI passes production values.
ARG VITE_STORAGE_BASE_URL=https://mis.crc.pshs.edu.ph/media
ARG VITE_PUSHER_HOST=localhost
ARG VITE_PUSHER_PORT=9601
ARG VITE_PUSHER_SCHEME=http
ARG VITE_PUSHER_APP_KEY=bugsaymis-app-key
ARG VITE_PUSHER_APP_CLUSTER=mt1
ARG VITE_VAPID_PUBLIC_KEY=

ENV VITE_STORAGE_BASE_URL=${VITE_STORAGE_BASE_URL}
ENV VITE_PUSHER_HOST=${VITE_PUSHER_HOST}
ENV VITE_PUSHER_PORT=${VITE_PUSHER_PORT}
ENV VITE_PUSHER_SCHEME=${VITE_PUSHER_SCHEME}
ENV VITE_PUSHER_APP_KEY=${VITE_PUSHER_APP_KEY}
ENV VITE_PUSHER_APP_CLUSTER=${VITE_PUSHER_APP_CLUSTER}
ENV VITE_VAPID_PUBLIC_KEY=${VITE_VAPID_PUBLIC_KEY}

RUN NODE_OPTIONS=--max-old-space-size=4096 npm run build

# ---------------------------------------------------------------------------
# Stage 3 — Runtime image (PHP-FPM + nginx). No Node.js.
# ---------------------------------------------------------------------------
# Pinned to the exact patch release AND the Debian release (trixie, the OS prod runs today), so the OS and its
# mysqldump client can't change on a rebuild — a Debian bump must be a deliberate edit here.
# 8.4.27 fixes PHP2Shell (CVE-2026-109618/109619). Bump deliberately; --pull the base on every build.
FROM php:8.4.27-fpm-trixie

RUN apt-get update && apt-get install -y \
    git curl zip unzip libpng-dev libonig-dev libxml2-dev libzip-dev libfreetype6-dev libjpeg-dev \
    cron default-mysql-client supervisor nginx awscli age \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd zip

# phpredis via PIE (PECL's replacement; pecl.php.net has been failing our builds). PIE is mounted for this
# step only — it is not kept in the image — and installs + enables the extension. unzip comes from the apt list above.
RUN --mount=type=bind,from=ghcr.io/php/pie:bin,source=/pie,target=/usr/local/bin/pie \
    pie install --no-cache phpredis/phpredis:6.3.0

COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Static ffmpeg/ffprobe for meeting audio normalisation (queue worker only; FPM has proc_open disabled).
COPY --from=mwader/static-ffmpeg:7.1 /ffmpeg /ffprobe /usr/local/bin/

WORKDIR /var/www

COPY . .

# OpenTelemetry boots and its shutdown handler tries to export even during
# build-time artisan calls (composer's post-autoload-dump package:discover).
# No ADOT sidecar exists during the build, and the failed export crashes the
# step with a non-zero exit — not just a logged warning. ECS's runtime env
# vars (from SSM) override this default once the container actually starts.
ENV OTEL_SDK_DISABLED=true

RUN COMPOSER_AUTH='{}' composer install --no-dev --optimize-autoloader

# Vite output from the frontend stage (public/build is excluded by .dockerignore).
COPY --from=frontend /app/public/build /var/www/public/build

# Ensure all storage/bootstrap directories exist and are writable at runtime
RUN mkdir -p \
        /var/www/storage/logs \
        /var/www/storage/app/public \
        /var/www/storage/framework/cache/data \
        /var/www/storage/framework/sessions \
        /var/www/storage/framework/views \
        /var/www/bootstrap/cache \
        /var/lib/nginx/body \
        /var/lib/nginx/proxy \
        /var/lib/nginx/fastcgi \
        /var/lib/nginx/uwsgi \
        /var/lib/nginx/scgi \
        /var/log/nginx \
        /var/run/nginx \
    && chmod -R 775 /var/www/storage /var/www/bootstrap/cache \
    && chown -R www-data:www-data \
        /var/www/storage \
        /var/www/bootstrap/cache \
        /var/lib/nginx \
        /var/log/nginx \
        /var/run/nginx

RUN echo "expose_php = Off" > /usr/local/etc/php/conf.d/security.ini \
    && echo "display_errors = Off" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "log_errors = On" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "session.cookie_httponly = 1" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "session.cookie_secure = 1" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "session.use_strict_mode = 1" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "memory_limit = 512M" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "upload_max_filesize = 20M" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "post_max_size = 25M" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "session.upload_progress.enabled = 0" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "max_execution_time = 120" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "allow_url_fopen = Off" >> /usr/local/etc/php/conf.d/security.ini \
    && echo "open_basedir = /var/www:/tmp:/usr/local/etc/php:/dev/stdin:/dev/stdout:/dev/stderr" >> /usr/local/etc/php/conf.d/security.ini

# disable_functions is FPM-only: the Laravel scheduler (cron -> schedule:run) spawns
# every task through Symfony Process, which needs proc_open in the CLI SAPI.
RUN echo "[www]" > /usr/local/etc/php-fpm.d/zz-security.conf \
    && echo "php_admin_value[disable_functions] = system,shell_exec,passthru,proc_open,popen,pcntl_exec" >> /usr/local/etc/php-fpm.d/zz-security.conf

# The php:8.4-fpm default pool is pm.max_children=5 — a couple of slow
# requests (large base64 uploads, long streams) starve the whole app and
# spike ALB p99 latency. Sized for the 2 vCPU / 4GB Fargate task (shared
# with nginx + soketi + adot): ~24 workers × ~100MB RSS + siblings fits 4GB
# with headroom; max_requests recycles workers to cap leaks. listen.backlog
# matches nginx's listen backlog so bursts queue instead of erroring.
# request_slowlog_timeout logs the request + script to the container log when it
# is still running after 5s (the stack trace needs SYS_PTRACE, which Fargate does
# not grant by default), so a latency stall can be matched to a request.
RUN { \
        echo "[www]"; \
        echo "pm = dynamic"; \
        echo "pm.max_children = 24"; \
        echo "pm.start_servers = 8"; \
        echo "pm.min_spare_servers = 4"; \
        echo "pm.max_spare_servers = 12"; \
        echo "pm.max_requests = 500"; \
        echo "listen.backlog = 4096"; \
        echo "request_slowlog_timeout = 5s"; \
        echo "slowlog = /proc/self/fd/2"; \
    } > /usr/local/etc/php-fpm.d/zz-pool-sizing.conf

# OPcache ships enabled but with stock sizing: 10k max files (the app + no-dev
# vendor tree exceeds this → cache thrash) and 128M memory. validate_timestamps
# is OFF because containers are immutable and deploys are blue-green — code
# NEVER changes in a running task. Consequence: hot-patching a file inside a
# live container will not take effect; a full deploy is required (already the rule).
RUN { \
        echo "opcache.memory_consumption = 256"; \
        echo "opcache.max_accelerated_files = 32531"; \
        echo "opcache.interned_strings_buffer = 32"; \
        echo "opcache.validate_timestamps = 0"; \
    } > /usr/local/etc/php/conf.d/zz-opcache-tuning.ini

RUN echo "* * * * * root . /etc/environment; cd /var/www && php artisan schedule:run >> /var/log/cron.log 2>&1" > /etc/cron.d/laravel-scheduler \
    && chmod 0644 /etc/cron.d/laravel-scheduler

# Amazon RDS CA bundle: lets the backup's mysqldump verify the RDS server certificate over TLS instead of skipping SSL.
RUN curl -fsSL https://truststore.pki.rds.amazonaws.com/global/global-bundle.pem -o /etc/ssl/certs/rds-global-bundle.pem \
    && grep -q 'BEGIN CERTIFICATE' /etc/ssl/certs/rds-global-bundle.pem \
    && chmod 0644 /etc/ssl/certs/rds-global-bundle.pem

# DB backups run from cron directly (bash dumps, PHP only uploads) — a mysqldump spawned by PHP exits 1 silently in prod.
# Cron runs in UTC: 22:00,00:00,04:00,09:00 UTC = 06:00,08:00,12:00,17:00 PHT. Output goes to the container log (CloudWatch).
RUN echo "0 22,0,4,9 * * * root set -a; . /etc/environment; set +a; bash /var/www/scripts/db-backup-dump.sh >> /proc/1/fd/1 2>&1" > /etc/cron.d/db-backup \
    && chmod 0644 /etc/cron.d/db-backup

COPY docker/nginx-main.conf /etc/nginx/nginx.conf
COPY docker/nginx-app.conf /etc/nginx/sites-enabled/default
RUN rm -f /etc/nginx/sites-enabled/default.conf 2>/dev/null; \
    rm -f /etc/nginx/conf.d/default.conf 2>/dev/null; true

COPY docker/supervisord.conf /etc/supervisor/conf.d/bugsaymis.conf
COPY docker/supervisord-worker.conf /etc/supervisor/conf.d/bugsaymis-worker.conf

COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 80

CMD ["/usr/local/bin/docker-entrypoint.sh"]
