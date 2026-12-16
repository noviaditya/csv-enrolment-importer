import type { Summary } from './api/types';

/** create + update: the rows an apply would write. */
export function applicableCount(summary: Summary): number {
  return (summary.by_action.create ?? 0) + (summary.by_action.update ?? 0);
}

/** skip + conflict: the rows that will not be applied. */
export function skippedOrConflicted(summary: Summary): number {
  return (summary.by_action.skip ?? 0) + (summary.by_action.conflict ?? 0);
}

// D-13: only validation failures and conflicts are rejects; the in-file
// duplicate and stale-source reasons are informational and deliberately excluded.
const REJECT_REASONS = [
  'missing_field',
  'invalid_email',
  'invalid_value',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
] as const;

export function rejectCount(summary: Summary): number {
  return REJECT_REASONS.reduce((total, reason) => total + (summary.by_reason[reason] ?? 0), 0);
}
