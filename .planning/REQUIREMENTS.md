# Requirements: enrolment-sync

**Defined:** 2026-12-16
**Core Value:** Nobody is ever surprised by what an import changed: every row is classified with a reason before anything is written, re-runs are harmless, and a stale export never overwrites fresher data.

Source of truth for rules: `docs/01-backend-spec.md` (BE) and `docs/02-frontend-spec.md` (FE); rationale in the decision register (D-xx, S-xx) carried in PROJECT.md. Requirement IDs were derived from the 18 PRD requirements and 19 SPEC constraints in `.planning/intel/`.

## v1 Requirements

### Foundation

- [x] **FND-01**: `docker compose up` brings up `db` (PostgreSQL 16), `api` and `web` with no manual steps, using a custom `docker/api.Dockerfile` (from `php:8.4-cli` with `pdo_pgsql` and `intl`).
- [x] **FND-02**: All configuration comes from environment variables (`DB_HOST DB_PORT DB_USER DB_PASSWORD DB_NAME`, `UPLOAD_DIR`, `PREVIEW_TTL_SECONDS`, `MCP_TOKEN_SECRET`); defaults exist only in compose, and `.env.example` is shipped.
- [x] **FND-03**: `php bin/sync create-schema` is idempotent (`schema_migrations` + `IF NOT EXISTS`) and creates `people`, `enrolments` and `import_runs` with the spec's keys and checks (unique email, unique `(person_id, course_code)`, role/status enums, `ends_at >= starts_at`, `timestamptz` columns); the api container runs it on start.
- [x] **FND-04**: Tooling and layout are in place: `strict_types` everywhere, PSR-12 (`php_codesniffer`), `phpstan` at max, `phpunit`; module skeleton (Domain, Csv, Normalise, Validate, Import, Persistence, Cli, Http, Mcp) with three entry points; every SQL statement uses PDO prepared statements with `ATTR_EMULATE_PREPARES` off.
- [x] **FND-05**: The api service serves `GET /api/health` (liveness + DB ping) through the tiny hand-written router, run with `PHP_CLI_SERVER_WORKERS=4` and `memory_limit=128M`.

### CSV Reading

- [x] **CSV-01**: The CSV is read as a stream only (`fopen` + `fgetcsv` or `SplFileObject`); the whole file is never loaded into memory.
- [x] **CSV-02**: The reader strips a UTF-8 BOM, handles CRLF and LF, and handles quoted fields containing delimiters and embedded newlines.
- [x] **CSV-03**: Invalid UTF-8 that is valid Windows-1252 is transcoded with a recorded warning; any other invalid encoding is a file-level error (D-09).
- [x] **CSV-04**: The delimiter is sniffed from the header among `,` `;` tab; the header is matched case-insensitively, trimmed, in any order, with extra columns ignored; a missing required header or an unterminated quote (citing the line) is a file-level error and nothing is processed.
- [x] **CSV-05**: `line` is the 1-based CSV record index (header excluded); blank records consume a number but emit no row; short rows give `missing_field` for absent cells; extra cells are ignored (D-06, D-08).

### Normalisation and Validation

