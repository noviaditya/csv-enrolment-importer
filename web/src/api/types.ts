export type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export const ACTIONS: readonly Action[] = ['create', 'update', 'unchanged', 'skip', 'conflict'];

export type Reason =
  | 'ok'
  | 'invalid_email'
  | 'missing_field'
  | 'invalid_value'
  | 'bad_date'
  | 'ends_before_start'
  | 'role_conflict_in_file'
  | 'stale_source'
  | 'duplicate_in_file';

export type ChangeValue = string | number | boolean | null;

export interface Problem {
  reason: string;
  field: string;
  message: string;
}

export interface RowResult {
  line: number;
  action: Action;
  reason: string;
  problems: Problem[];
  email: string | null;
  course_code: string | null;
  role: string | null;
  changes: Record<string, { from: ChangeValue; to: ChangeValue }> | null;
}

export interface Summary {
  total: number;
  by_action: Partial<Record<Action, number>>;
  by_reason: Record<string, number>;
}

export interface PreviewMeta {
  id: string;
  file: { name: string; size: number; sha256: string };
  summary: Summary;
  expires_at: string;
}

export interface RowsPage {
  rows: RowResult[];
  page: number;
  per_page: number;
  total: number;
}

export interface ApplyResult {
  run_id: string;
  applied: { create: number; update: number; unchanged: number; skipped: number; conflict: number };
  drift: boolean;
  duration_ms: number;
}

export interface ProblemDetails {
  type: string;
  title: string;
  status: number;
  detail: string;
  code: string;
}

const KNOWN_REASONS: readonly Reason[] = [
  'ok',
  'invalid_email',
  'missing_field',
  'invalid_value',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
];

export function isKnownReason(value: string): value is Reason {
  return (KNOWN_REASONS as readonly string[]).includes(value);
}
