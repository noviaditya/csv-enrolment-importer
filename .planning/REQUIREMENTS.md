# Requirements: Enrolment Sync

**Defined:** 2026-12-16
**Core Value:** Nobody is surprised by what an import does: preview with reasons before any write, bad data reported, re-runs harmless, stale data never overwrites fresher data.

Derived from the blueprint PRD (`docs/00-blueprint.md`), backend spec, frontend spec and the ambiguity register. Detail for each rule lives in `docs/01-backend-spec.md` and `docs/02-frontend-spec.md`.

## v1 Requirements

### Foundation

- [ ] **FOUND-01**: `docker compose up` brings up `db` (PostgreSQL 16), `api` (PHP 8.4 with `pdo_pgsql`, `intl`) and `web` with no manual steps
- [ ] **FOUND-02**: Schema is created automatically and idempotently (`create-schema`, `schema_migrations`, `IF NOT EXISTS`); the api container runs it on start
- [ ] **FOUND-03**: Configuration comes only from environment variables with a shipped `.env.example`; no defaults in code

### CSV Reading

- [ ] **READ-01**: CSV is read as a stream (never whole-file); UTF-8 BOM stripped, CRLF/LF and quoted embedded newlines handled; `line` is the 1-based record index excluding header, blank lines consume a number but emit no row
- [ ] **READ-02**: Encoding and delimiter tolerance: valid UTF-8 accepted; invalid UTF-8 that is valid Windows-1252 is transcoded with a warning; delimiter sniffed from `,` `;` tab
- [ ] **READ-03**: Header is case-insensitive, trimmed, any order, extra columns ignored; a missing required header or unterminated quote is a file-level error that processes nothing; short rows give `missing_field`, extra cells ignored

### Normalisation and Validation

- [ ] **NORM-01**: Emails are trimmed, NFC-normalised, lower-cased and validated (single `@`, length limits, dotted domain, no whitespace/angle brackets/`mailto:`); no plus-tag or dot stripping
- [ ] **NORM-02**: Display names are trimmed, whitespace-collapsed, NFC, stripped of control/zero-width chars, and title-cased only when entirely lower or upper (keeps `McDonald`, `O'Brien`, particles)
- [ ] **NORM-03**: Timestamps are parsed strictly (`YYYY-MM-DDTHH:MM[:SS]` or space separator), interpreted as Pacific/Auckland, converted to UTC; offsets, `Z`, date-only, impossible dates and nonexistent DST local times are `bad_date`; ambiguous local times resolve to the first occurrence
- [ ] **NORM-04**: `course_code` is trimmed and upper-cased as free text; `notes` is ignored
- [ ] **VAL-01**: The validator runs all checks and collects every failure as `problems[]` (`reason`, `field`, `message`); required fields missing give `missing_field`
- [ ] **VAL-02**: A row's primary reason is the first problem in the order `missing_field`, `invalid_email`, `invalid_value`, `bad_date`, `ends_before_start` (the last evaluated only when both dates are valid; equal dates allowed)
- [ ] **VAL-03**: `role` (student/teacher/assistant) and `status` (active/suspended) are trimmed, lower-cased and checked against their enums, failing as `invalid_value`

### Classification

- [ ] **CLS-01**: File analysis (pass 1) over valid rows only, using a compact hashed-key map: more than one distinct role for one `(email, course)` marks every row of the group `conflict/role_conflict_in_file`, taking precedence over duplicate/stale
- [ ] **CLS-02**: Within-file duplicates: later row older than first is `skip/stale_source`, otherwise `skip/duplicate_in_file` (first occurrence wins, even if the later is newer)
- [ ] **CLS-03**: DB diff in batches via `unnest()`: no stored enrolment gives `create/ok`; stored newer gives `skip/stale_source`; identical gives `unchanged/ok`; any difference gives `update/ok` with `changes` as `{field: {from, to}}`; equal timestamps with different data is an update
- [ ] **CLS-04**: Preview and apply use the same classification code; a validation failure never participates as a duplicate or conflict partner; classification is deterministic and its precedence is documented in code

### CLI

- [ ] **CLI-01**: `php bin/sync import --file <csv> --dry-run --format=json` streams exactly `{"rows":[{"line":N,"action":"...","reason":"..."}]}` on stdout with one object per line and no extra keys or logs
- [ ] **CLI-02**: `--format=text` prints per-row lines listing every problem plus a summary table
- [ ] **CLI-03**: Exit codes: 0 completed (even with rejected rows), 1 unexpected, 2 invalid args (usage message, no stack trace), 3 file-level error, 4 database unavailable; no raw PDO messages leak
- [ ] **CLI-04**: Dry run opens the DB read-only, works against an empty DB, writes nothing, and on a non-empty DB also shows `update`, `unchanged` and DB-based `stale_source`
- [ ] **CLI-05**: A real run (`import` without `--dry-run`) applies the file, prints applied counts, and exits 75 when another import is running

