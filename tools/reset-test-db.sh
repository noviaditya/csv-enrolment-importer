#!/bin/sh
# Idempotent reset of the scratch sync_test database (the Phase 2 test database),
# with its schema created. The database name is hardcoded so this can never touch
# the development database.
set -eu

exists=$(docker compose exec -T db psql -U "${DB_USER:-sync}" -d postgres -tAc \
    "SELECT 1 FROM pg_database WHERE datname='sync_test'")
if [ "$exists" != "1" ]; then
    docker compose exec -T db psql -U "${DB_USER:-sync}" -d postgres -c "CREATE DATABASE sync_test"
fi

docker compose exec -T -e DB_NAME=sync_test api php bin/sync create-schema

docker compose exec -T db psql -U "${DB_USER:-sync}" -d sync_test -v ON_ERROR_STOP=1 -c \
    "ALTER TABLE enrolments DROP CONSTRAINT IF EXISTS boom" \
    -c "TRUNCATE enrolments, people, import_runs RESTART IDENTITY CASCADE"
