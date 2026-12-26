FROM php:8.2-apache

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libonig-dev \
        libpng-dev \
        libsqlite3-dev \
        libxml2-dev \
        libzip-dev \
        unzip \
        zlib1g-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" gd zip \
    && for ext in dom mbstring pdo_sqlite xml; do \
         php -r "exit(extension_loaded('$ext') ? 0 : 1);" || docker-php-ext-install "$ext"; \
       done \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite \
    && sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/conf-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' -e '/<Directory /,/<\/Directory>/s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '\ndisplay_errors = Off\nlog_errors = On\nerror_log = /dev/stderr\n' >> "$PHP_INI_DIR/php.ini"


COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader

COPY . .

RUN mkdir -p storage/logos \
    && chown -R www-data:www-data storage \
    && chmod -R 775 storage

EXPOSE 10000

CMD ["sh", "-c", "sed -ri \"s/^Listen 80/Listen ${PORT:-10000}/\" /etc/apache2/ports.conf && sed -ri \"s~<VirtualHost \\*:80>~<VirtualHost *:${PORT:-10000}>~\" /etc/apache2/sites-available/000-default.conf && apache2-foreground"]
