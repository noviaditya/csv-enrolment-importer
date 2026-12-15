## Conflict Detection Report

### BLOCKERS (0)

(none)

### WARNINGS (0)

(none)

### INFO (6)

[INFO] No ADRs and no locked decisions in the ingest set
  Note: 0 of 6 classified docs are ADRs, so no LOCKED-vs-LOCKED or locked-vs-existing checks applied (MODE=new, no existing context). The owner-approved decisions D-01..D-30, S-01, S-02 in /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/03-decisions-and-questions.md were classified DOC (manifest override), so they rank below the SPECs. Compared against docs/01-backend-spec.md and docs/02-frontend-spec.md, no contradictions were found (D-02, D-03, D-06, D-10, D-12, D-13, D-20, D-23, D-24, D-27 and D-29 match the SPEC text). No auto-resolution was needed.

[INFO] No cycles in the cross-reference graph
  Note: Edges among classified docs: 00-blueprint -> 01-backend-spec, 02-frontend-spec, 04-test-and-delivery-plan; 01 -> CONVENTIONS; 02 -> CONVENTIONS; 04 -> 02, 03, CONVENTIONS; 03 -> (none in set). No cycle detected. References to DECISIONS.md, AI_USAGE.md and docker-compose.yml point outside the classified set and were not traversed.

[INFO] Status claims about DECISIONS.md cannot be verified from the ingest set
  Note: DECISIONS.md (repo root) is not in the classified set. docs/03-decisions-and-questions.md marks D-01, D-02, D-03, D-06, D-13, D-17, D-22, D-24..D-29, S-01, S-02 as "In DECISIONS.md" and the rest as "Agreed" (to be moved after implementation). docs/00-blueprint.md section 7 requires "Every ambiguity in the brief appears in DECISIONS.md", while the register says Agreed items move there only after implementation. This is a sequencing difference, not a contradiction. The SPECs already cite Agreed items (D-04, D-05, D-07..D-10, D-23) as settled.

[INFO] Test-layer count wording versus the MCP process test
  Note: docs/04-test-and-delivery-plan.md section 1 says test scope is "deliberately limited to these four layers" (Unit, CLI, E2E, Perf; D-24), yet section 2.4 defines T15 as an MCP stdio process test, and D-30 says MCP is built "with stdio process tests". Treated as consistent (MCP process tests are process tests like the CLI ones), but the roadmapper should plan T15 explicitly.

[INFO] Memory thresholds differ by document
  Note: docs/01-backend-spec.md section 10 sets a perf-test target of below 80 MB peak at 200k rows; docs/00-blueprint.md section 7 and docs/04-test-and-delivery-plan.md T10 state the pass criterion as completing under `memory_limit=128M`. Treated as a design target (80 MB) inside a hard limit (128M), not a contradiction.

[INFO] Open tooling preference and fixture path variance
  Note: docs/04-test-and-delivery-plan.md section 7 still lists "Confirm preference: hand-rolled router/CLI vs `symfony/console`", while docs/01-backend-spec.md section 1 already specifies a hand-written router and CLI parser with `symfony/console` as optional. Also, docs/02-frontend-spec.md section 5 references `sample/enrolments_sample.csv` whereas docs/04 section 3 places the sample at `tests/Fixtures/sample.csv` (a copy of the starter sample); different consumers, not a contradiction. Neither blocks routing.
