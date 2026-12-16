// Relies on 03-apply.spec.ts having applied the sample already: filename order
// plus the single worker guarantee this runs after it on the same database.
import { expect, test } from '@playwright/test';
import { SAMPLE_PATH, uploadAndWait } from './support/files';

test('re-uploading an applied sample shows every valid row unchanged and Apply Import disabled (API-03)', async ({
  page,
}) => {
  await page.goto('/');
  await uploadAndWait(page, SAMPLE_PATH);

  await expect(page.getByRole('button', { name: /unchanged\s*32/ })).toBeVisible();
  await expect(page.getByRole('button', { name: /create\s*0/ })).toBeVisible();
  await expect(page.getByRole('button', { name: /skip\s*2/ })).toBeVisible();
  await expect(page.getByRole('button', { name: /conflict\s*2/ })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Apply Import' })).toBeDisabled();
  await expect(page.getByRole('link', { name: 'Download rejects.csv' })).toBeVisible();
});
