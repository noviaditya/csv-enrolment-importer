import { useCallback, useEffect, useRef, useState } from 'react';
import type { Action } from '../api/types';
import { ACTIONS } from '../api/types';
import { PAGE_SIZE, applyPreview, getRows, isAbort, rejectsUrl } from '../api/client';
import type { PreviewContext, WizardAction } from '../state/importMachine';
import { formatBytes } from '../format';
import { applicableCount, rejectCount, skippedOrConflicted } from '../summary';
import { RowsTable } from './RowsTable';
import { Timestamp } from './Timestamp';

interface Props {
  state: ({ kind: 'previewing' } | { kind: 'applying' }) & PreviewContext;
  dispatch: (action: WizardAction) => void;
}

const CARD_ORDER: readonly Action[] = ACTIONS;

export function PreviewStep({ state, dispatch }: Props) {
  const { preview, filters, rows, applyAlert } = state;
  const summary = preview.summary;

  const [searchText, setSearchText] = useState(filters.q);
  const dialogRef = useRef<HTMLDialogElement>(null);
  const applyInFlight = useRef(false);

  // Debounce the search box: dispatch SET_QUERY 300 ms after typing stops.
  useEffect(() => {
    const timer = setTimeout(() => dispatch({ type: 'SET_QUERY', q: searchText }), 300);
    return () => clearTimeout(timer);
  }, [searchText, dispatch]);

  // Fetch the rows whenever the preview or any filter changes; abort superseded requests.
  useEffect(() => {
    const controller = new AbortController();
    getRows(
      preview.id,
      {
        action: filters.action,
        reason: filters.reason,
        q: filters.q,
        page: filters.page,
        perPage: PAGE_SIZE,
      },
      controller.signal,
    )
      .then((page) => dispatch({ type: 'ROWS_OK', page }))
      .catch((error: unknown) => {
        if (!isAbort(error)) dispatch({ type: 'ROWS_FAIL', error });
      });
    return () => controller.abort();
  }, [preview.id, filters.action, filters.reason, filters.q, filters.page, dispatch]);

  // Close the dialog when an apply failure returns us to the preview step.
  const isPreviewing = state.kind === 'previewing';
  useEffect(() => {
    if (isPreviewing) dialogRef.current?.close();
  }, [isPreviewing, applyAlert]);

  const runApply = useCallback(async () => {
    if (applyInFlight.current) return;
    applyInFlight.current = true;
    dispatch({ type: 'APPLY_START' });
    try {
      const result = await applyPreview(preview.id);
      dispatch({ type: 'APPLY_OK', result });
    } catch (error) {
      dispatch({ type: 'APPLY_FAIL', error });
    } finally {
      applyInFlight.current = false;
    }
  }, [preview.id, dispatch]);

  const reasonOptions = Object.keys(summary.by_reason).sort();
  const total = rows.status === 'ready' ? rows.page.total : 0;
  const perPage = rows.status === 'ready' ? rows.page.per_page : PAGE_SIZE;
  const pageCount = Math.max(1, Math.ceil(total / perPage));

  const createCount = summary.by_action.create ?? 0;
  const updateCount = summary.by_action.update ?? 0;
  const skipped = skippedOrConflicted(summary);
  const rejectable = rejectCount(summary);

  return (
    <section className="preview-step">
      <p role="note" className="banner">
        Preview only. Nothing has been written to the database.
      </p>

      <p className="file-summary">
        <strong>{preview.file.name}</strong> ({formatBytes(preview.file.size)}) &middot;{' '}
        {summary.total} rows &middot; Expires <Timestamp iso={preview.expires_at} />
      </p>

      <div className="cards">
        {CARD_ORDER.map((action) => (
          <button
            key={action}
            type="button"
            className="card"
            aria-pressed={filters.action === action}
            onClick={() => dispatch({ type: 'TOGGLE_ACTION', action })}
          >
            <span className="card-label">{action}</span>{' '}
            <span className="card-count">{summary.by_action[action] ?? 0}</span>
          </button>
        ))}
      </div>

      <div className="filters">
        <label>
          Action
          <select
            value={filters.action}
            onChange={(event) =>
              dispatch({ type: 'SET_ACTION', action: event.target.value as Action | 'all' })
            }
          >
            <option value="all">All</option>
            {CARD_ORDER.map((action) => (
              <option key={action} value={action}>
                {action}
              </option>
            ))}
          </select>
        </label>

        <label>
          Reason
          <select
            value={filters.reason}
            onChange={(event) => dispatch({ type: 'SET_REASON', reason: event.target.value })}
          >
            <option value="all">All</option>
            {reasonOptions.map((reason) => (
              <option key={reason} value={reason}>
                {reason}
              </option>
            ))}
          </select>
        </label>

        <label>
          Search
          <input
            type="search"
            value={searchText}
            onChange={(event) => setSearchText(event.target.value)}
          />
        </label>
        <span className="muted">Email, course code or line number</span>
      </div>

      <div className="actions">
        <button
          type="button"
          disabled={applicableCount(summary) === 0}
          onClick={() => dialogRef.current?.showModal()}
        >
          Apply Import
        </button>
        {rejectable > 0 ? (
          <a href={rejectsUrl(preview.id)} download>
            Download rejects.csv
          </a>
        ) : (
          <button type="button" disabled>
            Download rejects.csv
          </button>
        )}
        <button type="button" onClick={() => dispatch({ type: 'RESET' })}>
          Start Over
        </button>
      </div>

      {applyAlert !== null && (
        <div role="alert" className="alert">
          {applyAlert.kind === 'in_progress' ? (
            <>
              <p>
                Another import is already running. Your preview is still available; try again in a
                moment.
              </p>
              <button type="button" onClick={() => void runApply()}>
                Retry Apply
              </button>
            </>
          ) : (
            <p>{applyAlert.detail}</p>
          )}
          <button type="button" onClick={() => dispatch({ type: 'DISMISS_ALERT' })}>
            Dismiss
          </button>
        </div>
      )}

      <p aria-live="polite" className="status">
        {state.kind === 'applying'
          ? 'Applying import...'
          : rows.status === 'loading'
            ? 'Loading rows...'
            : rows.status === 'ready'
              ? `${rows.page.total} rows match`
              : ''}
      </p>

      {rows.status === 'error' && (
        <p role="alert" className="alert">
          {rows.detail}
        </p>
      )}

      {rows.status === 'ready' && <RowsTable rows={rows.page.rows} />}

      <div className="pagination">
        <button
          type="button"
          disabled={filters.page <= 1}
          onClick={() => dispatch({ type: 'SET_PAGE', page: filters.page - 1 })}
        >
          Previous
        </button>
        <span>
          Page {filters.page} of {pageCount}
        </span>
        <button
          type="button"
          disabled={filters.page >= pageCount}
          onClick={() => dispatch({ type: 'SET_PAGE', page: filters.page + 1 })}
        >
          Next
        </button>
      </div>

      <dialog
        ref={dialogRef}
        onCancel={(event) => {
          if (state.kind === 'applying') event.preventDefault();
        }}
      >
        <h2>Confirm import</h2>
        <p>
          This will create {createCount} and update {updateCount} enrolments. {skipped} rows will be
          skipped or conflicted.
        </p>
        <div className="dialog-actions">
          <button
            type="button"
            disabled={state.kind === 'applying'}
            onClick={() => void runApply()}
          >
            {state.kind === 'applying' ? 'Applying...' : 'Confirm apply'}
          </button>
          <button type="button" onClick={() => dialogRef.current?.close()}>
            Back
          </button>
        </div>
      </dialog>
    </section>
  );
}
