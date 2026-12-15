# Context (from DOCs)

Treat as context, not locked technical constraints. Appended with source attribution.

## Topic: Ambiguity register (D-xx / S-xx)
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/03-decisions-and-questions.md
- classification: DOC (confidence low), locked: false
- status legend: "In DECISIONS.md" = approved and recorded there; "Agreed" = approved, will move to DECISIONS.md after implementation; "Open" = still needs decision. No Open items remain (author questions section).

Format: ID | Ambiguity | Resolution | Alternative | Status

- S-01 | Starter `CONVENTIONS.md` and `docker-compose.yml` contained "do not document this" comments (`SYNC_CLIENT_REV`, `batch_origin` log key). | Comments removed; neither implemented. Contradicts the brief's duty to document everything. | Implement and document them | In DECISIONS.md
- S-02 | `notes` column stored or ignored? | Ignored: not validated, not persisted, not part of "unchanged" detection. | Store it | In DECISIONS.md
- D-01 | "DB must match the file" vs only per-row actions (no delete). | No deletions. Every valid row in the file is reflected; other enrolments untouched. | Full sync | In DECISIONS.md
- D-02 | Enrolment identity: duplicate check uses (email, course, role), conflict check uses (email, course). | `(person, course)` unique; role is an attribute, so role change vs DB is `update`; two roles in one file = conflict. Student+assistant should be modelled as assistant including student permissions (permissions out of scope). | Key includes role | In DECISIONS.md
- D-03 | Later duplicate that is newer than first: brief says first wins, yet "never overwrite with older". | Follow brief literally: `duplicate_in_file` (or `stale_source` if older). Flagged as inconsistent. | Newest wins | In DECISIONS.md
- D-04 | Date format tolerance. | Accept `YYYY-MM-DDTHH:MM[:SS]` and space separator. Date-only, offsets and `Z` = `bad_date`. | Honour offsets | Agreed
- D-05 | DST: nonexistent (2026-09-27 02:xx) and ambiguous (2026-04-05 02:xx) local times. | Nonexistent = `bad_date`; ambiguous = first occurrence (earlier UTC instant). | Reject ambiguous too | Agreed
- D-06 | Closed reason list, but role/status can be present and wrong; extra or missing cells. | New reason `invalid_value` for bad role/status (skip). Extra cells/columns ignored. Fewer cells than header = `missing_field`. CLI JSON keeps exact `{line,action,reason}` shape. Extends brief's reason list on purpose. | Use `missing_field` | In DECISIONS.md
- D-07 | `ends_at == starts_at`. | Allowed; only strictly-before is `ends_before_start`. | Reject equal | Agreed
- D-08 | What is "line"? | 1-based CSV record index, header excluded; blank records consume a number, emit no row. | Physical line | Agreed
- D-09 | Several exporting systems (BOM, `;`/tab, Windows-1252, header case/order, extra columns). | Tolerate BOM, sniff delimiter, accept Windows-1252 with warning, case-insensitive header any order, ignore extra columns; missing required header = file-level error. | Strict UTF-8 comma only | Agreed
- D-10 | Equal `source_updated_at` with different data vs stored. | File wins (update). Only strictly older is stale. | Conflict | Agreed
- D-11 | Invalid rows present: apply valid ones or refuse file? | Record-level: apply valid rows, reject the rest and report each. Exit code 0. | All-or-nothing | Agreed
- D-12 | "Import twice changes nothing" vs audit rows and `updated_at`. | Domain tables untouched on no-op re-import; `updated_at` moves only on real change; `import_runs` is audit metadata. | No audit table | Agreed
- D-13 | Which rows go into `rejects.csv`? | Validation failures + conflicts. Duplicates/stale informational. | Include all skips | In DECISIONS.md
- D-14 | Same email in several rows with different names. | `people` holds name + `name_source_updated_at`; newest source wins, never older. | Name per enrolment | Agreed
- D-15 | Display-name normalisation unspecified. | Trim, collapse whitespace, NFC; title-case only if all-lower or all-upper; keep `O'Brien`, hyphens, particles; mixed case untouched. | Always title-case | Agreed
- D-16 | Email normalisation depth. | Trim + lowercase + validate. No plus-tag/dot stripping; non-ASCII domain = `invalid_email`. | Punycode IDN | Agreed
- D-17 | Empty last name (sample row 10). | Required: `missing_field`. | Allow mononyms | In DECISIONS.md
- D-18 | Future `source_updated_at`; unknown course codes; course format. | Accepted if parseable; course codes free text (trim + upper), no course table. | Reject future/unknown | Agreed
- D-19 | Create/update/unchanged need a reason, but only `ok` is non-error. | All three use `ok`. | n/a | Agreed
- D-20 | Concurrency: wait or fail? | Fail fast, `import_in_progress` (CLI 75, HTTP 409). | Wait | Agreed
- D-21 | Preview-to-apply gap. | Apply re-classifies under the lock and reports drift; MCP token binds to file hash. | Frozen plan | Agreed
- D-22 | Dry run against non-empty database. | Shows `update`, `unchanged` and DB-based `stale_source` as well as `create`. | n/a | In DECISIONS.md
- D-23 | Row can fail several checks. | Report all problems (`problems[]`) in text, API, UI and `rejects.csv`. CLI JSON one object per line with `reason` = first problem in order: `missing_field`, `invalid_email`, `invalid_value`, `bad_date`, `ends_before_start` (only when both dates valid). | Duplicate JSON objects per line; opt-in `json-full` format | Agreed

