# Frontend Spec (v0.2): React + TypeScript (Vite)

The UI is intentionally minimal and functional, prioritizing clarity of what will change, transparency into row-level issues, and ease of live modification.

## 1. Stack and Tooling

- **Core:** Vite + React 18 + TypeScript (`strict: true`; `any` permitted only with an explanatory comment).
- **Styling:** Plain CSS in a single stylesheet (`src/index.css`) with semantic HTML. No UI component libraries.
- **Data Fetching:** Lightweight typed `fetch` wrapper with `AbortController` in `src/api/client.ts` (no `XMLHttpRequest` progress bars or external query libraries).
- **State Management:** Single `useReducer` state machine in `src/state/importMachine.ts` holding both wizard steps and filter state in memory (no URL query-string synchronization).
- **Dev & Proxy:** Vite running on `0.0.0.0:5173` inside the `web` container, proxying `/api` to `http://api:8080` via `vite.config.ts` (no CORS handling required).
- **Testing & Linting:** Playwright for end-to-end tests against the running `docker compose` stack (no component-level test suite, `DECISIONS.md` D-24); ESLint (`typescript-eslint` strict) + Prettier.
- **Exclusions:** Do not include the `SYNC_CLIENT_REV` export mentioned in the starter `CONVENTIONS.md` comment (`DECISIONS.md` S-01).

## 2. Three-Step Wizard Flow

```text
idle -> uploading -> previewing -> applying -> done
           \-> error (file-level: 413 / 422)
                         \-> error (expired: 410)
```

- Modeled via `useReducer` and a discriminated union so impossible UI states are unrepresentable.
- If `apply` fails with HTTP `409` (`import_in_progress`), the state machine remains in `previewing` with an inline alert and a **Retry Apply** action so the loaded preview context is preserved.
- If either `getRows` (pagination/filtering) or `apply` returns HTTP `410` (`expired`), transition to `error (expired)` and prompt the user to re-upload the CSV.

### Step 1: Upload
- Standard `<input type="file" accept=".csv">` element showing selected file name and size, with basic client-side non-empty validation.
- Submitting calls `POST /api/previews` via `fetch` + `AbortController`, showing an *"Uploading & analyzing CSV..."* loading indicator and a **Cancel** button.
- File-level errors (`422` invalid CSV/headers or `413` payload too large) display the server `ProblemDetails.detail` message alongside a **Choose another file** action.

### Step 2: Preview (Core Screen)
- **Persistent Banner:** Always visible at the top: *"Preview only. Nothing has been written to the database."*
- **Summary Cards:** Five cards (`create`, `update`, `unchanged`, `skip`, `conflict`) showing text label and count. Clicking a card toggles the `action` filter.
- **Filter Controls (in `useReducer` state):**
  - `action` dropdown (`All`, `create`, `update`, `unchanged`, `skip`, `conflict`)
  - `reason` dropdown (`All`, plus reason codes present in the preview)
  - Free-text search input `q` (debounced 300 ms) matching email, course code, or line number
  - Changing any filter resets `page` to `1`.
- **Paginated Rows Table (`GET /api/previews/{id}/rows`, 50 rows/page):**
  - Columns: `Line` | `Action` | `Reason` | `Email` | `Course` | `Role` | `Details / Changes`
  - `update` rows list `field: from -> to` diffs from `changes` (excluding `notes`, per `S-02`).
  - `skip` and `conflict` rows list every entry in `problems[]` (`field: message`), ordered with the primary `reason` first (`D-23`).
- **Actions:**
  - **Apply Import:** Disabled when `create + update === 0`. Opens a native HTML `<dialog>` (`showModal()`) stating exact counts: *"This will create X and update Y enrolments. Z rows will be skipped or conflicted."*
  - **Download rejects.csv:** Direct link to `GET /api/previews/{id}/rejects.csv`, enabled only when validation failures or `conflict` rows exist (per `D-13`, excluding informational `duplicate_in_file` and `stale_source` rows).
  - **Start Over:** Resets state back to `idle`.

### Step 3: Result
- Displays applied counts (`create`, `update`, `unchanged`, `skipped`, `conflict`), execution duration (`duration_ms`), and `run_id`.
- If `drift === true`, displays a notice explaining that database state changed between preview and apply.
- Provides **Download rejects.csv** (when applicable) and **Import Another File**.

## 3. Directory Structure

```text
web/
  src/
    api/
      client.ts          # Typed fetch wrapper: createPreview, getRows, applyPreview, rejectsUrl
      types.ts           # Action, Reason (including invalid_value), RowResult, Problem, Summary
    state/
      importMachine.ts   # useReducer wizard + filter state machine
    components/
      UploadStep.tsx
      PreviewStep.tsx    # Summary cards, filter bar, paginated table, native <dialog> confirmation
      ResultStep.tsx
    App.tsx
    main.tsx
    index.css
  vite.config.ts
  tsconfig.json
  package.json
```

`Action` and `Reason` are string-literal unions matching the backend enums exactly (`ok`, `invalid_email`, `missing_field`, `invalid_value`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, `duplicate_in_file`).

## 4. Accessibility, Formatting, and Resilience

- **Native Semantics:** Semantic `<table>` with `<th scope>`, native `<dialog>` for modal focus trapping and `Escape` handling, and `aria-live="polite"` for status updates.
- **Timezone Formatting:** Convert UTC timestamps from the API to `Pacific/Auckland` using native `Intl.DateTimeFormat('en-NZ', { timeZone: 'Pacific/Auckland', ... })`, displaying the raw ISO UTC timestamp in the `title` attribute.
- **Unknown Reason Fallback:** If the API returns an unrecognized `reason` code, render the raw code string directly without throwing.
- **Double-Click Guard:** Disable the confirmation button immediately upon transitioning to `applying`; backed by server-side idempotency on `POST /api/previews/{id}/apply`.

## 5. Test Plan (Playwright E2E only, real API and database)

- Happy path: upload `sample/enrolments_sample.csv`, see the *"nothing written"* banner and the summary (32 create, 2 skip, 2 conflict), apply, see the result counts.
- Re-upload and apply the same file: all rows are `unchanged` and nothing is created.
- Download `rejects.csv` and check it lists the invalid-email, missing-field and conflict rows.
- Filters (action, reason, search) narrow the table and reset to page 1; a row with several problems shows all of them, primary reason first.
- **Apply Import** is disabled when `create + update === 0`; a rapid double-click on confirm applies once.
- File-level errors: a non-CSV or oversized file shows the server error detail and allows choosing another file.
- Upload security: a text cell such as `<script>alert(1)</script>` appears as plain text and no script runs.
