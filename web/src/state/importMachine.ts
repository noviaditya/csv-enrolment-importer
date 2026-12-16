import { ApiError } from '../api/client';
import type { Action, ApplyResult, PreviewMeta, RowsPage } from '../api/types';

export type ErrorCause = 'file' | 'expired' | 'unexpected';

export interface Filters {
  action: Action | 'all';
  reason: string;
  q: string;
  page: number;
}

export type RowsState =
  { status: 'loading' } | { status: 'ready'; page: RowsPage } | { status: 'error'; detail: string };

export interface ApplyAlert {
  kind: 'in_progress' | 'failed';
  detail: string;
}

export interface PreviewContext {
  preview: PreviewMeta;
  filters: Filters;
  rows: RowsState;
  applyAlert: ApplyAlert | null;
}

export type WizardState =
  | { kind: 'idle' }
  | { kind: 'uploading'; fileName: string }
  | ({ kind: 'previewing' } & PreviewContext)
  | ({ kind: 'applying' } & PreviewContext)
  | { kind: 'done'; preview: PreviewMeta; result: ApplyResult }
  | { kind: 'error'; cause: ErrorCause; detail: string };

export type WizardAction =
  | { type: 'UPLOAD_START'; fileName: string }
  | { type: 'UPLOAD_OK'; preview: PreviewMeta }
  | { type: 'UPLOAD_FAIL'; error: unknown }
  | { type: 'TOGGLE_ACTION'; action: Action }
  | { type: 'SET_ACTION'; action: Action | 'all' }
  | { type: 'SET_REASON'; reason: string }
  | { type: 'SET_QUERY'; q: string }
  | { type: 'SET_PAGE'; page: number }
  | { type: 'ROWS_OK'; page: RowsPage }
  | { type: 'ROWS_FAIL'; error: unknown }
  | { type: 'APPLY_START' }
  | { type: 'APPLY_OK'; result: ApplyResult }
  | { type: 'APPLY_FAIL'; error: unknown }
  | { type: 'DISMISS_ALERT' }
  | { type: 'RESET' };

export const initialState: WizardState = { kind: 'idle' };

const initialFilters: Filters = { action: 'all', reason: 'all', q: '', page: 1 };

function isPreviewContext(state: WizardState): state is { kind: 'previewing' } & PreviewContext {
  return state.kind === 'previewing';
}

function contextOf(
  state: ({ kind: 'previewing' } | { kind: 'applying' }) & PreviewContext,
): PreviewContext {
  return {
    preview: state.preview,
    filters: state.filters,
    rows: state.rows,
    applyAlert: state.applyAlert,
  };
}

function uploadFailure(error: unknown): { cause: ErrorCause; detail: string } {
  if (error instanceof ApiError) {
    if (error.status === 410) return { cause: 'expired', detail: error.detail };
    if (error.status === 413 || error.status === 422)
      return { cause: 'file', detail: error.detail };
    return { cause: 'unexpected', detail: error.detail };
  }
  return { cause: 'unexpected', detail: 'The upload failed. Choose another file and try again.' };
}

function errorDetail(error: unknown, fallback: string): string {
  if (error instanceof ApiError) return error.detail || fallback;
  return fallback;
}

/** Recompute filters and switch the rows view to loading (any filter change resets to page 1). */
function withFilters(state: { kind: 'previewing' } & PreviewContext, filters: Filters) {
  return { ...state, filters, rows: { status: 'loading' } as RowsState };
}

export function reducer(state: WizardState, action: WizardAction): WizardState {
  switch (action.type) {
    case 'UPLOAD_START':
      if (state.kind === 'idle' || state.kind === 'error') {
        return { kind: 'uploading', fileName: action.fileName };
      }
      return state;

    case 'UPLOAD_OK':
      if (state.kind === 'uploading') {
        return {
          kind: 'previewing',
          preview: action.preview,
          filters: initialFilters,
          rows: { status: 'loading' },
          applyAlert: null,
        };
      }
      return state;

    case 'UPLOAD_FAIL':
      if (state.kind === 'uploading') {
        const failure = uploadFailure(action.error);
        return { kind: 'error', cause: failure.cause, detail: failure.detail };
      }
      return state;

    case 'TOGGLE_ACTION': {
      if (!isPreviewContext(state)) return state;
      const nextAction: Action | 'all' =
        state.filters.action === action.action ? 'all' : action.action;
      return withFilters(state, { ...state.filters, action: nextAction, page: 1 });
    }

    case 'SET_ACTION':
      if (!isPreviewContext(state)) return state;
      return withFilters(state, { ...state.filters, action: action.action, page: 1 });

    case 'SET_REASON':
      if (!isPreviewContext(state)) return state;
      return withFilters(state, { ...state.filters, reason: action.reason, page: 1 });

    case 'SET_QUERY':
      if (!isPreviewContext(state)) return state;
      if (state.filters.q === action.q) return state;
      return withFilters(state, { ...state.filters, q: action.q, page: 1 });

    case 'SET_PAGE':
      if (!isPreviewContext(state)) return state;
      return withFilters(state, { ...state.filters, page: action.page });

    case 'ROWS_OK':
      if (!isPreviewContext(state)) return state;
      return { ...state, rows: { status: 'ready', page: action.page } };

    case 'ROWS_FAIL':
      if (!isPreviewContext(state)) return state;
      if (action.error instanceof ApiError && action.error.status === 410) {
        return { kind: 'error', cause: 'expired', detail: action.error.detail };
      }
      return {
        ...state,
        rows: { status: 'error', detail: errorDetail(action.error, 'Could not load rows.') },
      };

    case 'APPLY_START':
      if (state.kind !== 'previewing') return state;
      return { kind: 'applying', ...contextOf(state), applyAlert: null };

    case 'APPLY_OK':
      if (state.kind === 'applying') {
        return { kind: 'done', preview: state.preview, result: action.result };
      }
      return state;

    case 'APPLY_FAIL':
      if (state.kind === 'applying') {
        if (action.error instanceof ApiError && action.error.status === 410) {
          return { kind: 'error', cause: 'expired', detail: action.error.detail };
        }
        const kind =
          action.error instanceof ApiError && action.error.status === 409
            ? 'in_progress'
            : 'failed';
        return {
          kind: 'previewing',
          ...contextOf(state),
          applyAlert: {
            kind,
            detail: errorDetail(action.error, 'The import could not be applied.'),
          },
        };
      }
      return state;

    case 'DISMISS_ALERT':
      if (state.kind === 'previewing') {
        return { ...state, applyAlert: null };
      }
      return state;

    case 'RESET':
      // Cancel (uploading), Start Over / Import Another File (previewing, done),
      // and recovery from error all return to idle. Applying is never abandoned.
      if (state.kind === 'applying') return state;
      return initialState;

    default: {
      const exhaustive: never = action;
      return exhaustive;
    }
  }
}
