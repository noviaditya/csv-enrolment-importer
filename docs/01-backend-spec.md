# Backend Spec (draft v0.1): PHP 8.4 + PostgreSQL 16

## 1. Stack and tooling

- PHP 8.4, `declare(strict_types=1)` everywhere, PSR-12, no global state (per CONVENTIONS.md).
- Custom `docker/api.Dockerfile` from `php:8.4-cli`: install `pdo_pgsql` (libpq-dev), `intl` (Normalizer), composer. Official image already has `mbstring`.
- Dependencies kept minimal: `phpunit`, `phpstan` (max), `php_codesniffer`. No framework. Tiny hand-written router (about 60 lines) and CLI parser; optional `symfony/console` if hand-rolled arg handling gets noisy.
- API served with `PHP_CLI_SERVER_WORKERS=4 php -d memory_limit=128M -S 0.0.0.0:8080 -t public`. The built-in server is single-process by default, which would hide concurrency bugs; workers make the two-imports-at-once test real.
- Config only via env: `DB_HOST DB_PORT DB_USER DB_PASSWORD DB_NAME`, `UPLOAD_DIR`, `PREVIEW_TTL_SECONDS`, `MCP_TOKEN_SECRET`. Ship `.env.example`. Defaults exist only in compose, never in code.

## 2. Layout (one core, three thin adapters)

```
bin/sync                       CLI entry
public/index.php               HTTP entry
bin/mcp                        MCP stdio entry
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
tests/         Unit/ Cli/ (process tests, real Postgres) Fixtures/   (E2E lives in web/e2e, Playwright)
```

Rule: adapters parse input and format output only. All behaviour lives in `ImportService`.

```php
interface ImportService {
  public function preview(string $path, PreviewSink $sink): ImportSummary;     // writes nothing to domain tables
  public function apply(string $path, ApplyOptions $o): ApplyResult;           // locked, atomic, re-classifies
}
```
`PreviewSink` is an iterator-style callback receiving `RowResult` one at a time: CLI sink prints/aggregates, HTTP sink bulk-inserts into `preview_rows`. This keeps memory flat.

## 3. Data model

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
`create-schema` is idempotent (`schema_migrations` table + `IF NOT EXISTS`); the api container runs it on start.

CLI `--dry-run` uses **no** persistent tables: it reads, validates, looks up the DB read-only and prints. `preview_rows` and `import_previews` are only for web/API/MCP preview sessions and are not domain data.

## 4. Pipeline

### 4.1 Reading (streaming, never `file()` / `str_getcsv` on the whole file)
- Open with `fopen` + `fgetcsv` (or `SplFileObject`), strip UTF-8 BOM, handle CRLF/LF, quoted embedded newlines.
- Encoding: accept UTF-8; if invalid UTF-8 and valid Windows-1252, transcode and record a warning (D-09). Otherwise file-level error.
- Delimiter: sniff `,` `;` `\t` from the header line (several exporters, D-09).
- Header: case-insensitive, trimmed, any order, extra columns ignored; any required header missing = **file-level** error (nothing processed).
- `line` = 1-based index of the data record (header excluded), counted per CSV record, so a quoted multi-line cell is one line and blank lines consume a number but emit no row (D-08).
- Row with fewer cells than the header: the absent fields are `missing_field`. Extra cells in a row (and extra columns) are ignored, not an error (D-06). Unterminated quote = file-level error citing the line.

### 4.2 Normalise then validate (per row, pure functions)
Order inside validation matters because the brief says validation runs first and failing rows take no part later. The validator runs **every** check and collects all failures as `problems[]` (each `{reason, field, message}`) instead of stopping at the first. The row's primary `reason` is the first problem in this order: `missing_field`, `invalid_email`, `invalid_value`, `bad_date`, `ends_before_start` (D-23). `ends_before_start` is only evaluated when both dates are valid.

