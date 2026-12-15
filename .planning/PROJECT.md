# Enrolment Sync

## What This Is

A tool that loads student/teacher course enrolments exported from a Student Information System (SIS) as CSV into PostgreSQL, safely. Files can reach hundreds of thousands of rows, arrive dirty, and come from several exporting systems. One shared import core serves a React/TypeScript Web UI, a PHP CLI, a small HTTP API, and (optionally) an MCP server. It is built as a coding-challenge deliverable, so explainability and ease of live change matter as much as correctness.

## Core Value

Nobody is surprised by what an import does: every row is classified with a reason before anything is written, bad data is reported (never swallowed), re-running the same file is harmless, and a stale export never overwrites fresher data.

## Success Metric

- The sample file (36 data rows) dry-run on an empty database yields exactly: 32 `create/ok`, row 5 `skip/invalid_email`, row 10 `skip/missing_field`, rows 15 and 16 `conflict/role_conflict_in_file`, in the exact CLI JSON shape.
- A 200k-row messy file previews and applies under PHP `memory_limit=128M` (peak target below 80 MB, under about 60 s), measured by a test.
- Importing the same file twice changes no domain-table data on the second run.
- `docker compose up` brings up `db`, `api`, `web` with no manual steps.

## Requirements

See `.planning/REQUIREMENTS.md` for the full list with IDs and traceability.

### Validated

(None yet. Ship to validate.)

### Active

- [ ] Shared import core: preview (nothing written) and apply (locked, atomic, re-classified) behind one `ImportService`
- [ ] Tolerant streaming CSV reading, normalisation and row validation with closed reason vocabulary
- [ ] Row classification: create / update / unchanged / skip / conflict, each with a reason
- [ ] Idempotent, concurrency-safe, never-older-overwrites apply
- [ ] CLI (`import`, `create-schema`, dry-run, json/text, stable exit codes)
- [ ] HTTP API and Web UI (upload, filtered preview, apply, result, rejects.csv)
- [ ] 200k-row performance under 128M, plus README, DECISIONS.md, AI_USAGE.md
- [ ] (Optional, last) MCP server with preview-token gate

### Out of Scope

- Auth/users/roles for the tool itself
- Visual polish of the UI
- Deleting enrolments absent from a file (D-01)
- Syncing back to the SIS, scheduling, email notifications
- Multi-tenant / multi-institution support
- Moodle-native plugin integration
- Storing the CSV `notes` column (ignored, S-02)
- Implementing the starter-kit `SYNC_CLIENT_REV` / `batch_origin` items (S-01, recorded and removed)

## Users

- **Registrar / data officer (Web UI):** uploads a file, understands the preview, fixes problems in the SIS or a copy using `rejects.csv`, applies, confirms the result.
- **Operator / integrator (CLI):** cron or script runs `import --dry-run --format=json`, inspects, then runs for real. Needs stable exit codes and machine-readable output.
- **Reviewer (evaluator):** runs `docker compose up`, a CLI dry run on an empty DB, throws messy files at it, and asks for a live change.

## Context

- Source docs live in `docs/` (blueprint PRD, backend spec, frontend spec, ambiguity register, test and delivery plan, conventions); synthesized intel is in `.planning/intel/`. All specs are drafts v0.1.
- Input timestamps are Pacific/Auckland local time with no offset; storage is UTC `timestamptz`. DST policy: nonexistent local time = `bad_date`, ambiguous = first occurrence.
- Top risks: memory blow-up at 200k rows (streaming, hashed pass-1 keys, measured test); DST edges (explicit policy, unit tests on 2026-04-05 and 2026-09-27); brief inconsistency "first occurrence wins" vs "never overwrite with older" (follow brief literally, document); live-change interview (small single-purpose classes, one place per rule); the stock PHP image lacks `pdo_pgsql`/`intl` (custom Dockerfile).
- Open preferences not yet recorded in any source: hand-rolled router/CLI vs `symfony/console` (spec default: hand-rolled, symfony optional); whether MCP is in or out (planned as optional last phase).

## Constraints

- **Runtime:** PHP 8.4 CLI (`php:8.4-cli` custom image with `pdo_pgsql`, `intl`), PostgreSQL 16, Vite + React 18 + TypeScript strict, Docker Compose.
- **Dependencies:** minimal (phpunit, phpstan max, php_codesniffer; no framework; hand-written router and CLI parser). Frontend has no UI framework, plain CSS.
- **Code style:** PSR-12, `declare(strict_types=1)` everywhere, no global state; TS strict with no uncommented `any`.
- **Config:** environment variables only; `.env.example` shipped; defaults only in compose, never in code.
- **Architecture rule:** adapters (CLI, HTTP, MCP) parse input and format output only; all behaviour lives in `ImportService`.
- **Process:** tests are never run without the owner's explicit go-ahead; small commits with imperative subjects, one logical change each; anything under `.local/` is never read into planning artifacts, staged or committed; DECISIONS.md stays short and holds only owner-approved entries.

## Key Decisions

None of these are ADR-locked. They come from the ambiguity register (`docs/03-decisions-and-questions.md`) and are non-locked context; "Recorded" means already in DECISIONS.md, "Agreed" means approved and pending move there after implementation.

| Decision | Outcome | Status |
|----------|---------|--------|
| S-01 starter "do not document" comments | Removed, not implemented | Recorded |
| S-02 `notes` column | Ignored, not stored | Recorded |
| D-01 DB must match file | No deletions; absent enrolments untouched | Recorded |
| D-02 enrolment identity | `(person, course)` unique; role is an attribute; two roles in one file = conflict | Recorded |
| D-03 newer later duplicate | `duplicate_in_file` (first wins), `stale_source` if older | Recorded |
| D-06 invalid role/status, short/long rows | New reason `invalid_value`; extra cells ignored; short rows `missing_field` | Recorded |
| D-13 rejects.csv contents | Validation failures + conflicts only | Recorded |
| D-17 empty last name | `missing_field` | Recorded |
| D-22 dry run on non-empty DB | Shows update, unchanged, DB-based stale | Recorded |
| D-04, D-05 date format and DST | Strict local format, no offsets; gap = `bad_date`, overlap = first occurrence | Agreed |
| D-07, D-08 equal dates, line numbering | Equal allowed; `line` = 1-based CSV record index | Agreed |
| D-09 messy exports | BOM, delimiter sniff, Windows-1252 with warning, flexible header | Agreed |
| D-10 equal timestamps | File wins (update) | Agreed |
| D-11 invalid rows present | Record-level: apply valid rows, report rest, exit 0 | Agreed |
| D-12 idempotency vs audit | Domain tables untouched on no-op; `import_runs` is audit metadata | Agreed |
| D-14 to D-16, D-18, D-19 | Person-level name staleness; name/email normalisation rules; free-text course codes; `ok` reason for create/update/unchanged | Agreed |
| D-20, D-21 | Fail fast on concurrent import (CLI 75, HTTP 409); apply re-classifies and reports drift | Agreed |
| D-23 | All problems reported; CLI JSON uses first problem in fixed order as `reason` | Agreed |

---
*Last updated: 2026-12-16 after initialization from ingested docs*
