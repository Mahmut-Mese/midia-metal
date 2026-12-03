import type { Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { test, expect, API_BASE } from './support/fixtures';

const adminApi = API_BASE.replace(/\/v1$/, '/admin');
const landline = '020 7946 0012';
const mobile = '07700 900123';

function simulateOlderSettingsImport() {
  const output = fs.realpathSync('output/e2e');
  const runtime = JSON.parse(fs.readFileSync(path.join(output, 'runtime.json'), 'utf8'));
  const database = fs.realpathSync(runtime.database);
  const runDir = path.dirname(database);
  if (path.dirname(runDir) !== output || !/^run-[A-Za-z0-9]+$/.test(path.basename(runDir))
    || path.basename(database) !== 'database.sqlite') {
    throw new Error('Contact regression setup requires the isolated E2E database.');
  }
  // Direct SQLite access keeps this setup independent of Laravel's local .env.
  execFileSync(runtime.phpPath, [...runtime.phpArgs, '-r', `
    if (file_get_contents($argv[1], false, null, 0, 16) !== "SQLite format 3\\0") exit(1);
    $db = new PDO('sqlite:'.$argv[1], options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $statement = $db->prepare('DELETE FROM site_settings WHERE key = ?');
    $statement->execute(['contact_mobile']);
  `, '--', database], { windowsHide: true, stdio: 'pipe' });
}

async function openContactSettings(page: Page) {
  await page.goto('/admin/settings');
  await page.getByRole('button', { name: 'Company & contact details', exact: true }).click();
}

async function saveContactSettings(page: Page) {
  const savedResponse = page.waitForResponse(response =>
    response.url().endsWith('/api/admin/settings') && response.request().method() === 'PUT', { timeout: 10000 });
  await page.getByRole('button', { name: 'Save General Settings', exact: true }).click();
  expect((await savedResponse).ok()).toBeTruthy();
}

test('admin restores a missing mobile setting and manages both contact numbers', async ({ page }) => {
  simulateOlderSettingsImport();
  // Location embeds are independent of the phone editing flow.
  await page.route('https://www.google.com/maps/**', route => route.fulfill({
    contentType: 'text/html', body: '<!doctype html><title>Location map</title>',
  }));
  const login = await page.request.post(`${adminApi}/login`, {
    data: { email: 'admin@midiametal.com', password: 'password' },
  });
  expect(login.ok()).toBeTruthy();

  await openContactSettings(page);
  await page.getByLabel('Landline phone number', { exact: true }).fill(landline);
  await page.getByLabel('Mobile phone number', { exact: true }).fill(mobile);
  await saveContactSettings(page);

  await page.reload();
  await page.getByRole('button', { name: 'Company & contact details', exact: true }).click();
  await expect(page.getByLabel('Landline phone number', { exact: true })).toHaveValue(landline);
  await expect(page.getByLabel('Mobile phone number', { exact: true })).toHaveValue(mobile);

  await page.goto('/contact');
  const numbers = page.locator('[data-contact-phone-numbers]');
  const links = numbers.locator('a[href^="tel:"]');
  await expect(numbers.getByText('Landline', { exact: true })).toBeVisible();
  await expect(numbers.getByText('Mobile', { exact: true })).toBeVisible();
  await expect(links).toHaveCount(2);
  await expect(links.nth(0)).toHaveText(landline);
  await expect(links.nth(0)).toHaveAttribute('href', 'tel:02079460012');
  await expect(links.nth(1)).toHaveText(mobile);
  await expect(links.nth(1)).toHaveAttribute('href', 'tel:07700900123');
  await expect(page.getByRole('link', { name: 'Call Us', exact: true })).toHaveAttribute('href', 'tel:02079460012');

  await page.setViewportSize({ width: 390, height: 844 });
  await numbers.scrollIntoViewIfNeeded();
  for (const link of await links.all()) {
    const bounds = await link.boundingBox();
    expect(bounds).not.toBeNull();
    expect(bounds!.x).toBeGreaterThanOrEqual(0);
    expect(bounds!.x + bounds!.width).toBeLessThanOrEqual(390);
  }
  await numbers.screenshot({ path: 'output/e2e/contact-phone-numbers-mobile.png' });

  // Removing one optional number must not clear the other.
  await openContactSettings(page);
  await page.getByLabel('Mobile phone number', { exact: true }).fill('');
  await saveContactSettings(page);
  await page.goto('/contact');
  await expect(links).toHaveCount(1);
  await expect(links).toHaveText(landline);
  await expect(numbers.getByText('Mobile', { exact: true })).toHaveCount(0);

  // Mobile-only businesses retain a working Call Us link.
  await openContactSettings(page);
  await expect(page.getByLabel('Mobile phone number', { exact: true })).toHaveValue('');
  await expect(page.getByLabel('Landline phone number', { exact: true })).toHaveValue(landline);
  await page.getByLabel('Landline phone number', { exact: true }).fill('');
  await page.getByLabel('Mobile phone number', { exact: true }).fill(mobile);
  await saveContactSettings(page);
  await page.goto('/contact');
  await expect(links).toHaveCount(1);
  await expect(links).toHaveText(mobile);
  await expect(numbers.getByText('Landline', { exact: true })).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'Call Us', exact: true })).toHaveAttribute('href', 'tel:07700900123');
});
