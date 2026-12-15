# Constraints (SPEC-derived)

Sources: BE = /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/01-backend-spec.md ; FE = /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/02-frontend-spec.md

## Backend stack and tooling
- source: BE section 1
- type: nfr
- content: PHP 8.4, `declare(strict_types=1)` everywhere, PSR-12, no global state (per CONVENTIONS.md). Custom `docker/api.Dockerfile` from `php:8.4-cli` installing `pdo_pgsql` (libpq-dev), `intl` (Normalizer), composer; `mbstring` already in the image. Dependencies minimal: `phpunit`, `phpstan` (max), `php_codesniffer`. No framework; tiny hand-written router (about 60 lines) and CLI parser; optional `symfony/console`. API served with `PHP_CLI_SERVER_WORKERS=4 php -d memory_limit=128M -S 0.0.0.0:8080 -t public` (workers make the concurrency test real). Config only via env: `DB_HOST DB_PORT DB_USER DB_PASSWORD DB_NAME`, `UPLOAD_DIR`, `PREVIEW_TTL_SECONDS`, `MCP_TOKEN_SECRET`. Ship `.env.example`. Defaults exist only in compose, never in code. PostgreSQL 16.

## Backend layout: one core, three thin adapters
- source: BE section 2
- type: protocol
- content: Entry points `bin/sync` (CLI), `public/index.php` (HTTP), `bin/mcp` (MCP stdio). `src/` modules: Domain (Action, Reason enums, RowResult with Problem list, ImportSummary, NormalisedRow), Csv (CsvReader, FileError), Normalise (EmailNormaliser, NameNormaliser, InstitutionTime), Validate (RowValidator returns NormalisedRow | non-empty Problem list), Import (FileAnalyser pass 1, Classifier pass 2, ImportService), Persistence (Db, Migrator, EnrolmentRepository, PreviewStore, ImportLock), Cli (ImportCommand, CreateSchemaCommand, Formatter Json|Text), Http (Router, PreviewController, ImportController, ProblemDetails), Mcp (Server, Tools). `migrations/001_init.sql ...`; `tests/` Unit/ Cli/ Fixtures/ (E2E in web/e2e, Playwright). Rule: adapters parse input and format output only; all behaviour lives in `ImportService`. Interface: `preview(string $path, PreviewSink $sink): ImportSummary` (writes nothing to domain tables) and `apply(string $path, ApplyOptions $o): ApplyResult` (locked, atomic, re-classifies). `PreviewSink` is an iterator-style callback receiving `RowResult` one at a time (CLI sink prints/aggregates; HTTP sink bulk-inserts into `preview_rows`) to keep memory flat.

## Data model
- source: BE section 3
- type: schema
- content: |
  people(id bigserial pk, email text not null unique (normalised lower-case), first_name text not null, last_name text not null, name_source_updated_at timestamptz not null, created_at/updated_at timestamptz default now(), check (email = lower(email))).
  enrolments(id bigserial pk, person_id bigint not null references people(id), course_code text not null (trim + upper), role text not null check in ('student','teacher','assistant'), status text not null check in ('active','suspended'), starts_at timestamptz not null, ends_at timestamptz not null, source_updated_at timestamptz not null (S-02: CSV `notes` ignored, not stored), created_at/updated_at timestamptz default now(), unique (person_id, course_code) (D-02: role is an attribute), check (ends_at >= starts_at)).
  import_runs(id uuid pk, channel text, file_name text, file_sha256 text, started_at, finished_at, status text, counts jsonb, error text).
  import_previews(id uuid pk, file_path text, file_sha256 text, file_name text, summary jsonb, created_at, expires_at, applied_run_id uuid null).
  preview_rows(preview_id uuid, line int, action text, reason text, problems jsonb, email text, course_code text, role text, changes jsonb, primary key (preview_id, line)); index on preview_rows(preview_id, action, reason).
  `create-schema` is idempotent (`schema_migrations` table + `IF NOT EXISTS`); the api container runs it on start. CLI `--dry-run` uses no persistent tables (read, validate, read-only DB lookup, print). `preview_rows` and `import_previews` are only for web/API/MCP preview sessions and are not domain data.

## CSV reading
- source: BE section 4.1
- type: protocol
- content: Streaming only (`fopen` + `fgetcsv` or `SplFileObject`; never `file()` / `str_getcsv` on the whole file). Strip UTF-8 BOM; handle CRLF/LF and quoted embedded newlines. Encoding: accept UTF-8; if invalid UTF-8 and valid Windows-1252, transcode and record a warning (D-09); otherwise file-level error. Delimiter sniffed from the header line among `,` `;` `\t`. Header: case-insensitive, trimmed, any order, extra columns ignored; any required header missing = file-level error (nothing processed). `line` = 1-based index of the data record (header excluded), per CSV record; blank lines consume a number but emit no row (D-08). Row with fewer cells than the header: absent fields are `missing_field`; extra cells ignored (D-06). Unterminated quote = file-level error citing the line.