- [x] **VAL-01**: Emails are trimmed, NFC-normalised and lowercased and validated (exactly one `@`, local <= 64, total <= 254, dotted non-empty domain, no whitespace/angle brackets/`mailto:`, `FILTER_VALIDATE_EMAIL`); failures are `invalid_email`; no plus-tag or dot stripping (D-16).
- [x] **VAL-02**: Display names are trimmed, inner whitespace collapsed, NFC-normalised, control/zero-width characters stripped, and title-cased only when entirely lower or entirely upper, keeping `McDonald`, `DiCaprio`, `O'Brien`, hyphens and particles (D-15).
- [x] **VAL-03**: `role` and `status` are trimmed and lowercased and must be in their enums (`student|teacher|assistant`, `active|suspended`); otherwise `invalid_value` (D-06).
- [x] **VAL-04**: Timestamps accept strict `YYYY-MM-DDTHH:MM[:SS]` (or space separator) in Pacific/Auckland local time and are converted to UTC by `InstitutionTime`; date-only, impossible dates, offsets and `Z` are `bad_date`; a nonexistent local time is `bad_date`; an ambiguous local time resolves to the first occurrence (D-04, D-05).
- [x] **VAL-05**: `ends_at` strictly before `starts_at` is `ends_before_start` (checked only when both dates are valid); equal is allowed (D-07).
- [x] **VAL-06**: `email`, `first_name`, `last_name`, `course_code`, `role`, `starts_at`, `ends_at`, `status` and `source_updated_at` are required (else `missing_field`, including an empty last name); `course_code` is trimmed and uppercased as free text; `notes` is ignored (D-17, D-18, S-02).
- [x] **VAL-07**: The validator runs every check and collects all failures as `problems[]` (`{reason, field, message}`); the primary reason is the first in order `missing_field`, `invalid_email`, `invalid_value`, `bad_date`, `ends_before_start` (D-23).

### Classification

- [x] **CLS-01**: File analysis (pass 1) runs over valid rows only and keeps one compact map keyed by a 20-byte `sha1(email|course_code)` (first line, first role, first source timestamp, conflict flag) so memory stays flat.
- [x] **CLS-02**: In-file precedence (pass 2) is applied in order: validation failure -> `skip`; more than one distinct role for a person+course -> `conflict/role_conflict_in_file` for every row of the group (including after email case normalisation); non-first row older than the first -> `skip/stale_source`, otherwise `skip/duplicate_in_file` (D-02, D-03); an invalid row never acts as a duplicate/conflict partner.
- [x] **CLS-03**: First/only rows are compared to the database in batches of 1,000 keys via `unnest()`: no stored enrolment -> `create/ok`; stored newer than the row -> `skip/stale_source`; any field difference -> `update/ok` with `changes` as `{field: {from, to}}`; identical -> `unchanged/ok`; equal timestamps with different data -> file wins (D-10, D-19, D-22).
- [x] **CLS-04**: Preview and apply share one classification code path (`ImportService`/`Classifier`); preview writes nothing to domain tables.
- [x] **CLS-05**: A person's name is never overwritten by an older source row (`name_source_updated_at`, D-14), and an older export never changes an enrolment (`stale_source`).

### CLI

