import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { SAMPLE_PATH, buildCsv, uploadAndWait, validRow, writeTempCsv } from './support/files';

test.describe.serial('preview', () => {
  test('the sample preview shows the nothing-written banner and 32 create, 2 skip, 2 conflict', async ({
    page,
  }) => {
    await page.goto('/');
    await uploadAndWait(page, SAMPLE_PATH);

    await expect(
      page.getByText('Preview only. Nothing has been written to the database.'),
    ).toBeVisible();
    await expect(page.getByRole('button', { name: /create\s*32/ })).toBeVisible();
    await expect(page.getByRole('button', { name: /skip\s*2/ })).toBeVisible();
    await expect(page.getByRole('button', { name: /conflict\s*2/ })).toBeVisible();
  });

  test('clicking a card toggles the action filter', async ({ page }) => {
    await page.goto('/');
    await uploadAndWait(page, SAMPLE_PATH);

    const skipCard = page.getByRole('button', { name: /skip\s*2/ });
    await skipCard.click();
    await expect(skipCard).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByRole('table').locator('tbody tr')).toHaveCount(2);

    await skipCard.click();
    await expect(skipCard).toHaveAttribute('aria-pressed', 'false');
    await expect(page.getByRole('table').locator('tbody tr')).toHaveCount(36);
  });

  test('action, reason and search filters narrow the table', async ({ page }) => {
    await page.goto('/');
    await uploadAndWait(page, SAMPLE_PATH);

    await page.getByLabel('Action').selectOption('conflict');
    const conflictRows = page.getByRole('table').locator('tbody tr');
    await expect(conflictRows).toHaveCount(2);
    await expect(conflictRows.first()).toContainText('role_conflict_in_file');

    await page.getByLabel('Action').selectOption('all');
    await page.getByLabel('Reason').selectOption('invalid_email');
    await expect(page.getByRole('table').locator('tbody tr')).toHaveCount(1);
    await expect(page.getByRole('table').locator('tbody tr').first()).toContainText('5');

    await page.getByLabel('Reason').selectOption('all');
    await page.getByLabel('Search').fill('user6@example.com');
    await expect(page.getByRole('table').locator('tbody tr')).toHaveCount(1);
    await expect(page.getByRole('table').locator('tbody tr').first()).toContainText(
      'user6@example.com',
    );
  });

  test('any filter change resets the page to 1', async ({ page }) => {
    const rows = Array.from({ length: 60 }, (_, index) => validRow(index + 1));
    rows.push(validRow(61, { email: 'not-an-email' }));
    const csvPath = writeTempCsv('paged.csv', buildCsv(rows));

    await page.goto('/');
    await uploadAndWait(page, csvPath);

    await expect(page.getByText('Page 1 of 2')).toBeVisible();
    await page.getByRole('button', { name: 'Next' }).click();
    await expect(page.getByText('Page 2 of 2')).toBeVisible();

    await page.getByLabel('Action').selectOption('skip');
    await expect(page.getByText('Page 1 of 1')).toBeVisible();
    await expect(page.getByRole('table').locator('tbody tr')).toHaveCount(1);
  });

  test('a row with several problems lists every problem, primary first (D-23)', async ({
    page,
  }) => {
    const row = validRow(1, { first_name: '', role: 'wizard' });
    const csvPath = writeTempCsv(
      'multi.csv',
      `email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes\n${row}\n`,
    );

    await page.goto('/');
    await uploadAndWait(page, csvPath);

    const tableRow = page.getByRole('table').locator('tbody tr').first();
    await expect(tableRow).toContainText('missing_field');
    const details = tableRow.locator('td').last();
    const items = details.locator('li');
    await expect(items.nth(0)).toContainText('first_name');
    await expect(items.nth(1)).toContainText('role');
  });

  test('rejects.csv for the sample lists the invalid-email, missing-field and conflict rows', async ({
    page,
  }) => {
    await page.goto('/');
    await uploadAndWait(page, SAMPLE_PATH);

    const downloadPromise = page.waitForEvent('download');
    await page.getByRole('link', { name: 'Download rejects.csv' }).click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toMatch(/rejects.*\.csv$/);

    const filePath = await download.path();
    expect(filePath).not.toBeNull();
    const content = readFileSync(filePath as string, 'utf8');
    const header = content.split('\n')[0];
    expect(header).toContain('reject_line,reject_reason,reject_messages');
    expect(content).toContain('john@example.com@example.com');
    expect(content).toContain('invalid_email');
    expect(content).toContain('missing_field');
    expect(content.match(/role_conflict_in_file/g)?.length ?? 0).toBeGreaterThanOrEqual(2);
    expect(content).not.toContain('duplicate_in_file');
    expect(content).not.toContain('stale_source');
  });

  test('rejects.csv neutralises formula-like cells (D-25)', async ({ page }) => {
    const row = validRow(1, { email: 'not-an-email', first_name: '=1+1', last_name: '@SUM(A1)' });
    const csvPath = writeTempCsv('formula.csv', buildCsv([row]));

    await page.goto('/');
    await uploadAndWait(page, csvPath);

    const downloadPromise = page.waitForEvent('download');
    await page.getByRole('link', { name: 'Download rejects.csv' }).click();
    const download = await downloadPromise;
    const content = readFileSync((await download.path()) as string, 'utf8');

    expect(content).toContain("'=1+1");
    expect(content).toContain("'@SUM(A1)");
    expect(content).not.toMatch(/[,\n]=1\+1/);
  });

  test('script text in a cell renders as plain text and no script runs (D-28)', async ({
    page,
  }) => {
    const dialogs: string[] = [];
    page.on('dialog', (dialog) => {
      dialogs.push(dialog.message());
      void dialog.dismiss();
    });

    const row = validRow(1, { course_code: '<script>alert(1)</script>' });
    const csvPath = writeTempCsv('xss.csv', buildCsv([row]));

    await page.goto('/');
    await uploadAndWait(page, csvPath);

    const table = page.getByRole('table');
    await expect(table).toBeVisible();
    await expect(table.getByText(/<script>alert\(1\)<\/script>/i)).toBeVisible();
    await expect(table.locator('script')).toHaveCount(0);
    expect(dialogs).toHaveLength(0);
  });
});