### Apply

- [ ] **APPLY-01**: Apply runs in one atomic transaction (batches of 1,000-5,000 rows); any DB error rolls back everything with a clear message; `skip`/`conflict` rows are never written, valid rows are applied (record-level rejection)
- [ ] **APPLY-02**: Importing the same file twice leaves domain tables untouched on the second run (all rows `unchanged`); `updated_at` changes only on a real data change
- [ ] **APPLY-03**: A Postgres advisory transaction lock makes concurrent applies fail fast with `import_in_progress` (no waiting); the loser gets a clear message and final state equals a single run
- [ ] **APPLY-04**: The upsert is conditional (`WHERE stored.source_updated_at <= EXCLUDED.source_updated_at AND ... IS DISTINCT FROM ...`) so an older write can never win and no-op writes never happen; people are upserted deduped per email with newest source winning, never older
- [ ] **APPLY-05**: Apply re-classifies under the lock instead of trusting the earlier preview and reports `drift` when the outcome differs
- [ ] **APPLY-06**: Each apply records an `import_runs` audit row (channel, file name, sha256, counts, status) which is excluded from the "nothing changes" guarantee

### Observability

- [ ] **OBS-01**: Typed exceptions (`FileError`, `ImportInProgress`, `DatabaseUnavailable`, `PreviewExpired`) are mapped by adapters to exit codes and HTTP statuses; structured JSON logs go to stderr with events `import.started`, `import.preview.done`, `import.apply.done`, `import.failed` (run id, counts, duration, file sha256)

### HTTP API

- [ ] **API-01**: `POST /api/previews` (multipart `file`) stores the file, runs preview, and returns 201 with id, file info, summary and expiry; 422 for file-level error, 413 for too large with a clear message
- [ ] **API-02**: `GET /api/previews/{id}/rows` returns paged, filtered rows (`action`, `reason`, `q`, `page`, `per_page` max 200) with problems and changes, backed by `preview_rows`
- [ ] **API-03**: `POST /api/previews/{id}/apply` returns run id, applied counts, drift and duration; 409 `import_in_progress`; 410 when expired; repeating returns the stored result
- [ ] **API-04**: `GET /api/previews/{id}/rejects.csv` streams original columns plus `reject_line`, `reject_reason`, `reject_messages`, containing validation failures and conflicts only
- [ ] **API-05**: `GET /api/imports/{id}` returns a past run and `GET /api/health` returns liveness plus DB ping; expired previews are cleaned up opportunistically (TTL default 1 h)
- [ ] **API-06**: Errors use RFC 7807 bodies (`type`, `title`, `status`, `detail`, `code`); the API is served by a multi-worker PHP server so concurrent imports are testable

### Web UI

- [ ] **UI-01**: Upload step: file input and drag-drop for `.csv`, name and size shown, client-side sanity checks, progress bar with cancel, and file-level errors shown prominently with the server `detail` and a choose-another-file action
- [ ] **UI-02**: Preview step: always-visible "nothing has been written" banner; summary cards per action (count, colour and text) that filter on click; action/reason/free-text filters kept in the URL; server-paginated table with plain-English reasons, all problems per row, before-to-after changes for updates, and conflict group line numbers
- [ ] **UI-03**: Apply control disabled when nothing to create/update; confirm dialog states exact counts and rejected rows; double-click sends one request; Download rejects.csv (disabled when none) and Start over are available
- [ ] **UI-04**: Result step shows counts, duration, run id, drift notice and rejects reminder; 409, 410 and network/5xx errors show distinct messages with retry; an unknown reason code from the API renders its raw code
- [ ] **UI-05**: Keyboard-operable throughout, dialog traps focus, `aria-live` for progress/result changes, table header scopes, AA contrast, dates shown in Pacific/Auckland with UTC in tooltip, only the current page rendered

### Testing

- [ ] **TEST-01**: Unit and CLI tests cover normalisers, validator precedence, file analyser precedence, messy CSV quirks, DST cases (2026-03-11, 2026-06-01, 2026-09-27, 2026-04-05, Feb 30), JSON shape exactness and exit codes, with the sample fixture and expected JSON
- [ ] **TEST-02**: Integration tests against real Postgres cover idempotency, stale protection (including equal timestamps), two-process concurrency, the conditional upsert `WHERE`, and dry-run-writes-nothing
- [ ] **TEST-03**: HTTP tests cover endpoints, problem+json, 409/410/413, and rejects.csv contents; frontend Vitest/RTL/MSW tests cover flow, filters, error states, double-click, and unknown reason code

### Performance and Delivery

