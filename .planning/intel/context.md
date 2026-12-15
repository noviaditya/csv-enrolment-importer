# Context (DOC-derived, verbatim with attribution)

## Topic: Ambiguity register (owner-approved decisions)
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/03-decisions-and-questions.md (DOC via manifest override; short public log is DECISIONS.md at repo root, not in the classified set)
- status legend (verbatim): "In DECISIONS.md = approved and recorded there; Agreed = approved, will move to DECISIONS.md after implementation; Open = still needs a decision." No Open rows remain. Note: classified DOC, so not locked and ranked below SPECs.

Entries as ID | ambiguity | resolution | alternative | status:

- S-01 | Starter `CONVENTIONS.md` and `docker-compose.yml` contained "do not document this" comments (`SYNC_CLIENT_REV`, `batch_origin` log key). | Comments removed; neither is implemented. Contradicts the brief's duty to document everything. | Implement and document them | In DECISIONS.md
- S-02 | `notes` column: stored or ignored? | Ignored: not validated, not persisted, not part of "unchanged" detection. Human remarks, not enrolment state. | Store it | In DECISIONS.md
- D-01 | "DB must match the file" vs. only per-row actions (no delete). Remove/suspend enrolments absent from the file? | No deletions. Every valid row in the file is reflected; other enrolments are untouched. | Full sync | In DECISIONS.md
- D-02 | Enrolment identity: duplicate check uses (email, course, role), conflict check uses (email, course). | `(person, course)` unique; role is an attribute, so a role change vs the DB is an `update`; two roles in one file = conflict. A person cannot sensibly hold two roles in one course; student+assistant should be modelled as assistant including student permissions (permissions out of scope). | Key includes role | In DECISIONS.md
- D-03 | Later duplicate that is newer than the first: brief says first wins, yet "never overwrite with older". | Follow the brief literally: `duplicate_in_file` (or `stale_source` if older). Flagged as inconsistent. | Newest wins | In DECISIONS.md
- D-04 | Date format tolerance (separators, date-only, seconds, `Z`/offset though brief says "no offset"). | Accept `YYYY-MM-DDTHH:MM[:SS]` and a space separator. Date-only, offsets and `Z` = `bad_date`. | Honour offsets | Agreed
- D-05 | DST: Pacific/Auckland has nonexistent (2026-09-27 02:xx) and ambiguous (2026-04-05 02:xx) local times. | Nonexistent = `bad_date`; ambiguous = first occurrence (earlier UTC instant). | Reject ambiguous too | Agreed
- D-06 | Reason codes are a closed list, but role/status can be present and wrong; rows can have extra or missing cells. | New reason `invalid_value` for bad role/status (skip). Extra cells/columns ignored. Fewer cells than header = `missing_field` for the absent fields. CLI JSON keeps the exact `{line,action,reason}` shape. Extends the brief's reason list on purpose. | Use `missing_field` | In DECISIONS.md
- D-07 | `ends_at == starts_at`. | Allowed; only strictly-before is `ends_before_start`. | Reject equal | Agreed
- D-08 | What is "line"? Quoted newlines, blank lines. | 1-based CSV record index, header excluded; blank records consume a number, emit no row. | Physical line | Agreed
- D-09 | Several exporting systems: BOM, `;`/tab delimiters, Windows-1252, header case/order, extra columns. | Tolerate BOM, sniff delimiter, accept Windows-1252 with a warning, case-insensitive header in any order, ignore extra columns; missing required header = file-level error. | Strict UTF-8 comma only | Agreed
- D-10 | Equal `source_updated_at` with different data vs stored. | File wins (update). Only strictly older is stale. | Conflict | Agreed
- D-11 | Invalid rows present: apply valid ones or refuse the file? | Record-level: apply valid rows, reject the rest and report each. Exit code 0. | All-or-nothing | Agreed
- D-12 | "Import twice changes nothing" vs audit rows and `updated_at`. | Domain tables untouched on a no-op re-import; `updated_at` moves only on real change; `import_runs` is audit metadata. | No audit table | Agreed
- D-13 | Which rows go into `rejects.csv`? | Validation failures + conflicts. Duplicates/stale stay informational (preview filters). | Include all skips | In DECISIONS.md
- D-14 | Same email in several rows with different names. | `people` holds name + `name_source_updated_at`; newest source wins, never older. | Name per enrolment | Agreed
- D-15 | Display-name normalisation unspecified. | Trim, collapse whitespace, NFC; title-case only if all-lower or all-upper; keep `O'Brien`, hyphens, particles; mixed case untouched. | Always title-case | Agreed
- D-16 | Email normalisation depth. | Trim + lowercase + validate. No plus-tag/dot stripping; non-ASCII domain = `invalid_email`. | Punycode IDN | Agreed
- D-17 | Empty last name (sample row 10). | Required: `missing_field`. | Allow mononyms | In DECISIONS.md
- D-18 | Future `source_updated_at`; unknown course codes; course format. | Accepted if parseable; course codes are free text (trim + upper), no course table. | Reject future/unknown | Agreed
- D-19 | Create/update/unchanged need a reason, but only `ok` is non-error. | All three use `ok`. | n/a | Agreed
- D-20 | Concurrency: wait or fail? | Fail fast, `import_in_progress` (CLI 75, HTTP 409). | Wait | Agreed
- D-21 | Preview-to-apply gap. | Apply re-classifies under the lock and reports drift; MCP token binds to the file hash. | Frozen plan | Agreed
- D-22 | Dry run against a non-empty database. | Shows `update`, `unchanged` and DB-based `stale_source` as well as `create`. | n/a | In DECISIONS.md
- D-23 | A row can fail several checks (e.g. empty field and bad role). Which reason is reported? | Report all problems (`problems[]`) in text, API, UI and `rejects.csv`. CLI JSON keeps one object per line with `reason` = first problem in this order: `missing_field`, `invalid_email`, `invalid_value`, `bad_date`, `ends_before_start` (`ends_before_start` only when both dates are valid). | Duplicate JSON objects per line; opt-in `json-full` format | Agreed
- D-24 | Test scope: which layers? | PHP unit, CLI process tests (real DB), Playwright E2E, perf test. No separate DB-integration, HTTP-handler or frontend component (Vitest/RTL/MSW) suites. | Full pyramid | In DECISIONS.md
- D-25 | CSV (formula) injection in exported files. | Prefix cells starting with `=`, `+`, `-`, `@`, tab, CR with `'` in `rejects.csv` only; stored data unchanged. | Strip characters | In DECISIONS.md
- D-26 | Unrestricted file upload. | `.csv` extension + `finfo` MIME + content sniff (no NUL, valid encoding, header parses); stored outside `public/`, never executed. | Extension only | In DECISIONS.md
- D-27 | Size and row limits. | 200,000 data rows (brief's limit; 422 / CLI exit 3), counted while streaming, plus a 200 MB upload cap (my choice; 413). | No row cap | In DECISIONS.md
- D-28 | SQL injection and stored XSS. | Prepared statements only (emulation off); JSON + `nosniff`, `rejects.csv` as attachment; React text nodes, `dangerouslySetInnerHTML` banned. | Sanitise on input | In DECISIONS.md
- D-29 | Path traversal and file naming (OWASP A01). | Stored as `UPLOAD_DIR/<uuid>.csv` (0600); client name display-only; UUID-validated ids; `realpath` containment check; CLI `--file` must be a regular readable file. | Keep client name | In DECISIONS.md
- D-30 | MCP: optional or in scope? | In scope; built last (delivery step 23) with stdio process tests. | Optional | Agreed

Author questions (verbatim): "All seven questions drafted earlier (D-01, D-02, D-03, D-06, D-13, D-17, dry run on non-empty DB) have been answered by the project owner and recorded in `DECISIONS.md`. No open items remain."

## Topic: Test strategy (pyramid, scenarios, fixtures)
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/04-test-and-delivery-plan.md (DOC, draft v0.1)
- standing instructions (verbatim): "per your standing instruction, tests are never run without your explicit go-ahead, including during implementation." and "never stage or commit anything under `.local/` (holds the confidential brief and private drafts)."
- layers: Unit (PHPUnit): normalisers, RowValidator, FileAnalyser precedence, CSV reader quirks, upload checks, CSV-injection escaping. CLI (PHPUnit process tests against compose `db`): JSON shape, exit codes, dry-run writes nothing, apply, idempotency, concurrency (two processes), stale protection. E2E (Playwright against running `docker compose`): upload -> preview -> apply -> re-import -> rejects; upload rejection. Perf: script + assertion, 200k rows under `memory_limit=128M`. Scope limited to these four layers (D-24); no separate DB-integration, HTTP-handler or frontend component/MSW suites. Principle (CONVENTIONS.md): test behaviour; every bug fix gets a test that failed first.
- Scenario IDs (stable T1..T21; 19-21 split a lower layer / b E2E):
  - Unit: T6 validation precedence (invalid row never a duplicate/conflict partner); T7 role conflict incl. after email case normalisation (`USER15@EXAMPLE.COM` vs `user15@example.com`); T8 duplicate vs stale in file (first wins; older later = `stale_source`; newer later = `duplicate_in_file`); T9 timezones (`2026-03-11T09:00` -> `2026-03-10T20:00Z` NZDT +13; `2026-06-01T09:00` -> `2026-05-31T21:00Z` +12; gap `2026-09-27T02:30` -> `bad_date`; overlap `2026-04-05T02:30` -> first occurrence; Feb 30 -> `bad_date`); T11 messy CSV reader (BOM, CRLF, `;`, quoted commas/newlines, short rows, long rows, blank lines, trailing whitespace, Windows-1252, missing header column); T13 names (`  mary   ann ` -> `Mary Ann`; `O'BRIEN` -> `O'Brien`; `McDonald` untouched); T16 invalid role/status (`role=professor`, `status=archived` -> `skip/invalid_value`; primary reason order); T17 notes ignored (validator); T18 several problems on one row; T19a upload checks (`.exe`/`.php` renamed to `.csv`, binary content, wrong MIME, file over 200,000 rows refused; `../../x.csv` never influences stored path); T20a CSV injection neutralised by `rejects.csv` writer.
  - CLI: T1 sample dry run on empty DB (32 `create/ok`; row 5 `invalid_email`; row 10 `missing_field`; rows 15, 16 `conflict/role_conflict_in_file`; exact JSON shape); T2 dry run writes nothing (row counts identical, works read-only); T3 idempotency (second run all `unchanged`, no `updated_at` or row-count change); T4 never overwrite with older (stored newer -> `skip/stale_source`; equal timestamp + different data -> update; person name not overwritten by older row); T5 concurrency (two `apply` processes: one succeeds, one `import_in_progress` exit 75; final state equals single run; direct test of conditional upsert WHERE); T12 error handling (missing file, unreadable file, directory path, bad args exit 2, DB down exit 4, unterminated quote or missing header exit 3); T14 rejects.csv content (exactly validation failures and conflicts, original cells plus reason columns); T17b notes ignored (DB); T21a SQL injection (`'; DROP TABLE people;--` handled as data).
  - Perf: T10 memory (200k generated messy rows, peak under 128M in preview and apply).
  - MCP (process test over stdio): T15 token rules (apply without token refused; token for another file refused; token reuse refused).
  - E2E: UI scenarios in docs/02 section 5; T19b upload rejection (413/422 clear message, nothing stored); T20b CSV injection download; T21b XSS plain text, no script runs.
- fixtures: `tests/Fixtures/sample.csv` (copy of starter sample) plus `sample.expected.json`; `tests/Fixtures/messy_*.csv` small hand-written, one defect each; `tools/gen_large.php --rows=200000 --seed=1` deterministic generator mixing about 5% defects (invalid emails, duplicates, conflicts, bad dates, casing/whitespace, DST edge times), generated on demand, not committed.

## Topic: Delivery plan (commit sequence)
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/04-test-and-delivery-plan.md section 4
- Small commits, imperative subjects, one logical change each. Sequence: 1 Add custom api Dockerfile with pdo_pgsql and intl; 2 Wire compose services to serve api and web with schema bootstrap; 3 Add domain enums and RowResult; 4 Add streaming CSV reader with BOM and header mapping; 5 Add email and name normalisers with tests; 6 Add institution time conversion with DST tests; 7 Add row validator with reason codes; 8 Add file analyser for duplicates, stale and role conflicts; 9 Add schema migrations and create-schema command; 10 Add DB differ and classifier (create/update/unchanged/stale); 11 Add import dry-run CLI with json and text formats; 12 Add apply with advisory lock and conditional upsert; 13 Add idempotency and concurrency tests (CLI process tests); 14 Add HTTP API: previews, rows, apply, rejects.csv; 15 Add upload hardening: extension, MIME and content checks, size and row limits, server-side file names; 16 Add CSV-injection escaping for rejects.csv; 17 Scaffold Vite React app and API client; 18 Add upload and preview screens with filters; 19 Add apply, result and error states; 20 Add Playwright E2E tests (happy path, re-import, rejects, upload rejection); 21 Add 200k-row generator and memory test; 22 Write README, DECISIONS, AI_USAGE; 23 Add MCP server (stdio) with preview token and process tests.
- Bug found along the way = separate commit with the failing test first. Stage files by explicit path; check `git status` before each commit so nothing under `.local/` is ever included.

## Topic: GSD phase mapping
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/04-test-and-delivery-plan.md section 5; /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md section 9
- Suggested phases: 1 Foundation (M0), 2 Import core (M1-M3), 3 API+UI (M4-M5), 4 Hardening+docs (M6), 5 MCP (M7). Use `/gsd-discuss-phase` on phase 2 first (D-01..D-10 matter there). Milestones: M0 repo + Docker + schema -> M1 parsing/normalisation/validation -> M2 file analysis + DB diff (CLI dry run) -> M3 apply + idempotency + concurrency -> M4 HTTP API -> M5 Web UI -> M6 docs + perf + hardening -> M7 MCP.

## Topic: Deliverable skeletons
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/04-test-and-delivery-plan.md section 6
- README.md: overview, prerequisites, `docker compose up`, URLs/ports, running UI/CLI/tests (commands), configuration table (env vars), exit codes, project layout, link to DECISIONS.md.
- DECISIONS.md: kept short for the interviewer: one or two lines per decision (decision plus why). Entries added only when the owner approves; the full register stays in `03-decisions-and-questions.md`.
- AI_USAGE.md: where AI helped (scaffolding, fixtures, test cases, spec drafting) and one concrete place AI output was wrong or needed correction and how it was noticed. Keep a running note during implementation. Candidates: DST handling, `ON CONFLICT` duplicate-in-batch error, `fgetcsv` multi-line records, `php -S` single-process hiding the race. Also record how the hidden instructions in the starter files were handled (S-01).

## Topic: Open items before coding
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/04-test-and-delivery-plan.md section 7
- Starter-kit hidden instructions and author questions are resolved. "Confirm preference: hand-rolled router/CLI vs `symfony/console` (MCP is in scope)." (still listed as open in the source)

## Topic: Code conventions
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/CONVENTIONS.md
- Code style: PHP: PSR-12, strict types in every file, no global state. TypeScript: strict mode on, no `any` without a comment explaining why.
- Git: small commits with imperative subject lines; one logical change per commit.
- Testing: test behaviour, not implementation details; every bug fix comes with a test that failed before the fix.

## Topic: Problem statement, users and journeys (PRD background)
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md sections 1, 3, 4
- Problem: a student information system (SIS) exports enrolments (who is in which course, in what role, for what period) as CSV. Files are large (hundreds of thousands of rows), dirty, and from several exporting systems. Load into PostgreSQL safely: nobody surprised by what changed, bad data reported not swallowed, re-runs harmless, stale export never clobbers fresher data.
- Users: Registrar/data officer (Web UI); Operator/integrator (CLI, cron/script, stable exit codes, machine-readable output); System/agent (HTTP API, MCP with human-in-the-loop preview-token gate); Reviewer/evaluator.
- Flow: Upload -> Parse (stream) -> Normalise+Validate (per row) -> Analyse file (dups/conflicts/stale) -> Diff vs DB (create/update/unchanged/skip) -> PREVIEW (nothing written) -> human looks -> APPLY (single locked transaction, recomputed) -> Result + rejects.csv.

## Topic: Non-goals
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md section 2
- Auth/users/roles for the tool itself; visual polish of the UI; deleting enrolments absent from a file (D-01); syncing back to the SIS, scheduling, email notifications; multi-tenant / multi-institution support; Moodle-native plugin integration.

## Topic: Top risks and mitigations
- source: /home/noviaditya/Projects/moodle-coding-challenge/enrolment-sync/docs/00-blueprint.md section 8
- Memory blow-up at 200k rows -> streaming, no whole-file arrays, measured perf test, keys hashed to fixed size. DST edge cases -> explicit policy (D-05), unit tests on 2026-04-05 and 2026-09-27. Brief inconsistencies (e.g. "first occurrence wins" vs "never overwrite with older") -> follow the brief literally, record in DECISIONS.md. Live-change interview -> small single-purpose classes, one place per rule, tests that name the rule. Hidden instructions inside starter files -> removed and not implemented; recorded in DECISIONS.md (S-01). Added reason code `invalid_value` goes beyond the brief's list -> deliberate (D-06). PHP image lacks `pdo_pgsql`/`intl` -> custom Dockerfile for api service.
