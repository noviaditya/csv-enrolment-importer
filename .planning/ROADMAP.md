# Roadmap: enrolment-sync

## Overview

enrolment-sync is built core-first. Phase 1 stands up the Docker stack and schema. Phase 2 builds the import core (streaming CSV, normalisation, validation, file analysis, DB classification) and proves it through the CLI dry run on the sample file. Phase 3 adds the locked, atomic, idempotent apply and proves it at 200k rows. Phases 4 and 5 put the same core behind the HTTP API (with upload security) and the React web UI. Phase 6 adds the MCP server last and finishes the README, DECISIONS.md and AI_USAGE.md. Every surface calls the same `ImportService`, so the rules live in one place.

Standing rule for all phases: tests are never run without the owner's explicit go-ahead, and nothing under `.local/` is ever staged or committed.

## Phases

**Phase Numbering:**
- Integer phases (1, 2, 3): Planned milestone work
- Decimal phases (2.1, 2.2): Urgent insertions (marked with INSERTED)

Decimal phases appear between their surrounding integers in numeric order.

- [x] **Phase 1: Foundation** - Docker stack, config, schema bootstrap and project tooling (completed 2026-12-16)
- [x] **Phase 2: Import Core and CLI Dry Run** - Stream, validate, analyse and classify a CSV; preview via CLI (completed 2026-12-16)
- [ ] **Phase 3: Apply, Idempotency and Scale** - Locked atomic apply, idempotent re-import, 200k rows under 128M
- [ ] **Phase 4: HTTP API and Upload Security** - Preview/apply/rejects endpoints with hardened uploads
- [ ] **Phase 5: Web UI** - Registrar wizard (upload, preview, apply, result) with Playwright E2E
- [ ] **Phase 6: MCP Server and Delivery Docs** - Token-gated MCP tools plus README, DECISIONS and AI_USAGE

## Phase Details

### Phase 1: Foundation
**Goal**: A reviewer can run `docker compose up` and get a healthy db, api and web stack with the schema created, on a project skeleton that enforces the code conventions.
**Depends on**: Nothing (first phase)
**Requirements**: FND-01, FND-02, FND-03, FND-04, FND-05
**Success Criteria** (what must be TRUE):
  1. `docker compose up` on a clean checkout starts `db`, `api` and `web` with no manual steps and no missing PHP extensions (`pdo_pgsql`, `intl`).
  2. `GET /api/health` on the api service returns success including a working database ping.
  3. The `people`, `enrolments` and `import_runs` tables exist after startup, and running `php bin/sync create-schema` a second time changes nothing and does not fail.
  4. All configuration is read from environment variables, `.env.example` lists every variable, and no defaults are hard-coded in PHP.
  5. The static-analysis, code-style and test tooling (phpstan max, phpcs PSR-12, phpunit) are configured so each can be invoked once the owner approves running them.
**Plans**: 4/4 plans complete
- [x] 01-01-PLAN.md
- [x] 01-02-PLAN.md
- [x] 01-03-PLAN.md
- [x] 01-04-PLAN.md

### Phase 2: Import Core and CLI Dry Run
**Goal**: An operator can dry-run any messy CSV and get a correct, row-identified classification of every row (create, update, unchanged, skip, conflict) without anything being written.
**Depends on**: Phase 1
**Requirements**: CSV-01, CSV-02, CSV-03, CSV-04, CSV-05, VAL-01, VAL-02, VAL-03, VAL-04, VAL-05, VAL-06, VAL-07, CLS-01, CLS-02, CLS-03, CLS-04, CLS-05, CLI-01, CLI-02, CLI-03, CLI-04, CLI-05, OBS-01, TST-01, QUAL-01
**Success Criteria** (what must be TRUE):
  1. `php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json` on an empty database prints exactly the expected JSON shape: 32 `create/ok`, row 5 `skip/invalid_email`, row 10 `skip/missing_field`, rows 15 and 16 `conflict/role_conflict_in_file`.
  2. Files with a BOM, CRLF, `;` or tab delimiters, quoted commas and newlines, short/long/blank rows, Windows-1252 text, or reordered headers are read correctly, and a missing header column or unterminated quote stops with a file-level error citing the problem.
  3. Rows with several faults show all problems (text format and `problems[]`) while the JSON `reason` is the primary one; bad role/status gives `invalid_value`; DST gap times are `bad_date` and ambiguous times resolve to the first occurrence.
  4. Against a non-empty database the dry run also reports `update`, `unchanged` and database-based `stale_source`, and the database row counts and `updated_at` values are identical before and after.
  5. A missing file, bad arguments, an unreachable database or a malformed file produce the documented exit codes (2, 3, 4) with a usage or error message and no stack trace; logs go to stderr only.
