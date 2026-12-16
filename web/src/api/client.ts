import type { Action, ApplyResult, PreviewMeta, ProblemDetails, RowsPage } from './types';

export const PAGE_SIZE = 50;

export class ApiError extends Error {
  readonly status: number;
  readonly code: string;
  readonly detail: string;

  constructor(status: number, code: string, detail: string) {
    super(detail);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.detail = detail;
  }
}

export function isAbort(error: unknown): boolean {
  return error instanceof DOMException && error.name === 'AbortError';
}

function genericDetail(status: number): string {
  if (status === 413) return 'The file is larger than the 200 MB limit.';
  if (status === 422) return 'The file could not be accepted. Choose another file and try again.';
  if (status === 410) return 'This preview has expired. Upload the CSV again.';
  return 'Something went wrong. Please try again.';
}

async function readProblem(response: Response): Promise<ProblemDetails> {
  try {
    const body = await response.json();
    if (body && typeof body === 'object' && 'detail' in body) {
      const parsed = body as Partial<ProblemDetails>;
      return {
        type: parsed.type ?? 'about:blank',
        title: parsed.title ?? 'Error',
        status: parsed.status ?? response.status,
        detail: parsed.detail ?? genericDetail(response.status),
        code: parsed.code ?? 'unknown',
      };
    }
  } catch {
    // fall through to the generic detail
  }
  return {
    type: 'about:blank',
    title: 'Error',
    status: response.status,
    detail: genericDetail(response.status),
    code: 'unknown',
  };
}

async function errorFrom(response: Response): Promise<ApiError> {
  const problem = await readProblem(response);
  return new ApiError(problem.status, problem.code, problem.detail);
}

export async function createPreview(file: File, signal: AbortSignal): Promise<PreviewMeta> {
  const form = new FormData();
  form.append('file', file);

  let response: Response;
  try {
    response = await fetch('/api/previews', { method: 'POST', body: form, signal });
  } catch (error) {
    if (isAbort(error)) throw error;
    throw new ApiError(
      0,
      'network_error',
      'Could not reach the server. Check your connection and try again.',
    );
  }

  if (response.status !== 201) {
    throw await errorFrom(response);
  }

  // The backend contract is the source of truth for this response shape.
  const meta = (await response.json()) as PreviewMeta;
  return meta;
}

export interface RowsParams {
  action: Action | 'all';
  reason: string;
  q: string;
  page: number;
  perPage: number;
}

export async function getRows(
  id: string,
  params: RowsParams,
  signal: AbortSignal,
): Promise<RowsPage> {
  const search = new URLSearchParams();
  if (params.action !== 'all') search.set('action', params.action);
  if (params.reason !== 'all' && params.reason !== '') search.set('reason', params.reason);
  if (params.q.trim() !== '') search.set('q', params.q.trim());
  search.set('page', String(params.page));
  search.set('per_page', String(params.perPage));

  let response: Response;
  try {
    response = await fetch(`/api/previews/${encodeURIComponent(id)}/rows?${search.toString()}`, {
      signal,
    });
  } catch (error) {
    if (isAbort(error)) throw error;
    throw new ApiError(
      0,
      'network_error',
      'Could not reach the server. Check your connection and try again.',
    );
  }

  if (response.status !== 200) {
    throw await errorFrom(response);
  }

  const page = (await response.json()) as RowsPage;
  return page;
}

export async function applyPreview(id: string, signal?: AbortSignal): Promise<ApplyResult> {
  let response: Response;
  try {
    response = await fetch(`/api/previews/${encodeURIComponent(id)}/apply`, {
      method: 'POST',
      signal,
    });
  } catch (error) {
    if (isAbort(error)) throw error;
    throw new ApiError(
      0,
      'network_error',
      'Could not reach the server. Check your connection and try again.',
    );
  }

  if (response.status !== 200) {
    throw await errorFrom(response);
  }

  const result = (await response.json()) as ApplyResult;
  return result;
}

export function rejectsUrl(id: string): string {
  return `/api/previews/${encodeURIComponent(id)}/rejects.csv`;
}
