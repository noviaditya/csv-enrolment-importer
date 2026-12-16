# enrolment-sync

A CSV enrolment importer that previews before it writes. Every row is classified
with a reason (`create`, `update`, `unchanged`, `skip` or `conflict`) before
anything touches the database, re-runs are idempotent, and a stale export can
never overwrite fresher data. The web UI, the CLI, the HTTP API and the MCP
server are thin adapters over one shared `ImportService`, so they all behave the
same way.

## Prerequisites

Docker with Compose v2. Nothing else needs to be installed on the host.

## Quick start

```sh
docker compose up
```

The first run builds the api image and installs the web dependencies, so allow a
few minutes. The api container creates the database schema on start. When the
`db`, `api` and `web` services report healthy (see `docker compose ps`), open the
web UI at http://localhost:5173.

## URLs and ports

| Service | URL / address | Notes |
|---|---|---|
| Web UI | http://localhost:5173 | Vite dev server, proxies `/api` to the api service |
| API | http://localhost:8080 | JSON over HTTP |
| Health check | http://localhost:8080/api/health | Returns `{"status":"ok","db":"ok"}` |
| PostgreSQL | `127.0.0.1:5432` | Bound to loopback only; credentials from `.env` |

## Using the web UI

1. **Upload** a CSV file. The file is validated, stored and classified; a
   file-level error shows the server message.
2. **Preview** shows the counts, a filterable and searchable table of every row
   with its reason and changes, and a **Download rejects.csv** link for the rows
   that need fixing.
3. **Result** shows the applied counts, the run id and duration after confirming
   the apply, and offers **Import Another File**.

## Using the CLI

Run the CLI inside the api container; the repository is mounted at `/app`.

```sh
# Dry run of the sample file (writes nothing), JSON output
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json

# Apply the sample file
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv

# Create or update the schema (idempotent)
docker compose exec api php bin/sync create-schema
```

On an empty database the sample dry run reports 32 `create`, row 5
`invalid_email`, row 10 `missing_field`, and rows 15 and 16
`role_conflict_in_file`.

## Exit codes

| Code | Meaning |
|---|---|
| 0 | Completed (even when rows are rejected) |
| 1 | Unexpected error |
| 2 | Invalid arguments |
| 3 | File-level error (missing, unreadable, malformed, bad header) |
| 4 | Database unavailable |
| 75 | An import is already running |

## Configuration

Configuration comes from the environment. Defaults live only in
`docker-compose.yml`, and `.env.example` documents them. Copy it to `.env` to
override.

| Variable | Meaning | Compose default |
|---|---|---|
| `DB_HOST` | PostgreSQL host | `db` |
| `DB_PORT` | PostgreSQL port | `5432` |
| `DB_USER` | PostgreSQL user | `sync` |
| `DB_PASSWORD` | PostgreSQL password | `sync` |
| `DB_NAME` | PostgreSQL database | `sync` |
| `UPLOAD_DIR` | Where uploaded files are stored | `/app/var/uploads` |
| `PREVIEW_TTL_SECONDS` | How long a preview stays valid | `3600` |
| `MCP_TOKEN_SECRET` | Signs MCP apply tokens | `dev-only-change-me` |

`MCP_TOKEN_SECRET` must be changed to a real secret outside development.

## HTTP API

Errors are `application/problem+json` (`type`, `title`, `status`, `detail`, `code`).

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/health` | Liveness and DB ping |
| POST | `/api/previews` | Upload a CSV and create a preview |
| GET | `/api/previews/{id}/rows` | Page, filter and search preview rows |
| GET | `/api/previews/{id}/rejects.csv` | Download the rows that need fixing |
| POST | `/api/previews/{id}/apply` | Apply the preview (idempotent) |
| GET | `/api/imports/{id}` | Fetch a past import run |

## MCP server

The MCP server speaks JSON-RPC 2.0 over stdio. Register it with an MCP client,
for example:

```json
{
  "mcpServers": {
    "enrolment-sync": {
      "command": "docker",
      "args": ["compose", "exec", "-T", "api", "php", "bin/mcp"]
    }
  }
}
```

Two tools are available:

- `preview_import({file})` classifies a CSV read-only and returns the summary,
  the first problem rows and a token.
- `apply_import({file, token})` applies the file and returns the applied counts,
  drift, run id and duration. It needs the token from `preview_import`.

The human-in-the-loop rule: an agent cannot apply without a token the human
received from a preview of the same file. Tokens expire with the preview and are
single use. The `file` path is a path inside the api container (the repo is
mounted at `/app`, so `/app/sample/enrolments_sample.csv` works). stdout is
protocol only; logs go to stderr. `MCP_TOKEN_SECRET` signs the tokens.

## Running the tests

PHP unit and CLI process tests, static analysis and code style run inside the api
container; the CLI and process tests use the compose database.

```sh
docker compose exec api composer test
docker compose exec api composer analyse
docker compose exec api composer cs
```

Playwright E2E tests run against the full compose stack. Empty the dev database
first, then run the suite:

```sh
docker compose up -d --build
sh web/e2e/reset-db.sh --yes
docker compose --profile e2e run --rm e2e
```

The 200k-row performance test is opt-in. Generate a large messy file and run the
Perf suite:

```sh
docker compose exec api php tools/gen_large.php --rows=200000 --seed=1 --out=/tmp/large.csv
docker compose exec -e RUN_PERF=1 api vendor/bin/phpunit --testsuite Perf
```

## Project layout

```
bin/sync            CLI entry point
bin/mcp             MCP stdio entry point
public/index.php    HTTP entry point
src/
  Config            Environment configuration
  Domain            Value objects and enums
  Csv               Streaming CSV reader and limits
  Normalise         Email, name and time normalisation
  Validate          Row validation
  Import            ImportService, classification, preview/apply
  Persistence       Database access and migrations
  Upload            Safe upload storage and upload guard
  Cli               CLI command wiring and formatters
  Http              Router, controllers and problem+json
  Mcp               JSON-RPC server, tools and tokens
  Log               Structured JSON logging
```

The three entry points (`bin/sync`, `public/index.php`, `bin/mcp`) are adapters
that parse input and format output; all behaviour lives in `ImportService`.

## Documentation

- `DECISIONS.md`: the decisions taken and how the brief's ambiguities were
  resolved.
- `AI_USAGE.md`: where AI helped, one concrete mistake and how it was caught,
  and how the hidden starter-file instructions were handled.
