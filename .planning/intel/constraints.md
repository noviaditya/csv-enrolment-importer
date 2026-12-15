# Constraints (from SPECs)

Sources: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md (BE) and /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/02-frontend-spec.md (FE). Both are drafts v0.1, not locked.

# Backend (01-backend-spec.md)

## BE: Stack and tooling
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: nfr
- content:
  - PHP 8.4, `declare(strict_types=1)` everywhere, PSR-12, no global state (per CONVENTIONS.md).
  - Custom `docker/api.Dockerfile` from `php:8.4-cli`: install `pdo_pgsql` (libpq-dev), `intl` (Normalizer), composer. Official image already has `mbstring`.
  - Dependencies minimal: `phpunit`, `phpstan` (max), `php_codesniffer`. No framework. Tiny hand-written router (about 60 lines) and CLI parser; optional `symfony/console` if hand-rolled arg handling gets noisy.
  - API served with `PHP_CLI_SERVER_WORKERS=4 php -d memory_limit=128M -S 0.0.0.0:8080 -t public` (workers make the two-imports-at-once test real).
  - Config only via env: `DB_HOST DB_PORT DB_USER DB_PASSWORD DB_NAME`, `UPLOAD_DIR`, `PREVIEW_TTL_SECONDS`, `MCP_TOKEN_SECRET`. Ship `.env.example`. Defaults exist only in compose, never in code.
  - Database: PostgreSQL 16.

## BE: Layout and ImportService contract
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: api-contract
- content:
```
bin/sync                       CLI entry
public/index.php               HTTP entry
bin/mcp                        MCP stdio entry (optional)
src/
  Domain/      Action, Reason (enums), RowResult (with a Problem list), ImportSummary, NormalisedRow
  Csv/         CsvReader (stream, BOM, delimiter, header map), FileError
  Normalise/   EmailNormaliser, NameNormaliser, InstitutionTime
  Validate/    RowValidator (returns NormalisedRow | non-empty Problem list)
  Import/      FileAnalyser (pass 1), Classifier (pass 2), ImportService (preview/apply)
  Persistence/ Db (PDO factory), Migrator, EnrolmentRepository, PreviewStore, ImportLock
  Cli/         ImportCommand, CreateSchemaCommand, Formatter(Json|Text)
  Http/        Router, PreviewController, ImportController, ProblemDetails
  Mcp/         Server, Tools
migrations/    001_init.sql ...
tests/         Unit/ Integration/ (real Postgres) Fixtures/
```
  Rule: adapters parse input and format output only. All behaviour lives in `ImportService`.
```php
interface ImportService {
  public function preview(string $path, PreviewSink $sink): ImportSummary;     // writes nothing to domain tables
  public function apply(string $path, ApplyOptions $o): ApplyResult;           // locked, atomic, re-classifies
}
```
  `PreviewSink` is an iterator-style callback receiving `RowResult` one at a time: CLI sink prints/aggregates, HTTP sink bulk-inserts into `preview_rows`. Keeps memory flat.

## BE: Data model
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: schema
- content:
```sql
people(
  id bigserial pk, email text not null unique,            -- normalised, lower-case
  first_name text not null, last_name text not null,
  name_source_updated_at timestamptz not null,             -- staleness for names
  created_at timestamptz default now(), updated_at timestamptz default now(),
  check (email = lower(email))
);
enrolments(
  id bigserial pk, person_id bigint not null references people(id),
  course_code text not null,                               -- trim + upper
  role text not null check (role in ('student','teacher','assistant')),
  status text not null check (status in ('active','suspended')),
  starts_at timestamptz not null, ends_at timestamptz not null,
  source_updated_at timestamptz not null,                  -- S-02: CSV `notes` is ignored, not stored
  created_at timestamptz default now(), updated_at timestamptz default now(),
  unique (person_id, course_code),                         -- D-02: role is an attribute
  check (ends_at >= starts_at)
);
import_runs(id uuid pk, channel text, file_name text, file_sha256 text, started_at, finished_at,
  status text, counts jsonb, error text);
import_previews(id uuid pk, file_path text, file_sha256 text, file_name text, summary jsonb,
  created_at, expires_at, applied_run_id uuid null);
preview_rows(preview_id uuid, line int, action text, reason text, problems jsonb,
  email text, course_code text, role text, changes jsonb, primary key (preview_id, line));
create index on preview_rows(preview_id, action, reason);
```
  `create-schema` is idempotent (`schema_migrations` table + `IF NOT EXISTS`); the api container runs it on start. CLI `--dry-run` uses no persistent tables (read, validate, read-only DB lookup, print). `preview_rows` and `import_previews` are only for web/API/MCP preview sessions and are not domain data.

