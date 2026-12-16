#!/bin/sh
# Reset the DEV compose database and upload directory for E2E runs.
#
# Empties enrolments, people, import_runs, import_previews and preview_rows in
# the compose dev database, and removes loose upload files. Never touches
# schema_migrations.
#
# Phase 6 README should document:
#   docker compose --profile e2e run --rm e2e
#   sh web/e2e/reset-db.sh --yes
set -eu

if [ "${1:-}" != "--yes" ]; then
    echo "Usage: sh web/e2e/reset-db.sh --yes" >&2
    echo "This empties enrolments, people, import_runs, import_previews and preview_rows" >&2
    echo "in the compose dev database and clears loose files in the upload directory." >&2
    exit 2
fi

echo "Emptying the compose dev database tables..."
docker compose exec -T db sh -c \
    'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c \
     "TRUNCATE enrolments, people, import_runs, import_previews, preview_rows"'

echo "Clearing loose upload files..."
docker compose exec -T api sh -c \
    'dir="${UPLOAD_DIR:-/app/var/uploads}"; removed=$(find "$dir" -mindepth 1 -maxdepth 1 -type f ! -name ".gitkeep" -delete -print | wc -l); echo "Removed $removed upload file(s) from $dir"'

echo "Reset complete."
