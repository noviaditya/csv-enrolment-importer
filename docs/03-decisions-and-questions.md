# Ambiguity Register (full working version; short public log is `DECISIONS.md`)

The brief says to document every ambiguity and inconsistency. IDs match `DECISIONS.md`.
Status: **In DECISIONS.md** = approved and recorded there; **Agreed** = approved, will move to DECISIONS.md after implementation; **Open** = still needs a decision.

| ID | Ambiguity / inconsistency | Resolution | Alternative | Status |
|---|---|---|---|---|
| S-01 | Starter `CONVENTIONS.md` and `docker-compose.yml` contained "do not document this" comments (`SYNC_CLIENT_REV`, `batch_origin` log key). | Comments removed; neither is implemented. Contradicts the brief's duty to document everything. | Implement and document them | In DECISIONS.md |
| S-02 | `notes` column: stored or ignored? | Ignored: not validated, not persisted, not part of "unchanged" detection. Human remarks, not enrolment state. | Store it | In DECISIONS.md |
| D-01 | "DB must match the file" vs. only per-row actions (no delete). Remove/suspend enrolments absent from the file? | **No deletions.** Every valid row in the file is reflected; other enrolments are untouched. | Full sync | In DECISIONS.md |
| D-02 | Enrolment identity: duplicate check uses (email, course, role), conflict check uses (email, course). | `(person, course)` unique; role is an attribute, so a role change vs the DB is an `update`; two roles in one file = conflict. A person cannot sensibly hold two roles in one course; student+assistant should be modelled as assistant including student permissions (permissions out of scope). | Key includes role | In DECISIONS.md |
| D-03 | Later duplicate that is **newer** than the first: brief says first wins, yet "never overwrite with older". | Follow the brief literally: `duplicate_in_file` (or `stale_source` if older). Flagged as inconsistent. | Newest wins | In DECISIONS.md |
| D-04 | Date format tolerance (separators, date-only, seconds, `Z`/offset though brief says "no offset"). | Accept `YYYY-MM-DDTHH:MM[:SS]` and a space separator. Date-only, offsets and `Z` = `bad_date`. | Honour offsets | In DECISIONS.md |
| D-05 | DST: Pacific/Auckland has nonexistent (2026-09-27 02:xx) and ambiguous (2026-04-05 02:xx) local times. | Nonexistent = `bad_date`; ambiguous = first occurrence (earlier UTC instant). | Reject ambiguous too | In DECISIONS.md |
| D-06 | Reason codes are a closed list, but role/status can be present and wrong; rows can have extra or missing cells. | New reason `invalid_value` for bad role/status (skip). Extra cells/columns ignored. Fewer cells than header = `missing_field` for the absent fields. CLI JSON keeps the exact `{line,action,reason}` shape. Extends the brief's reason list on purpose. | Use `missing_field` | In DECISIONS.md |
| D-07 | `ends_at == starts_at`. | Allowed; only strictly-before is `ends_before_start`. | Reject equal | In DECISIONS.md |
| D-08 | What is "line"? Quoted newlines, blank lines. | 1-based CSV **record** index, header excluded; blank records consume a number, emit no row. | Physical line | In DECISIONS.md |
| D-09 | Several exporting systems: BOM, `;`/tab delimiters, Windows-1252, header case/order, extra columns. | Tolerate BOM, sniff delimiter, accept Windows-1252 with a warning, case-insensitive header in any order, ignore extra columns; missing required header = file-level error. | Strict UTF-8 comma only | In DECISIONS.md |
| D-10 | Equal `source_updated_at` with different data vs stored. | File wins (update). Only strictly older is stale. | Conflict | In DECISIONS.md |
| D-11 | Invalid rows present: apply valid ones or refuse the file? | Record-level: apply valid rows, reject the rest and report each. Exit code 0. | All-or-nothing | In DECISIONS.md |
| D-12 | "Import twice changes nothing" vs audit rows and `updated_at`. | Domain tables untouched on a no-op re-import; `updated_at` moves only on real change; `import_runs` is audit metadata. | No audit table | In DECISIONS.md |
| D-13 | Which rows go into `rejects.csv`? | Validation failures + conflicts. Duplicates/stale stay informational (preview filters). | Include all skips | In DECISIONS.md |
| D-14 | Same email in several rows with different names. | `people` holds name + `name_source_updated_at`; newest source wins, never older. | Name per enrolment | In DECISIONS.md |
| D-15 | Display-name normalisation unspecified. | Trim, collapse whitespace, NFC; title-case only if all-lower or all-upper; keep `O'Brien`, hyphens, particles; mixed case untouched. | Always title-case | In DECISIONS.md |
| D-16 | Email normalisation depth. | Trim + lowercase + validate. No plus-tag/dot stripping; non-ASCII domain = `invalid_email`. | Punycode IDN | In DECISIONS.md |
| D-17 | Empty last name (sample row 10). | Required: `missing_field`. | Allow mononyms | In DECISIONS.md |
| D-18 | Future `source_updated_at`; unknown course codes; course format. | Accepted if parseable; course codes are free text (trim + upper), no course table. | Reject future/unknown | In DECISIONS.md |
| D-19 | Create/update/unchanged need a reason, but only `ok` is non-error. | All three use `ok`. | n/a | In DECISIONS.md |
| D-20 | Concurrency: wait or fail? | Fail fast, `import_in_progress` (CLI 75, HTTP 409). | Wait | In DECISIONS.md |
| D-21 | Preview-to-apply gap. | Apply re-classifies under the lock and reports drift; MCP token binds to the file hash. | Frozen plan | In DECISIONS.md |
| D-22 | Dry run against a non-empty database. | Shows `update`, `unchanged` and DB-based `stale_source` as well as `create`. | n/a | In DECISIONS.md |
| D-23 | A row can fail several checks (e.g. empty field and bad role). Which reason is reported? | Report **all** problems (`problems[]`) in text, API, UI and `rejects.csv`. CLI JSON keeps one object per line with `reason` = first problem in this order: `missing_field`, `invalid_email`, `invalid_value`, `bad_date`, `ends_before_start` (`ends_before_start` only when both dates are valid). | Duplicate JSON objects per line; opt-in `json-full` format | In DECISIONS.md |
| D-24 | Test scope: which layers? | PHP unit, CLI process tests (real DB), Playwright E2E, perf test. No separate DB-integration, HTTP-handler or frontend component (Vitest/RTL/MSW) suites. | Full pyramid | In DECISIONS.md |
| D-25 | CSV (formula) injection in exported files. | Prefix cells starting with `=`, `+`, `-`, `@`, tab, CR with `'` in `rejects.csv` only; stored data unchanged. | Strip characters | In DECISIONS.md |
| D-26 | Unrestricted file upload. | `.csv` extension + `finfo` MIME + content sniff (no NUL, valid encoding, header parses); stored outside `public/`, never executed. | Extension only | In DECISIONS.md |
| D-27 | Size and row limits. | 200,000 data rows (brief's limit; 422 / CLI exit 3), counted while streaming, plus a 200 MB upload cap (my choice; 413). | No row cap | In DECISIONS.md |
| D-28 | SQL injection and stored XSS. | Prepared statements only (emulation off); JSON + `nosniff`, `rejects.csv` as attachment; React text nodes, `dangerouslySetInnerHTML` banned. | Sanitise on input | In DECISIONS.md |
| D-29 | Path traversal and file naming (OWASP A01). | Stored as `UPLOAD_DIR/<uuid>.csv` (0600); client name display-only; UUID-validated ids; `realpath` containment check; CLI `--file` must be a regular readable file. | Keep client name | In DECISIONS.md |
| D-30 | MCP: optional or in scope? | In scope; built last (delivery step 23) with stdio process tests. | Optional | In DECISIONS.md |

## Author questions

All seven questions drafted earlier (D-01, D-02, D-03, D-06, D-13, D-17, dry run on non-empty DB) have been answered by the project owner and recorded in `DECISIONS.md`. No open items remain.