## BE: CSV reading rules
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: protocol
- content:
  - Streaming only (`fopen` + `fgetcsv` or `SplFileObject`); never `file()` / `str_getcsv` on the whole file. Strip UTF-8 BOM, handle CRLF/LF, quoted embedded newlines.
  - Encoding: accept UTF-8; if invalid UTF-8 and valid Windows-1252, transcode and record a warning (D-09). Otherwise file-level error.
  - Delimiter: sniff `,` `;` `\t` from the header line (D-09).
  - Header: case-insensitive, trimmed, any order, extra columns ignored; any required header missing = file-level error (nothing processed).
  - `line` = 1-based index of the data record (header excluded), counted per CSV record; quoted multi-line cell is one line; blank lines consume a number but emit no row (D-08).
  - Row with fewer cells than header: absent fields are `missing_field`. Extra cells/columns ignored, not an error (D-06). Unterminated quote = file-level error citing the line.

## BE: Normalisation and validation rules
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: protocol
- content:
  - Validator runs every check and collects all failures as `problems[]` (each `{reason, field, message}`). Row's primary `reason` is the first problem in order: `missing_field`, `invalid_email`, `invalid_value`, `bad_date`, `ends_before_start` (D-23). `ends_before_start` only evaluated when both dates valid.
  1. Trim all cells. Required non-empty: email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at, else `missing_field`. `notes` ignored (S-02).
  2. Email: trim, NFC, lowercase; exactly one `@`; local <= 64, total <= 254; non-empty domain with a dot; no whitespace/angle brackets/`mailto:`; `filter_var(FILTER_VALIDATE_EMAIL)`. Else `invalid_email` (`john@example.com@example.com` fails). No plus-tag or dot stripping.
  3. role/status: trim + lowercase, must be in enum, else `invalid_value` (D-06).
  4. Dates: strict `YYYY-MM-DD'T'HH:MM[:SS]` (also space separator); anything else, impossible dates (Feb 30), or explicit offset/`Z` = `bad_date` (D-04). Convert `Pacific/Auckland` -> UTC. Nonexistent local time (e.g. 2026-09-27 02:30) = `bad_date`. Ambiguous local time (e.g. 2026-04-05 02:30) resolves to the first occurrence (D-05).
  5. `ends_at` strictly before `starts_at` = `ends_before_start` (equal allowed, D-07).
  6. Names: trim, collapse inner whitespace, NFC, strip control/zero-width chars; title-case only if entirely lower or entirely upper (keeps `McDonald`, `DiCaprio`), handling `'`, `-`, particles (`van`, `de`, `la`). Keep `O'Brien`.
  7. course_code: trim + uppercase; free text, no course table (D-18).
  8. notes: ignored (S-02).

## BE: File analysis memory structure
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: nfr
- content: Pass 1 over valid rows only. Key `K = sha1(email|course_code)` as 20 raw bytes. One map `K -> {firstLine, firstRole(2 bits), firstSourceTs(int), conflict(bool)}`. Second small set holds `K|role` for duplicate detection only if needed (or encode role inside the value). Estimated about 120 B/entry, 200k rows about 25 MB. Measured by the perf test.

## BE: Classification precedence (pass 2)
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: protocol
- content: Pass 2 re-reads the file. In this precedence:
  1. Validation failure -> `skip` + reason. Takes no part below.
  2. `K` has more than one distinct role among valid rows -> `conflict`/`role_conflict_in_file` for every row of the group (takes precedence over duplicate/stale).
  3. Not first row for `(email, course, role)`: later `source_updated_at` strictly older than first -> `skip`/`stale_source`; otherwise -> `skip`/`duplicate_in_file` (first occurrence wins even if later is newer, D-03).
  4. First/only row: DB lookup in batches of 1,000 keys via `unnest()`: no stored enrolment -> `create`/`ok`; stored `source_updated_at` newer than row -> `skip`/`stale_source`; otherwise compare every stored field (person name where the row is not stale for the name, role, status, starts/ends, source_updated_at): identical -> `unchanged`/`ok`; any difference -> `update`/`ok` with `changes` = `{field: {from, to}}`. Equal timestamps with different data: file wins (D-10).
  - `reason` for `update`/`unchanged` is `ok` (closed vocabulary). Richer `changes` and human `message` are for UI/API only.