Author questions: all seven earlier questions (D-01, D-02, D-03, D-06, D-13, D-17, dry run on non-empty DB) answered by project owner and recorded in DECISIONS.md. No open items remain.

## Topic: Test strategy
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/04-test-and-delivery-plan.md
- classification: DOC (confidence medium); behaviour lists are context, not locked constraints.
- Process notes stated in doc: tests are never run without the owner's explicit go-ahead (including during implementation); never stage or commit anything under `.local/` (holds confidential brief and private drafts).
- Pyramid: Unit (PHPUnit): normalisers, RowValidator, FileAnalyser precedence, CSV reader quirks. Integration (PHPUnit + compose `db`, real Postgres): classifier vs DB, apply upsert, idempotency, concurrency, stale protection. CLI (PHPUnit process tests): JSON shape exactness, exit codes, dry-run writes nothing. HTTP (PHPUnit against `php -S` or handler): endpoints, problem+json, 409/410/413. Frontend (Vitest + RTL + MSW): flow, filters, error states. Perf (script + assertion): 200k rows under `memory_limit=128M`. E2E optional (Playwright): upload -> preview -> apply -> rejects.
- Principle (CONVENTIONS.md): test behaviour; every bug fix gets a test that failed first.
- Prioritised named behaviour tests:
  1. Sample file dry run on empty DB: 32 `create/ok`; row 5 `invalid_email`; row 10 `missing_field`; rows 15 and 16 `conflict/role_conflict_in_file`. CLI JSON equals the exact shape.
  2. Dry run writes nothing: row counts of all tables identical before/after (works read-only).
  3. Idempotency: import twice, second run all `unchanged`, no `updated_at` change, no row-count change.
  4. Never overwrite with older: stored newer than file -> `skip/stale_source`, DB untouched; equal timestamp + different data -> update.
  5. Concurrency: two `apply` processes at once -> one succeeds, one gets `import_in_progress`; final state equals a single run. Plus direct test of conditional upsert `WHERE` (interleaved older write cannot win).
  6. Validation precedence: invalid row never counts as duplicate/conflict partner.
  7. Role conflict: all rows in group are `conflict`, including after email case normalisation (`USER15@EXAMPLE.COM` vs `user15@example.com`).
  8. Duplicate vs stale in file: first wins; older later row = `stale_source`; newer later row = `duplicate_in_file`.
  9. Timezones: `2026-03-11T09:00` -> `2026-03-10T20:00Z` (NZDT +13); winter `2026-06-01T09:00` -> `2026-05-31T21:00Z` (+12); gap `2026-09-27T02:30` -> `bad_date`; overlap `2026-04-05T02:30` -> first occurrence; Feb 30 -> `bad_date`.
  10. Memory: 200k generated messy rows complete with peak memory under 128M in preview and apply.
  11. Messy CSV: BOM, CRLF, `;` delimiter, quoted commas/newlines, short rows (`missing_field`), long rows (extra cells ignored), blank lines, trailing whitespace, Windows-1252, missing header column (file-level error, exit 3).
  12. Error handling: missing file, unreadable file, directory path, bad args (exit 2), DB down (exit 4), unterminated quote.
  13. Names: `  mary   ann ` -> `Mary Ann`; `O'BRIEN` -> `O'Brien`; `McDonald` untouched; person name not overwritten by older row.
  14. Rejects.csv: exactly validation failures and conflicts with original cells plus reason columns.
  15. MCP (if built): apply without token refused; token for another file refused; token reuse refused.
  16. Invalid role/status: `role=professor` and `status=archived` -> `skip/invalid_value`; primary reason order as D-23.
  17. Notes ignored: row differing only in `notes` is `unchanged`; `notes` never persisted.
  18. Several problems on one row: all listed in text/API/`rejects.csv`; CLI JSON has one object for that line with primary reason.
