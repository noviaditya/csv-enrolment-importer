#!/bin/sh
# Runs from the /app bind mount (not copied into the image), so edits apply on a plain `docker compose up`.
set -eu

cd /app
composer install --no-interaction --no-progress --prefer-dist

php bin/sync create-schema

exec "$@"
