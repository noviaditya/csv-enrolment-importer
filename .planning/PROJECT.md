# enrolment-sync

## What This Is

enrolment-sync loads student-information-system (SIS) enrolment CSV exports into PostgreSQL safely. It is a PHP 8.4 / PostgreSQL 16 tool with one shared import core and four thin surfaces: a CLI, an HTTP API, a React web UI and an MCP stdio server. Registrars use the UI, operators use the CLI, systems and agents use the API and MCP, and a reviewer evaluates the whole thing through `docker compose up`, a CLI dry run and a live change request.

## Core Value

Nobody is ever surprised by what an import changed: every row is classified (create / update / unchanged / skip / conflict) with a reason before anything is written, re-running a file is harmless, and a stale export never overwrites fresher data.

## Success Metric (developer-facing)

From a clean checkout, `docker compose up` brings up `db`, `api` and `web` with no manual steps, and the CLI dry run on `sample/` against an empty database prints exactly the expected result (36 data rows: 32 `create/ok`, row 5 `skip/invalid_email`, row 10 `skip/missing_field`, rows 15 and 16 `conflict/role_conflict_in_file`). A second import of the same file reports all rows `unchanged` with zero writes, and a 200k-row messy file completes under PHP `memory_limit=128M`.

## Target Runtime

- Backend: PHP 8.4 (custom `docker/api.Dockerfile` from `php:8.4-cli` adding `pdo_pgsql` and `intl`), PostgreSQL 16, served via `php -S` with `PHP_CLI_SERVER_WORKERS=4` and `memory_limit=128M`.
- Frontend: Vite + React 18 + TypeScript (strict) in the `web` container on port 5173, proxying `/api` to `http://api:8080`.
- Everything runs under Docker Compose (`db`, `api`, `web`). Sample institution time zone: Pacific/Auckland.

## Requirements

### Validated

(None yet - ship to validate)

### Active

All v1 requirements are listed with IDs in `.planning/REQUIREMENTS.md` (66 requirements across foundation, CSV reading, validation, classification, CLI, apply, performance, HTTP API, upload security, web UI, MCP and delivery docs).

### Out of Scope

- Authentication, users or roles for the tool itself - internal tool, not a product concern for this challenge.
- Visual polish of the UI - functional and accessible only.
- Deleting or suspending enrolments absent from a file (D-01) - the file reflects its own rows only; other enrolments are untouched.
- Syncing back to the SIS, scheduling, email notifications - not part of the import problem.
- Multi-tenant / multi-institution support - single institution time zone.
- Moodle-native plugin integration - standalone tool.
- Storing the CSV `notes` column (S-02) - human remarks, not enrolment state.
- Separate DB-integration, HTTP-handler or frontend component (Vitest/RTL/MSW) test suites (D-24) - tests are limited to unit, CLI process, Playwright E2E and perf.

## Context

- Problem: a SIS exports enrolments (who, which course, which role, which period) as CSV. Files are large (up to 200,000 rows), dirty, and come from several exporting systems. They must be loaded into PostgreSQL so that nobody is surprised by changes, bad data is reported rather than swallowed, re-runs are harmless, and stale exports never clobber fresher data.
- Users: Registrar/data officer (web UI), Operator/integrator (CLI with stable exit codes and machine-readable output), System/agent (HTTP API, MCP with human-in-the-loop preview token), Reviewer/evaluator (explainability and changeability).
- Flow: Upload -> Parse (stream) -> Normalise + Validate per row -> Analyse file (duplicates/conflicts/stale) -> Diff vs DB -> PREVIEW (nothing written) -> human looks -> APPLY (single locked transaction, re-classified) -> Result + rejects.csv.
- Source documents (all unlocked drafts) under `docs/`: `00-blueprint.md` (PRD), `01-backend-spec.md`, `02-frontend-spec.md` (SPECs), `03-decisions-and-questions.md`, `04-test-and-delivery-plan.md`, `CONVENTIONS.md`. Synthesised intel is in `.planning/intel/`; ingest report in `.planning/INGEST-CONFLICTS.md` (0 blockers, 0 warnings, 6 INFO).
- Precedence applied during ingest: SPEC > PRD > DOC. No ADRs exist, so nothing is ADR-locked.
- Open tooling note: hand-rolled router/CLI parser (spec default) vs optional `symfony/console` is still listed as a preference to confirm; the spec default is hand-rolled.
- Minor doc variances (no action needed): perf design target is under 80 MB peak inside the hard 128M limit; the sample file lives at `sample/enrolments_sample.csv` and is copied to `tests/Fixtures/sample.csv`; the MCP stdio test (T15) is a process test and counts under the "CLI process tests" layer.

