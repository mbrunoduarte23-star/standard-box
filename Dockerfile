FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends sqlite3 libsqlite3-dev libpq-dev libonig-dev pkg-config \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_sqlite pdo_pgsql mbstring \
    && a2enmod rewrite

ENV BOX_DB_DRIVER=sqlite \
    BOX_DB_PATH=/var/lib/box/box.sqlite

WORKDIR /var/www/html
COPY . /var/www/html/
COPY deploy/entrypoint.sh /usr/local/bin/box-entrypoint

RUN chmod +x /usr/local/bin/box-entrypoint \
    && mkdir -p /var/lib/box /var/www/html/uploads/produtos \
    && chown -R www-data:www-data /var/lib/box /var/www/html/uploads

EXPOSE 80
ENTRYPOINT ["box-entrypoint"]
