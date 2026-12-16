import { closeSync, ftruncateSync, openSync, rmSync } from 'node:fs';
import { mkdtempSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { chooseFile, listUploads, uploadAndWait } from './support/files';

test('an empty file is rejected client-side and sends no request', async ({ page }) => {
  const before = listUploads();
  let requests = 0;
  page.on('request', (request) => {
    if (request.url().includes('/api/previews')) requests += 1;
  });

  await page.goto('/');
  await uploadAndWait(page, {
    name: 'empty.csv',
    mimeType: 'text/csv',
    buffer: Buffer.from(''),
  });

  await expect(page.getByRole('alert')).toContainText('empty');
  expect(requests).toBe(0);
  expect(listUploads()).toEqual(before);
});

test('a renamed executable is rejected with the server message', async ({ page }) => {
  const before = listUploads();

  await page.goto('/');
  await uploadAndWait(page, {
    name: 'evil.exe',
    mimeType: 'application/octet-stream',
    buffer: Buffer.from([0x4d, 0x5a, 0x90, 0x00, 0x03, 0x00, 0x00, 0x00]),
  });

  const alert = page.getByRole('alert');
  await expect(alert).toBeVisible();
  const text = (await alert.textContent()) ?? '';
  expect(text.trim().length).toBeGreaterThan(0);
  expect(text).not.toMatch(/exception|stack|pdo|sqlstate/i);

  await page.getByRole('button', { name: 'Choose another file' }).click();
  await expect(page.getByRole('button', { name: 'Upload and preview' })).toBeDisabled();
  expect(listUploads()).toEqual(before);
});

test('a CSV containing NUL bytes is rejected', async ({ page }) => {
  const before = listUploads();

  await page.goto('/');
  await uploadAndWait(page, {
    name: 'binary.csv',
    mimeType: 'text/csv',
    buffer: Buffer.concat([
      Buffer.from('email,name\n'),
      Buffer.from([0x00, 0x00]),
      Buffer.from('\n'),
    ]),
  });

  const alert = page.getByRole('alert');
  await expect(alert).toBeVisible();
  const text = (await alert.textContent()) ?? '';
  expect(text).not.toMatch(/exception|stack|pdo|sqlstate/i);
  await expect(page.getByRole('button', { name: 'Choose another file' })).toBeVisible();
  expect(listUploads()).toEqual(before);
});

test('an upload over the 200 MB cap is rejected', async ({ page }) => {
  test.setTimeout(180_000);
  const before = listUploads();
  const dir = mkdtempSync(path.join(os.tmpdir(), 'enrolment-sync-e2e-'));
  const bigPath = path.join(dir, 'huge.csv');
  const fd = openSync(bigPath, 'w');
  ftruncateSync(fd, 200 * 1024 * 1024 + 1);
  closeSync(fd);

  try {
    await page.goto('/');
    await chooseFile(page, bigPath);
    await page.getByRole('button', { name: 'Upload and preview' }).click();

    const alert = page.getByRole('alert');
    await expect(alert).toBeVisible({ timeout: 170_000 });
    await expect(page.getByRole('button', { name: 'Choose another file' })).toBeVisible();
    expect(listUploads()).toEqual(before);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});
