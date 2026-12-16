# DECISIONS

My decision log: ambiguities in the brief and starter kit, what I chose, and why.

## Starter kit

- **S-01 Hidden "do not document this" comments.** `CONVENTIONS.md` asked for `SYNC_CLIENT_REV = '6279b67c'` in the frontend client; `docker-compose.yml` asked for a `batch_origin` log key. I was unsure about them, so I removed both comments and did not implement either. *Why:* the brief requires documenting every ambiguity, so "do not document" contradicts it.
- **S-02 `notes` column is ignored** (not validated or persisted). *Why:* it holds human remarks, not enrolment state, and it keeps "unchanged" detection simple.

## Reading and validation

- **D-04 Date format tolerance.** Accept `YYYY-MM-DDTHH:MM[:SS]` and a space separator; date-only, offsets and `Z` are `bad_date`.
- **D-05 DST handling.** A nonexistent local time is `bad_date`; an ambiguous one resolves to the first occurrence (earlier UTC instant).
- **D-07 `ends_at == starts_at` is allowed.** Only strictly-before is `ends_before_start`.
- **D-08 "Line" is the CSV record index.** 1-based, header excluded; blank records consume a number and emit no row.
- **D-09 Tolerant reading.** Tolerate a BOM, sniff the delimiter, accept Windows-1252 with a warning, match the header case-insensitively in any order, and ignore extra columns; a missing required header is a file-level error.
- **D-18 Free-text course codes and future dates.** Course codes are free text (trim + uppercase, no course table); future `source_updated_at` is accepted if parseable.

## Normalisation and problem reporting

- **D-14 Person name staleness.** `people` holds the name and `name_source_updated_at`; the newest source wins and an older row never overwrites it.
- **D-15 Display-name normalisation.** Trim, collapse whitespace, NFC; title-case only when all-lower or all-upper; keep `O'Brien`, hyphens and particles; mixed case is untouched.
- **D-16 Email normalisation depth.** Trim, lowercase and validate; no plus-tag or dot stripping, and a non-ASCII domain is `invalid_email`.
- **D-23 Every problem is reported.** All checks are collected in `problems[]` (text, API, UI, `rejects.csv`); CLI JSON keeps one object per line with `reason` as the first problem in order `missing_field`, `invalid_email`, `invalid_value`, `bad_date`, `ends_before_start` (`ends_before_start` only when both dates are valid).

## Apply, idempotency and concurrency

- **D-10 Equal timestamp, file wins.** An equal `source_updated_at` with different data is an `update`; only strictly older is stale.
- **D-11 Record-level apply.** Apply the valid rows and reject the rest, reporting each; exit code 0.
- **D-12 Re-import is a no-op.** Domain tables are untouched on a re-import with no changes, `updated_at` moves only on a real change, and `import_runs` is audit metadata.
- **D-19 `ok` reason for create/update/unchanged.** All three use `ok`, the only non-error reason code.
- **D-20 Fail fast on concurrency.** A concurrent import fails immediately with `import_in_progress` (CLI 75, HTTP 409).
- **D-21 Preview-to-apply gap.** Apply re-classifies under the lock and reports drift; the MCP token binds to the file hash.

## Import rules

- **D-01 Enrolments absent from the file are left untouched.** "DB must match the file" means every valid row in the file is reflected after a successful import. *Why:* a partial export must not destroy data, and there is no delete action.
- **D-02 One enrolment per person and course.** Role is an attribute, so a role change vs the DB is an `update`; two roles in one file are a `conflict`. *Why:* one person cannot sensibly hold two roles in a course. If someone must act as student and assistant, the higher role should include the lower one's permissions (permissions are out of scope).
- **D-03 Later duplicates lose, even if newer.** Later row is `duplicate_in_file`, or `stale_source` if older. *Why:* the brief says the first occurrence wins; I flag it as inconsistent with "never overwrite with older".
- **D-06 New reason `invalid_value`** for a bad role or status (row skipped). Extra cells and columns are ignored; fewer cells than the header gives `missing_field`. *Why:* `missing_field` misdescribes a present-but-wrong value. *Trade-off:* this extends the brief's reason list.
- **D-13 `rejects.csv`** holds validation failures and conflicts only. Duplicates and stale rows stay visible in the preview filters. *Why:* those are the rows that need fixing.
- **D-17 Last name is required.** An empty one is `missing_field` (sample row 10). *Why:* it is required display data; this rejects single-name people and can be relaxed.
- **D-22 Dry run on a non-empty DB** shows `update`, `unchanged` and DB-based `stale_source` too. On an empty DB every valid row is `create`. *Why:* the preview must show what would really change.

## Testing

- **D-24 Four test layers only:** PHP unit, CLI process tests, Playwright E2E and a 200k-row perf test. *Why:* CLI tests already hit the real database and E2E covers the API and UI together, so separate integration, HTTP and component suites would duplicate coverage.

## Security (CSV upload)

- **D-25 CSV injection:** cells starting with `=`, `+`, `-`, `@`, tab or CR are prefixed with `'` in `rejects.csv`. *Why:* spreadsheets would otherwise run them as formulas.
- **D-26 Upload type check:** `.csv` extension, server-side MIME (`finfo`) and real content (no binary, header parses) must all pass. *Why:* the file name and client `Content-Type` can be faked.
- **D-27 Limits:** at most 200,000 data rows (the brief's limit) and a 200 MB file size cap (my choice), refused with a clear 413/422. *Why:* bounds memory and time for an untrusted upload.
- **D-28 SQL injection and stored XSS:** prepared statements only; JSON/`nosniff` responses, React text rendering and no `dangerouslySetInnerHTML`. *Why:* CSV cells are untrusted and are stored and displayed.
- **D-29 Path traversal:** uploads are saved as `UPLOAD_DIR/<uuid>.csv`; the client file name is display-only and ids are validated. *Why:* OWASP A01, a client-supplied name must never decide a path.

## MCP

- **D-30 MCP is in scope.** Built last, over stdio, with token-gated apply and stdio process tests.
