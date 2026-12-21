# Phase 11: pin the PHP patch (matches the development runtime and avoids
# floating-tag drift; the floating `php:8.3-fpm` tag moved to a broken/non-reproducible
# build during verification and is not used).
FROM php:8.3.37-fpm AS base

RUN set -eux; \
    apt-get update; \
    apt-get install -y \
        git curl libpng-dev libpq-dev libonig-dev libxml2-dev libicu-dev \
        zip unzip libzip-dev postgresql-client procps \
        $PHPIZE_DEPS; \
    docker-php-ext-install intl pdo_pgsql mbstring exif pcntl bcmath gd zip; \
    # Install the official phpredis extension via PECL (Debian build).
    # $PHPIZE_DEPS (autoconf, gcc, make, ...) is required to compile it and is
    # purged afterwards so the runtime image stays slim.
    printf '\n\n\n\n\n\n\n\n\n\n\n\n\n\n\n\n' | pecl install redis; \
    docker-php-ext-enable redis; \
    apt-get purge -y $PHPIZE_DEPS; \
    apt-get autoremove -y; \
    rm -rf /var/lib/apt/lists/*

# Runtime limits + hardening: uploads up to 20M, bounded execution time and
# memory, and no X-Powered-By header fingerprint.
RUN printf 'expose_php=Off\nupload_max_filesize=20M\npost_max_size=25M\nmemory_limit=256M\nmax_execution_time=60\n' \
    > /usr/local/etc/php/conf.d/zz-app.ini

COPY --from=composer:2.8 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www

RUN mkdir -p storage/app/private \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

ENTRYPOINT ["docker-entrypoint.sh"]

# Run PHP-FPM in the foreground so the container stays alive; the default
# daemonize=yes would let the entrypoint exit (PID 1) right away.
CMD ["php-fpm", "-F"]

FROM base AS development

COPY . .

RUN composer install --no-interaction --prefer-dist --optimize-autoloader

RUN if [ ! -f .env ]; then \
        if [ -f .env.docker ]; then cp .env.docker .env; \
        elif [ -f .env.example ]; then cp .env.example .env; fi; \
    fi; \
    if [ -f "artisan" ] && [ ! -f ".env" ]; then php artisan key:generate; fi

RUN chown -R www-data:www-data /var/www/storage /var/www/bootstrap/cache && \
    chmod -R 775 /var/www/storage /var/www/bootstrap/cache

FROM base AS production

RUN set -eux; \
    apt-get update; \
    apt-get install -y nginx supervisor; \
    rm -rf /var/lib/apt/lists/*

COPY . .

RUN composer install --no-interaction --prefer-dist --no-dev --optimize-autoloader

RUN chown -R www-data:www-data /var/www/storage /var/www/bootstrap/cache && \
    chmod -R 775 /var/www/storage /var/www/bootstrap/cache

# Harden PHP-FPM: listen on localhost only (not exposed to network)
RUN sed -i 's/^listen = .*/listen = 127.0.0.1:9000/' /usr/local/etc/php-fpm.d/www.conf && \
    sed -i 's/^;listen.allowed_clients/listen.allowed_clients/' /usr/local/etc/php-fpm.d/www.conf && \
    sed -i 's/^listen.allowed_clients = .*/listen.allowed_clients = 127.0.0.1/' /usr/local/etc/php-fpm.d/www.conf && \
    # Ensure PHP-FPM runs in foreground under Supervisor
    sed -i 's/^;daemonize = yes/daemonize = no/' /usr/local/etc/php-fpm.conf

# Copy production Nginx and Supervisor configs
COPY production/nginx.conf /etc/nginx/conf.d/default.conf
COPY production/supervisord.conf /etc/supervisor/supervisord.conf

# Remove default nginx site
RUN rm -f /etc/nginx/sites-enabled/default

EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=10s --start-period=60s --retries=3 \
    CMD curl -f http://127.0.0.1:${PORT:-8080}/healthcheck.txt || exit 1

CMD ["supervisord", "-c", "/etc/supervisor/supervisord.conf"]
