import { randomBytes } from 'node:crypto';
import type { Page } from '@playwright/test';
import { test, expect, hydrated, freshAdmin, authenticatorCode, loginAdmin, API_BASE } from './support/fixtures';

test.use({ trace: 'off', screenshot: 'off' });

async function passwordLogin(page: Page, admin: { email: string; password: string }, fragment = '') {
  await page.goto('/admin/login' + fragment);
  await hydrated(page);
  const email = page.getByLabel('Email Address', { exact: true });
  const password = page.getByLabel('Password', { exact: true });
  // Fields intentionally stay read-only until the user enters them.
  await email.click();
  await email.fill(admin.email);
  await password.click();
  await password.fill(admin.password);
  const response = page.waitForResponse(response => response.url().endsWith('/api/admin/login'));
  await page.getByRole('button', { name: /sign in/i }).click();
  expect((await response).status()).toBe(202);
  await expect(page).toHaveURL(/\/admin\/login$/);
  expect((await page.context().cookies()).some(cookie => cookie.name === 'admin_token')).toBe(false);
}

test('an emailed activation link still requires the existing password before QR setup', async ({ page }) => {
  const admin = freshAdmin('pending');
  await passwordLogin(page, admin, '#activation=' + admin.activationCode);
  await expect(page.getByRole('img', { name: 'Scan in your authenticator app' })).toBeVisible();
  expect((await page.context().cookies()).some(cookie => cookie.name === 'admin_token')).toBe(false);
});

test('an invited Super Admin completes MFA before choosing between two staff roles', async ({ page }) => {
  const admin = freshAdmin('invited');
  await page.goto('/admin/login#invite=' + admin.activationCode);
  await hydrated(page);
  await expect(page).toHaveURL(/\/admin\/login$/);
  await page.getByRole('button', { name: 'Accept invitation' }).click();
  await page.getByText('Manual setup key').click();
  const secret = decodeManualKey(await page.locator('details code').innerText());
  expect((await page.context().cookies()).some(cookie => cookie.name === 'admin_token')).toBe(false);
  const password = randomBytes(20).toString('hex') + '!';
  await page.getByLabel('New password', { exact: true }).fill(password);
  await page.getByLabel('Confirm new password', { exact: true }).fill(password);
  await page.getByLabel('Authenticator code', { exact: true }).fill(authenticatorCode(secret));
  await page.getByRole('button', { name: 'Verify and sign in' }).click();
  await expect(page.getByRole('list', { name: 'Recovery codes' }).getByRole('listitem')).toHaveCount(8);
  await page.getByRole('checkbox', { name: /saved my recovery codes/ }).check();
  await page.getByRole('button', { name: 'Continue to dashboard' }).click();
  await page.getByRole('link', { name: /Staff access/i }).click();
  await expect(page).toHaveURL(/\/admin\/staff$/);
  await page.getByRole('button', { name: /invite staff/i }).click();
  const roles = page.getByRole('dialog').getByRole('combobox', { name: 'Role' });
  await expect(roles).toHaveValue('');
  await expect(roles.getByRole('option')).toHaveText(['Select a role', 'Admin', 'Super Admin']);
  await roles.selectOption({ label: 'Admin' });
  await expect(roles).toHaveValue('admin');
  await roles.selectOption({ label: 'Super Admin' });
  await expect(roles).toHaveValue('super_admin');
});

test('Admin sees products, orders and content but cannot open staff access', async ({ page }) => {
  await loginAdmin(page.request, 'admin');
  await page.goto('/admin/staff');
  await expect(page).toHaveURL(/\/admin\/products$/);
  const menu = page.getByRole('navigation', { name: 'Admin navigation' });
  for (const name of ['Products', 'Orders', 'Blog']) {
    await expect(menu.getByRole('link', { name, exact: true })).toBeVisible();
  }
  for (const name of ['Staff access', 'Settings', 'Dashboard']) {
    await expect(menu.getByRole('link', { name, exact: true })).toHaveCount(0);
  }
  const staff = await page.request.get(API_BASE.replace(/\/v1$/, '/admin/staff'));
  expect(staff.status()).toBe(403);
});

