import { test, expect, hydrated, loginAdmin } from './support/fixtures';

test.use({ trace: 'off' });

test('new products track stock and keep a separate price, count and SKU for each colour and size', async ({ page }) => {
  await loginAdmin(page.request);
  await page.goto('/admin/products');
  const add = page.getByRole('button', { name: 'Add Product', exact: true });
  const editor = page.getByRole('dialog', { name: /^(New|Edit) Product$/ });
  const tracking = editor.getByRole('checkbox', { name: 'Track Stock', exact: true });
  const field = (name: string) => editor.getByLabel(name, { exact: true });
  await add.click();
  await expect(tracking).toBeChecked();
  await tracking.uncheck();
  await editor.getByRole('button', { name: 'Cancel', exact: true }).click();
  await add.click();
  await expect(tracking).toBeChecked();
  await field('Name').fill('Colour and size matrix test panel');
  await field('Product Code (SKU)').fill('MATRIX-PANEL');
  await editor.getByRole('radio', { name: /Combination matrix/ }).check();
  await field('Colour values').fill('Red, Blue');
  await field('Size values').fill('10X20X100, 10X20X150');
  await editor.getByRole('button', { name: 'Create 4 combinations', exact: true }).click();

  const rows = [
    { colour: 'Red', size: '10X20X100', price: 100, stock: 1 },
    { colour: 'Red', size: '10X20X150', price: 110, stock: 2 },
    { colour: 'Blue', size: '10X20X100', price: 120, stock: 3 },
    { colour: 'Blue', size: '10X20X150', price: 190, stock: 4 },
  ];
  for (const { colour, size, price, stock } of rows) {
    await field(`Price for ${colour} / ${size}`).fill(String(price));
    await field(`Stock for ${colour} / ${size}`).fill(String(stock));
  }
  const creating = page.waitForResponse(r => r.request().method() === 'POST' && r.url().endsWith('/api/admin/products'));
  await editor.getByRole('button', { name: 'Save Product', exact: true }).click();
  const response = await creating;
  expect(response.status(), await response.text()).toBe(201);
  const created = await response.json();
  expect(created).toMatchObject({ track_stock: true, variant_mode: 'combination', price: '£100.00', stock_quantity: 10 });
  expect(created.variants).toHaveLength(4);
  expect(new Set(created.variants.map(row => row.item_id)).size).toBe(4);
  expect(new Set(created.variants.map(row => row.sku)).size).toBe(4);
  await expect(editor).toHaveCount(0);

  const loading = page.waitForResponse(r => r.request().method() === 'GET' && r.url().endsWith('/api/admin/products/' + created.id));
  await page.goto('/admin/products?edit=' + created.id);
  const loaded = await loading;
  expect(loaded.status(), await loaded.text()).toBe(200);
  const reopened = await loaded.json();
  expect(reopened.variants).toHaveLength(4);
  await expect(tracking).toBeChecked();
  for (const { colour, size, price, stock } of rows) {
    const attributes = { Colour: colour, Size: size };
    const saved = created.variants.find(row => row.attributes.Colour === colour && row.attributes.Size === size);
    expect(saved).toMatchObject({
      attributes, price: '£' + price.toFixed(2), stock, item_id: expect.any(String), sku: expect.any(String),
    });
    expect(reopened.variants).toContainEqual(expect.objectContaining({
      attributes, price: saved.price, stock, item_id: saved.item_id, sku: saved.sku,
    }));
    await expect(field(`Price for ${colour} / ${size}`)).toHaveValue(price.toFixed(2));
    await expect(field(`Stock for ${colour} / ${size}`)).toHaveValue(String(stock));
  }

  await page.goto('/shop/' + created.slug);
  await hydrated(page);
  for (const { colour, size, price } of rows) {
    await page.locator('#variant-Colour').selectOption(colour);
    await page.locator('#variant-Size').selectOption(size);
    await expect(page.getByText('£' + price.toFixed(2), { exact: true }).first()).toBeVisible();
  }
});

test('adding colours to existing sizes preserves original SKUs and avoids copying stock', async ({ page }) => {
  await loginAdmin(page.request);
  const response = await page.request.post('/api/admin/products', { data: {
    product_code: 'MATRIX-EXISTING', name: 'Existing size matrix test', price: '£100.00',
    active: true, track_stock: true, variant_mode: 'legacy',
    variants: [
      { option: 'Size', value: '10X20X100', price: '£100.00', stock: 6 },
      { option: 'Size', value: '10X20X150', price: '£110.00', stock: 8 },
    ],
  } });
  expect(response.status(), await response.text()).toBe(201);
  const product = await response.json();
  await page.goto('/admin/products?edit=' + product.id);
  const editor = page.getByRole('dialog', { name: 'Edit Product' });
  await editor.getByRole('radio', { name: /Combination matrix/ }).check();
  await editor.getByLabel('Colour for existing sizes').fill('Red');
  await editor.getByRole('button', { name: 'Create colour matrix' }).click();
  await editor.getByRole('button', { name: 'Add values' }).click();
  await editor.getByLabel('Colour values').fill('Blue');
  await editor.getByRole('button', { name: 'Add 2 combinations' }).click();
  await editor.getByLabel('Price for Blue / 10X20X100').fill('120');
  const save = editor.getByRole('button', { name: 'Save Product', exact: true });
  await save.click();
  await expect(editor.getByRole('alert').filter({ hasText: 'Blue / 10X20X150' })).toBeVisible();
  await editor.getByLabel('Price for Blue / 10X20X150').fill('190');
  const saving = page.waitForResponse(r => r.request().method() === 'PUT' && r.url().endsWith('/api/admin/products/' + product.id));
  await save.click();
  const saved = await saving;
  expect(saved.status(), await saved.text()).toBe(200);
  const result = await saved.json();
  expect(result.variants).toHaveLength(4);
  for (const original of product.variants) {
    const { item_id, sku, stock, price, value } = original;
    expect(result.variants).toContainEqual(expect.objectContaining({
      item_id, sku, stock, price, attributes: { Colour: 'Red', Size: value },
    }));
    expect(result.variants).toContainEqual(expect.objectContaining({
      stock: 0, attributes: { Colour: 'Blue', Size: value },
    }));
  }
});