1. Trim all cells. Required non-empty: email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at -> else `missing_field`. `notes` is ignored (S-02).
2. Email: trim, NFC, lowercase; exactly one `@`; local <= 64, total <= 254; non-empty domain with a dot; no whitespace/angle brackets/`mailto:`; `filter_var(FILTER_VALIDATE_EMAIL)`. Else `invalid_email`. (`john@example.com@example.com` fails here.) No plus-tag or dot stripping.
3. role/status: trim + lowercase, must be in the enum, else `invalid_value` (D-06: a reason code added to the brief's list; detail names the field).
4. Dates: strict `YYYY-MM-DD'T'HH:MM[:SS]` (also accept a space separator); anything else, impossible dates (Feb 30), or an explicit offset/`Z` = `bad_date` (D-04). Converted with `Pacific/Auckland` -> UTC. Nonexistent local time (spring-forward gap, e.g. 2026-09-27 02:30) = `bad_date`. Ambiguous local time (fall-back overlap, e.g. 2026-04-05 02:30) resolves to the **first** occurrence (D-05).
5. `ends_at` strictly before `starts_at` = `ends_before_start` (equal is allowed, D-07).
6. Names: trim, collapse inner whitespace, NFC, strip control/zero-width chars; title-case **only** if entirely lower or entirely upper (keeps `McDonald`, `DiCaprio`), handling `'`, `-`, and particles (`van`, `de`, `la`). Keep `O'Brien`.
7. course_code: trim + uppercase; free text, no course table (D-18).
8. notes: ignored (S-02).

### 4.3 File analysis (pass 1 over valid rows only)
Key `K = sha1(email|course_code)` as 20 raw bytes. One map `K -> {firstLine, firstRole(2 bits), firstSourceTs(int), conflict(bool)}`. A second small set holds `K|role` for duplicate detection only if needed (or encode role inside the value). Estimated about 120 B/entry -> 200k rows is about 25 MB. Measured by the perf test.

### 4.4 Classification (pass 2, re-reads the file) in this precedence
1. Validation failure -> `skip` + reason. Takes no part below.
2. `K` has more than one distinct role among valid rows -> `conflict`/`role_conflict_in_file` for **every** row of the group (takes precedence over duplicate/stale).
3. Not the first row for `(email, course, role)`:
   - later `source_updated_at` strictly older than the first -> `skip`/`stale_source`
   - otherwise -> `skip`/`duplicate_in_file` (first occurrence wins even if the later one is newer; follows the brief literally, D-03)
4. First/only row: look up DB in batches of 1,000 keys via `unnest()`:
   - no stored enrolment -> `create`/`ok`
   - stored `source_updated_at` newer than the row -> `skip`/`stale_source`
   - otherwise compare every stored field (person name where the row is not stale for the name, role, status, starts/ends, source_updated_at): identical -> `unchanged`/`ok`; any difference -> `update`/`ok` with `changes` = `{field: {from, to}}`.
   - equal timestamps with different data: file wins (D-10).

`reason` for `update`/`unchanged` is `ok` because the closed vocabulary has no other code. The richer `changes` and human `message` are for UI/API only.

## 5. Apply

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
- Batches of 1,000-5,000 rows; one transaction for the whole file (atomic: DB error = full rollback + clear message).
- Rows classified `skip`/`conflict` are never written. Valid rows are applied (record-level rejection, D-11).
- `updated_at` only changes when a data column changes, so re-import is a true no-op on domain tables (D-12: `import_runs` is audit metadata, excluded from "nothing changes").
- Lock key: `hashtext('enrolment-sync:import')`. Fail-fast, not wait.
- The conditional `WHERE` is the second line of defence if the lock is ever bypassed.

## 6. CLI contract

```
php bin/sync import --file <csv> [--dry-run] [--format=json|text]
php bin/sync create-schema
```
- `--format=json` prints **exactly** `{"rows":[{"line":1,"action":"create","reason":"ok"}]}` on stdout (`reason` is the brief's set plus `invalid_value`, D-06). Always **one object per line**; `reason` is the row's primary (first) problem (D-23): no extra keys, no logs on stdout. Stream rows so memory stays flat (write `{"rows":[` then each element then `]}`).
- Text format: per-row lines listing **every** problem on the row, plus a summary table. Real (non-dry) run also prints counts applied.
- Logs: structured JSON to **stderr**.
- Exit codes: 0 completed (even if rows rejected), 1 unexpected error, 2 invalid CLI args, 3 file-level error (missing/unreadable/malformed/bad header), 4 database unavailable, 75 import already running. Documented in README.
- Dry run opens the DB read-only (`SET TRANSACTION READ ONLY`) and works against an empty DB.
- Missing `--file`, unknown flag, bad `--format`: usage message and exit 2, no stack traces.

## 7. HTTP API (JSON, problem+json errors)

| Method + path | Purpose | Notes |
|---|---|---|
| `POST /api/previews` multipart `file` | Store file, run preview | 201 `{id, file:{name,size,sha256}, summary:{total, by_action, by_reason}, expires_at}`; 422 file-level error; 413 too large |
| `GET /api/previews/{id}/rows?action=&reason=&q=&page=&per_page=` | Paged, filtered rows | `{rows:[{line,action,reason,problems,email,course_code,role,changes}], page, per_page, total}`; per_page max 200 |
| `POST /api/previews/{id}/apply` | Apply | 200 `{run_id, applied:{create,update,unchanged,skipped,conflict}, drift, duration_ms}`; 409 `import_in_progress`; 410 expired; repeating returns the stored result (idempotent) |
| `GET /api/previews/{id}/rejects.csv` | Rows needing fixing | original columns + `reject_line, reject_reason` (primary) + `reject_messages` (all problems, `; `-separated); streams by re-reading the stored file |
| `GET /api/imports/{id}` | Past run result | |
| `GET /api/health` | liveness + DB ping | |

Error body: RFC 7807 `{type,title,status,detail,code}`. Upload limits and checks are in section 11. Expired previews cleaned opportunistically (TTL default 1 h), files in `UPLOAD_DIR`.

`rejects.csv` contains validation failures and `conflict` rows (the ones needing human fixing). `duplicate_in_file` and `stale_source` are informational and reachable by preview filters (D-13).

## 8. MCP (stdio)

- Hand-rolled JSON-RPC 2.0: `initialize`, `tools/list`, `tools/call`. **stdout is protocol only**; all logging to stderr.
- `preview_import({file})` -> runs preview, returns summary + first N problem rows + `token`.
- `apply_import({file, token})` -> verifies `token = HMAC(MCP_TOKEN_SECRET, preview_id|file_sha256|expiry)` against the **current** sha256 of the same file, not expired, not already used; otherwise refuses with an explanatory error. Calls the same `ImportService::apply`.
- Tokens recorded in `import_previews` so single-use is enforced.

## 9. Observability and errors

- Every layer throws typed exceptions (`FileError`, `ImportInProgress`, `DatabaseUnavailable`, `PreviewExpired`); adapters map them to exit codes / HTTP statuses. No raw PDO messages leak.
- Log events: `import.started`, `import.preview.done`, `import.apply.done`, `import.failed` with run id, counts, duration, file sha256.
- The `batch_origin` log key suggested by a comment in the starter `docker-compose.yml` is not implemented (DECISIONS.md S-01).

## 10. Performance budget

- Memory: no unbounded arrays except the pass-1 map; batches released each iteration; `gc` not needed. Add `memory_get_peak_usage()` assertion in the perf test, target below 80 MB at 200k rows.
- Time: aim for below 60 s for preview and apply on a laptop; `unnest()` batch SQL and one transaction.
- Postgres: unique indexes already cover lookups; `ANALYZE` not required.

## 11. Security (CSV upload)

1. **CSV injection.** Any cell written back out to CSV (`rejects.csv`) that starts with `=`, `+`, `-`, `@`, tab or CR is prefixed with a single quote so spreadsheets read it as text. Stored data is not altered; escaping happens only on CSV output.
2. **Unrestricted file upload.** Three checks, all must pass, else 422: (a) extension is `.csv` (case-insensitive); (b) MIME type from `finfo` (not the client-sent `Content-Type`) is `text/csv`, `text/plain` or `application/csv`; (c) actual content: no NUL bytes, valid UTF-8 or Windows-1252 (D-09), and the first record parses as the expected header. Uploaded files are never executed or served back, and `UPLOAD_DIR` is outside `public/`.
3. **Size and row limits.** Max upload size 200 MB (`upload_max_filesize`/`post_max_size`; 413 with a clear message) and max **200,000 data rows**, counted while streaming; a larger file is a file-level error (422, CLI exit 3) naming the limit and nothing is processed.
4. **SQL injection and stored XSS.** All SQL uses PDO prepared statements with bound parameters (including `unnest()` batches); no string-built SQL, and `PDO::ATTR_EMULATE_PREPARES` off. The API returns JSON only (`Content-Type: application/json`, `X-Content-Type-Options: nosniff`); `rejects.csv` is `text/csv` with `Content-Disposition: attachment`. The UI renders every value through React text nodes; `dangerouslySetInnerHTML` is banned by ESLint. Imported names/emails are stored raw (after normalisation) and escaped on output, never on input.
5. **Path traversal and file naming (OWASP A01).** The client file name is never used for a path: uploads are stored as `UPLOAD_DIR/<random uuid>.csv` (mode 0600), and the original name is kept only as display text (`basename`, control chars stripped, length capped) in `import_previews.file_name`. Preview ids are validated as UUIDs before any lookup. The CLI `--file` path is the operator's own and is opened as given, but must be a regular readable file (no directories). Before reading a stored upload, `realpath()` must stay inside `UPLOAD_DIR`.
