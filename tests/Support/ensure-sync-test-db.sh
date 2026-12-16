#!/bin/sh
# Prepare the scratch sync_test database. Never touches the development database.
# Usage: sh tests/Support/ensure-sync-test-db.sh [--reset]
set -eu

docker compose up -d --wait db api

exists=$(docker compose exec -T db psql -U "${DB_USER:-sync}" -d postgres -tAc \
    "SELECT 1 FROM pg_database WHERE datname='sync_test'")
if [ "$exists" != "1" ]; then
    docker compose exec -T db psql -U "${DB_USER:-sync}" -d postgres -c "CREATE DATABASE sync_test"
fi

docker compose exec -T -e DB_NAME=sync_test api php bin/sync create-schema

if [ "${1:-}" = "--reset" ]; then
    docker compose exec -T db psql -U "${DB_USER:-sync}" -d sync_test -c \
        "TRUNCATE enrolments, people, import_runs RESTART IDENTITY CASCADE"
fi
