-- 002_previews: preview sessions (import_previews) and their classified rows
-- (preview_rows). These are not domain data: they hold a preview's classification
-- so the API can page/filter it and answer rejects. apply_result and purged_at
-- support idempotent apply and opportunistic cleanup (API-03, API-07).

CREATE TABLE IF NOT EXISTS import_previews (
    id uuid PRIMARY KEY,
    file_path text NOT NULL,
    file_sha256 text NOT NULL,
    file_name text NOT NULL,
    file_size bigint NOT NULL,
    summary jsonb NOT NULL DEFAULT '{}',
    created_at timestamptz NOT NULL DEFAULT now(),
    expires_at timestamptz NOT NULL,
    applied_run_id uuid NULL REFERENCES import_runs (id),
    apply_result jsonb NULL,
    purged_at timestamptz NULL
);

CREATE INDEX IF NOT EXISTS import_previews_expires_at_idx ON import_previews (expires_at);

CREATE TABLE IF NOT EXISTS preview_rows (
    preview_id uuid NOT NULL REFERENCES import_previews (id) ON DELETE CASCADE,
    line int NOT NULL,
    action text NOT NULL,
    reason text NOT NULL,
    problems jsonb NOT NULL DEFAULT '[]',
    email text,
    course_code text,
    role text,
    changes jsonb,
    PRIMARY KEY (preview_id, line)
);

CREATE INDEX IF NOT EXISTS preview_rows_filter_idx ON preview_rows (preview_id, action, reason);
