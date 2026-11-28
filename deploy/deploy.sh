#!/usr/bin/env bash
set -euo pipefail

APP_DIR="${1:-/var/www/prod-backend}"
BRANCH="${2:-master}"

cd "$APP_DIR"

php artisan down --retry=15
trap 'php artisan up' EXIT

git pull --ff-only origin "$BRANCH"
composer install --no-dev --optimize-autoloader --no-interaction
php artisan migrate --force
php artisan optimize
php artisan queue:restart

chown -R deploy:www-data storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache
