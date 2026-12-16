-- 001_init: domain tables people, enrolments, import_runs.
-- Preview tables (import_previews, preview_rows) are added by migration 002 in a later phase.
-- No updated_at trigger: the importer sets updated_at only on a real data change.

CREATE TABLE IF NOT EXISTS people (
    id bigserial PRIMARY KEY,
    email text NOT NULL,
    first_name text NOT NULL,
    last_name text NOT NULL,
    name_source_updated_at timestamptz NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT people_email_uq UNIQUE (email),
    CONSTRAINT people_email_lower_chk CHECK (email = lower(email))
);

CREATE TABLE IF NOT EXISTS enrolments (
    id bigserial PRIMARY KEY,
    person_id bigint NOT NULL REFERENCES people (id),
    course_code text NOT NULL,
    role text NOT NULL,
    status text NOT NULL,
    starts_at timestamptz NOT NULL,
    ends_at timestamptz NOT NULL,
    source_updated_at timestamptz NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT enrolments_person_course_uq UNIQUE (person_id, course_code),
    CONSTRAINT enrolments_role_chk CHECK (role IN ('student', 'teacher', 'assistant')),
    CONSTRAINT enrolments_status_chk CHECK (status IN ('active', 'suspended')),
    CONSTRAINT enrolments_period_chk CHECK (ends_at >= starts_at)
);

CREATE TABLE IF NOT EXISTS import_runs (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    channel text NOT NULL,
    file_name text,
    file_sha256 text,
    started_at timestamptz NOT NULL DEFAULT now(),
    finished_at timestamptz,
    status text NOT NULL,
    counts jsonb,
    error text
);