- [x] **CLI-01**: `php bin/sync import --file <csv> --dry-run --format=json` streams exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}]}` on stdout (one object per record, `reason` = primary problem, no extra keys, no logs on stdout).
- [x] **CLI-02**: `--format=text` prints per-row lines listing every problem plus a summary table.
- [x] **CLI-03**: Exit codes and argument handling are stable and documented: 0 completed (even with rejected rows), 1 unexpected error, 2 invalid arguments (usage message, no stack trace), 3 file-level error, 4 database unavailable, 75 import already running.
- [x] **CLI-04**: The dry run opens the DB read-only (`SET TRANSACTION READ ONLY`), works against an empty DB, and writes nothing (row counts unchanged).
- [x] **CLI-05**: A dry run of the sample file against an empty DB yields 32 `create/ok`, row 5 `skip/invalid_email`, row 10 `skip/missing_field`, rows 15 and 16 `conflict/role_conflict_in_file` (36 data rows).

### Observability and Test Harness

- [x] **OBS-01**: Typed exceptions (`FileError`, `ImportInProgress`, `DatabaseUnavailable`, `PreviewExpired`) are mapped by adapters to exit codes / HTTP statuses with no raw PDO messages leaking; structured JSON logs (`import.started`, `import.preview.done`, `import.apply.done`, `import.failed`) go to stderr only.
- [x] **TST-01**: PHPUnit unit tests (named after the rule they verify) and CLI process tests against the compose `db` cover this phase's behaviour, with `tests/Fixtures/sample.csv` + `sample.expected.json` and small single-defect `messy_*.csv` fixtures.
- [x] **QUAL-01**: Code is small and single-purpose: one place per rule, tests that name the rule, so a rule can be changed live (explainability and changeability).

### Apply

- [ ] **APP-01**: `import --file <csv>` (without `--dry-run`) applies in one transaction: `BEGIN`, advisory lock, re-classification, upsert of people then enrolments in batches of 1,000-5,000, `import_runs` row, `COMMIT`; `skip`/`conflict` rows are never written, valid rows are applied, a DB error rolls back everything with a clear message, and the run prints applied counts; hostile cell data such as `'; DROP TABLE people;--` is stored as data.
- [ ] **APP-02**: Importing the same file twice is idempotent: the second run reports every row `unchanged`, makes zero writes and does not move `updated_at` (D-12).
- [ ] **APP-03**: A Postgres advisory lock (`pg_try_advisory_xact_lock(hashtext('enrolment-sync:import'))`) makes a concurrent import fail fast with `ImportInProgress` (CLI exit 75, HTTP 409) and a clear message; the final state of two simultaneous imports equals a single run (D-20).
- [ ] **APP-04**: Enrolment upserts use `ON CONFLICT (person_id, course_code) DO UPDATE ... WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at AND ... IS DISTINCT FROM ...`, deduplicating people per email in a batch with max `source_updated_at` winning, as the second line of defence against stale writes.
- [ ] **APP-05**: Apply re-classifies under the lock rather than trusting an earlier preview and reports `drift` when its outcome differs from the preview (D-21).
- [ ] **APP-06**: Every apply writes an `import_runs` audit row (channel, file name, sha256, timestamps, status, counts, error); domain `updated_at` changes only when a data column changes.
- [ ] **APP-07**: The database matches the file for every valid row in it (upsert) and enrolments absent from the file are never deleted or suspended (D-01).

### Performance

- [ ] **PERF-01**: A deterministic generator (`tools/gen_large.php --rows=200000 --seed=1`, about 5% mixed defects) feeds a perf test proving 200k-row preview and apply complete under `memory_limit=128M` (peak below 80 MB asserted via `memory_get_peak_usage()`).
- [ ] **PERF-02**: Preview and apply of 200k rows each finish in under 60 seconds on a laptop (batched `unnest()` SQL, one transaction).

### HTTP API

- [ ] **API-01**: `POST /api/previews` (multipart `file`) stores the upload, runs the preview into `preview_rows` / `import_previews` and returns 201 `{id, file:{name,size,sha256}, summary:{total, by_action, by_reason}, expires_at}`; 422 for file-level errors, 413 when too large.
- [ ] **API-02**: `GET /api/previews/{id}/rows` supports `action`, `reason`, `q` (email, course code or line), `page` and `per_page` (max 200) and returns rows with `line, action, reason, problems, email, course_code, role, changes` plus `page`, `per_page`, `total`.
- [ ] **API-03**: `POST /api/previews/{id}/apply` returns 200 `{run_id, applied:{create,update,unchanged,skipped,conflict}, drift, duration_ms}`, 409 `import_in_progress`, 410 when expired, and repeating the call returns the stored result.
- [ ] **API-04**: `GET /api/previews/{id}/rejects.csv` streams the original columns plus `reject_line`, `reject_reason` (primary) and `reject_messages` (all problems, `; `-separated) for validation failures and conflicts only, by re-reading the stored file (D-13).
- [ ] **API-05**: `GET /api/imports/{id}` returns a past run result.
- [ ] **API-06**: Errors are RFC 7807 `application/problem+json` (`type,title,status,detail,code`) mapped from the typed exceptions.
- [ ] **API-07**: Preview rows and files expire after `PREVIEW_TTL_SECONDS` (default 1 hour) and are cleaned up opportunistically; migration `002` adds `import_previews` and `preview_rows` with the `(preview_id, action, reason)` index.