## Normalisation and validation rules
- source: BE section 4.2
- type: protocol
- content: Validator runs every check and collects all failures as `problems[]` (each `{reason, field, message}`). Primary `reason` = first problem in order `missing_field`, `invalid_email`, `invalid_value`, `bad_date`, `ends_before_start` (D-23); `ends_before_start` evaluated only when both dates are valid. (1) Trim all cells; required non-empty: email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at, else `missing_field`; `notes` ignored (S-02). (2) Email: trim, NFC, lowercase; exactly one `@`; local <= 64, total <= 254; non-empty domain with a dot; no whitespace/angle brackets/`mailto:`; `filter_var(FILTER_VALIDATE_EMAIL)`; else `invalid_email` (`john@example.com@example.com` fails); no plus-tag or dot stripping. (3) role/status: trim + lowercase, must be in enum, else `invalid_value` (D-06). (4) Dates: strict `YYYY-MM-DD'T'HH:MM[:SS]` (space separator also accepted); anything else, impossible dates (Feb 30), or explicit offset/`Z` = `bad_date` (D-04); converted Pacific/Auckland -> UTC; nonexistent local time (e.g. 2026-09-27 02:30) = `bad_date`; ambiguous local time (e.g. 2026-04-05 02:30) resolves to the first occurrence (D-05). (5) `ends_at` strictly before `starts_at` = `ends_before_start`; equal allowed (D-07). (6) Names: trim, collapse inner whitespace, NFC, strip control/zero-width chars; title-case only if entirely lower or entirely upper (keeps `McDonald`, `DiCaprio`), handling `'`, `-`, particles (`van`, `de`, `la`); keep `O'Brien`. (7) course_code: trim + uppercase; free text, no course table (D-18). (8) notes ignored (S-02).

## File analysis (pass 1)
- source: BE section 4.3
- type: nfr
- content: Over valid rows only. Key `K = sha1(email|course_code)` as 20 raw bytes. One map `K -> {firstLine, firstRole(2 bits), firstSourceTs(int), conflict(bool)}`; optional small set `K|role` for duplicate detection (or encode role in the value). Estimated about 120 B/entry, about 25 MB at 200k rows, measured by the perf test.

## Classification precedence (pass 2)
- source: BE section 4.4
- type: protocol
- content: Re-reads the file; applied in this order. (1) Validation failure -> `skip` + reason; takes no part below. (2) `K` has more than one distinct role among valid rows -> `conflict`/`role_conflict_in_file` for every row of the group (precedes duplicate/stale). (3) Not the first row for `(email, course, role)`: later `source_updated_at` strictly older than the first -> `skip`/`stale_source`; otherwise `skip`/`duplicate_in_file` (first occurrence wins even if later is newer, D-03). (4) First/only row: look up DB in batches of 1,000 keys via `unnest()`: no stored enrolment -> `create`/`ok`; stored `source_updated_at` newer than the row -> `skip`/`stale_source`; otherwise compare every stored field (person name where the row is not stale for the name, role, status, starts/ends, source_updated_at): identical -> `unchanged`/`ok`, any difference -> `update`/`ok` with `changes` = `{field: {from, to}}`; equal timestamps with different data: file wins (D-10). `reason` for update/unchanged is `ok`; richer `changes` and human `message` are for UI/API only.

## Apply transaction and advisory lock
- source: BE section 5
- type: protocol
- content: BEGIN; `pg_try_advisory_xact_lock(<const key>)` (false => ImportInProgress: CLI exit 75, HTTP 409); re-run classification (same code as preview); upsert people (deduped per email in batch, max(source_updated_at) wins); upsert enrolments via `INSERT ... SELECT FROM unnest(...) ON CONFLICT (person_id, course_code) DO UPDATE SET ... WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at AND (enrolments.*) IS DISTINCT FROM ...`; insert import_runs row; COMMIT. Batches of 1,000-5,000 rows; one transaction for the whole file (DB error = full rollback + clear message). `skip`/`conflict` rows never written; valid rows applied (record-level rejection, D-11). `updated_at` changes only when a data column changes (D-12; `import_runs` is audit metadata). Lock key `hashtext('enrolment-sync:import')`; fail-fast, not wait. The conditional WHERE is the second line of defence.