## Constraints

- **Tech stack**: PHP 8.4 with `declare(strict_types=1)`, PSR-12, no global state, no framework; dev tools `phpunit`, `phpstan` (max), `php_codesniffer` - keep the code small and explainable for a live change interview.
- **Config**: environment variables only (`DB_HOST DB_PORT DB_USER DB_PASSWORD DB_NAME`, `UPLOAD_DIR`, `PREVIEW_TTL_SECONDS`, `MCP_TOKEN_SECRET`); defaults live only in compose, never in code; ship `.env.example`.
- **Architecture**: adapters (`bin/sync`, `public/index.php`, `bin/mcp`) parse input and format output only; all behaviour lives in `ImportService` (`preview` writes nothing to domain tables, `apply` is locked, atomic and re-classifies).
- **Performance**: 200k rows under `memory_limit=128M` (design target below 80 MB peak, under 60 s); streaming reader only, one compact pass-1 map, batched `unnest()` SQL.
- **Security**: upload extension + `finfo` MIME + content sniff, 200 MB / 200,000-row limits, prepared statements with emulation off, CSV-injection prefixing in `rejects.csv`, UUID-named uploads outside `public/`, `realpath` containment.
- **Frontend**: Vite + React 18 + TypeScript strict, plain CSS, no UI libraries, single `useReducer` state machine, `dangerouslySetInnerHTML` banned by ESLint; Playwright E2E only (no component tests).
- **Process (standing instructions)**: never run tests without the owner's explicit go-ahead, including during implementation; never stage or commit anything under `.local/`; stage files by explicit path; small commits with imperative subjects; every bug fix lands with a test that failed first; `DECISIONS.md` stays short (one or two lines per decision, owner-approved entries only).

## Key Decisions

<decisions>
No ADR-locked decisions exist (0 ADRs in the ingest set). The entries below are owner-approved decisions from `docs/03-decisions-and-questions.md` (a DOC, ranked below the SPECs; no contradictions with the SPECs were found). Status is carried verbatim: "In DECISIONS.md" = approved and recorded; "Agreed" = approved, moves to `DECISIONS.md` after implementation. No Open items remain.