### Upload Security

- [ ] **SEC-01**: An upload is accepted only if all of these hold, else 422: `.csv` extension (case-insensitive), `finfo` MIME (not the client's) is `text/csv`, `text/plain` or `application/csv`, and the content has no NUL bytes, valid UTF-8 or Windows-1252, and a first record that parses as the expected header.
- [ ] **SEC-02**: Limits are enforced with clear errors: 200 MB upload cap (413) and 200,000 data rows counted while streaming (422 / CLI exit 3 naming the limit) (D-27).
- [ ] **SEC-03**: `rejects.csv` neutralises CSV injection by prefixing cells that start with `=`, `+`, `-`, `@`, tab or CR with a single quote while stored data stays unaltered (D-25).
- [ ] **SEC-04**: JSON responses carry `Content-Type: application/json` and `X-Content-Type-Options: nosniff`; `rejects.csv` is `text/csv` with `Content-Disposition: attachment`; data is stored raw (after normalisation) and escaped on output (D-28).
- [ ] **SEC-05**: Uploads are stored as `UPLOAD_DIR/<random uuid>.csv` (mode 0600) outside `public/`, never executed or served back; the client file name is display text only (`basename`, control chars stripped, length capped); preview ids are validated as UUIDs; `realpath()` must stay inside `UPLOAD_DIR`; CLI `--file` must be a regular readable file (D-29).

### Web UI

- [ ] **UI-01**: Step 1 Upload: file picker (`accept=".csv"`) showing name and size, a client-side non-empty check, an "Uploading & analyzing CSV..." indicator with **Cancel** (AbortController), and 413/422 errors shown as the server `detail` with **Choose another file**.
- [ ] **UI-02**: Step 2 Preview shows the persistent banner "Preview only. Nothing has been written to the database.", five summary cards (create, update, unchanged, skip, conflict) that toggle the action filter, `action`/`reason` dropdowns and a debounced (300 ms) search, and a paginated table (50 per page, filters reset to page 1) with Line, Action, Reason, Email, Course, Role and Details/Changes columns.
- [ ] **UI-03**: The table shows `update` rows as `field: from -> to` and lists every `problems[]` entry for `skip`/`conflict` rows with the primary reason first.
- [ ] **UI-04**: **Apply Import** is disabled when `create + update === 0`, otherwise opens a native `<dialog>` ("This will create X and update Y enrolments. Z rows will be skipped or conflicted."); **Download rejects.csv** is enabled only when validation failures or conflicts exist; **Start Over** resets the wizard.
- [ ] **UI-05**: Step 3 Result shows applied counts, `duration_ms` and `run_id`, a drift notice when `drift === true`, **Download rejects.csv** where applicable and **Import Another File**.
- [ ] **UI-06**: Resilience states work: apply 409 stays in `previewing` with an inline alert and **Retry Apply**; 410 moves to an expired error prompting re-upload; an unknown `reason` renders as a raw string without throwing; the confirm button disables immediately on `applying` (double-click applies once, backed by server idempotency).
- [ ] **UI-07**: The UI is accessible and typed: semantic table with `<th scope>`, native `<dialog>` focus handling, `aria-live="polite"` status, UTC timestamps shown in Pacific/Auckland via `Intl.DateTimeFormat('en-NZ', ...)` with raw ISO in `title`; Vite + React 18 + TypeScript strict, single `useReducer` state machine, plain CSS, no UI libraries, ESLint strict with `dangerouslySetInnerHTML` banned, Prettier; the Vite dev server proxies `/api` to the api service.
- [ ] **E2E-01**: Playwright E2E tests run against the real compose stack and cover: sample upload (banner; 32 create / 2 skip / 2 conflict) and apply; re-upload shows all `unchanged`; `rejects.csv` download content and injection prefixing; filters/search narrowing and page reset; multi-problem rows; Apply disabled when nothing to apply; double-click applies once; non-CSV and oversized upload errors with nothing stored; `<script>` text in a cell rendered as plain text.

### MCP

- [ ] **MCP-01**: `bin/mcp` is a hand-rolled JSON-RPC 2.0 stdio server supporting `initialize`, `tools/list` and `tools/call`, with stdout reserved for protocol messages and all logging on stderr.
- [ ] **MCP-02**: The `preview_import({file})` tool runs the preview and returns the summary, the first N problem rows and a `token`.
- [ ] **MCP-03**: The `apply_import({file, token})` tool verifies `token = HMAC(MCP_TOKEN_SECRET, preview_id|file_sha256|expiry)` against the current sha256 of the same file, that it is unexpired and unused (single-use recorded in `import_previews`), refuses with an explanatory error otherwise, and calls the same `ImportService::apply`.
- [ ] **MCP-04**: MCP process tests over stdio prove apply without a token, a token for a different file, and a reused token are all refused.

### Delivery Documents

- [ ] **DOC-01**: `README.md` covers overview, prerequisites, `docker compose up`, URLs/ports, running the UI/CLI/tests, the environment variable table, documented exit codes, project layout and a link to `DECISIONS.md`.
- [ ] **DOC-02**: `DECISIONS.md` lists every brief ambiguity with the chosen resolution in one or two lines each, adding only owner-approved entries (Agreed items move over after implementation).
- [ ] **DOC-03**: `AI_USAGE.md` records where AI helped and at least one concrete place its output was wrong and how that was noticed, plus how the hidden starter-file instructions were handled (S-01).

## v2 Requirements

None. The source documents define no deferred scope; everything below is a non-goal rather than a deferral.

## Out of Scope

| Feature | Reason |
|---------|--------|
| Authentication / users / roles for the tool | Not part of the challenge; internal tool |
| Visual polish of the UI | Functional and accessible is enough |
| Deleting or suspending enrolments absent from the file | D-01: only rows in the file are reflected |
| Storing the `notes` column | S-02: human remarks, not enrolment state |
| Sync back to the SIS, scheduling, email notifications | Outside the import problem |
| Multi-tenant / multi-institution support | Single Pacific/Auckland institution |
| Moodle-native plugin integration | Standalone tool |
| `SYNC_CLIENT_REV` export and `batch_origin` log key | S-01: hidden starter instructions removed, not implemented |
| DB-integration, HTTP-handler and frontend component suites | D-24: four test layers only |
| Course table / course code validation | D-18: course codes are free text |

## Traceability

Which phases cover which requirements. Each requirement maps to exactly one phase.

| Requirement | Phase | Status |
|-------------|-------|--------|
| FND-01 | Phase 1 | Complete |
| FND-02 | Phase 1 | Complete |
| FND-03 | Phase 1 | Complete |
| FND-04 | Phase 1 | Complete |
| FND-05 | Phase 1 | Complete |
| CSV-01 | Phase 2 | Complete |
| CSV-02 | Phase 2 | Complete |
| CSV-03 | Phase 2 | Complete |
| CSV-04 | Phase 2 | Complete |
| CSV-05 | Phase 2 | Complete |
| VAL-01 | Phase 2 | Complete |
| VAL-02 | Phase 2 | Complete |
| VAL-03 | Phase 2 | Complete |
| VAL-04 | Phase 2 | Complete |
| VAL-05 | Phase 2 | Complete |
| VAL-06 | Phase 2 | Complete |
| VAL-07 | Phase 2 | Complete |
| CLS-01 | Phase 2 | Complete |
| CLS-02 | Phase 2 | Complete |
| CLS-03 | Phase 2 | Complete |
| CLS-04 | Phase 2 | Complete |
| CLS-05 | Phase 2 | Complete |
| CLI-01 | Phase 2 | Complete |
| CLI-02 | Phase 2 | Complete |
| CLI-03 | Phase 2 | Complete |
| CLI-04 | Phase 2 | Complete |
| CLI-05 | Phase 2 | Complete |
| OBS-01 | Phase 2 | Complete |
| TST-01 | Phase 2 | Complete |
| QUAL-01 | Phase 2 | Complete |
| APP-01 | Phase 3 | Pending |
| APP-02 | Phase 3 | Pending |
| APP-03 | Phase 3 | Pending |
| APP-04 | Phase 3 | Pending |
| APP-05 | Phase 3 | Pending |
| APP-06 | Phase 3 | Pending |
| APP-07 | Phase 3 | Pending |
| PERF-01 | Phase 3 | Pending |
| PERF-02 | Phase 3 | Pending |
| API-01 | Phase 4 | Pending |
| API-02 | Phase 4 | Pending |
| API-03 | Phase 4 | Pending |
| API-04 | Phase 4 | Pending |
| API-05 | Phase 4 | Pending |
| API-06 | Phase 4 | Pending |
| API-07 | Phase 4 | Pending |
| SEC-01 | Phase 4 | Pending |
| SEC-02 | Phase 4 | Pending |
| SEC-03 | Phase 4 | Pending |
| SEC-04 | Phase 4 | Pending |
| SEC-05 | Phase 4 | Pending |
| UI-01 | Phase 5 | Pending |
| UI-02 | Phase 5 | Pending |
| UI-03 | Phase 5 | Pending |
| UI-04 | Phase 5 | Pending |
| UI-05 | Phase 5 | Pending |
| UI-06 | Phase 5 | Pending |
| UI-07 | Phase 5 | Pending |
| E2E-01 | Phase 5 | Pending |
| MCP-01 | Phase 6 | Pending |
| MCP-02 | Phase 6 | Pending |
| MCP-03 | Phase 6 | Pending |
| MCP-04 | Phase 6 | Pending |
| DOC-01 | Phase 6 | Pending |
| DOC-02 | Phase 6 | Pending |
| DOC-03 | Phase 6 | Pending |

**Coverage:**
- v1 requirements: 66 total (Foundation 5, CSV 5, Validation 7, Classification 5, CLI 5, Observability/Test/Quality 3, Apply 7, Performance 2, API 7, Security 5, UI 8, MCP 4, Docs 3)
- Mapped to phases: 66 (Phase 1: 5, Phase 2: 25, Phase 3: 9, Phase 4: 12, Phase 5: 8, Phase 6: 7)
- Unmapped: 0

### Intel requirement cross-reference

| Intel requirement (docs/00-blueprint.md) | Covered by |
|------------------------------------------|------------|
| REQ-shared-import-core | CLS-04, FND-04 |
| REQ-preview-before-write | CLS-03, CLS-04, APP-05, API-01 |
| REQ-idempotent-apply | APP-02 |
| REQ-concurrency-safe-apply | APP-03, APP-04 |
| REQ-large-file-memory | PERF-01, PERF-02, CSV-01, CLS-01 |
| REQ-row-error-reporting | VAL-07, CLI-01, CLI-02, API-04 |
| REQ-stale-protection | CLS-05, APP-04 |
| REQ-normalisation | VAL-01, VAL-02 |
| REQ-timestamps-utc | VAL-04 |
| REQ-file-source-of-truth | APP-07 |
| REQ-docker-compose-up | FND-01, FND-03 |
| REQ-cli | CLI-01 to CLI-05, APP-01 |
| REQ-sample-dry-run | CLI-05 |
| REQ-web-ui | UI-01 to UI-07, E2E-01 |
| REQ-http-api | API-01 to API-07 |
| REQ-mcp-server | MCP-01 to MCP-04 |
| REQ-written-decisions-and-ai-usage | DOC-01, DOC-02, DOC-03 |
| REQ-explainability-changeability | QUAL-01 |

---
*Requirements defined: 2026-12-16*
*Last updated: 2026-12-16 after roadmap creation*
