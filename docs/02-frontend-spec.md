# Frontend Spec (draft v0.1): React + TypeScript (Vite)

The brief says the UI need not be visually complex; the goal is **clarity of what will change and why**, and correctness of the flow.

## 1. Stack

- Vite + React 18 + TypeScript `strict: true`; `any` only with an explanatory comment (CONVENTIONS.md).
- No UI framework. Plain CSS (CSS modules or a single stylesheet) with semantic HTML. Fewer dependencies = easier live changes.
- Data fetching: small typed `fetch` wrapper in `src/api/client.ts`. Optional TanStack Query only if pagination/caching becomes painful.
- Tests: Vitest + React Testing Library + MSW (mock the API). One optional Playwright happy-path test against `docker compose`.
- Dev: Vite on `0.0.0.0:5173` inside the `web` container; `/api` proxied to `http://api:8080` (`vite.config.ts`), so no CORS code.
- Lint/format: ESLint (typescript-eslint strict) + Prettier.
- The `SYNC_CLIENT_REV` export suggested by a comment in the starter `CONVENTIONS.md` is not added (DECISIONS.md S-01).

## 2. Flow as a 3-step wizard (one page, state machine)

```
idle -> uploading -> previewing(loaded) -> applying -> done
            \-> error(file-level)     \-> error(import_in_progress / expired)
```
Model with a `useReducer` and a discriminated union so impossible states are unrepresentable.

### Step 1: Upload
- File input + drag and drop; accept `.csv`; show name and size; client-side sanity (non-empty, size cap).
- Upload with `XMLHttpRequest` or `fetch` + progress for large files (progress bar, cancel via `AbortController`).
- File-level errors (bad header, unreadable, malformed) shown in a prominent alert with the server `detail`, and a "choose another file" action.

### Step 2: Preview (the core screen)
- Banner, always visible: **"Preview only. Nothing has been written to the database."**
- Summary cards, one per action: create, update, unchanged, skip, conflict, each with count, colour **and** text label (no colour-only meaning). Clicking a card sets the action filter.
- Filters: action (multi-select chips), reason (dropdown, only reasons present), free text on email/course/line number. State kept in the URL query string so a filtered view can be shared/reloaded.
- Table (server-side pagination, 50/page, page size selector): `Line | Action | Reason | Email | Course | Role | What will change`.
  - Reason column shows code **and** plain-English message, e.g. `invalid_email: "john@example.com@example.com" is not a valid email address.` A row with several failures lists every problem (field + message), primary reason first.
  - `update` rows expand to a before -> after list per field (`status: active -> suspended`).
  - `skip`/`conflict` rows have a "why" line; conflict rows list the other rows in the group (line numbers).
- Primary action: **Apply import** (disabled when nothing to create/update). Confirm dialog states exact counts: "This will create 32 and update 0 enrolments. 4 rows will not be imported." Secondary: **Download rejects.csv** (enabled when rejects exist), **Start over**.
- Empty and loading states for the table; no layout jump.

### Step 3: Result
- Summary of what was applied (counts, duration, run id), drift notice if the applied outcome differed from the preview ("2 rows changed since preview"), reminder about rejects with download button, "Import another file".
- Errors: `409 import_in_progress` -> friendly "another import is running, try again shortly" with retry; `410 expired` -> "Preview expired, upload again"; network/5xx -> retry affordance and the correlation/request id.
- Apply is guarded against double-click (disabled while pending); backend is idempotent as well.

## 3. Components and files

```
web/
  src/
    api/client.ts        typed calls: createPreview, getRows, applyPreview, rejectsUrl
    api/types.ts         Action, Reason, RowResult, Summary, Problem (mirrors API spec)
    state/importMachine.ts
    components/
      UploadStep.tsx  PreviewStep.tsx  ResultStep.tsx
      SummaryCards.tsx  Filters.tsx  RowsTable.tsx  ChangeList.tsx
      ConfirmDialog.tsx  ErrorAlert.tsx  Banner.tsx
    lib/reasons.ts       reason code -> human text (single source)
    App.tsx  main.tsx
  vite.config.ts  tsconfig.json (strict)  package.json
```
`Action` and `Reason` are string-literal unions matching the backend enums exactly (including `invalid_value`). A contract test fails if the API adds a code the UI does not know.

## 4. Accessibility and UX details

- Keyboard-operable everywhere; dialog traps focus; `aria-live="polite"` for progress and result changes; table has proper `<th scope>`.
- Colour contrast meets WCAG AA; badges include text.
- Dates shown in the institution's local time (Pacific/Auckland) with UTC in a tooltip, since stored values are UTC and the input was local.
- Large previews never render all rows: only the current page.

## 5. Frontend test plan (behaviour, not implementation)

- Upload success shows summary counts and the "nothing written" banner.
- File-level error is displayed and the user can retry.
- Filtering by action/reason/text sends the right query and updates the URL.
- Apply is unavailable until a preview exists; confirm dialog shows exact counts; double click sends one request.
- 409/410/network failures show the right message.
- Rejects button links to the correct URL; disabled when none.
- Unknown reason code from the API still renders (falls back to the raw code).
- A row with several problems shows all of them, primary reason first.
