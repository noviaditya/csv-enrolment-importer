import { expect, test } from '@playwright/test';
import { SAMPLE_PATH, buildCsv, uploadAndWait, validRow, writeTempCsv } from './support/files';

test.describe.serial('apply', () => {
  test('applying the sample creates 32 enrolments and reports the result', async ({ page }) => {
    await page.goto('/');
    await uploadAndWait(page, SAMPLE_PATH);

    await page.getByRole('button', { name: 'Apply Import' }).click();
    await expect(
      page.getByText(
        'This will create 32 and update 0 enrolments. 4 rows will be skipped or conflicted.',
      ),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Confirm apply' }).click();

    await expect(page.getByRole('heading', { name: 'Import complete' })).toBeVisible();

    const result = page.locator('.result-step');
    const readDd = async (label: string): Promise<string> => {
      const value = result
        .locator('dt', { hasText: new RegExp(`^${label}$`) })
        .locator('xpath=following-sibling::dd[1]');
      return (await value.textContent())?.trim() ?? '';
    };
    expect(await readDd('create')).toBe('32');
    expect(await readDd('update')).toBe('0');
    expect(await readDd('unchanged')).toBe('0');
    expect(await readDd('skipped')).toBe('2');
    expect(await readDd('conflict')).toBe('2');
    expect(await readDd('Duration')).toMatch(/\d+ ms/);
    expect((await readDd('Run ID')).length).toBeGreaterThan(0);

    await expect(page.getByRole('link', { name: 'Download rejects.csv' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Import Another File' })).toBeVisible();
  });

  test('the Back button closes the dialog and applies nothing', async ({ page }) => {
    const csvPath = writeTempCsv('back.csv', buildCsv([validRow(1), validRow(2)]));
    let applyRequests = 0;
    page.on('request', (request) => {
      if (request.url().endsWith('/apply')) applyRequests += 1;
    });

    await page.goto('/');
    await uploadAndWait(page, csvPath);
    await page.getByRole('button', { name: 'Apply Import' }).click();
    await expect(page.getByRole('heading', { name: 'Confirm import' })).toBeVisible();

    await page.getByRole('button', { name: 'Back' }).click();
    await expect(page.getByRole('heading', { name: 'Confirm import' })).toBeHidden();
    await expect(page.getByRole('button', { name: 'Apply Import' })).toBeVisible();
    expect(applyRequests).toBe(0);
  });

  test('a double-click on Confirm apply applies exactly once (UI-06)', async ({ page }) => {
    const csvPath = writeTempCsv('double.csv', buildCsv([validRow(1), validRow(2), validRow(3)]));
    let applyRequests = 0;
    page.on('request', (request) => {
      if (request.url().endsWith('/apply') && request.method() === 'POST') applyRequests += 1;
    });

    await page.goto('/');
    await uploadAndWait(page, csvPath);
    await page.getByRole('button', { name: 'Apply Import' }).click();
    await page.getByRole('button', { name: 'Confirm apply' }).dblclick();

    await expect(page.getByRole('heading', { name: 'Import complete' })).toBeVisible();
    const createValue = (
      await page
        .locator('.result-step dt', { hasText: /^create$/ })
        .locator('xpath=following-sibling::dd[1]')
        .textContent()
    )?.trim();
    expect(createValue).toBe('3');
    expect(applyRequests).toBe(1);
  });

  test('a file with no rejects shows Download rejects.csv as a disabled button (D-13)', async ({
    page,
  }) => {
    const csvPath = writeTempCsv('clean.csv', buildCsv([validRow(1), validRow(2)]));

    await page.goto('/');
    await uploadAndWait(page, csvPath);

    await expect(page.getByRole('button', { name: 'Download rejects.csv' })).toBeDisabled();
    expect(await page.getByRole('link', { name: 'Download rejects.csv' }).count()).toBe(0);
  });
});