**Plans**: 7/7 plans complete
- [x] 02-01-PLAN.md
- [x] 02-02-PLAN.md
- [x] 02-03-PLAN.md
- [x] 02-04-PLAN.md
- [x] 02-05-PLAN.md
- [x] 02-06-PLAN.md
- [x] 02-07-PLAN.md

### Phase 3: Apply, Idempotency and Scale
**Goal**: An operator can apply an import for real and trust it: atomic, safe to repeat, safe under concurrent runs, never overwriting fresher data, and fast and small enough for 200k-row files.
**Depends on**: Phase 2
**Requirements**: APP-01, APP-02, APP-03, APP-04, APP-05, APP-06, APP-07, PERF-01, PERF-02
**Success Criteria** (what must be TRUE):
  1. `php bin/sync import --file <csv>` applies valid rows in one transaction, prints applied counts, never writes `skip` or `conflict` rows, and rolls back completely with a clear message on a database error.
  2. Importing the same file a second time reports every row `unchanged`, writes nothing, and leaves row counts and `updated_at` untouched.
  3. Two simultaneous imports leave the database exactly as one run would, and the loser exits with code 75 and an `import_in_progress` message instead of waiting.
  4. A stored enrolment with a newer `source_updated_at` is never overwritten by an older file row (and a person's name is not overwritten by an older row), while an equal timestamp with different data updates; enrolments absent from the file are left alone.
  5. A generated 200,000-row messy file is previewed and applied under `memory_limit=128M` (peak under 80 MB asserted) and each takes under about 60 seconds.
**Plans**: 0/4 plans complete
- [ ] 03-01-PLAN.md
- [ ] 03-02-PLAN.md
- [ ] 03-03-PLAN.md
- [ ] 03-04-PLAN.md

### Phase 4: HTTP API and Upload Security
**Goal**: Any client can upload a CSV, page through the classified preview, apply it once, and download the rejects, with hostile files and inputs handled safely.
**Depends on**: Phase 3
**Requirements**: API-01, API-02, API-03, API-04, API-05, API-06, API-07, SEC-01, SEC-02, SEC-03, SEC-04, SEC-05
**Success Criteria** (what must be TRUE):
  1. `POST /api/previews` with the sample file returns 201 with an id, file info, summary counts and an expiry, and `GET /api/previews/{id}/rows` filters by action, reason and search text and pages at up to 200 rows per page.
  2. `POST /api/previews/{id}/apply` returns applied counts, `drift` and `duration_ms`; repeating the call returns the same stored result; a concurrent import gives 409 and an expired preview gives 410.
  3. `rejects.csv` contains exactly the validation failures and conflicts with the original columns plus `reject_line`, `reject_reason` and `reject_messages`, and cells starting with `=`, `+`, `-`, `@`, tab or CR are prefixed with a single quote.
  4. A renamed `.exe`/`.php`, a binary file, a wrong-MIME file, an oversized upload (413) and a file over 200,000 rows (422) are rejected with a clear problem+json message and nothing is stored; a client file name like `../../x.csv` never influences the stored path.
  5. Errors are `application/problem+json`, JSON responses carry `nosniff`, `rejects.csv` downloads as an attachment, and expired previews and their files are cleaned up.
**Plans**: 0/5 plans complete
- [ ] 04-01-PLAN.md
- [ ] 04-02-PLAN.md
- [ ] 04-03-PLAN.md
- [ ] 04-04-PLAN.md
- [ ] 04-05-PLAN.md

### Phase 5: Web UI
**Goal**: A registrar can upload a file, understand the preview, fix problems using `rejects.csv`, apply, and confirm the result in the browser.
**Depends on**: Phase 4
**Requirements**: UI-01, UI-02, UI-03, UI-04, UI-05, UI-06, UI-07, E2E-01
**UI hint**: yes
**Success Criteria** (what must be TRUE):
  1. Uploading the sample file at the web URL shows the "Preview only. Nothing has been written to the database." banner and cards for 32 create, 2 skip and 2 conflict; clicking a card, the filters or the search narrows the table and resets it to page 1, and a multi-problem row lists every problem with the primary first.
  2. The registrar can download `rejects.csv`, confirm the apply in the dialog, and see applied counts, duration and run id; re-uploading the same file then shows everything `unchanged` and Apply Import disabled.
  3. A non-CSV or oversized file shows the server's error message with a way to choose another file, an upload can be cancelled, an expired preview prompts re-upload, and a 409 keeps the preview with a **Retry Apply** option.
  4. A double-click on the confirm button applies once, and a cell containing `<script>alert(1)</script>` appears as plain text with no script running.
  5. The Playwright E2E suite covering these scenarios against the running compose stack is in place (run only with the owner's go-ahead).
**Plans**: 0/6 plans complete
- [ ] 05-01-PLAN.md
- [ ] 05-02-PLAN.md
- [ ] 05-03-PLAN.md
- [ ] 05-04-PLAN.md
- [ ] 05-05-PLAN.md
- [ ] 05-06-PLAN.md

### Phase 6: MCP Server and Delivery Docs
**Goal**: An AI agent can preview and apply an import only through a human-in-the-loop token, and a reviewer can run, understand and evaluate the whole project from the written deliverables.
**Depends on**: Phase 5
**Requirements**: MCP-01, MCP-02, MCP-03, MCP-04, DOC-01, DOC-02, DOC-03
**Success Criteria** (what must be TRUE):
  1. An MCP client can run `initialize`, `tools/list` and `tools/call` over stdio, and `preview_import` returns a summary, the first problem rows and a token while stdout carries only protocol messages.
  2. `apply_import` succeeds with the matching token and file, and is refused with an explanatory error when the token is missing, belongs to a different file, has expired, or was already used.
  3. A reviewer following the README can bring the stack up, find the URLs and ports, run the UI/CLI/tests, read the env var table and the exit-code list, and navigate the project layout.
  4. `DECISIONS.md` lists every brief ambiguity with its resolution in one or two lines (Agreed items moved over after implementation), and `AI_USAGE.md` names where AI helped, one concrete AI mistake and how it was caught, and how the hidden starter instructions were handled.
**Plans**: 0/5 plans complete
- [ ] 06-01-PLAN.md
- [ ] 06-02-PLAN.md
- [ ] 06-03-PLAN.md
- [ ] 06-04-PLAN.md
- [ ] 06-05-PLAN.md

## Progress

**Execution Order:**
Phases execute in numeric order: 1 → 2 → 3 → 4 → 5 → 6

| Phase | Plans Complete | Status | Completed |
|-------|----------------|--------|-----------|
| 1. Foundation | 4/4 | Complete    | 2026-12-16 |
| 2. Import Core and CLI Dry Run | 0/TBD | Not started | - |
| 3. Apply, Idempotency and Scale | 0/TBD | Not started | - |
| 4. HTTP API and Upload Security | 0/TBD | Not started | - |
| 5. Web UI | 0/TBD | Not started | - |
| 6. MCP Server and Delivery Docs | 0/TBD | Not started | - |
