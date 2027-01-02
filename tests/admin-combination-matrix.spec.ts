import type { Locator, Page } from '@playwright/test';
import { test, expect, hydrated, loginAdmin } from './support/fixtures';

test.use({ trace: 'off' });

const products = '/api/admin/products';
const dialog = (page: Page) => page.getByRole('dialog', { name: /^(New|Edit) Product$/ });
const button = (scope: Locator, name: string) => scope.getByRole('button', { name, exact: true });
const shipping = (scope: Locator) => scope.getByRole('group', { name: /^Shipping for / });
const price = (row: Locator) => row.getByLabel(/^Website price in pounds for /);
const stock = (row: Locator) => row.getByLabel(/^Physical stock for /);

async function save(page: Page, id?: number) {
  const url = id ? products + '/' + id : products;
  const response = page.waitForResponse(r => r.request().method() === (id ? 'PUT' : 'POST') && r.url().endsWith(url));
  await button(dialog(page), 'Save Product').click();
  const saved = await response;
  expect(saved.status(), await saved.text()).toBe(id ? 200 : 201);
  await expect(dialog(page)).toHaveCount(0);
  return saved.json();
}

async function reopen(page: Page, id: number) {
  const response = page.waitForResponse(r => r.request().method() === 'GET' && r.url().endsWith(products + '/' + id));
  await page.goto('/admin/products?edit=' + id);
  const loaded = await response;
  expect(loaded.status(), await loaded.text()).toBe(200);
  await expect(dialog(page)).toBeVisible();
  return loaded.json();
}

async function addSize(editor: Locator, length: number, value: number, quantity: number) {
  await button(editor, 'Add size').click();
  const draft = editor.getByRole('group', { name: 'Shipping for new size', exact: true });
  await draft.getByLabel('Length (cm)').fill(String(length));
  await draft.getByLabel('Width (cm)').fill('20');
  await draft.getByLabel('Height (cm)').fill('5');
  await draft.getByLabel('Weight (kg)').fill('2');
  await price(draft).fill(String(value));
  await stock(draft).fill(String(quantity));
  await button(editor, 'Save size').click();
  await expect(draft).toHaveCount(0);
}

async function combinations(editor: Locator) {
  const summary = editor.locator('summary').filter({ hasText: /^Combinations/ });
  await expect(summary).toBeVisible();
  if (!await summary.evaluate(node => node.parentElement?.hasAttribute('open'))) await summary.click();
  return summary;
}

async function addAttribute(editor: Locator, name: string, options = '') {
  await combinations(editor);
  await button(editor, 'Add Combination').click();
  const attribute = editor.getByLabel('Attribute name', { exact: true });
  const values = editor.getByLabel('Options', { exact: true });
  await expect(attribute).toHaveValue('');
  await expect(values).toHaveValue('');
  await attribute.fill(name);
  if (options) await values.fill(options);
  await button(editor, 'Save attribute').click();
  await expect(attribute).toBeHidden();
}

test('sizes expand into independently priced and stocked combinations on the admin and shop pages', async ({ page }) => {
  await loginAdmin(page.request);
  await page.goto('/admin/products');
  const add = page.getByRole('button', { name: 'Add Product', exact: true });
  const editor = dialog(page);
  const tracking = editor.getByRole('checkbox', { name: 'Track Stock', exact: true });
  await add.click();
  await expect(tracking).toBeChecked();
  await tracking.uncheck();
  await button(editor, 'Cancel').click();
  await add.click();
  await expect(tracking).toBeChecked();
  await expect(editor.getByRole('radio', { name: /Simple option lists|Combination matrix/ })).toHaveCount(0);
  await editor.getByLabel('Name', { exact: true }).fill('Custom panel');
  await editor.getByLabel('Product Code (SKU)', { exact: true }).fill('CUSTOM-PANEL');
  await addSize(editor, 10, 100, 1);
  await addSize(editor, 15, 110, 2);
  await addAttribute(editor, 'Tone', 'Red, Blue');
  await expect(shipping(editor)).toHaveCount(4);
  const summary = await combinations(editor);
  await summary.click();
  await expect(button(editor, 'Add Combination')).toBeHidden();
  await expect(shipping(editor)).toHaveCount(4);

  const rows = [
    { tone: 'Red', index: 0, length: 10, value: 100, quantity: 1 },
    { tone: 'Red', index: 1, length: 15, value: 110, quantity: 2 },
    { tone: 'Blue', index: 0, length: 10, value: 120, quantity: 3 },
    { tone: 'Blue', index: 1, length: 15, value: 190, quantity: 4 },
  ];
  for (const { tone, index, length, value, quantity } of rows) {
    const row = editor.getByRole('region', { name: tone, exact: true }).nth(index);
    await expect(row.getByLabel('Length (cm)')).toHaveValue(String(length));
    if (tone === 'Blue') await expect(stock(row)).toHaveValue('0');
    await price(row).fill(String(value));
    await stock(row).fill(String(quantity));
  }

  const created = await save(page);
  expect(created).toMatchObject({ track_stock: true, variant_mode: 'combination', price: '£100.00', stock_quantity: 10 });
  expect(created.variants).toHaveLength(4);
  expect(new Set(created.variants.map(row => row.item_id)).size).toBe(4);
  expect(new Set(created.variants.map(row => row.sku)).size).toBe(4);
  expect(new Set(created.variants.map(row => row.size_group)).size).toBe(2);
  const reopened = await reopen(page, created.id);
  expect(reopened.variants).toHaveLength(4);
  await expect(tracking).toBeChecked();
  for (const { tone, length, value, quantity } of rows) {
    const saved = created.variants.find(row => row.attributes.Tone === tone && row.shipping_length_cm === length);
    expect(saved).toMatchObject({
      attributes: { Tone: tone, Size: expect.any(String) }, price: '£' + value.toFixed(2), stock: quantity,
      item_id: expect.any(String), sku: expect.any(String),
    });
    expect(reopened.variants).toContainEqual(expect.objectContaining({
      attributes: saved.attributes, price: saved.price, stock: quantity, item_id: saved.item_id, sku: saved.sku,
    }));
    const row = editor.getByRole('group', { name: 'Shipping for ' + saved.sku, exact: true });
    await expect(price(row)).toHaveValue(value.toFixed(2));
    await expect(stock(row)).toHaveValue(String(quantity));
  }

  await page.goto('/shop/' + created.slug);
  await hydrated(page);
  for (const row of reopened.variants) {
    await page.locator('#variant-Size').selectOption(row.attributes.Size);
    await page.locator('#variant-Tone').selectOption(row.attributes.Tone);
    await expect(page.getByText(row.price, { exact: true }).first()).toBeVisible();
  }
});

