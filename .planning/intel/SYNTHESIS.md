# Synthesis Summary

Entry point for gsd-roadmapper. Mode: new. Precedence: ADR > SPEC > PRD > DOC.

## Doc counts by type (6 total)
- ADR: 0
- SPEC: 2 (docs/01-backend-spec.md, docs/02-frontend-spec.md)
- PRD: 1 (docs/00-blueprint.md)
- DOC: 3 (docs/03-decisions-and-questions.md [manifest override from UNKNOWN], docs/04-test-and-delivery-plan.md, docs/CONVENTIONS.md)
- UNKNOWN: 0

All source paths are under /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/. All docs are unlocked drafts (v0.1 / v0.2).

## Decisions locked
- 0 (no ADRs). Owner-approved decisions D-01..D-30, S-01, S-02 live in the DOC register and are preserved with status in `context.md` (topic "Ambiguity register"). They are consistent with the SPECs; downstream should treat them as the authoritative rationale for SPEC rules.

## Requirements extracted
- 18, all from docs/00-blueprint.md: REQ-shared-import-core, REQ-preview-before-write, REQ-idempotent-apply, REQ-concurrency-safe-apply, REQ-large-file-memory, REQ-row-error-reporting, REQ-stale-protection, REQ-normalisation, REQ-timestamps-utc, REQ-file-source-of-truth, REQ-docker-compose-up, REQ-cli, REQ-sample-dry-run, REQ-web-ui, REQ-http-api, REQ-mcp-server, REQ-written-decisions-and-ai-usage, REQ-explainability-changeability.

## Constraints
- 19 total: 8 nfr, 7 protocol, 2 api-contract, 2 schema.
- Backend (14): stack/tooling, layout, data model, CSV reading, normalisation/validation, file analysis, classification, apply/lock, CLI contract, HTTP API, MCP, observability, performance budget, upload security.
- Frontend (5): stack/tooling, wizard flow, directory/types, accessibility/resilience, Playwright E2E plan.

## Context topics
- 10: ambiguity register, test strategy, delivery plan, GSD phase mapping, deliverable skeletons, open items, code conventions, problem/users/flow, non-goals, risks.

## Conflicts
- 0 blockers, 0 competing variants, 0 auto-resolved. 6 informational notes (no gate).
- Detail: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/.planning/INGEST-CONFLICTS.md

## Per-type intel files
- /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/.planning/intel/decisions.md (empty: no ADRs)
- /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/.planning/intel/requirements.md
- /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/.planning/intel/constraints.md
- /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/.planning/intel/context.md

## Standing constraints surfaced for downstream
- Never run tests without the owner's explicit go-ahead (docs/04 header; also the owner's global instruction).
- Never stage or commit anything under `.local/`.
- DECISIONS.md must stay short (one or two lines per decision, only owner-approved entries).
