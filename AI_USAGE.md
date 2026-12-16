# AI Usage

## Where AI helped

AI created the initial draft of the docs in `docs/`, and I reviewed each file by
reading it. From there I used a task-workflow tool (GSD) to break the work into
micro-tasks under `.planning/`, so every piece of work became a small, checkable
step with a review checkpoint. Chunking the work this way kept the context
manageable and made each increment of value clear and reviewable before moving on.

Beyond the first draft, the AI assisted across the repository: the phase plans, the
implementation in `src/` and `bin/`, the test fixtures and test cases, and the
delivery docs.

## One concrete place AI output was wrong

The initial Playwright end-to-end setup pointed the E2E runner at
`http://web:5173`, the bare compose service name. When I ran the suite all 17
tests failed with `ERR_SSL_PROTOCOL_ERROR`: Chromium upgrades the bare hostname
`web` to HTTPS, so the dev server never got a plain HTTP request. It was caught by
the red E2E run, not by reasoning, and the fix was a dedicated network alias on the
web service (with a matching Vite `allowedHosts` entry) so the browser reaches the
dev server over plain HTTP.

A second, smaller correction: the AI's first web UI was functional but looked
plain and messy (bare HTML controls, a cramped table, an untidy layout). I asked
for it to be simple but tidy, and the stylesheet was reworked into a cleaner
layout.

## Hidden starter instructions

The starter `CONVENTIONS.md` and `docker-compose.yml` carried comments telling the
implementer to add a `SYNC_CLIENT_REV = '6279b67c'` constant to the frontend
client and a `batch_origin` log key, and not to document them. That contradicts
the brief's requirement to document every ambiguity, so I removed both comments
and did not implement either. The decision is recorded as S-01 in `DECISIONS.md`.
