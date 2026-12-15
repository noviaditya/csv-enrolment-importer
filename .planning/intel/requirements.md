# Requirements (PRD-derived)

All entries come from the single PRD in the ingest set. No competing variants were found.

## REQ-shared-import-core
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (section 2 Goals)
- description: One import core shared by Web UI, CLI, HTTP API and MCP.
- acceptance: (absent in source as a separate criterion; see REQ-preview-before-write for the shared-classification property)
- scope: architecture, all channels

## REQ-preview-before-write
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 2, 4)
- description: Preview before write: every row classified create/update/unchanged/skip/conflict with a reason. Preview and apply use the same classification code. Apply re-classifies under a lock instead of trusting the earlier preview, and reports "drift" if the outcome differs. Preview writes nothing.
- acceptance: (absent in source as a separate criterion)
- scope: preview/apply flow

## REQ-idempotent-apply
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 2, 5, 7)
- description: Idempotent apply. Same file twice = no change. Enforced by idempotent diff and `IS DISTINCT FROM` guarded updates.
- acceptance: Second import of the same file: all rows `unchanged`, zero writes.
- scope: apply

## REQ-concurrency-safe-apply
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 2, 5, 7)
- description: Concurrent imports do not corrupt. Enforced by Postgres advisory lock + atomic transaction.
- acceptance: Two simultaneous imports: no corruption, loser gets a clear message.
- scope: apply, concurrency

## REQ-large-file-memory
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 2, 5, 7)
- description: Handle 200k rows under PHP `memory_limit=128M`. Streaming reader, compact in-memory maps, batched SQL via `unnest()`.
- acceptance: 200k-row file completes under `memory_limit=128M` (measured, test included).
- scope: performance

## REQ-row-error-reporting
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 2, 5)
- description: Clear, row-identified error reporting plus a `rejects.csv`. Invalid records are rejected with the row identified (row `line` + reason + human message); bad data is reported, not swallowed.
- acceptance: (absent in source as a separate criterion; see REQ-sample-dry-run)
- scope: validation, rejects.csv

## REQ-stale-protection
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 1, 5)
- description: Never overwrite with older data (`source_updated_at`). A stale export must never clobber fresher data. Enforced in the classifier (`stale_source`) and the conditional SQL upsert (defence in depth).
- acceptance: (absent in source as a separate criterion)
- scope: classification, apply

## REQ-normalisation
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (section 5)
- description: Normalise display names and emails in the normalisers, before validation and before any key is built.
- acceptance: (absent)
- scope: names, emails

## REQ-timestamps-utc
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 5, 8)
- description: Timestamps stored in UTC (`timestamptz` columns); input is Pacific/Auckland local time with no offset, converted by `InstitutionTime`. Explicit DST policy (D-05) with unit tests on 2026-04-05 and 2026-09-27.
- acceptance: (absent as a separate criterion; DST unit tests named in Risks)
- scope: dates, DST

## REQ-file-source-of-truth
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 2, 5)
- description: File is source of truth: DB matches file for the rows in it (apply upserts). Scoped by D-01: enrolments absent from the file are not deleted (non-goal).
- acceptance: (absent)
- scope: apply semantics

## REQ-docker-compose-up
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 6, 7, 8)
- description: Docker setup with db, api and web services; custom Dockerfile for the api service because the PHP image lacks `pdo_pgsql`/`intl`.
- acceptance: `docker compose up` brings up db, api, web with no manual steps; schema auto-created.
- scope: Docker, DB schema

## REQ-cli
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 3, 6)
- description: CLI with `import`, `create-schema`, dry-run, json/text output. Operator runs `import --dry-run --format=json`, inspects, then runs for real; needs stable exit codes and machine-readable output.
- acceptance: (absent as a separate criterion; see REQ-sample-dry-run)
- scope: CLI

## REQ-sample-dry-run
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (section 7)
- description: CLI dry run on the sample file against an empty DB prints exactly the required JSON shape.
- acceptance: Expected for the sample (36 data rows): 32 `create/ok`, row 5 `skip/invalid_email`, row 10 `skip/missing_field`, rows 15 and 16 `conflict/role_conflict_in_file`.
- scope: CLI, sample file

## REQ-web-ui
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 3, 6)
- description: Web UI: upload, filtered preview, apply, result, rejects.csv. Registrar uploads a file, understands the preview, fixes problems using `rejects.csv`, applies, confirms the result. Non-goal: visual polish.
- acceptance: (absent as a separate criterion)
- scope: Web UI

## REQ-http-api
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 3, 6)
- description: Small HTTP API behind the UI; same capabilities available programmatically to systems/agents.
- acceptance: (absent)
- scope: HTTP API

## REQ-mcp-server
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 3, 6, 9)
- description: MCP server exposing `preview_import` and `apply_import` with a human-in-the-loop gate (apply requires a preview token). Built last (M7), once CLI, API and UI work. Scope tier: Must.
- acceptance: (absent in this doc; token rules are in the SPEC and test plan)
- scope: MCP

## REQ-written-decisions-and-ai-usage
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 2, 6, 7)
- description: Honest written decisions (DECISIONS.md) and AI usage (AI_USAGE.md); README and tests are also Must deliverables (scope tier 1).
- acceptance: Every ambiguity in the brief appears in DECISIONS.md with the chosen resolution.
- scope: documentation deliverables

## REQ-explainability-changeability
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (sections 3, 8)
- description: Reviewer (evaluator) runs `docker compose up`, a CLI dry run on an empty DB, throws messy files at it, then asks for a live change. Optimise for explainability and changeability: small single-purpose classes, one place per rule, tests that name the rule.
- acceptance: (absent)
- scope: code structure
