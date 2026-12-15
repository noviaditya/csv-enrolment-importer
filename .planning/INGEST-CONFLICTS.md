## Conflict Detection Report

### BLOCKERS (0)

(none)

### WARNINGS (0)

(none)

### INFO (5)

[INFO] Auto-resolved: SPEC > PRD on "zero writes" for a repeated import
  Note: docs/00-blueprint.md (PRD) success criteria say a second import of the same file produces "zero writes". docs/01-backend-spec.md (SPEC, section 5) inserts an `import_runs` audit row on every apply, and the register entry D-12 (docs/03-decisions-and-questions.md) defines the no-op guarantee as applying to domain tables only. SPEC wins: synthesized as "domain tables untouched on no-op re-import; `import_runs` is audit metadata". Recorded in constraints.md (BE: Apply transaction) and requirements.md (REQ-idempotent-apply keeps the PRD wording as source text).

[INFO] Decisions D-04 to D-12, D-14 to D-21 and D-23 are "Agreed" but not yet in DECISIONS.md
  Note: docs/03-decisions-and-questions.md lists these as approved but pending move to DECISIONS.md after implementation. docs/01-backend-spec.md and docs/00-blueprint.md already rely on them (for example D-05 DST policy, D-10, D-23). Treated as context (DOC, locked: false), not as locked decisions. DECISIONS.md currently holds only S-01, S-02, D-01, D-02, D-03, D-06, D-13, D-17, D-22; the entries marked "In DECISIONS.md" in the register match it.

[INFO] No ADR documents in the ingest set; no locked decisions
  Note: all six classified docs are PRD (1), SPEC (2) or DOC (3). decisions.md contains no locked entries, so no LOCKED-vs-LOCKED or locked-vs-existing checks applied. Mode is `new`, so there is no existing context to compare against. No UNKNOWN classifications were present. docs/03-decisions-and-questions.md is DOC with low confidence, but its type is not UNKNOWN, so it was synthesized as context rather than raised as a blocker.

[INFO] Cross-references outside the classified set; no cycles
  Note: cycle detection ran over the cross_refs graph (00 -> 01, 02, 04; 01 -> CONVENTIONS; 02 -> CONVENTIONS; 04 -> CONVENTIONS, 03; 03 -> none in set). No cycles found. DECISIONS.md and AI_USAGE.md are referenced by several docs and exist at the repo root, but were not classified, so they were not synthesized (DECISIONS.md was read only to check the register's "In DECISIONS.md" status, which matched).

[INFO] Open preferences noted in docs/04-test-and-delivery-plan.md
  Note: section 7 lists unconfirmed preferences (hand-rolled router/CLI vs `symfony/console`; MCP in or out). docs/01-backend-spec.md specifies a hand-written router and CLI parser with `symfony/console` optional, and docs/00-blueprint.md marks MCP as optional tier 3. These are consistent, not contradictory, but the final choice is not recorded in any source.
