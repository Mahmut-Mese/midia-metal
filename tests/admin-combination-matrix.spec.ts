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
  const matrix = editor.getByRole('button', { name: 'Price matrix', exact: true });
  await matrix.click();
  await expect(editor.getByRole('table', { name: 'Prices, stock and shipping by size' })).toBeVisible();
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

test('cloning a combination copies stock and editable offers into a separate SKU', async ({ page }) => {
  await loginAdmin(page.request);
  const created = await page.request.post('/api/admin/products', { data: {
    product_code: 'CLONE-SINK', name: 'Clone test sink', active: true, track_stock: true,
    price: '£651.00', variant_mode: 'combination', variant_options: ['Colour', 'Type'],
    variants: [{ attributes: { Colour: 'red', Type: 'xx' }, price: '£651.00', stock: 1 }],
    initial_channels: [
      { channel: 'amazon-uk', price_override_pence: 67995 }, { channel: 'ebay-uk' }, { channel: 'google-shopping' },
    ],
  } });
  expect(created.status(), await created.text()).toBe(201);
  const product = await created.json();
  const editor = page.getByRole('dialog', { name: 'Edit Product' });
  const open = () => page.goto('/admin/products?edit=' + product.id);
  const table = editor.getByRole('table', { name: 'Prices, stock and shipping by size' });
  const shipping = (name: string) => table.getByRole('group', { name: 'Shipping for ' + name, exact: true });
  const originalParcel = shipping(product.variants[0].sku);
  const clone = page.getByRole('button', { name: 'Clone', exact: true });
  const rows = table.getByRole('row').filter({ has: clone });
  const original = rows.first();
  const copy = rows.nth(1);
  await open();
  await editor.getByLabel('Measurement unit').selectOption('mm');
  await originalParcel.getByLabel('Weight (kg)').fill('2');
  await originalParcel.getByLabel('Length (mm)').fill('100');
  await originalParcel.getByLabel(/^Own parcel for /).check();
  await original.getByLabel(/^eBay UK stock for /).fill('0');
  await original.getByLabel(/^eBay UK stock for /).fill('1');
  await expect(original.getByText('Cap 1', { exact: true })).toBeVisible();
  await original.getByRole('button', { name: 'Clone', exact: true }).click();
  await expect(copy.getByLabel('Colour', { exact: true })).toHaveValue('red');
  await expect(copy.getByLabel('Type', { exact: true })).toHaveValue('xx');
  await expect(copy.getByLabel(/^Website price in pounds for /)).toHaveValue('651.00');
  await expect(copy.getByLabel(/^Physical stock for /)).toHaveValue('1');
  for (const channel of ['Amazon UK', 'eBay UK', 'Google Shopping']) {
    await expect(copy.getByRole('checkbox', { name: new RegExp(' on ' + channel + '$') })).toBeChecked();
  }
  await expect(copy.getByRole('checkbox', { name: / on Google Ads$/ })).not.toBeChecked();
  await expect(copy.getByLabel(/^Amazon UK price in pounds for /)).toHaveValue('679.95');
  await expect(copy.getByLabel(/^eBay UK price in pounds for /)).toHaveValue('651.00');
  await expect(copy.getByText('Cap 1', { exact: true })).toBeVisible();
  const cloneParcel = shipping('Row 2');
  await expect(cloneParcel.getByLabel('Weight (kg)')).toHaveValue('2');
  await expect(cloneParcel.getByLabel('Length (mm)')).toHaveValue('100');
  await expect(cloneParcel.getByLabel(/^Own parcel for /)).toBeChecked();

  await copy.getByLabel('Type', { exact: true }).fill('xy');
  await copy.getByLabel('Type', { exact: true }).blur();
  await copy.getByLabel(/^Website price in pounds for /).fill('700.00');
  await copy.getByLabel(/^Physical stock for /).fill('3');
  await cloneParcel.getByLabel('Length (mm)').fill('150');
  await cloneParcel.getByLabel(/^Own parcel for /).uncheck();
  await expect(originalParcel.getByLabel('Length (mm)')).toHaveValue('100');
  await expect(originalParcel.getByLabel(/^Own parcel for /)).toBeChecked();
  await copy.getByRole('checkbox', { name: / on Google Shopping$/ }).uncheck();
  await expect(original.getByLabel('Type', { exact: true })).toHaveValue('xx');
  await expect(original.getByLabel(/^Physical stock for /)).toHaveValue('1');
  await expect(original.getByLabel(/^Website price in pounds for /)).toHaveValue('651.00');
  const saving = page.waitForResponse(r => r.request().method() === 'PUT' && r.url().endsWith('/api/admin/products/' + product.id));
  await editor.getByRole('button', { name: 'Save Product', exact: true }).click();
  const saved = await saving;
  expect(saved.status(), await saved.text()).toBe(200);
  const result = await saved.json();
  expect(result.variants).toHaveLength(2);
  const [source, added] = result.variants;
  expect(source).toMatchObject({
    item_id: product.variants[0].item_id, sku: product.variants[0].sku, stock: 1,
    shipping_weight_kg: 2, shipping_length_cm: 10, ships_separately: true,
  });
  expect(added).toMatchObject({
    item_id: expect.any(String), sku: expect.any(String), attributes: { Colour: 'red', Type: 'xy' }, price: '£700.00', stock: 3,
    shipping_weight_kg: 2, shipping_length_cm: 15, ships_separately: false,
  });
  expect(added.item_id).not.toBe(source.item_id);
  expect(added.sku).not.toBe(source.sku);
  await expect(editor).toHaveCount(0);
  await open();
  await expect(originalParcel.getByLabel('Length (mm)')).toHaveValue('100');
  await expect(shipping(added.sku).getByLabel('Length (mm)')).toHaveValue('150');
  await expect(shipping(added.sku).getByLabel(/^Own parcel for /)).not.toBeChecked();
  await expect(original.getByRole('checkbox', { name: / on Google Shopping$/ })).toBeChecked();
  await expect(copy.getByRole('checkbox', { name: / on Google Shopping$/ })).not.toBeChecked();
  await expect(copy.getByLabel(/^Amazon UK price in pounds for /)).toHaveValue('679.95');
  await expect(copy.getByLabel(/^eBay UK price in pounds for /)).toHaveValue('700.00');
  await expect(copy.getByLabel(/^Amazon UK stock for /)).toHaveValue('3');
  await expect(copy.getByLabel(/^eBay UK stock for /)).toHaveValue('1');

  await page.setViewportSize({ width: 1110, height: 840 });
  await originalParcel.getByLabel('Weight (kg)').scrollIntoViewIfNeeded();
  await expect(originalParcel.getByLabel(/^Own parcel for /)).toBeInViewport();
  await expect(original.getByRole('button', { name: 'Clone', exact: true })).toBeInViewport();

  // The browser suite shares one database. Leave no marketplace drafts for other tests.
  const cleanup = await page.request.put('/api/admin/products/' + product.id, { data: {
    ...result, channel_changes: result.channel_items.flatMap(item =>
      item.drafts.map(draft => ({ item_id: item.item_id, channel: draft.channel, selected: false }))),
  } });
  expect(cleanup.status(), await cleanup.text()).toBe(200);
});
