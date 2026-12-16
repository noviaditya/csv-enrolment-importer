import type { ChangeValue, Problem, RowResult } from '../api/types';
import { Timestamp } from './Timestamp';

interface Props {
  rows: RowResult[];
}

const TIMESTAMP_FIELDS = new Set(['starts_at', 'ends_at', 'source_updated_at']);

function displayValue(field: string, value: ChangeValue) {
  if (value === null) return '';
  if (typeof value === 'string' && TIMESTAMP_FIELDS.has(field)) {
    return <Timestamp iso={value} />;
  }
  return String(value);
}

function orderedProblems(row: RowResult): Problem[] {
  const primary = row.problems.filter((problem) => problem.reason === row.reason);
  const rest = row.problems.filter((problem) => problem.reason !== row.reason);
  return [...primary, ...rest];
}

function ChangesCell({ row }: { row: RowResult }) {
  if (row.action === 'update') {
    const changes = row.changes ?? {};
    const entries = Object.entries(changes).filter(([field]) => field !== 'notes');
    return (
      <ul>
        {entries.map(([field, change]) => (
          <li key={field}>
            {field}: {displayValue(field, change.from)} &rarr; {displayValue(field, change.to)}
          </li>
        ))}
      </ul>
    );
  }
  if (row.action === 'skip' || row.action === 'conflict') {
    return (
      <ul>
        {orderedProblems(row).map((problem, index) => (
          <li key={`${problem.reason}-${problem.field}-${index}`}>
            {problem.field}: {problem.message}
          </li>
        ))}
      </ul>
    );
  }
  return null;
}

export function RowsTable({ rows }: Props) {
  if (rows.length === 0) {
    return <p>No rows match the current filters.</p>;
  }
  return (
    <table>
      <caption>Preview rows</caption>
      <thead>
        <tr>
          <th scope="col">Line</th>
          <th scope="col">Action</th>
          <th scope="col">Reason</th>
          <th scope="col">Email</th>
          <th scope="col">Course</th>
          <th scope="col">Role</th>
          <th scope="col">Details / Changes</th>
        </tr>
      </thead>
      <tbody>
        {rows.map((row) => (
          <tr key={row.line}>
            <td>{row.line}</td>
            <td>
              <span className={`action action-${row.action}`}>{row.action}</span>
            </td>
            <td>{row.reason}</td>
            <td>{row.email ?? ''}</td>
            <td>{row.course_code ?? ''}</td>
            <td>{row.role ?? ''}</td>
            <td>
              <ChangesCell row={row} />
            </td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}