## BE: Apply transaction
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: protocol
- content:
```
BEGIN;
SELECT pg_try_advisory_xact_lock(<const key>)   -- false => ImportInProgress (CLI exit 75, HTTP 409)
re-run classification (same code as preview)
upsert people (deduped per email in batch: max(source_updated_at) wins)   -- avoids "ON CONFLICT cannot affect row a second time"
upsert enrolments via INSERT ... SELECT FROM unnest(...) ON CONFLICT (person_id, course_code)
   DO UPDATE SET ... WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at
                      AND (enrolments.*) IS DISTINCT FROM ...   -- never older, never no-op writes
insert import_runs row
COMMIT;
```
  - Batches of 1,000-5,000 rows; one transaction for the whole file (DB error = full rollback + clear message).
  - `skip`/`conflict` rows never written. Valid rows applied (record-level rejection, D-11).
  - `updated_at` changes only when a data column changes; re-import is a true no-op on domain tables (D-12: `import_runs` is audit metadata, excluded from "nothing changes").
  - Lock key `hashtext('enrolment-sync:import')`. Fail-fast, not wait. Conditional `WHERE` is second line of defence.

## BE: CLI contract
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: api-contract
- content:
```
php bin/sync import --file <csv> [--dry-run] [--format=json|text]
php bin/sync create-schema
```
  - `--format=json` prints exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}]}` on stdout. One object per line; `reason` = row's primary problem (D-23); no extra keys, no logs on stdout. Stream rows (write `{"rows":[` then each element then `]}`).
  - Text format: per-row lines listing every problem on the row, plus a summary table. Real run also prints counts applied.
  - Logs: structured JSON to stderr.
  - Exit codes: 0 completed (even if rows rejected), 1 unexpected error, 2 invalid CLI args, 3 file-level error (missing/unreadable/malformed/bad header), 4 database unavailable, 75 import already running. Documented in README.
  - Dry run opens DB read-only (`SET TRANSACTION READ ONLY`) and works against an empty DB.
  - Missing `--file`, unknown flag, bad `--format`: usage message and exit 2, no stack traces.

## BE: HTTP API
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: api-contract
- content:
  - `POST /api/previews` multipart `file`: store file, run preview. 201 `{id, file:{name,size,sha256}, summary:{total, by_action, by_reason}, expires_at}`; 422 file-level error; 413 too large.
  - `GET /api/previews/{id}/rows?action=&reason=&q=&page=&per_page=`: paged, filtered. `{rows:[{line,action,reason,problems,email,course_code,role,changes}], page, per_page, total}`; per_page max 200.
  - `POST /api/previews/{id}/apply`: 200 `{run_id, applied:{create,update,unchanged,skipped,conflict}, drift, duration_ms}`; 409 `import_in_progress`; 410 expired; repeating returns the stored result (idempotent).
  - `GET /api/previews/{id}/rejects.csv`: original columns + `reject_line, reject_reason` (primary) + `reject_messages` (all problems, `; `-separated); streams by re-reading stored file.
  - `GET /api/imports/{id}`: past run result.
  - `GET /api/health`: liveness + DB ping.
  - Error body RFC 7807 `{type,title,status,detail,code}`. Upload limits via `upload_max_filesize`/`post_max_size` (about 200M) with clear 413 message. Expired previews cleaned opportunistically (TTL default 1 h), files in `UPLOAD_DIR`.
  - `rejects.csv` contains validation failures and `conflict` rows. `duplicate_in_file` and `stale_source` informational, reachable by preview filters (D-13).

## BE: MCP (optional, stdio)
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: protocol
- content:
  - Hand-rolled JSON-RPC 2.0: `initialize`, `tools/list`, `tools/call`. stdout is protocol only; all logging to stderr.
  - `preview_import({file})` -> runs preview, returns summary + first N problem rows + `token`.
  - `apply_import({file, token})` -> verifies `token = HMAC(MCP_TOKEN_SECRET, preview_id|file_sha256|expiry)` against the current sha256 of the same file, not expired, not already used; otherwise refuses with explanatory error. Calls the same `ImportService::apply`.
  - Tokens recorded in `import_previews` so single-use is enforced.

## BE: Observability and errors
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: nfr
- content:
  - Typed exceptions per layer (`FileError`, `ImportInProgress`, `DatabaseUnavailable`, `PreviewExpired`); adapters map to exit codes / HTTP statuses. No raw PDO messages leak.
  - Log events: `import.started`, `import.preview.done`, `import.apply.done`, `import.failed` with run id, counts, duration, file sha256.
  - `batch_origin` log key from starter `docker-compose.yml` comment is not implemented (DECISIONS.md S-01).

## BE: Performance budget
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md
- type: nfr
- content: No unbounded arrays except the pass-1 map; batches released each iteration. `memory_get_peak_usage()` assertion in perf test, target below 80 MB at 200k rows. Aim below 60 s for preview and apply on a laptop; `unnest()` batch SQL and one transaction. Unique indexes cover lookups; `ANALYZE` not required.

# Frontend (02-frontend-spec.md)

## FE: Stack
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/02-frontend-spec.md
- type: nfr
- content:
  - Vite + React 18 + TypeScript `strict: true`; `any` only with explanatory comment.
  - No UI framework; plain CSS (modules or single stylesheet), semantic HTML.
  - Small typed `fetch` wrapper in `src/api/client.ts`; optional TanStack Query only if pagination/caching becomes painful.
  - Tests: Vitest + React Testing Library + MSW; one optional Playwright happy-path against `docker compose`.
  - Dev: Vite on `0.0.0.0:5173` in `web` container; `/api` proxied to `http://api:8080` (`vite.config.ts`), no CORS code.
  - Lint/format: ESLint (typescript-eslint strict) + Prettier.
  - `SYNC_CLIENT_REV` export from starter `CONVENTIONS.md` comment is not added (DECISIONS.md S-01).