## CLI contract
- source: BE section 6
- type: api-contract
- content: `php bin/sync import --file <csv> [--dry-run] [--format=json|text]` and `php bin/sync create-schema`. `--format=json` prints exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}]}` on stdout; one object per line; `reason` is the row's primary problem (D-23); no extra keys, no logs on stdout; stream rows (write `{"rows":[`, each element, `]}`). Text format: per-row lines listing every problem plus a summary table; real run also prints counts applied. Logs: structured JSON to stderr. Exit codes: 0 completed (even if rows rejected), 1 unexpected error, 2 invalid CLI args, 3 file-level error (missing/unreadable/malformed/bad header), 4 database unavailable, 75 import already running; documented in README. Dry run opens DB read-only (`SET TRANSACTION READ ONLY`) and works against an empty DB. Missing `--file`, unknown flag, bad `--format`: usage message and exit 2, no stack traces.

## HTTP API
- source: BE section 7
- type: api-contract
- content: JSON, problem+json errors (RFC 7807 `{type,title,status,detail,code}`). `POST /api/previews` multipart `file` -> 201 `{id, file:{name,size,sha256}, summary:{total, by_action, by_reason}, expires_at}`; 422 file-level error; 413 too large. `GET /api/previews/{id}/rows?action=&reason=&q=&page=&per_page=` -> `{rows:[{line,action,reason,problems,email,course_code,role,changes}], page, per_page, total}`; per_page max 200. `POST /api/previews/{id}/apply` -> 200 `{run_id, applied:{create,update,unchanged,skipped,conflict}, drift, duration_ms}`; 409 `import_in_progress`; 410 expired; repeating returns the stored result (idempotent). `GET /api/previews/{id}/rejects.csv` -> original columns + `reject_line`, `reject_reason` (primary), `reject_messages` (all problems, `; `-separated); streams by re-reading the stored file. `GET /api/imports/{id}` past run result. `GET /api/health` liveness + DB ping. Expired previews cleaned opportunistically (TTL default 1 h), files in `UPLOAD_DIR`. `rejects.csv` contains validation failures and `conflict` rows; `duplicate_in_file` and `stale_source` are informational and reachable via preview filters (D-13).

## MCP stdio server
- source: BE section 8
- type: protocol
- content: Hand-rolled JSON-RPC 2.0: `initialize`, `tools/list`, `tools/call`. stdout is protocol only; all logging to stderr. `preview_import({file})` runs preview, returns summary + first N problem rows + `token`. `apply_import({file, token})` verifies `token = HMAC(MCP_TOKEN_SECRET, preview_id|file_sha256|expiry)` against the current sha256 of the same file, not expired, not already used; otherwise refuses with an explanatory error; calls the same `ImportService::apply`. Tokens recorded in `import_previews` so single-use is enforced.

## Observability and error mapping
- source: BE section 9
- type: nfr
- content: Typed exceptions at every layer (`FileError`, `ImportInProgress`, `DatabaseUnavailable`, `PreviewExpired`); adapters map to exit codes / HTTP statuses; no raw PDO messages leak. Log events: `import.started`, `import.preview.done`, `import.apply.done`, `import.failed` with run id, counts, duration, file sha256. The `batch_origin` log key from the starter `docker-compose.yml` comment is not implemented (S-01).

## Performance budget
- source: BE section 10
- type: nfr
- content: No unbounded arrays except the pass-1 map; batches released each iteration. `memory_get_peak_usage()` assertion in the perf test, target below 80 MB at 200k rows. Time: aim below 60 s for preview and apply on a laptop; `unnest()` batch SQL and one transaction. Unique indexes cover lookups; `ANALYZE` not required.

## CSV upload security
- source: BE section 11
- type: nfr
- content: (1) CSV injection: cells written to `rejects.csv` starting with `=`, `+`, `-`, `@`, tab or CR are prefixed with a single quote; stored data unaltered. (2) Unrestricted upload: all three must pass else 422: extension `.csv` (case-insensitive); `finfo` MIME (not client Content-Type) is `text/csv`, `text/plain` or `application/csv`; content has no NUL bytes, valid UTF-8 or Windows-1252, first record parses as the expected header. Uploads never executed or served back; `UPLOAD_DIR` outside `public/`. (3) Limits: max upload 200 MB (`upload_max_filesize`/`post_max_size`; 413 with clear message) and max 200,000 data rows counted while streaming; larger = file-level error (422, CLI exit 3) naming the limit. (4) SQL injection / stored XSS: PDO prepared statements with bound parameters (including `unnest()` batches), `PDO::ATTR_EMULATE_PREPARES` off; JSON only with `Content-Type: application/json` and `X-Content-Type-Options: nosniff`; `rejects.csv` is `text/csv` with `Content-Disposition: attachment`; UI renders via React text nodes; `dangerouslySetInnerHTML` banned by ESLint; data stored raw (after normalisation), escaped on output. (5) Path traversal (OWASP A01): uploads stored as `UPLOAD_DIR/<random uuid>.csv` (mode 0600); original name kept only as display text (`basename`, control chars stripped, length capped) in `import_previews.file_name`; preview ids validated as UUIDs; CLI `--file` opened as given but must be a regular readable file; `realpath()` must stay inside `UPLOAD_DIR` before reading a stored upload.

## Frontend stack and tooling
- source: FE section 1
- type: nfr
- content: Vite + React 18 + TypeScript (`strict: true`; `any` only with an explanatory comment). Plain CSS in a single stylesheet (`src/index.css`), semantic HTML, no UI component libraries. Typed `fetch` wrapper with `AbortController` in `src/api/client.ts` (no XHR progress bars or external query libraries). Single `useReducer` state machine in `src/state/importMachine.ts` holding wizard steps and filter state in memory (no URL query-string sync). Vite on `0.0.0.0:5173` in the `web` container proxying `/api` to `http://api:8080` via `vite.config.ts` (no CORS). Playwright E2E against the running compose stack, no component-level test suite (D-24); ESLint (`typescript-eslint` strict) + Prettier. Do not include the `SYNC_CLIENT_REV` export from the starter CONVENTIONS.md comment (S-01).

