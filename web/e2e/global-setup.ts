import { request } from '@playwright/test';
import { SAMPLE_PATH } from './support/files';

const FAIL_MESSAGE =
  'E2E needs an empty database: the sample must preview as 32 create. ' +
  'Run web/e2e/reset-db.sh --yes and retry.';

export default async function globalSetup(): Promise<void> {
  const baseURL = process.env.E2E_BASE_URL ?? 'http://localhost:5173';
  const context = await request.newContext({ baseURL });
  try {
    const response = await context.post('/api/previews', {
      multipart: {
        file: { name: 'enrolments_sample.csv', mimeType: 'text/csv', buffer: await readSample() },
      },
    });
    if (response.status() !== 201) {
      throw new Error(`${FAIL_MESSAGE} (HTTP ${response.status()})`);
    }
    const body: unknown = await response.json();
    const create = extractCreate(body);
    if (create !== 32) {
      throw new Error(`${FAIL_MESSAGE} (saw create ${String(create)})`);
    }
  } finally {
    await context.dispose();
  }
}

async function readSample(): Promise<Buffer> {
  const { readFile } = await import('node:fs/promises');
  return readFile(SAMPLE_PATH);
}

function extractCreate(body: unknown): number | undefined {
  if (body && typeof body === 'object' && 'summary' in body) {
    const summary = (body as { summary?: { by_action?: { create?: number } } }).summary;
    return summary?.by_action?.create;
  }
  return undefined;
}
