import { mkdtempSync, readdirSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import type { Page } from '@playwright/test';

export const SAMPLE_PATH = path.resolve(process.cwd(), '../sample/enrolments_sample.csv');

export const CSV_HEADER =
  'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes';

let tagCounter = 0;

export function runTag(): string {
  tagCounter += 1;
  return `${Date.now().toString(36)}-${process.pid}-${tagCounter}`;
}

type RowField =
  | 'email'
  | 'first_name'
  | 'last_name'
  | 'course_code'
  | 'role'
  | 'starts_at'
  | 'ends_at'
  | 'status'
  | 'source_updated_at';

export function validRow(n: number, overrides: Partial<Record<RowField, string>> = {}): string {
  const fields: Record<RowField, string> = {
    email: `e2e-${runTag()}-${n}@example.com`,
    first_name: 'Test',
    last_name: 'Person',
    course_code: 'E2E101',
    role: 'student',
    starts_at: '2026-03-11T09:00:00',
    ends_at: '2026-11-11T17:00:00',
    status: 'active',
    source_updated_at: '2026-02-11T08:00:00',
  };
  const merged = { ...fields, ...overrides };
  return `${merged.email},${merged.first_name},${merged.last_name},${merged.course_code},${merged.role},${merged.starts_at},${merged.ends_at},${merged.status},${merged.source_updated_at},`;
}

export function buildCsv(lines: string[]): string {
  return `${CSV_HEADER}\n${lines.join('\n')}\n`;
}

export function writeTempCsv(fileName: string, content: string): string {
  const dir = mkdtempSync(path.join(os.tmpdir(), 'enrolment-sync-e2e-'));
  const filePath = path.join(dir, fileName);
  writeFileSync(filePath, content);
  return filePath;
}

export function listUploads(): string[] {
  const dir = process.env.E2E_UPLOAD_DIR;
  if (!dir) return [];
  try {
    return readdirSync(dir).sort();
  } catch {
    return [];
  }
}

type FileInput = string | { name: string; mimeType: string; buffer: Buffer };

export async function chooseFile(page: Page, file: FileInput): Promise<void> {
  await page.getByLabel('CSV file').setInputFiles(file);
}

export async function uploadAndWait(page: Page, file: FileInput): Promise<void> {
  await chooseFile(page, file);
  await page.getByRole('button', { name: 'Upload and preview' }).click();
}
