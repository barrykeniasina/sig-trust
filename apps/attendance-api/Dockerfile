# SIG Workforce API: Laravel 12 on PHP 8.4 FPM with the Microsoft SQL Server driver.
# The gateway talks FastCGI to port 9000; there is no HTTP server in this image.
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative

FROM php:8.4-fpm-bookworm
ARG SQLSRV_VERSION=5.12.0
RUN apt-get update && apt-get install -y --no-install-recommends curl gnupg ca-certificates unixodbc-dev \
    && curl -fsSL https://packages.microsoft.com/keys/microsoft.asc | gpg --dearmor -o /usr/share/keyrings/microsoft.gpg \
    && echo "deb [arch=amd64 signed-by=/usr/share/keyrings/microsoft.gpg] https://packages.microsoft.com/debian/12/prod bookworm main" > /etc/apt/sources.list.d/mssql.list \
    && apt-get update && ACCEPT_EULA=Y apt-get install -y --no-install-recommends msodbcsql18 \
    && pecl install sqlsrv-${SQLSRV_VERSION} pdo_sqlsrv-${SQLSRV_VERSION} \
    && docker-php-ext-enable sqlsrv pdo_sqlsrv opcache \
    && apt-get purge -y gnupg unixodbc-dev && apt-get autoremove -y && rm -rf /var/lib/apt/lists/* /tmp/pear
# GD (JPEG/PNG) for employee photos: every upload is decoded and re-encoded, which checks it
# is a real image and drops metadata such as the phone's GPS position.
RUN apt-get update && apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev \
    && docker-php-ext-configure gd --with-jpeg && docker-php-ext-install -j"$(nproc)" gd \
    && apt-mark manual libjpeg62-turbo libpng16-16 \
    && apt-get purge -y libjpeg62-turbo-dev libpng-dev && apt-get autoremove -y && rm -rf /var/lib/apt/lists/*

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-sig.ini
COPY docker/fpm.conf /usr/local/etc/php-fpm.d/zz-sig.conf
COPY docker/entrypoint.sh /usr/local/bin/sig-entrypoint
WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app /var/www/html
RUN rm -rf tests .env .env.example && chmod +x /usr/local/bin/sig-entrypoint \
    && mkdir -p storage/framework/outlook storage/framework/cache storage/framework/views storage/framework/sessions storage/logs \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data
EXPOSE 9000
ENTRYPOINT ["sig-entrypoint"]
CMD ["php-fpm"]
