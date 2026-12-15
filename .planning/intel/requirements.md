# Requirements (from PRD: docs/00-blueprint.md)

All requirements derive from a single PRD. No competing variants exist.
Document status in source: draft v0.1.

## REQ-shared-import-core
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: One import core shared by Web UI, CLI, HTTP API (and optional MCP).
- acceptance: (absent in source as explicit criteria; see section 3 journeys and section 4 flow: "preview and apply use the same classification code"; apply re-classifies under a lock instead of trusting the earlier preview, and reports "drift" if the outcome differs)
- scope: import core, Web UI, CLI, HTTP API, MCP server

## REQ-preview-classification
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Preview before write: every row classified create/update/unchanged/skip/conflict with a reason. Nothing is written during preview.
- acceptance: (absent as explicit criteria) Flow: Upload -> Parse (stream) -> Normalise+Validate (per row) -> Analyse file (dups/conflicts/stale) -> Diff vs DB (create/update/unchanged/skip) -> PREVIEW (nothing written) -> human looks -> APPLY (single locked transaction, recomputed) -> Result + rejects.csv
- scope: preview and apply

## REQ-idempotent-apply
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Idempotent apply. Same file twice = no change (idempotent diff and `IS DISTINCT FROM` guarded updates).
- acceptance: Second import of the same file: all rows `unchanged`, zero writes.
- scope: apply, idempotency

## REQ-concurrency-safety
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Concurrency-safe apply. Concurrent imports don't corrupt (Postgres advisory lock + atomic transaction).
- acceptance: Two simultaneous imports: no corruption, loser gets a clear message.
- scope: apply, concurrency

## REQ-large-file-memory
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Handles 200k rows under PHP `memory_limit=128M` (streaming reader, compact in-memory maps, batched SQL via `unnest()`).
- acceptance: 200k-row file completes under `memory_limit=128M` (measured, test included).
- scope: performance, memory

## REQ-row-error-reporting
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Clear, row-identified error reporting plus a `rejects.csv`. Invalid records are rejected with the row identified (row `line` + reason + human message). Bad data must be reported, not swallowed.
- acceptance: For the sample (36 data rows): 32 `create/ok`, row 5 `skip/invalid_email`, row 10 `skip/missing_field`, rows 15 and 16 `conflict/role_conflict_in_file`.
- scope: validation, rejects.csv

## REQ-file-source-of-truth
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: File is source of truth: DB matches file for the rows in it (apply upserts). Scoped by decision D-01; enrolments absent from a file are NOT deleted (non-goal: "Deleting enrolments absent from a file (see decision D-01)").
- acceptance: (absent)
- scope: apply upserts

## REQ-no-overwrite-older
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Never overwrite with older data (`source_updated_at`). A stale export must never clobber fresher data. Enforced in classifier (`stale_source`) and conditional SQL upsert (defence in depth).
- acceptance: (absent)
- scope: staleness, source_updated_at

## REQ-normalisation
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Normalise display names and emails, before validation and before any key is built.
- acceptance: (absent)
- scope: names, emails

## REQ-utc-timestamps
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Timestamps stored in UTC (`timestamptz` columns); input is Pacific/Auckland local time with no offset, converted by an `InstitutionTime` converter. Explicit DST policy (D-05) with unit tests on 2026-04-05 and 2026-09-27.
- acceptance: (absent as explicit criteria)
- scope: timestamps, DST

## REQ-docker-compose-up
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Docker Compose runs db, api, web.
- acceptance: `docker compose up` brings up db, api, web with no manual steps; schema auto-created.
- scope: Docker Compose, schema bootstrap

## REQ-cli-operator-interface
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Operator/integrator CLI: cron or script runs `import --dry-run --format=json`, inspects, then runs for real. Needs stable exit codes and machine-readable output. Tier 1 (Must) scope: core, CLI (`import`, `create-schema`, dry-run, json/text).
- acceptance: CLI dry run on the sample against an empty DB prints exactly the required JSON shape (see REQ-row-error-reporting for expected sample outcomes).
- scope: CLI

## REQ-web-ui
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Registrar/data officer Web UI: upload file, understand preview, fix problems in the SIS or a copy of the file using `rejects.csv`, apply, confirm result. Tier 2 (Must): Web UI (upload, filtered preview, apply, result, rejects.csv) and the small HTTP API behind it. Visual polish is a non-goal.
- acceptance: (absent)
- scope: Web UI, HTTP API

## REQ-mcp-server
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Optional (tier 3, do last, only if time remains): MCP server (`preview_import`, `apply_import` with token). MCP adds a human-in-the-loop gate: apply requires a preview token.
- acceptance: (absent)
- scope: MCP server

## REQ-delivery-artifacts
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- description: Tier 1 (Must) deliverables include DB schema, README, DECISIONS.md, AI_USAGE.md, tests. Honest written decisions (DECISIONS.md) and AI usage (AI_USAGE.md).
- acceptance: Every ambiguity in the brief appears in DECISIONS.md with the chosen resolution.
- scope: README, DECISIONS.md, AI_USAGE.md, tests

## Non-goals (from source)
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- Auth/users/roles for the tool itself
- Visual polish of the UI
- Deleting enrolments absent from a file (D-01)
- Syncing back to the SIS, scheduling, email notifications
- Multi-tenant / multi-institution support
- Moodle-native plugin integration

## Milestones (from source)
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md
- M0 repo + Docker + schema -> M1 parsing/normalisation/validation -> M2 file analysis + DB diff (CLI dry run) -> M3 apply + idempotency + concurrency -> M4 HTTP API -> M5 Web UI -> M6 docs + perf + hardening -> M7 (optional) MCP.