## Frontend wizard flow
- source: FE section 2
- type: protocol
- content: States `idle -> uploading -> previewing -> applying -> done`, with `error` (file-level 413/422) and `error (expired: 410)`. Discriminated union via `useReducer`. Apply 409 (`import_in_progress`): stay in `previewing` with inline alert and **Retry Apply**. `getRows` or `apply` 410: transition to `error (expired)` and prompt re-upload. Step 1 Upload: `<input type="file" accept=".csv">` showing name and size, client-side non-empty check; `POST /api/previews` via fetch + AbortController with "Uploading & analyzing CSV..." indicator and **Cancel**; 422/413 show `ProblemDetails.detail` with **Choose another file**. Step 2 Preview: persistent banner "Preview only. Nothing has been written to the database."; five summary cards (create, update, unchanged, skip, conflict) toggling the action filter; filters `action` dropdown, `reason` dropdown (reason codes present), debounced (300 ms) free-text `q` matching email, course code or line number; changing any filter resets `page` to 1; paginated table (50 rows/page) with columns Line | Action | Reason | Email | Course | Role | Details / Changes; `update` rows show `field: from -> to` (excluding `notes`, S-02); `skip`/`conflict` rows list every `problems[]` entry primary reason first (D-23). Actions: **Apply Import** disabled when `create + update === 0`, opens native `<dialog>` (`showModal()`) "This will create X and update Y enrolments. Z rows will be skipped or conflicted."; **Download rejects.csv** enabled only when validation failures or `conflict` rows exist (D-13); **Start Over** resets to `idle`. Step 3 Result: applied counts, `duration_ms`, `run_id`; if `drift === true` a notice that DB state changed between preview and apply; **Download rejects.csv** (when applicable) and **Import Another File**.

## Frontend directory structure and API types
- source: FE section 3
- type: schema
- content: `web/src/api/client.ts` (createPreview, getRows, applyPreview, rejectsUrl), `api/types.ts` (Action, Reason including `invalid_value`, RowResult, Problem, Summary), `state/importMachine.ts`, `components/UploadStep.tsx`, `PreviewStep.tsx`, `ResultStep.tsx`, `App.tsx`, `main.tsx`, `index.css`, plus `vite.config.ts`, `tsconfig.json`, `package.json`. `Action` and `Reason` are string-literal unions matching backend enums exactly: `ok`, `invalid_email`, `missing_field`, `invalid_value`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, `duplicate_in_file`.

## Frontend accessibility, formatting, resilience
- source: FE section 4
- type: nfr
- content: Semantic `<table>` with `<th scope>`, native `<dialog>` for focus trapping and Escape, `aria-live="polite"` status updates. Convert UTC timestamps to Pacific/Auckland with `Intl.DateTimeFormat('en-NZ', { timeZone: 'Pacific/Auckland', ... })`, raw ISO UTC in the `title` attribute. Unknown `reason` code: render raw string without throwing. Double-click guard: disable confirmation button immediately on `applying`, backed by server-side idempotency on `POST /api/previews/{id}/apply`.

## Frontend Playwright E2E test plan
- source: FE section 5
- type: nfr
- content: Real API and database. Happy path: upload `sample/enrolments_sample.csv`, see the "nothing written" banner and summary (32 create, 2 skip, 2 conflict), apply, see result counts. Re-upload and apply same file: all `unchanged`, nothing created. Download `rejects.csv`, check it lists invalid-email, missing-field and conflict rows. Filters (action, reason, search) narrow the table and reset to page 1; multi-problem row shows all problems, primary first. Apply Import disabled when `create + update === 0`; rapid double-click on confirm applies once. File-level errors: non-CSV or oversized file shows server error detail and allows choosing another file. Upload security: a text cell `<script>alert(1)</script>` appears as plain text and no script runs.
