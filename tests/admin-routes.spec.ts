import { test, expect } from './support/fixtures';

async function mockAdminApi(page: import('@playwright/test').Page, dashboard = {}) {
  // Mock essential endpoints for admin
  await page.route('**/api/admin/me', async route => {
    await route.fulfill({
      status: 200,
      json: { id: 1, job_role: 'manager', name: 'Admin', email: 'admin@midiametal.com' }
    });
  });

  await page.route('**/api/admin/dashboard', async route => {
    await route.fulfill({
      status: 200,
      json: {
        stats: { monthly_revenue: 125, total_products: 3, pending_orders: 1, unread_messages: 0 },
        payments: { net_collected: 125, pending_payments: 50, completed_refunds: 25, unreconciled_orders: 0 },
        period: { label: 'October 2026', start: '2026-10-01', end: '2026-10-31', basis: 'order_created_at' },
        recent_orders: [], recent_messages: [],
        ...dashboard,
      }
    });
  });

  await page.route('**/api/admin/stats/top-products', async route => {
    await route.fulfill({
      status: 200,
      json: []
    });
  });

  await page.route('**/api/admin/products*', async route => {
    await route.fulfill({
      status: 200,
      json: { data: [], current_page: 1, last_page: 1, per_page: 20, total: 0 }
    });
  });

  await page.route('**/api/admin/product-category-list', async route => {
    await route.fulfill({
      status: 200,
      json: []
    });
  });
}

test('authenticated admin can open dashboard route', async ({ page }) => {
  await mockAdminApi(page);

  await page.goto('/admin');
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible({ timeout: 10000 });
  await expect(page.getByText('Admin Panel')).toBeVisible({ timeout: 10000 });
  await expect(page.getByRole('heading', { name: 'Payments · October 2026' })).toBeVisible();
  await expect(page.getByText('£125.00', { exact: true })).toBeVisible();
});

test('authenticated admin can open nested dashboard route', async ({ page }) => {
  await mockAdminApi(page);

  await page.goto('/admin/dashboard');
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible({ timeout: 10000 });
  await expect(page.getByText('Coming Soon')).toHaveCount(0);
  await expect(page.getByText('Net Collected', { exact: true })).toBeVisible();
  await expect(page.locator('#admin-sidebar a[aria-current="page"]')).toHaveText('Dashboard');
  await page.route('**/api/admin/portfolio-categories', route => route.fulfill({ json: [] }));
  await page.goto('/admin/portfolio-categories');
  await expect(page.locator('#admin-sidebar a[aria-current="page"]')).toHaveText('Portfolio Categories');
});

test('dashboard fits narrow phones with long customer names and collection statuses', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 720 });
  await mockAdminApi(page, {
    recent_orders: [{
      id: 1, order_number: 'ORD-12345678', customer_name: 'LongCustomerNameWithoutAnySpaces',
      created_at: '2026-10-23', total: '100.00', status: 'ready_for_collection',
    }],
    recent_messages: [{ id: 1, name: 'AnotherCustomerNameWithoutSpaces', subject: 'Delivery', created_at: '2026-10-24' }],
  });
  await page.goto('/admin');
  await expect(page.getByText('ready for collection')).toBeVisible();
  expect(await page.locator('main').evaluate(el => el.scrollWidth - el.clientWidth)).toBe(0);
});

