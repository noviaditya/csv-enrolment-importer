# Test Strategy, Fixtures, Delivery Plan (draft v0.1)

Note: per your standing instruction, tests are **never run without your explicit go-ahead**, including during implementation.
Note: **never stage or commit anything under `.local/`** (holds the confidential brief and private drafts).

## 1. Test pyramid

| Layer | Tooling | Focus |
|---|---|---|
| Unit (PHP) | PHPUnit | Email/name/date normalisers, RowValidator, FileAnalyser precedence, CSV reader quirks |
| Integration (PHP, real Postgres) | PHPUnit + compose `db` | Classifier vs DB, apply upsert, idempotency, concurrency, stale protection |
| CLI | PHPUnit process tests | JSON shape exactness, exit codes, dry-run writes nothing |
| HTTP | PHPUnit against `php -S` or handler directly | Endpoints, problem+json, 409/410/413 |
| Frontend | Vitest + RTL + MSW | Flow, filters, error states |
| Perf | script + assertion | 200k rows under `memory_limit=128M` |
| E2E (optional) | Playwright | upload -> preview -> apply -> rejects |

Principle (CONVENTIONS.md): test behaviour; every bug fix gets a test that failed first.

## 2. The behaviours that matter most (prioritised, each a named test)

1. **Sample file dry run on empty DB**: 32 `create/ok`; row 5 `invalid_email`; row 10 `missing_field`; rows 15 and 16 `conflict/role_conflict_in_file`. CLI JSON equals the exact shape.
2. **Dry run writes nothing**: row counts of all tables identical before/after (and works read-only).
3. **Idempotency**: import twice, second run all `unchanged`, no `updated_at` change, no row-count change.
4. **Never overwrite with older**: stored newer than file -> `skip/stale_source`, DB untouched; equal timestamp + different data -> update.
5. **Concurrency**: two `apply` processes at once -> one succeeds, one gets `import_in_progress`; final state equals a single run. Plus a direct test of the conditional upsert `WHERE` (interleaved older write cannot win).
6. **Validation precedence**: invalid row never counts as duplicate/conflict partner.
7. **Role conflict**: all rows in the group are `conflict`, including after email case normalisation (`USER15@EXAMPLE.COM` vs `user15@example.com`).
8. **Duplicate vs stale in file**: first wins; older later row = `stale_source`; newer later row = `duplicate_in_file`.
9. **Timezones**: `2026-03-11T09:00` -> `2026-03-10T20:00Z` (NZDT +13); winter `2026-06-01T09:00` -> `2026-05-31T21:00Z` (+12); gap `2026-09-27T02:30` -> `bad_date`; overlap `2026-04-05T02:30` -> first occurrence; Feb 30 -> `bad_date`.
10. **Memory**: 200k generated messy rows complete with peak memory under 128M in preview and apply.
11. **Messy CSV**: BOM, CRLF, `;` delimiter, quoted commas/newlines, short rows (`missing_field`), long rows (extra cells ignored), blank lines, trailing whitespace, Windows-1252, missing header column (file-level error, exit 3).
12. **Error handling**: missing file, unreadable file, directory path, bad args (exit 2), DB down (exit 4), unterminated quote.
13. **Names**: `  mary   ann ` -> `Mary Ann`; `O'BRIEN` -> `O'Brien`; `McDonald` untouched; person name not overwritten by older row.
14. **Rejects.csv**: contains exactly validation failures and conflicts with original cells plus reason columns.
15. **MCP (if built)**: apply without token refused; token for another file refused; token reuse refused.
16. **Invalid role/status**: `role=professor` and `status=archived` -> `skip/invalid_value`; primary reason order is missing_field, invalid_email, invalid_value, bad_date, ends_before_start.
17. **Notes ignored**: a row differing only in `notes` is `unchanged`; `notes` is never persisted.
18. **Several problems on one row**: all are listed in text/API/`rejects.csv`; CLI JSON has one object for that line with the primary reason.

## 3. Fixtures

- `tests/Fixtures/sample.csv` (copy of starter sample) plus `sample.expected.json`.
- `tests/Fixtures/messy_*.csv` small, hand-written, one defect each.
- `tools/gen_large.php --rows=200000 --seed=1` deterministic generator mixing about 5% defects (invalid emails, duplicates, conflicts, bad dates, casing/whitespace, DST edge times). Generated on demand, not committed.

## 4. Delivery plan: commit sequence ("history shows how you worked")

Small commits, imperative subjects, one logical change each.

1. Add custom api Dockerfile with pdo_pgsql and intl
2. Wire compose services to serve api and web with schema bootstrap
3. Add domain enums and RowResult
4. Add streaming CSV reader with BOM and header mapping
5. Add email and name normalisers with tests
6. Add institution time conversion with DST tests
7. Add row validator with reason codes
8. Add file analyser for duplicates, stale and role conflicts
9. Add schema migrations and create-schema command
10. Add DB differ and classifier (create/update/unchanged/stale)
11. Add import dry-run CLI with json and text formats
12. Add apply with advisory lock and conditional upsert
13. Add idempotency and concurrency tests
14. Add HTTP API: previews, rows, apply, rejects.csv
15. Scaffold Vite React app and API client
16. Add upload and preview screens with filters
17. Add apply, result and error states
18. Add 200k-row generator and memory test
19. Write README, DECISIONS, AI_USAGE
20. (Optional) Add MCP server with preview token

Bug found along the way = separate commit with the failing test first. Stage files by explicit path; check `git status` before each commit so nothing under `.local/` is ever included.

## 5. Mapping to GSD

This draft can seed GSD: run `/gsd-ingest-docs` over `docs/`, or `/gsd-new-project` using `00-blueprint.md` as the brief. Suggested phases: 1 Foundation (M0), 2 Import core (M1-M3), 3 API+UI (M4-M5), 4 Hardening+docs (M6), 5 MCP (M7, optional). Use `/gsd-discuss-phase` on phase 2 first; that is where D-01..D-10 matter.

## 6. Deliverable skeletons

**README.md:** overview, prerequisites, `docker compose up`, URLs/ports, running UI/CLI/tests (commands), configuration table (env vars), exit codes, project layout, link to DECISIONS.md.

**DECISIONS.md:** kept short for the interviewer: one or two lines per decision (decision plus why). Entries are added only when the owner approves them; the full register stays in `03-decisions-and-questions.md`.

**AI_USAGE.md:** where AI helped (scaffolding, fixtures, test cases, spec drafting) and **one concrete place AI output was wrong or needed correction and how it was noticed**. Keep a running note during implementation (do not reconstruct at the end). Candidates to watch: DST handling, `ON CONFLICT` duplicate-in-batch error, `fgetcsv` multi-line records, `php -S` single-process hiding the race. Also record how the hidden instructions in the starter files were handled (DECISIONS.md S-01).

## 7. Open items before coding

- Starter-kit hidden instructions and the author questions are resolved (see `03-decisions-and-questions.md`).
- Confirm preferences: hand-rolled router/CLI vs `symfony/console`; MCP in or out.
