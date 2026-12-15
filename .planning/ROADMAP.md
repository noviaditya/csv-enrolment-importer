# Roadmap: Enrolment Sync

## Overview

Enrolment Sync is built core-first. Phase 1 stands up the Docker/Postgres/PHP skeleton. Phases 2 and 3 build the shared import core and prove it through the CLI: first everything that reads, validates and classifies without writing (the dry run), then the safe, idempotent, concurrency-guarded apply. Phase 4 puts the HTTP API and React UI on top of that unchanged core. Phase 5 proves the 200k-row memory budget and writes the delivery documents. Phase 6 (optional, last) adds an MCP server with a preview-token gate.

Granularity: standard (no `config.json` present; defaults assumed: sequential phase IDs). The source delivery plan suggested 5 phases with import core as one; it is split into Phases 2 and 3 here because read/validate/classify and locked apply are separate, independently verifiable capabilities.

## Phases

- [ ] **Phase 1: Foundation** - Docker Compose with db, api, web; custom PHP image; automatic idempotent schema
- [ ] **Phase 2: Parse, Validate and Classify (CLI Dry Run)** - Streaming CSV reading, normalisation, validation and row classification exposed through `import --dry-run`
- [ ] **Phase 3: Safe Apply** - Atomic, idempotent, concurrency-safe, never-older apply via CLI with audit record
- [ ] **Phase 4: HTTP API and Web UI** - Preview/apply/rejects API and the three-step React wizard
- [ ] **Phase 5: Performance, Hardening and Documentation** - 200k-row memory proof, README, DECISIONS.md, AI_USAGE.md
- [ ] **Phase 6: MCP Server (Optional)** - Token-gated `preview_import` / `apply_import` over stdio, only if time remains

## Phase Details

### Phase 1: Foundation
**Goal**: A reviewer can clone the repo, run one command, and get a working database, API container and web container with the schema already in place.
**Depends on**: Nothing (first phase)
**Requirements**: FOUND-01, FOUND-02, FOUND-03
**Success Criteria** (what must be TRUE):
  1. `docker compose up` brings up `db`, `api` and `web` with no manual steps, and the api container has `pdo_pgsql` and `intl` available
  2. After startup the domain and bookkeeping tables exist, and running `create-schema` again changes nothing and does not fail
  3. All configuration is read from environment variables; `.env.example` lists every variable and the code contains no hard-coded defaults
**Plans**: TBD

### Phase 2: Parse, Validate and Classify (CLI Dry Run)
**Goal**: An operator can dry-run any messy CSV against the database and see, for every row, exactly what would happen and why, with nothing written.
**Depends on**: Phase 1
**Requirements**: READ-01, READ-02, READ-03, NORM-01, NORM-02, NORM-03, NORM-04, VAL-01, VAL-02, VAL-03, CLS-01, CLS-02, CLS-03, CLS-04, CLI-01, CLI-02, CLI-03, CLI-04, OBS-01, TEST-01
**Success Criteria** (what must be TRUE):
  1. Dry-running the sample file on an empty database prints exactly the required JSON shape: 32 `create/ok`, row 5 `skip/invalid_email`, row 10 `skip/missing_field`, rows 15 and 16 `conflict/role_conflict_in_file`
  2. Messy files (BOM, CRLF, `;` or tab delimiter, Windows-1252, quoted commas/newlines, short and long rows, blank lines, reordered headers) are read correctly with correct line numbers; a missing required header or unterminated quote stops with a file-level error and exit code 3
  3. A row with several problems lists all of them in text output and reports the first one (in the fixed order) as its JSON `reason`; bad role/status give `invalid_value`; DST gap times give `bad_date` while ambiguous times resolve to the first occurrence
  4. Against a non-empty database the dry run also shows `update` (with from/to changes), `unchanged`, and DB-based `stale_source`, and row counts in every table are identical before and after
  5. Bad arguments exit 2 with a usage message, an unreachable database exits 4, and no stack traces or raw PDO messages appear
**Plans**: TBD