test('custom attributes can wait for options and expand existing sizes without copying inventory', async ({ page }) => {
  await loginAdmin(page.request);
  const response = await page.request.post(products, { data: {
    product_code: 'CUSTOM-EXISTING', name: 'Existing sizes', price: '£100.00',
    active: true, track_stock: true, variant_mode: 'legacy',
    variants: [
      { option: 'Size', value: 'Small', price: '£100.00', stock: 6, safety_stock: 1 },
      { option: 'Size', value: 'Large', price: '£110.00', stock: 8, safety_stock: 2 },
    ],
  } });
  expect(response.status(), await response.text()).toBe(201);
  const product = await response.json();
  const editor = dialog(page);
  await reopen(page, product.id);
  await addAttribute(editor, 'Tone');
  const pending = await save(page, product.id);
  expect(pending.variant_mode).toBe('legacy');
  expect(pending.variant_table_columns.pending_attributes).toEqual(['Tone']);
  expect(pending.variants).toHaveLength(2);

  await reopen(page, product.id);
  await combinations(editor);
  await button(editor, 'Edit options').click();
  await expect(editor.getByLabel('Attribute name', { exact: true })).toHaveValue('Tone');
  await editor.getByLabel('Options', { exact: true }).fill('Red, Blue');
  await button(editor, 'Save changes').click();
  await expect(shipping(editor)).toHaveCount(4);
  await addAttribute(editor, 'Grade', 'Standard, Premium');
  await expect(shipping(editor)).toHaveCount(8);
  const result = await save(page, product.id);
  expect(result.variants).toHaveLength(8);
  expect(result.variant_table_columns.pending_attributes ?? []).toEqual([]);
  for (const { item_id, sku, stock, safety_stock, price, value } of product.variants) {
    expect(result.variants).toContainEqual(expect.objectContaining({
      item_id, sku, stock, safety_stock, price, attributes: { Tone: 'Red', Grade: 'Standard', Size: value },
    }));
    for (const [Tone, Grade] of [['Red', 'Premium'], ['Blue', 'Standard'], ['Blue', 'Premium']]) {
      expect(result.variants).toContainEqual(expect.objectContaining({
        price, stock: 0, safety_stock: 0, attributes: { Tone, Grade, Size: value },
      }));
    }
  }
});