test('product editor manages keyboard focus and protects edits on Escape', async ({ page }) => {
  await mockAdminApi(page);
  await page.goto('/admin/products');
  const add = page.getByRole('button', { name: 'Add Product' });
  await add.click();
  const editor = page.getByRole('dialog', { name: 'New Product' });
  await expect(editor.getByRole('button', { name: 'Close product editor' })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(editor).toHaveCount(0);
  await expect(add).toBeFocused();
  await add.click();
  const name = editor.getByRole('textbox', { name: 'Name', exact: true });
  await name.fill('Draft product');
  page.once('dialog', dialog => dialog.dismiss());
  await page.keyboard.press('Escape');
  await expect(name).toHaveValue('Draft product');
  page.once('dialog', dialog => dialog.accept());
  await page.keyboard.press('Escape');
  await expect(editor).toHaveCount(0);
});

test('a resolved message can be opened from the keyboard and retains its status', async ({ page }) => {
  await mockAdminApi(page);
  await page.route('**/api/admin/messages*', route => route.fulfill({ json: {
    data: [{ id: 1, name: 'Test Buyer', email: 'buyer@example.test', read: true, created_at: '2026-10-23',
      subject: 'Delivery', message: 'Test message', message_type: 'contact', request_status: 'resolved' }],
    current_page: 1, last_page: 1, per_page: 20, total: 1,
  } }));
  await page.goto('/admin/messages');
  const row = page.getByRole('button', { name: /Test Buyer.*Resolved/i });
  await expect(row.getByText('Resolved')).toHaveClass(/bg-green/);
  await row.press('Enter');
  await expect(row).toHaveAttribute('aria-pressed', 'true');
  await expect(page.getByRole('heading', { name: 'Test Buyer' })).toBeVisible();
});

test('authenticated admin can open products route', async ({ page }) => {
  await mockAdminApi(page);

  await page.goto('/admin/products');
  await expect(page.getByRole('heading', { name: 'Products' })).toBeVisible({ timeout: 10000 });
  await expect(page.getByRole('button', { name: /add product/i })).toBeVisible({ timeout: 10000 });
});

test('service thumbnails and editor previews use the current site for imported uploads', async ({ page }) => {
  await mockAdminApi(page);
  const upload = '/storage/uploads/fixture.jpg';
  const service = { id: 7, title: 'Filter Service', active: true, image: 'https://api-test.midiawork.com' + upload };
  await page.route('**/api/admin/services*', route => route.fulfill({ json: {
    data: [service], current_page: 1, last_page: 1, per_page: 20, total: 1,
  } }));
  await page.route('**/api/admin/services/7', route => route.fulfill({ json: service }));
  await page.route(`**${upload}`, route => route.fulfill({ path: 'public/logo.png' }));
  await page.goto('/admin/services');
  await expect(page.locator('main table img')).toHaveAttribute('src', upload);
  await page.getByRole('button', { name: 'Edit Filter Service' }).click();
  const preview = page.getByRole('dialog').getByAltText('Preview');
  await expect(page.getByLabel('Service Image')).toHaveAttribute('type', 'file');
  await expect(preview).toHaveAttribute('src', upload);
  await preview.evaluate((img: HTMLImageElement) => img.decode());
});

test('a narrow quote fits long text and stays closed after a delayed autosave', async ({ page }) => {
  await mockAdminApi(page);
  await page.setViewportSize({ width: 320, height: 720 });
  const quote = {
    id: 7, name: 'Test Buyer', email: 'purchasing.department@fabricationcompany.example.test',
    description: 'https://example.test/shop/long-category-name-with-product-dimensions', status: 'new', created_at: '2026-10-20',
  };
  await page.route('**/api/admin/quotes', route => route.fulfill({ json: [quote] }));
  let release!: () => void;
  const ready = new Promise<void>(resolve => { release = resolve; });
  await page.route('**/api/admin/quotes/7', async route => {
    await ready;
    await route.fulfill({ json: { ...quote, ...route.request().postDataJSON() } });
  });
  await page.goto('/admin/quotes');
  const view = page.getByRole('button', { name: 'View quote from Test Buyer' });
  await view.click();
  const editor = page.getByRole('dialog', { name: 'Quote from Test Buyer' });
  expect(await editor.evaluate(el => el.scrollWidth - el.clientWidth)).toBe(0);
  await editor.getByLabel('Customer Response').fill('Local test reply');
  const save = page.waitForRequest('**/api/admin/quotes/7', { timeout: 5000 });
  await page.keyboard.press('Escape');
  await expect(editor).toHaveCount(0);
  release();
  expect((await save).postDataJSON()).toEqual({ response_message: 'Local test reply' });
  await expect(page.getByText('Quote updated')).toBeVisible();
  await expect(editor).toHaveCount(0);
  await expect(view).toBeFocused();
});