- S-01 (In DECISIONS.md): Starter "do not document this" comments (`SYNC_CLIENT_REV`, `batch_origin` log key) removed and not implemented.
- S-02 (In DECISIONS.md): CSV `notes` column is ignored - not validated, not stored, not part of "unchanged" detection.
- D-01 (In DECISIONS.md): No deletions; every valid row is reflected, other enrolments untouched.
- D-02 (In DECISIONS.md): Identity is `(person, course)`; role is an attribute. Role change vs DB = `update`; two roles for one person+course in a file = `conflict`.
- D-03 (In DECISIONS.md): A later duplicate is `duplicate_in_file` (or `stale_source` if older); first occurrence wins even if the later one is newer (brief followed literally).
- D-04 (Agreed): Dates `YYYY-MM-DDTHH:MM[:SS]` or space separator; date-only, offsets and `Z` = `bad_date`.
- D-05 (Agreed): DST - nonexistent local time = `bad_date`; ambiguous = first occurrence.
- D-06 (In DECISIONS.md): New reason `invalid_value` for bad role/status; extra cells ignored; short rows give `missing_field`.
- D-07 (Agreed): `ends_at == starts_at` allowed; only strictly-before is `ends_before_start`.
- D-08 (Agreed): `line` = 1-based CSV record index, header excluded; blank records consume a number and emit no row.
- D-09 (Agreed): Tolerate BOM, sniffed delimiter (`,` `;` tab), Windows-1252 with a warning, case-insensitive header in any order, extra columns; missing required header = file-level error.
- D-10 (Agreed): Equal `source_updated_at` with different data - file wins (update); only strictly older is stale.
- D-11 (Agreed): Record-level rejection - apply valid rows, report the rest; exit code 0.
- D-12 (Agreed): No-op re-import leaves domain tables untouched; `updated_at` moves only on real change; `import_runs` is audit metadata.
- D-13 (In DECISIONS.md): `rejects.csv` holds validation failures and conflicts; duplicates and stale stay informational (preview filters).
- D-14 (Agreed): `people` holds name + `name_source_updated_at`; newest source wins, never older.
- D-15 (Agreed): Name normalisation - trim, collapse whitespace, NFC; title-case only if all-lower or all-upper; keep `O'Brien`, hyphens, particles.
- D-16 (Agreed): Email - trim + lowercase + validate; no plus-tag or dot stripping; non-ASCII domain = `invalid_email`.
- D-17 (In DECISIONS.md): Empty last name is `missing_field` (no mononyms).
- D-18 (Agreed): Future `source_updated_at` accepted if parseable; course codes are free text (trim + upper), no course table.
- D-19 (Agreed): create/update/unchanged all use reason `ok`.
- D-20 (Agreed): Concurrency fails fast with `import_in_progress` (CLI 75, HTTP 409).
- D-21 (Agreed): Apply re-classifies under the lock and reports drift; MCP token binds to the file hash.
- D-22 (In DECISIONS.md): Dry run against a non-empty DB also shows `update`, `unchanged` and DB-based `stale_source`.
- D-23 (Agreed): Report all problems (`problems[]`); CLI JSON keeps one object per line with `reason` = first problem in order `missing_field`, `invalid_email`, `invalid_value`, `bad_date`, `ends_before_start`.
- D-24 (In DECISIONS.md): Test layers are PHP unit, CLI process tests (real DB), Playwright E2E and perf only.
- D-25 (In DECISIONS.md): CSV-injection prefixing (`'`) applies to `rejects.csv` only; stored data unchanged.
- D-26 (In DECISIONS.md): Upload checked by `.csv` extension + `finfo` MIME + content sniff; stored outside `public/`, never executed.
- D-27 (In DECISIONS.md): 200,000 data-row cap (422 / CLI exit 3) plus 200 MB upload cap (413).
- D-28 (In DECISIONS.md): Prepared statements only; JSON + `nosniff`; `rejects.csv` as attachment; React text nodes; `dangerouslySetInnerHTML` banned.
- D-29 (In DECISIONS.md): Uploads stored as `UPLOAD_DIR/<uuid>.csv` (0600); client name is display-only; UUID-validated ids; `realpath` containment.
- D-30 (Agreed): MCP is in scope, built last with stdio process tests.
</decisions>

| Decision | Rationale | Outcome |
|----------|-----------|---------|
| One import core, three thin adapters | Preview and apply share classification code; adapters only parse and format | - Pending |
| Apply re-classifies under a Postgres advisory lock in one transaction, fail-fast | Preview cannot be trusted at apply time; concurrent imports must not corrupt | - Pending |
| Defence in depth for stale data (classifier + conditional `ON CONFLICT ... WHERE`) | Stale export must never clobber fresher data even under races | - Pending |
| No framework; hand-rolled router and CLI parser | Small, explainable and changeable in a live interview | - Pending |
| Closed reason list extended with `invalid_value` (D-06) | Brief's list cannot express a present-but-wrong role/status | - Pending |

## Evolution

This document evolves at phase transitions and milestone boundaries.

**After each phase transition**:
1. Requirements invalidated? Move to Out of Scope with reason
2. Requirements validated? Move to Validated with phase reference
3. New requirements emerged? Add to Active
4. Decisions to log? Add to Key Decisions
5. "What This Is" still accurate? Update if drifted

**After each milestone**:
1. Full review of all sections
2. Core Value check - still the right priority?
3. Audit Out of Scope - reasons still valid?
4. Update Context with current state

---
*Last updated: 2026-12-16 after initialization from ingested docs*