test('a cloned combination keeps channels but uses its own price, stock and measurements', async ({ page }) => {
  await loginAdmin(page.request);
  const created = await page.request.post(products, { data: {
    product_code: 'CLONE-SINK', name: 'Clone test sink', active: true, track_stock: true,
    price: '£651.00', variant_mode: 'combination', variant_options: ['Size', 'Tone'],
    variants: [{
      attributes: { Size: 'Small', Tone: 'Red' }, price: '£651.00', stock: 1,
      shipping_length_cm: 10, shipping_width_cm: 10, shipping_height_cm: 5, shipping_weight_kg: 2,
    }],
    initial_channels: [
      { channel: 'amazon-uk', price_override_pence: 67995 }, { channel: 'ebay-uk' }, { channel: 'google-shopping' },
    ],
  } });
  expect(created.status(), await created.text()).toBe(201);
  const product = await created.json();
  const editor = dialog(page);
  const original = shipping(editor).first();
  const copy = shipping(editor).nth(1);
  const parcel = (row: Locator) => row.getByLabel(/^Own parcel for /);
  const channel = (name: string) => editor.getByRole('checkbox', { name: name + ' for all sizes', exact: true });
  await reopen(page, product.id);
  await expect(channel('Amazon UK')).toBeChecked();
  await expect(channel('eBay UK')).toBeChecked();
  await expect(channel('Google Shopping')).toBeChecked();
  await expect(channel('Google Ads')).not.toBeChecked();
  await channel('Google Ads').check();
  await channel('Google Ads').uncheck();
  await expect(editor.getByRole('heading', { name: 'Sales channels' })).toHaveCount(1);
  await expect(editor.getByRole('region', { name: 'Sizes & variants' }).getByText('Amazon UK')).toHaveCount(0);

  await parcel(original).check();
  await button(editor, 'Clone').click();
  await expect(price(copy)).toHaveValue('651.00');
  await expect(stock(copy)).toHaveValue('0');
  await expect(parcel(copy)).toBeChecked();
  await copy.getByLabel('Measurement unit').selectOption('mm');
  await expect(copy.getByLabel('Length (mm)')).toHaveValue('100');
  await copy.getByLabel('Length (mm)').fill('150');
  await copy.getByLabel('Weight (kg)').fill('3.25');
  await price(copy).fill('700.00');
  await stock(copy).fill('3');
  await parcel(copy).uncheck();
  await expect(original.getByLabel('Length (cm)')).toHaveValue('10');
  await expect(original.getByLabel('Weight (kg)')).toHaveValue('2');
  await expect(parcel(original)).toBeChecked();
  await expect(stock(original)).toHaveValue('1');

  await copy.getByRole('button', { name: /^Delete / }).click();
  await button(editor.getByRole('group', { name: 'Confirm deletion' }), 'Delete').click();
  await expect(shipping(editor)).toHaveCount(1);
  await button(editor, 'Undo').click();
  await expect(copy.getByLabel('Length (mm)')).toHaveValue('150');
  const result = await save(page, product.id);
  expect(result.variants).toHaveLength(2);
  const [source, added] = result.variants;
  expect(source).toMatchObject({
    item_id: product.variants[0].item_id, sku: product.variants[0].sku, price: '£651.00', stock: 1,
    shipping_weight_kg: 2, shipping_length_cm: 10, ships_separately: true,
  });
  expect(added).toMatchObject({
    item_id: expect.any(String), sku: expect.any(String), attributes: { Tone: 'Red' }, price: '£700.00', stock: 3,
    dimension_unit: 'mm', shipping_weight_kg: 3.25, shipping_length_cm: 15, ships_separately: false,
  });
  expect(added.attributes.Size).not.toBe(source.attributes.Size);
  expect(added.item_id).not.toBe(source.item_id);
  expect(added.sku).not.toBe(source.sku);
  for (const row of [source, added]) {
    const item = result.channel_items.find(item => item.item_id === row.item_id);
    expect(item.drafts).toHaveLength(3);
    expect(item.drafts).toEqual(expect.arrayContaining([
      { channel: 'amazon-uk', price_override_pence: row.item_id === source.item_id ? 67995 : null },
      { channel: 'ebay-uk', price_override_pence: null },
      expect.objectContaining({ channel: 'google-shopping' }),
    ]));
  }
  const clonedOffer = result.channel_items.find(item => item.item_id === added.item_id);
  expect(clonedOffer.website_price_pence).toBe(70000);
  expect(clonedOffer.stock_limits).toEqual({ amazon: null, ebay: null });
  expect(clonedOffer.preparation).toMatchObject({ amazon_allocated: 3, ebay_allocated: 3 });

  await page.setViewportSize({ width: 1110, height: 840 });
  await reopen(page, product.id);
  await expect(original.getByLabel('Length (cm)')).toHaveValue('10');
  await expect(copy.getByLabel('Length (mm)')).toHaveValue('150');
  await expect(copy.getByLabel('Weight (kg)')).toHaveValue('3.25');
  await expect(parcel(copy)).not.toBeChecked();
  const toggle = editor.getByRole('button', { name: /^Size & weight/ }).nth(1);
  await toggle.click();
  await expect(shipping(editor)).toHaveCount(1);
  await toggle.click();
  await copy.scrollIntoViewIfNeeded();
  const remove = copy.getByRole('button', { name: /^Delete / });
  await expect(remove).toBeInViewport();
  const controls = [copy.getByLabel('Length (mm)'), copy.getByLabel('Weight (kg)'), price(copy), stock(copy), remove];
  const boxes = await Promise.all(controls.map(control => control.boundingBox()));
  for (let i = 1; i < boxes.length; i++) {
    expect(boxes[i]!.x).toBeGreaterThan(boxes[i - 1]!.x);
    expect(Math.abs(boxes[i]!.y - boxes[0]!.y)).toBeLessThan(2);
  }

  // The local suite shares a database. Leave no marketplace drafts for other tests.
  const cleanup = await page.request.put(products + '/' + product.id, { data: {
    ...result, channel_changes: result.channel_items.flatMap(item =>
      item.drafts.map(draft => ({ item_id: item.item_id, channel: draft.channel, selected: false }))),
  } });
  expect(cleanup.status(), await cleanup.text()).toBe(200);
});
