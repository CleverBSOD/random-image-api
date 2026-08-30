FROM php:8.3-apache

# The runtime includes PHP, Apache, SQLite tooling and all PDO drivers this
# project supports. No PHP installation is required on the 1Panel host.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends libcurl4-openssl-dev libpq-dev libsqlite3-dev sqlite3; \
    docker-php-ext-install -j "$(nproc)" curl pdo_mysql pdo_pgsql pdo_sqlite; \
    a2enmod rewrite; \
    printf '%s\n' \
        '<Directory /var/www/html>' \
        '    AllowOverride All' \
        '    Require all granted' \
        '</Directory>' \
        > /etc/apache2/conf-available/random-image-api.conf; \
    a2enconf random-image-api; \
    rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY . /var/www/html/

RUN mkdir -p /var/lib/random-image-api \
    && chown -R www-data:www-data /var/www/html /var/lib/random-image-api

EXPOSE 80