test('Super Admin requires an authenticator code before a dashboard session starts', async ({ page }) => {
  const admin = freshAdmin();
  await passwordLogin(page, admin);
  const code = page.getByLabel('Authenticator code', { exact: true });
  await expect(code).toBeVisible();
  await code.fill(authenticatorCode(admin.secret));
  const verified = page.waitForResponse(response => response.url().endsWith('/api/admin/login/verify'));
  await page.getByRole('button', { name: 'Verify and sign in' }).click();
  expect((await verified).status()).toBe(200);
  await expect(page).toHaveURL(/\/admin$/);
  await expect(page.getByText('Admin Panel')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Dashboard', exact: true })).toBeVisible();
  await expect(page.getByText('Net Collected', { exact: true })).toBeVisible();
});

// Decode the 160-bit setup key exactly as an authenticator would, independent of Laravel.
function decodeManualKey(key: string): string {
  if (!/^[A-Z2-7]{32}$/.test(key)) throw new Error('Invalid authenticator setup key format.');
  const bits = Array.from(key, character =>
    'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(character).toString(2).padStart(5, '0')).join('');
  return Buffer.from(bits.match(/.{8}/g)!.map(byte => parseInt(byte, 2))).toString('hex');
}

test('admin activates MFA, rotates the password and can use a recovery code only once', async ({ page }) => {
  const admin = freshAdmin('pending');
  await passwordLogin(page, admin);
  await expect(page.getByRole('heading', { name: 'Activate your account' })).toBeVisible();
  await expect(page.getByText('Manual setup key')).toHaveCount(0);
  await page.getByLabel('Activation code', { exact: true }).fill(admin.activationCode);
  await page.getByRole('button', { name: 'Continue to setup' }).click();

  const qr = page.getByRole('img', { name: 'Scan in your authenticator app' });
  await expect(qr).toBeVisible();
  expect(await qr.evaluate((image: HTMLImageElement) =>
    image.src.startsWith('data:image/png;base64,') && image.naturalWidth > 0)).toBe(true);
  expect((await page.context().cookies()).some(cookie => cookie.name === 'admin_token')).toBe(false);
  await page.getByText('Manual setup key').click();
  const secret = decodeManualKey(await page.locator('details code').innerText());
  const password = randomBytes(20).toString('hex') + '!';
  await page.getByLabel('New password', { exact: true }).fill(password);
  await page.getByLabel('Confirm new password', { exact: true }).fill(password);
  await page.getByLabel('Authenticator code', { exact: true }).fill(authenticatorCode(secret));
  await page.getByRole('button', { name: 'Verify and sign in' }).click();

  const codes = page.getByRole('list', { name: 'Recovery codes' }).getByRole('listitem');
  await expect(codes).toHaveCount(8);
  const recovery = await codes.first().innerText();
  const proceed = page.getByRole('button', { name: 'Continue to dashboard' });
  await expect(proceed).toBeDisabled();
  await page.getByRole('checkbox', { name: /saved my recovery codes/ }).check();
  await proceed.click();
  const dashboard = page.getByRole('heading', { name: 'Dashboard', exact: true });
  await expect(dashboard).toBeVisible();

  for (const status of [200, 422]) {
    await page.context().clearCookies();
    await passwordLogin(page, { email: admin.email, password });
    await page.getByRole('button', { name: 'Use a recovery code' }).click();
    await expect(page.getByLabel('New password', { exact: true })).toHaveCount(0);
    await page.getByLabel('Recovery code', { exact: true }).fill(recovery);
    const result = page.waitForResponse(response => response.url().endsWith('/api/admin/login/verify'));
    await page.getByRole('button', { name: 'Verify and sign in' }).click();
    expect((await result).status()).toBe(status);
    if (status === 200) {
      await expect(dashboard).toBeVisible();
      await expect(codes).toHaveCount(0);
    } else {
      await expect(page.getByRole('alert')).toContainText('The code was not accepted');
      expect((await page.context().cookies()).some(cookie => cookie.name === 'admin_token')).toBe(false);
    }
  }
});
