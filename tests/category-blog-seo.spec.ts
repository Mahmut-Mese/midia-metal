import type { Page } from '@playwright/test';
import { expect, seededAdmin, test as appTest } from './support/fixtures';

const test = appTest.extend<{ reader: Page; recordsToDelete: string[] }>({
  reader: async ({ browser, baseURL }, provide) => {
    const reader = await browser.newPage({ baseURL, javaScriptEnabled: false });
    await reader.route('https://fonts.googleapis.com/**', route => route.fulfill({ contentType: 'text/css', body: '' }));
    try {
      await provide(reader);
    } finally {
      await reader.close();
    }
  },
  recordsToDelete: async ({ page }, provide) => {
    const paths: string[] = [];
    try {
      await provide(paths);
    } finally {
      for (const path of paths) {
        expect((await page.request.delete(path)).ok()).toBeTruthy();
      }
    }
  },
});

test.beforeEach(async ({ page }) => {
  expect((await page.request.post('/api/admin/login', { data: seededAdmin })).ok()).toBeTruthy();
});

test('category editors can save, edit and clear a search summary independently of the overview', async ({ page, reader, recordsToDelete }) => {
  const name = 'Workshop filter housings';
  const overview = 'Compare **filter housings** &amp; mounting plates. ' + 'Ask about [custom sizes](/contact) and frame details. '.repeat(5);
  const summary = 'Filter housings & mounting plates for extraction systems.';
  await page.goto('/admin/product-categories');
  await page.getByRole('button', { name: 'Add Category' }).click();
  await page.getByLabel('Name', { exact: true }).fill(name);
  await page.getByLabel('Description', { exact: true }).fill(overview);
  await page.getByLabel('Meta description').fill(summary);
  const created = page.waitForResponse(r => r.url().endsWith('/admin/product-categories') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Save Category' }).click();
  const response = await created;
  expect(response.status()).toBe(201);
  const { id, slug } = await response.json();
  recordsToDelete.push('/api/admin/product-categories/' + id);

  const publicPage = await reader.goto('/shop/category/' + slug);
  expect(publicPage?.status()).toBe(200);
  expect(publicPage?.headers()['x-robots-tag']).toBe('noindex, nofollow');
  const description = reader.locator('meta[name="description"]');
  await expect(description).toHaveAttribute('content', summary);
  await expect(reader.locator('meta[property="og:description"]')).toHaveAttribute('content', summary);
  await expect(reader.locator('main')).toContainText(overview.trim());
  await expect(reader.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex, nofollow');

  await page.reload();
  await page.getByRole('button', { name: 'Edit ' + name, exact: true }).click();
  await expect(page.getByLabel('Meta description')).toHaveValue(summary);
  await expect(page.getByLabel('Description', { exact: true })).toHaveValue(overview.trim());
  await page.getByLabel('Meta description').fill('');
  await page.getByRole('button', { name: 'Save Category' }).click();
  await expect(page.getByRole('heading', { name: 'Edit Category' })).toHaveCount(0);
  await reader.reload();
  const fallback = await description.getAttribute('content');
  expect(fallback).toMatch(/^Compare filter housings & mounting plates\. Ask about custom sizes/);
  expect(fallback).toMatch(/…$/);
  expect(fallback!.length).toBeLessThanOrEqual(160);
  expect(fallback).not.toMatch(/\*\*|&amp;|\/contact/);
});

test('the shop links active empty categories and removes retired categories from discovery', async ({ page, reader, recordsToDelete }) => {
  const name = 'Replacement bracket enquiries';
  const created = await page.request.post('/api/admin/product-categories', { data: { name, active: true } });
  expect(created.status()).toBe(201);
  const { id, slug } = await created.json();
  recordsToDelete.push('/api/admin/product-categories/' + id);
  const path = '/shop/category/' + slug;
  await reader.goto('/shop');
  const link = reader.getByRole('navigation', { name: 'Category enquiries' }).getByRole('link', { name, exact: true });
  await expect(link).toHaveAttribute('href', path);
  await link.click();
  await expect(reader.getByRole('heading', { name, exact: true })).toBeVisible();
  await expect(reader.locator('meta[name="description"]')).toHaveAttribute('content', `Browse ${name} products from Midia Metal.`);
  await expect(reader.getByRole('link', { name: 'Ask about availability' })).toBeVisible();
  expect(await (await reader.request.get('/sitemap-content.xml')).text()).toContain(path + '</loc>');

  const retired = await page.request.put('/api/admin/product-categories/' + id, { data: { name, active: false } });
  expect(retired.ok()).toBeTruthy();
  await reader.goto('/shop');
  await expect(link).toHaveCount(0);
  expect(await (await reader.request.get('/sitemap-content.xml')).text()).not.toContain(path + '</loc>');
  expect((await reader.goto(path))?.status()).toBe(404);
});

test('blog cover alt text persists and reaches the article, listing and recent posts', async ({ page, reader, recordsToDelete }) => {
  const title = 'Choosing a workshop extraction canopy';
  const alt = 'A folded canopy above two stainless steel preparation tables.';
  const created = await page.request.post('/api/admin/blog', { data: {
    title, image: '/images/workshop.jpg', content: '<p>Measure the working area first.</p>', active: true,
  } });
  expect(created.status()).toBe(201);
  const { id, slug } = await created.json();
  recordsToDelete.push('/api/admin/blog/' + id);
  const path = '/blog/' + slug;
  await reader.goto(path);
  const cover = reader.locator('article img').first();
  await expect(cover).toHaveAttribute('alt', title);

  await page.goto('/admin/blog');
  const edit = page.getByRole('button', { name: 'Edit ' + title, exact: true });
  await edit.click();
  const field = page.getByLabel('Cover image alt text');
  await field.fill(alt);
  await page.getByRole('button', { name: 'Save Post' }).click();
  await expect(page.getByRole('button', { name: 'Save Post' })).toHaveCount(0);
  await page.reload();
  await edit.click();
  await expect(field).toHaveValue(alt);
  await reader.reload();
  await expect(cover).toHaveAttribute('alt', alt);
  await expect(reader.locator('meta[property="og:image:alt"]')).toHaveAttribute('content', alt);
  await expect(reader.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex, nofollow');
  await reader.goto('/blog?search=' + encodeURIComponent(title));
  await expect(reader.locator('article').getByAltText(alt, { exact: true })).toHaveCount(1);
  await expect(reader.locator('aside').getByAltText(alt, { exact: true })).toHaveCount(1);

  await field.fill('');
  await page.getByRole('button', { name: 'Save Post' }).click();
  await expect(page.getByRole('button', { name: 'Save Post' })).toHaveCount(0);
  await reader.goto(path);
  await expect(cover).toHaveAttribute('alt', title);
});