## FE: Wizard state machine
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/02-frontend-spec.md
- type: protocol
- content:
```
idle -> uploading -> previewing(loaded) -> applying -> done
            \-> error(file-level)     \-> error(import_in_progress / expired)
```
  Model with `useReducer` and a discriminated union so impossible states are unrepresentable. One page, 3 steps (Upload, Preview, Result).

## FE: Upload step
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/02-frontend-spec.md
- type: protocol
- content: File input + drag and drop; accept `.csv`; show name and size; client-side sanity (non-empty, size cap). Upload via `XMLHttpRequest` or `fetch` + progress (progress bar, cancel via `AbortController`). File-level errors (bad header, unreadable, malformed) shown in prominent alert with server `detail` and a "choose another file" action.

## FE: Preview step
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/02-frontend-spec.md
- type: protocol
- content:
  - Always-visible banner: "Preview only. Nothing has been written to the database."
  - Summary cards per action (create, update, unchanged, skip, conflict) with count, colour and text label (no colour-only meaning); clicking a card sets action filter.
  - Filters: action (multi-select chips), reason (dropdown, only reasons present), free text on email/course/line number. State kept in URL query string.
  - Table (server-side pagination, 50/page, page size selector): `Line | Action | Reason | Email | Course | Role | What will change`. Reason column shows code and plain-English message, e.g. `invalid_email: "john@example.com@example.com" is not a valid email address.` Multi-failure rows list every problem (field + message), primary reason first. `update` rows expand to before -> after per field (`status: active -> suspended`). `skip`/`conflict` rows have a "why" line; conflict rows list other rows in the group (line numbers).
  - Primary action **Apply import** (disabled when nothing to create/update). Confirm dialog states exact counts: "This will create 32 and update 0 enrolments. 4 rows will not be imported." Secondary: **Download rejects.csv** (enabled when rejects exist), **Start over**.
  - Empty and loading states for the table; no layout jump.

## FE: Result step and API error handling
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/02-frontend-spec.md
- type: api-contract
- content: Result summary (counts, duration, run id), drift notice if applied outcome differed from preview ("2 rows changed since preview"), reminder about rejects with download button, "Import another file". Errors: `409 import_in_progress` -> "another import is running, try again shortly" with retry; `410 expired` -> "Preview expired, upload again"; network/5xx -> retry affordance and correlation/request id. Apply guarded against double-click (disabled while pending); backend also idempotent.

## FE: Components, files and type contract
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/02-frontend-spec.md
- type: api-contract
- content:
```
web/
  src/
    api/client.ts        typed calls: createPreview, getRows, applyPreview, rejectsUrl
    api/types.ts         Action, Reason, RowResult, Summary, Problem (mirrors API spec)
    state/importMachine.ts
    components/
      UploadStep.tsx  PreviewStep.tsx  ResultStep.tsx
      SummaryCards.tsx  Filters.tsx  RowsTable.tsx  ChangeList.tsx
      ConfirmDialog.tsx  ErrorAlert.tsx  Banner.tsx
    lib/reasons.ts       reason code -> human text (single source)
    App.tsx  main.tsx
  vite.config.ts  tsconfig.json (strict)  package.json
```
  `Action` and `Reason` are string-literal unions matching backend enums exactly (including `invalid_value`). A contract test fails if the API adds a code the UI does not know.

## FE: Accessibility and UX
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/02-frontend-spec.md
- type: nfr
- content: Keyboard-operable everywhere; dialog traps focus; `aria-live="polite"` for progress and result changes; table `<th scope>`. WCAG AA contrast; badges include text. Dates shown in Pacific/Auckland local time with UTC in tooltip. Large previews render only current page.

## FE: Test plan
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/02-frontend-spec.md
- type: nfr
- content: Behaviour tests: upload success shows summary counts and banner; file-level error displayed and retry possible; filtering sends right query and updates URL; apply unavailable until preview exists, confirm dialog shows exact counts, double click sends one request; 409/410/network failures show right message; rejects button links to correct URL and is disabled when none; unknown reason code from API still renders (falls back to raw code); multi-problem row shows all, primary first.
