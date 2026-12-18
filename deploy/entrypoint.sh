#!/bin/sh
set -eu

PORT="${PORT:-80}"
DB_PATH="${BOX_DB_PATH:-/var/lib/box/box.sqlite}"

mkdir -p "$(dirname "$DB_PATH")" /var/www/html/uploads/produtos
chown -R www-data:www-data "$(dirname "$DB_PATH")" /var/www/html/uploads

if [ ! -f "$DB_PATH" ]; then
  echo "Inicializando banco SQLite do BOX..."
  sqlite3 "$DB_PATH" < /var/www/html/database/schema.sqlite.sql
fi

if [ -n "${BOX_SEED_PASSWORD:-}" ]; then
  echo "Executando seed do usuário gestor..."
  BOX_DB_DRIVER=sqlite BOX_DB_PATH="$DB_PATH" \
    BOX_SEED_PASSWORD="$BOX_SEED_PASSWORD" \
    BOX_SEED_LOGIN="${BOX_SEED_LOGIN:-admin}" \
    BOX_SEED_EMPRESA="${BOX_SEED_EMPRESA:-Standard}" \
    BOX_SEED_NOME="${BOX_SEED_NOME:-Administrador}" \
    php /var/www/html/database/seed.php
fi

# O Apache roda como www-data e precisa gravar vendas, produtos e sessões no SQLite.
touch "$DB_PATH"
chown www-data:www-data "$DB_PATH"
chmod 664 "$DB_PATH"

sed -ri "s/^Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \\*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf
printf 'ServerName localhost\n' > /etc/apache2/conf-available/box-servername.conf
 a2enconf box-servername >/dev/null

exec apache2-foreground
