# Test Strategy, Fixtures, Delivery Plan (draft v0.1)

Note: per your standing instruction, tests are **never run without your explicit go-ahead**, including during implementation.
Note: **never stage or commit anything under `.local/`** (holds the confidential brief and private drafts).

## 1. Test pyramid

| Layer | Tooling | Focus |
|---|---|---|
| Unit (PHP) | PHPUnit | Email/name/date normalisers, RowValidator, FileAnalyser precedence, CSV reader quirks, upload checks (extension, MIME, content, file naming), CSV-injection escaping |
| CLI | PHPUnit process tests against the compose `db` | JSON shape exactness, exit codes, dry-run writes nothing, apply, idempotency, concurrency (two processes), stale protection |
| E2E | Playwright against the running `docker compose` stack | upload -> preview -> apply -> re-import -> rejects; upload rejection (wrong type, too large) |
| Perf | script + assertion | 200k rows under `memory_limit=128M` |

Test scope is deliberately limited to these four layers (DECISIONS.md D-24). There are no separate DB-integration, HTTP-handler or frontend component/MSW suites: the CLI process tests already exercise the real database, and Playwright exercises the HTTP API and the UI together.

Principle (CONVENTIONS.md): test behaviour; every bug fix gets a test that failed first.

## 2. Test scenarios by layer

Numbers are stable IDs (T1..T21). Scenarios 19-21 span two layers and are split into a (lower layer) and b (E2E).

### 2.1 Unit (PHPUnit, no database)

- **T6 Validation precedence**: an invalid row never counts as a duplicate/conflict partner.
- **T7 Role conflict**: all rows in the group are `conflict`, including after email case normalisation (`USER15@EXAMPLE.COM` vs `user15@example.com`).
- **T8 Duplicate vs stale in file**: first wins; older later row = `stale_source`; newer later row = `duplicate_in_file`.
- **T9 Timezones**: `2026-03-11T09:00` -> `2026-03-10T20:00Z` (NZDT +13); winter `2026-06-01T09:00` -> `2026-05-31T21:00Z` (+12); gap `2026-09-27T02:30` -> `bad_date`; overlap `2026-04-05T02:30` -> first occurrence; Feb 30 -> `bad_date`.
- **T11 Messy CSV (reader)**: BOM, CRLF, `;` delimiter, quoted commas/newlines, short rows (`missing_field`), long rows (extra cells ignored), blank lines, trailing whitespace, Windows-1252, missing header column (file-level error).
- **T13 Names**: `  mary   ann ` -> `Mary Ann`; `O'BRIEN` -> `O'Brien`; `McDonald` untouched.
- **T16 Invalid role/status**: `role=professor` and `status=archived` -> `skip/invalid_value`; primary reason order is missing_field, invalid_email, invalid_value, bad_date, ends_before_start.
- **T17 Notes ignored (validator)**: `notes` is never validated or carried into the normalised row.
- **T18 Several problems on one row**: the validator returns every problem, primary reason first.
- **T19a Upload checks**: `.exe`/`.php` renamed to `.csv`, binary content with a `.csv` name, wrong MIME, a file over 200,000 rows are all refused with a clear error; a client name such as `../../x.csv` never influences the stored path (docs/01 section 11).
- **T20a CSV injection**: cells starting with `=`, `+`, `-`, `@`, tab or CR are neutralised by the `rejects.csv` writer.

### 2.2 CLI (PHPUnit process tests against the compose `db`)

- **T1 Sample file dry run on empty DB**: 32 `create/ok`; row 5 `invalid_email`; row 10 `missing_field`; rows 15 and 16 `conflict/role_conflict_in_file`. CLI JSON equals the exact shape.
- **T2 Dry run writes nothing**: row counts of all tables identical before/after (and works read-only).
- **T3 Idempotency**: import twice, second run all `unchanged`, no `updated_at` change, no row-count change.
- **T4 Never overwrite with older**: stored newer than file -> `skip/stale_source`, DB untouched; equal timestamp + different data -> update. Person name is not overwritten by an older row (T13 part 2).
- **T5 Concurrency**: two `apply` processes at once -> one succeeds, one gets `import_in_progress` (exit 75); final state equals a single run. Plus a direct test of the conditional upsert `WHERE` (interleaved older write cannot win).
- **T12 Error handling**: missing file, unreadable file, directory path, bad args (exit 2), DB down (exit 4), unterminated quote or missing header (exit 3).
- **T14 Rejects.csv content**: contains exactly validation failures and conflicts, with original cells plus reason columns.
- **T17b Notes ignored (DB)**: a row differing only in `notes` is `unchanged`; `notes` is never persisted.
- **T21a SQL injection**: a name or email like `'; DROP TABLE people;--` is handled as data (stored or rejected), tables intact.

### 2.3 Perf

- **T10 Memory**: 200k generated messy rows complete with peak memory under 128M in preview and apply.

### 2.4 MCP (process test over stdio)

- **T15 Token rules**: apply without token refused; token for another file refused; token reuse refused.

### 2.5 E2E (Playwright, real API and database)

The UI scenarios are listed in `docs/02-frontend-spec.md` section 5. Backend-facing ones:

- **T19b Upload rejection**: non-CSV or oversized file shows 413/422 with a clear message and nothing is stored.
- **T20b CSV injection download**: a downloaded `rejects.csv` has formula-like cells neutralised.
- **T21b XSS**: `<script>alert(1)</script>` in a name or email renders as plain text and no script runs.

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
13. Add idempotency and concurrency tests (CLI process tests)
14. Add HTTP API: previews, rows, apply, rejects.csv
15. Add upload hardening: extension, MIME and content checks, size and row limits, server-side file names
16. Add CSV-injection escaping for rejects.csv
17. Scaffold Vite React app and API client
18. Add upload and preview screens with filters
19. Add apply, result and error states
20. Add Playwright E2E tests (happy path, re-import, rejects, upload rejection)
21. Add 200k-row generator and memory test
22. Write README, DECISIONS, AI_USAGE
23. Add MCP server (stdio) with preview token and process tests

Bug found along the way = separate commit with the failing test first. Stage files by explicit path; check `git status` before each commit so nothing under `.local/` is ever included.

## 5. Mapping to GSD

This draft can seed GSD: run `/gsd-ingest-docs` over `docs/`, or `/gsd-new-project`. Suggested phases: 1 Foundation (M0), 2 Import core (M1-M3), 3 API+UI (M4-M5), 4 Hardening+docs (M6), 5 MCP (M7). Use `/gsd-discuss-phase` on phase 2 first; that is where D-01..D-10 matter.

## 6. Deliverable skeletons

**README.md:** overview, prerequisites, `docker compose up`, URLs/ports, running UI/CLI/tests (commands), configuration table (env vars), exit codes, project layout, link to DECISIONS.md.

**DECISIONS.md:** kept short for the interviewer: one or two lines per decision (decision plus why). Entries are added only when the owner approves them; the full register stays in `03-decisions-and-questions.md`.

**AI_USAGE.md:** where AI helped (scaffolding, fixtures, test cases, spec drafting) and **one concrete place AI output was wrong or needed correction and how it was noticed**. Keep a running note during implementation (do not reconstruct at the end). Candidates to watch: DST handling, `ON CONFLICT` duplicate-in-batch error, `fgetcsv` multi-line records, `php -S` single-process hiding the race. Also record how the hidden instructions in the starter files were handled (DECISIONS.md S-01).

## 7. Open items before coding

- Starter-kit hidden instructions and the author questions are resolved (see `03-decisions-and-questions.md`).
- Confirm preference: hand-rolled router/CLI vs `symfony/console` (MCP is in scope).