### Phase 3: Safe Apply
**Goal**: An operator can apply a file for real, repeatedly and concurrently, without duplicating, corrupting or regressing data.
**Depends on**: Phase 2
**Requirements**: APPLY-01, APPLY-02, APPLY-03, APPLY-04, APPLY-05, APPLY-06, CLI-05, TEST-02
**Success Criteria** (what must be TRUE):
  1. Running `import` on the sample creates the 32 valid enrolments, never writes skipped or conflicting rows, prints applied counts, and exits 0
  2. Running the same file a second time classifies every row `unchanged` and leaves domain tables and their `updated_at` values untouched (only an `import_runs` audit row is added)
  3. An export older than the stored data never overwrites it (`skip/stale_source`), while an equal timestamp with different data updates
  4. Two imports started at the same time result in one success and one clear `import_in_progress` failure (exit 75), and the final state equals a single run
  5. A database error mid-file rolls back the whole import with a clear message, and apply reports `drift` if its re-classification differs from an earlier preview
**Plans**: TBD

### Phase 4: HTTP API and Web UI
**Goal**: A registrar can upload a file in the browser, understand the preview, apply it, and download rejects, using the same core as the CLI.
**Depends on**: Phase 3
**Requirements**: API-01, API-02, API-03, API-04, API-05, API-06, UI-01, UI-02, UI-03, UI-04, UI-05, TEST-03
**Success Criteria** (what must be TRUE):
  1. User uploads a CSV and sees summary cards per action plus a banner stating nothing has been written; a bad-header or unreadable file shows a prominent error with the server's detail and a way to choose another file
  2. User can filter the preview by action, reason and free text (reflected in the URL), page through server-side results, and read each row's plain-English reason, every problem, and before-to-after changes for updates
  3. User clicks Apply, sees a confirm dialog with exact counts and rejected rows, applies once (double-click sends one request), and sees counts, duration, run id and any drift notice
  4. User can download `rejects.csv` containing only validation failures and conflicts with the original columns plus reject reason columns, and the button is disabled when there are none
  5. A concurrent import, an expired preview and a network failure each show a distinct, actionable message; the whole wizard is operable by keyboard with a focus-trapped dialog
**Plans**: TBD
**UI hint**: yes

### Phase 5: Performance, Hardening and Documentation
**Goal**: The tool is proven at 200k rows and a reviewer can run, understand and question every decision from the repo alone.
**Depends on**: Phase 4
**Requirements**: PERF-01, DOC-01, DOC-02, DOC-03
**Success Criteria** (what must be TRUE):
  1. A generated 200k-row messy file completes preview and apply under `memory_limit=128M`, with measured peak memory below 80 MB and a test asserting it
  2. A new reader can follow the README from a clean checkout through `docker compose up` to running the UI, CLI and tests, and finds the env table and exit codes
  3. Every ambiguity in the brief appears in DECISIONS.md with its chosen resolution in one or two lines
  4. AI_USAGE.md states where AI helped, one concrete case where AI output was wrong and how it was caught, and how the starter-kit hidden instructions were handled
**Plans**: TBD

### Phase 6: MCP Server (Optional)
**Goal**: An AI agent can preview an import and apply it only after a human-visible preview token proves the same file was previewed.
**Depends on**: Phase 5
**Requirements**: MCP-01, MCP-02, MCP-03
**Success Criteria** (what must be TRUE):
  1. An MCP client can initialise, list tools, and call `preview_import` to get a summary, the first problem rows and a token, with nothing written
  2. `apply_import` with a valid token for the unchanged file applies through the same `ImportService`
  3. `apply_import` without a token, with a token for a different file, or with a reused or expired token is refused with an explanation
**Plans**: TBD

## Progress

| Phase | Plans Complete | Status | Completed |
|-------|----------------|--------|-----------|
| 1. Foundation | 0/TBD | Not started | - |
| 2. Parse, Validate and Classify (CLI Dry Run) | 0/TBD | Not started | - |
| 3. Safe Apply | 0/TBD | Not started | - |
| 4. HTTP API and Web UI | 0/TBD | Not started | - |
| 5. Performance, Hardening and Documentation | 0/TBD | Not started | - |
| 6. MCP Server (Optional) | 0/TBD | Not started | - |
