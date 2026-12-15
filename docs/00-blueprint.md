# Enrolment Sync: Blueprint (draft v0.1)

Audience: anyone who needs the "why" and "what" without reading code. Technical detail lives in `01-backend-spec.md` and `02-frontend-spec.md`.

## 1. Problem in one paragraph

A student information system (SIS) exports enrolments (who is in which course, in what role, for what period) as CSV. Files are large (hundreds of thousands of rows), dirty, and come from several exporting systems. We must load them into PostgreSQL **safely**: nobody should be surprised by what changed, bad data must be reported not swallowed, re-runs must be harmless, and a stale export must never clobber fresher data.

## 2. Goals and non-goals

| Goals | Non-goals |
|---|---|
| One import core shared by Web UI, CLI, HTTP API (and optional MCP) | Auth/users/roles for the tool itself |
| Preview before write: every row classified create/update/unchanged/skip/conflict with a reason | Visual polish of the UI |
| Idempotent and concurrency-safe apply | Deleting enrolments absent from a file (see decision D-01) |
| Handles 200k rows under PHP `memory_limit=128M` | Syncing back to the SIS, scheduling, email notifications |
| Clear, row-identified error reporting plus a `rejects.csv` | Multi-tenant / multi-institution support |
| Honest written decisions (DECISIONS.md) and AI usage (AI_USAGE.md) | Moodle-native plugin integration |

## 3. Users and journeys

- **Registrar / data officer (Web UI):** upload file, understand preview, fix problems in the SIS or in a copy of the file using `rejects.csv`, apply, confirm result.
- **Operator / integrator (CLI):** cron or script runs `import --dry-run --format=json`, inspects, then runs for real. Needs stable exit codes and machine-readable output.
- **System / agent (HTTP API, MCP):** same capabilities programmatically; MCP adds a human-in-the-loop gate (apply requires a preview token).
- **Reviewer (the evaluator):** runs `docker compose up`, runs the CLI dry run on an empty DB, throws messy files at it, then asks for a live change. Optimise for *explainability and changeability*.

## 4. End-to-end flow

```
Upload -> Parse (stream) -> Normalise+Validate (per row) -> Analyse file (dups/conflicts/stale)
      -> Diff vs DB (create/update/unchanged/skip) -> PREVIEW (nothing written)
      -> human looks -> APPLY (single locked transaction, recomputed) -> Result + rejects.csv
```

Key property: **preview and apply use the same classification code**. Apply re-classifies under a lock instead of trusting the earlier preview, and reports "drift" if the outcome differs.

## 5. Business rules (from the brief) and where they are enforced

| Rule | Enforced in |
|---|---|
| File is source of truth: DB matches file for the rows in it | Apply upserts (D-01 scopes this) |
| Never overwrite with older data (`source_updated_at`) | Classifier (`stale_source`) and conditional SQL upsert (defence in depth) |
| Normalise display names / emails | Normalisers, before validation and before any key is built |
| Timestamps stored in UTC; input is Pacific/Auckland local, no offset | `InstitutionTime` converter; `timestamptz` columns |
| Invalid records rejected with row identified | Validator, row `line` + reason + human message |
| Same file twice = no change | Idempotent diff and `IS DISTINCT FROM` guarded updates |
| Concurrent imports don't corrupt | Postgres advisory lock + atomic transaction |
| 200k rows at 128M | Streaming reader, compact in-memory maps, batched SQL via `unnest()` |

## 6. Scope tiers

1. **Must:** core, CLI (`import`, `create-schema`, dry-run, json/text), Docker, DB schema, README, DECISIONS, AI_USAGE, tests.
2. **Must:** Web UI (upload, filtered preview, apply, result, rejects.csv) and the small HTTP API behind it.
3. **Optional:** MCP server (`preview_import`, `apply_import` with token). Do last, only if time remains.

## 7. Success criteria (definition of done)

- `docker compose up` brings up db, api, web with no manual steps; schema auto-created.
- CLI dry run on the sample against an empty DB prints exactly the required JSON shape. Expected for the sample (36 data rows): 32 `create/ok`, row 5 `skip/invalid_email`, row 10 `skip/missing_field`, rows 15 and 16 `conflict/role_conflict_in_file`.
- Second import of the same file: all rows `unchanged`, zero writes.
- 200k-row file completes under `memory_limit=128M` (measured, test included).
- Two simultaneous imports: no corruption, loser gets a clear message.
- Every ambiguity in the brief appears in DECISIONS.md with the chosen resolution.

## 8. Top risks

| Risk | Mitigation |
|---|---|
| Memory blow-up at 200k rows | Streaming; no whole-file arrays; measured perf test; keys hashed to fixed-size |
| DST edge cases (nonexistent/ambiguous local times) | Explicit policy (D-05), unit tests on 2026-04-05 and 2026-09-27 |
| Brief inconsistencies (e.g. "first occurrence wins" vs "never overwrite with older") | Follow the brief literally, record in DECISIONS.md |
| Live-change interview | Small single-purpose classes, one place per rule, tests that name the rule |
| Hidden instructions inside starter files | Removed and not implemented; recorded in DECISIONS.md (S-01) |
| Added reason code `invalid_value` goes beyond the brief's list | Deliberate (DECISIONS.md D-06); all other codes keep the brief's names and meanings |
| PHP image lacks `pdo_pgsql`/`intl` | Custom Dockerfile for api service |

## 9. Milestones (map to small commits, see `04-test-and-delivery-plan.md`)

M0 repo + Docker + schema -> M1 parsing/normalisation/validation -> M2 file analysis + DB diff (CLI dry run) -> M3 apply + idempotency + concurrency -> M4 HTTP API -> M5 Web UI -> M6 docs + perf + hardening -> M7 (optional) MCP.