- [ ] **PERF-01**: A deterministic generator (`tools/gen_large.php --rows=200000 --seed=1`, about 5% defects) and a test show preview and apply of 200k rows under `memory_limit=128M` (peak below 80 MB, aiming under 60 s)
- [ ] **DOC-01**: README covers overview, prerequisites, `docker compose up`, URLs/ports, running UI/CLI/tests, env configuration table, exit codes, layout and a link to DECISIONS.md
- [ ] **DOC-02**: DECISIONS.md lists every ambiguity in the brief with its chosen resolution in one or two lines each, containing only owner-approved entries
- [ ] **DOC-03**: AI_USAGE.md records where AI helped, at least one concrete place AI output was wrong and how it was noticed, and how the starter-kit hidden instructions were handled (S-01)

## v2 / Optional Requirements

Tier 3, built last and only if time remains (Phase 6).

- [ ] **MCP-01**: Stdio MCP server (hand-rolled JSON-RPC 2.0: `initialize`, `tools/list`, `tools/call`) with stdout reserved for protocol and logs on stderr; `preview_import` returns summary, first N problem rows and a token
- [ ] **MCP-02**: `apply_import({file, token})` requires `token = HMAC(MCP_TOKEN_SECRET, preview_id|file_sha256|expiry)` matching the current file hash, unexpired and unused; otherwise it refuses with an explanation; it calls the same `ImportService::apply`
- [ ] **MCP-03**: MCP tests show apply without a token, with a token for another file, and with a reused token are all refused

## Out of Scope

| Feature | Reason |
|---------|--------|
| Auth/users/roles for the tool | Not in the brief |
| Visual polish of the UI | Explicit non-goal |
| Deleting enrolments absent from a file | D-01: no deletions |
| SIS write-back, scheduling, email notifications | Explicit non-goal |
| Multi-tenant support | Explicit non-goal |
| Moodle-native plugin integration | Explicit non-goal |
| Storing `notes` | S-02: ignored |
| Playwright E2E | Optional; not required for v1 |

## Traceability

| Requirement | Phase | Status |
|-------------|-------|--------|
| FOUND-01 | Phase 1 | Pending |
| FOUND-02 | Phase 1 | Pending |
| FOUND-03 | Phase 1 | Pending |
| READ-01 | Phase 2 | Pending |
| READ-02 | Phase 2 | Pending |
| READ-03 | Phase 2 | Pending |
| NORM-01 | Phase 2 | Pending |
| NORM-02 | Phase 2 | Pending |
| NORM-03 | Phase 2 | Pending |
| NORM-04 | Phase 2 | Pending |
| VAL-01 | Phase 2 | Pending |
| VAL-02 | Phase 2 | Pending |
| VAL-03 | Phase 2 | Pending |
| CLS-01 | Phase 2 | Pending |
| CLS-02 | Phase 2 | Pending |
| CLS-03 | Phase 2 | Pending |
| CLS-04 | Phase 2 | Pending |
| CLI-01 | Phase 2 | Pending |
| CLI-02 | Phase 2 | Pending |
| CLI-03 | Phase 2 | Pending |
| CLI-04 | Phase 2 | Pending |
| OBS-01 | Phase 2 | Pending |
| TEST-01 | Phase 2 | Pending |
| APPLY-01 | Phase 3 | Pending |
| APPLY-02 | Phase 3 | Pending |
| APPLY-03 | Phase 3 | Pending |
| APPLY-04 | Phase 3 | Pending |
| APPLY-05 | Phase 3 | Pending |
| APPLY-06 | Phase 3 | Pending |
| CLI-05 | Phase 3 | Pending |
| TEST-02 | Phase 3 | Pending |
| API-01 | Phase 4 | Pending |
| API-02 | Phase 4 | Pending |
| API-03 | Phase 4 | Pending |
| API-04 | Phase 4 | Pending |
| API-05 | Phase 4 | Pending |
| API-06 | Phase 4 | Pending |
| UI-01 | Phase 4 | Pending |
| UI-02 | Phase 4 | Pending |
| UI-03 | Phase 4 | Pending |
| UI-04 | Phase 4 | Pending |
| UI-05 | Phase 4 | Pending |
| TEST-03 | Phase 4 | Pending |
| PERF-01 | Phase 5 | Pending |
| DOC-01 | Phase 5 | Pending |
| DOC-02 | Phase 5 | Pending |
| DOC-03 | Phase 5 | Pending |
| MCP-01 | Phase 6 | Pending |
| MCP-02 | Phase 6 | Pending |
| MCP-03 | Phase 6 | Pending |

**Coverage:**
- v1 requirements: 47 total (all mapped)
- Optional (MCP) requirements: 3 total (all mapped)
- Unmapped: 0

---
*Requirements defined: 2026-12-16*
*Last updated: 2026-12-16 after roadmap creation*