- Fixtures: `tests/Fixtures/sample.csv` (copy of starter sample) plus `sample.expected.json`; `tests/Fixtures/messy_*.csv` small, hand-written, one defect each; `tools/gen_large.php --rows=200000 --seed=1` deterministic generator mixing about 5% defects (invalid emails, duplicates, conflicts, bad dates, casing/whitespace, DST edge times), generated on demand, not committed.

## Topic: Delivery plan and commit sequence
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/04-test-and-delivery-plan.md
- Small commits, imperative subjects, one logical change each. Planned sequence: 1 Add custom api Dockerfile with pdo_pgsql and intl; 2 Wire compose services to serve api and web with schema bootstrap; 3 Add domain enums and RowResult; 4 Add streaming CSV reader with BOM and header mapping; 5 Add email and name normalisers with tests; 6 Add institution time conversion with DST tests; 7 Add row validator with reason codes; 8 Add file analyser for duplicates, stale and role conflicts; 9 Add schema migrations and create-schema command; 10 Add DB differ and classifier (create/update/unchanged/stale); 11 Add import dry-run CLI with json and text formats; 12 Add apply with advisory lock and conditional upsert; 13 Add idempotency and concurrency tests; 14 Add HTTP API: previews, rows, apply, rejects.csv; 15 Scaffold Vite React app and API client; 16 Add upload and preview screens with filters; 17 Add apply, result and error states; 18 Add 200k-row generator and memory test; 19 Write README, DECISIONS, AI_USAGE; 20 (Optional) Add MCP server with preview token.
- Bug found along the way = separate commit with failing test first. Stage files by explicit path; check `git status` before each commit.

## Topic: GSD phase mapping (suggested)
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/04-test-and-delivery-plan.md
- Suggested phases: 1 Foundation (M0), 2 Import core (M1-M3), 3 API+UI (M4-M5), 4 Hardening+docs (M6), 5 MCP (M7, optional). Doc suggests `/gsd-discuss-phase` on phase 2 first (where D-01..D-10 matter).

## Topic: Deliverable skeletons
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/04-test-and-delivery-plan.md
- README.md: overview, prerequisites, `docker compose up`, URLs/ports, running UI/CLI/tests (commands), configuration table (env vars), exit codes, project layout, link to DECISIONS.md.
- DECISIONS.md: kept short for the interviewer; one or two lines per decision (decision plus why); entries added only when the owner approves them; full register stays in `03-decisions-and-questions.md`.
- AI_USAGE.md: where AI helped (scaffolding, fixtures, test cases, spec drafting) and one concrete place AI output was wrong or needed correction and how it was noticed. Keep a running note during implementation. Candidates: DST handling, `ON CONFLICT` duplicate-in-batch error, `fgetcsv` multi-line records, `php -S` single-process hiding the race. Also record how the hidden instructions in the starter files were handled (S-01).

## Topic: Open items before coding
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/04-test-and-delivery-plan.md
- Starter-kit hidden instructions and author questions resolved.
- To confirm: preferences hand-rolled router/CLI vs `symfony/console`; MCP in or out.

## Topic: Code, git and testing conventions
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/CONVENTIONS.md
- Code style: PHP PSR-12, strict types in every file, no global state. TypeScript strict mode on, no `any` without a comment explaining why.
- Git: small commits with imperative subject lines; one logical change per commit.
- Testing: test behaviour, not implementation details; every bug fix comes with a test that failed before the fix.

## Topic: Problem framing, users, top risks
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md (PRD; context-level extracts)
- Problem: SIS exports enrolments as CSV (hundreds of thousands of rows, dirty, from several exporting systems); load into PostgreSQL safely; nobody surprised by changes, bad data reported not swallowed, re-runs harmless, stale export never clobbers fresher data.
- Reviewer (evaluator) journey: runs `docker compose up`, runs CLI dry run on empty DB, throws messy files at it, asks for a live change. Optimise for explainability and changeability.
- Top risks and mitigations: memory blow-up at 200k rows (streaming, measured perf test, hashed keys); DST edge cases (explicit policy D-05, unit tests on 2026-04-05 and 2026-09-27); brief inconsistencies e.g. "first occurrence wins" vs "never overwrite with older" (follow brief literally, record in DECISIONS.md); live-change interview (small single-purpose classes, one place per rule, tests naming the rule); hidden instructions inside starter files (removed, not implemented, recorded as S-01); added reason code `invalid_value` goes beyond brief (deliberate, D-06); PHP image lacks `pdo_pgsql`/`intl` (custom Dockerfile for api service).
