import { test, expect, API_BASE, loginAdmin } from './support/fixtures';

test.use({ trace: 'off' });

const admin = API_BASE.replace(/\/v1$/, '/admin');

test('a size goes through the original product editor, saves only a draft and returns to the originating view', async ({ page }) => {
  await loginAdmin(page.request);
  const created = await page.request.post(admin + '/products', { data: {
    name: 'Example extraction filter', product_code: 'CHANNEL-BF', price: '£16.00', active: true,
    image: '/images/baffle-filter.jpg', variant_mode: 'legacy',
    variants: [{option: 'Size', value: '495 mm', price: '£17.00'}, {option: 'Size', value: '445 mm', price: '£16.00'}],
  }});
  expect(created.status(), await created.text()).toBe(201);
  const product = await created.json();
  const item = product.variants[0];
  await page.goto('/admin/sales-channels?view=website');
  await expect(page.getByRole('heading', { name: 'Sales Channels' })).toBeVisible();
  await page.getByLabel('Search channel products').fill(item.sku);
  await page.getByRole('button', { name: 'Search products', exact: true }).click();
  const sku = page.getByRole('link', { name: item.sku, exact: true });
  await expect(page).toHaveURL(/search=CHANNEL-BF/);
  await expect(page.getByRole('region', {name: 'Channel products'}).getByRole('listitem')).toHaveCount(1);
  await expect(sku).toBeVisible();
  await sku.click();
  await expect(page).toHaveURL(new RegExp('/admin/products\\?edit=' + product.id + '&item=' + item.item_id));
  const editor = page.getByRole('dialog', { name: 'Edit Product' });
  const picker = editor.getByRole('combobox', { name: 'Product or size' });
  await expect(picker).toHaveValue(item.item_id);
  await expect(picker).toBeFocused();
  const overview = editor.getByRole('region', { name: 'Sales channels' });
  const allSizes = (channel: string) => overview.getByRole('checkbox', { name: `${channel} for all sizes`, exact: true });
  const variants = editor.locator('#product-variants');
  const offer = (sku: string, channel: string) => overview.getByRole('button', { name: `Offer ${sku} on ${channel}`, exact: true });
  const amazon = overview.getByLabel(`Amazon UK price in pounds for ${item.sku}`, { exact: true });
  const free = offer(item.sku, 'Google Shopping');
  const paid = offer(item.sku, 'Google Ads');
  const offers = overview.getByText('Marketplace prices and stock', { exact: true });
  await offers.click();
  await offer(item.sku, 'Amazon UK').click();
  await amazon.fill('22.80');
  await expect(paid).toHaveAttribute('aria-pressed', 'false');
  await free.click();
  await expect(paid).toHaveAttribute('aria-pressed', 'false');
  await paid.click();
  await expect(overview.getByRole('checkbox')).toHaveCount(4);
  for (const channel of ['Amazon UK', 'Google Shopping', 'Google Ads']) {
    await expect(allSizes(channel)).toBeChecked({ indeterminate: true });
  }
  await expect(allSizes('eBay UK')).not.toBeChecked();
  const allFree = allSizes('Google Shopping');
  const otherFree = offer(product.variants[1].sku, 'Google Shopping');
  await allFree.click();
  await expect(allFree).toBeChecked();
  await expect(free).toHaveAttribute('aria-pressed', 'true');
  await picker.selectOption(product.variants[1].item_id);
  await expect(otherFree).toHaveAttribute('aria-pressed', 'true');
  await allFree.uncheck();
  await expect(otherFree).toHaveAttribute('aria-pressed', 'false');
  await picker.selectOption(item.item_id);
  await expect(free).toHaveAttribute('aria-pressed', 'false');
  await expect(paid).toHaveAttribute('aria-pressed', 'true');
  await free.click();
  await expect(allFree).toBeChecked({ indeterminate: true });
  await expect(variants.getByLabel(/UK price in pounds|UK stock for|Offer /)).toHaveCount(0);
  await expect(overview.getByText('Shared stock', { exact: true })).toHaveCount(0);
  await expect(overview).not.toContainText('1/2');
  await expect(variants.getByLabel(`Website price in pounds for ${item.sku}`)).toHaveValue('17.00');
  const details = editor.getByText('Marketplace details and listing matches', { exact: true });
  await details.click();
  const category = editor.getByRole('button', { name: /Amazon UK category/ });
  await category.click();
  const chooser = page.getByRole('dialog', { name: 'Choose an Amazon UK category' });
  await chooser.getByRole('searchbox').fill('baffle');
  await chooser.getByRole('button', { name: /Cooker hood filters.*1350624031/ }).click();
  await expect(chooser).toHaveCount(0);
  await expect(category).toContainText('Cooker hood filters');
  await picker.selectOption(product.variants[1].item_id);
  for (const channel of ['Amazon UK', 'Google Shopping', 'Google Ads']) {
    await expect(offer(product.variants[1].sku, channel)).toHaveAttribute('aria-pressed', 'false');
  }
  await picker.selectOption(item.item_id);
  await expect(free).toHaveAttribute('aria-pressed', 'true');
  await expect(paid).toHaveAttribute('aria-pressed', 'true');
  await expect(amazon).toHaveValue('22.80');
  const saving = page.waitForResponse(r => r.request().method() === 'PUT' && r.url().endsWith('/admin/products/' + product.id));
  await editor.getByRole('button', { name: 'Save Product', exact: true }).click();
  const response = await saving;
  expect(response.status(), await response.text()).toBe(200);
  const sizes = (await response.json()).channel_items;
  const first = sizes.find(row => row.item_id === item.item_id);
  const other = sizes.find(row => row.item_id !== item.item_id);
  expect(first.preparation.amazon_category).toBe('1350624031');
  expect(other.preparation.amazon_category).toBeNull();
  expect(other.drafts).toEqual([]);
  expect(first.drafts)
    .toEqual(expect.arrayContaining([
      {channel:'amazon-uk', price_override_pence:2280},
      {channel:'google-shopping', price_override_pence:null}, {channel:'google-ads', price_override_pence:null},
    ]));
  await expect(page).toHaveURL(/sales-channels.*search=CHANNEL-BF/);
  await expect(sku).toBeFocused();
  const tab = (name: string) => page.getByRole('navigation', { name: 'Sales channels' }).getByRole('link', { name });
  await tab('Amazon UK').click();
  await expect(page.getByText('Draft', {exact:true})).toBeVisible();
  await expect(page.getByText('£22.80', {exact:true})).toBeVisible();
  await expect(page.getByText(/Count stock/)).toBeVisible();
  for (const name of [product.name, 'Edit ' + item.sku, 'Open image for ' + item.sku]) {
    await page.getByRole('link', {name, exact:true}).click();
    await expect(picker).toHaveValue(item.item_id);
    if (name === product.name) {
      await page.reload();
      await expect(picker).toHaveValue(item.item_id);
      await page.goBack();
    } else await editor.getByLabel('Close product editor').click();
    await expect(page).toHaveURL(/view=amazon-uk/);
  }
  await tab('Google Shopping').click();
  const google = page.getByRole('navigation', {name: 'Google Shopping options'});
  await expect(google.getByRole('link', {name:'Free listings'})).toHaveAttribute('aria-current', 'page');
  await expect(page.getByText('£17.00', {exact:true})).toBeVisible();
  await expect(page.getByRole('link', {name:'View orders'})).toHaveAttribute('href', /attribution=google_free/);
  await google.getByRole('link', {name:'Google Ads'}).click();
  await expect(tab('Google Shopping')).toHaveAttribute('aria-current', 'page');
  await expect(google.getByRole('link',{name:'Google Ads'})).toHaveAttribute('aria-current', 'page');
  await expect(page.getByText('Ad spend', {exact:true})).toBeVisible();
  await expect(page.getByText('Unavailable', {exact:true})).toHaveCount(2);
  await expect(page.getByRole('link', {name:'View orders'})).toHaveAttribute('href', /attribution=google_ads_shopping/);
  await expect(page.getByText('£17.00', {exact:true})).toBeVisible();
  await page.reload();
  await expect(sku).toBeVisible();
  await sku.click();
  await offers.click();
  await expect(free).toHaveAttribute('aria-pressed', 'true');
  await expect(allFree).toBeChecked({ indeterminate: true });
  await details.click();
  await expect(category).toContainText('Cooker hood filters');
  await expect(paid).toHaveAttribute('aria-pressed', 'true');
  await editor.getByLabel('Close product editor').click();
  await expect(page).toHaveURL(/view=google-ads/);
  await tab('eBay UK').click();
  await expect(page.getByText('No eBay UK drafts yet')).toBeVisible();
  await page.setViewportSize({ width: 390, height: 844 });
  await tab('Amazon UK').click();
  await expect(sku).toBeVisible();
  expect(await page.locator('main').evaluate(el => el.scrollWidth - el.clientWidth)).toBe(0);
  await page.goto('/admin/products?edit=' + product.id + '&item=missing&return=https://invalid.example');
  await expect(page.getByText(/This product or size is unavailable/)).toBeVisible();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page).toHaveURL(/^http:\/\/127.0.0.1:4323\/admin\/products/);
});

test('one product without sizes uses the same stock controls and keeps its original inventory identity', async ({ page }) => {
  await loginAdmin(page.request);
  // Fresh products require an option. Duplicate a seeded single item to exercise the legacy no-variant path.
  const duplicate = await page.request.post(admin + '/products/1/duplicate');
  expect(duplicate.status(), await duplicate.text()).toBe(201);
  const copy = await duplicate.json();
  const url = admin + '/products/' + copy.id;
  const setup = await page.request.put(url, { data: {
    name: 'Single test filter', product_code: 'CHANNEL-SINGLE', price: '£75.00', track_stock: false,
    item_id: copy.item_id, inventory_version: copy.inventory_version,
  } });
  expect(setup.status(), await setup.text()).toBe(200);
  const product = await setup.json();
  expect(product.variants).toBeNull();
  const editor = page.getByRole('dialog', { name: 'Edit Product' });
  const field = (label: string) => editor.getByLabel(label, { exact: true });
  const count = field(`Physical stock for ${product.sku}`);
  const amazon = field(`Amazon UK stock for ${product.sku}`);
  const ebay = field(`eBay UK stock for ${product.sku}`);
  await page.goto('/admin/products?edit=' + product.id);
  await field('eBay UK for all sizes').check();
  await field('Amazon UK for all sizes').check();
  await field('Google Shopping for all sizes').check();
  const offers = editor.getByText('Marketplace prices and stock', { exact: true });
  await offers.click();
  await expect(field('Amazon UK for all sizes')).toBeChecked();
  await expect(field('eBay UK for all sizes')).toBeChecked();
  await expect(amazon).toBeDisabled();
  await expect(ebay).toBeDisabled();
  await editor.getByRole('checkbox', { name: 'Track Stock', exact: true }).check();
  await count.fill('22');
  await expect(amazon).toHaveValue('22');
  await expect(ebay).toHaveValue('22');
  await amazon.fill('2');
  await count.fill('21');
  await expect(amazon).toHaveValue('2');
  await expect(ebay).toHaveValue('21');
  await field(`Website price in pounds for ${product.sku}`).fill('76.00');
  await expect(field(`Amazon UK price in pounds for ${product.sku}`)).toHaveValue('76.00');
  await field(`eBay UK price in pounds for ${product.sku}`).fill('80.50');
  const saving = page.waitForResponse(r => r.request().method() === 'PUT' && r.url().endsWith('/admin/products/' + product.id));
  await editor.getByRole('button', { name: 'Save Product', exact: true }).click();
  const response = await saving;
  expect(response.status(), await response.text()).toBe(200);
  const saved = await response.json();
  expect(saved).toMatchObject({ variants: null, item_id: copy.item_id, price: '£76.00', track_stock: true, stock_quantity: 21 });
  expect(saved.channel_items).toHaveLength(1);
  expect(saved.channel_items[0].stock_limits).toEqual({ amazon: 2, ebay: null });
  expect(saved.channel_items[0].drafts).toEqual(expect.arrayContaining([
    { channel: 'amazon-uk', price_override_pence: null },
    { channel: 'ebay-uk', price_override_pence: 8050 },
    { channel: 'google-shopping', price_override_pence: null },
  ]));
  await expect(editor).toHaveCount(0);
  await page.goto('/admin/products?edit=' + product.id);
  await offers.click();
  await expect(count).toHaveValue('21');
  await expect(amazon).toHaveValue('2');
  await expect(ebay).toHaveValue('21');
  await expect(field('Google Shopping for all sizes')).toBeChecked();
  await expect(field('Google Ads for all sizes')).not.toBeChecked();
});

test('channel orders keep their filters and open the existing order dialog without posting any actions', async ({ page }) => {
  await loginAdmin(page.request);
  const filters = {channel: 'website', attribution: 'google_free', from: '2026-03-23', through: '2026-03-29'};
  const order = { id: 701, order_channel: 'website', order_attribution: 'google_free', order_number: 'ORDER-701',
    status: 'processing', payment_status: 'paid', total: '17.00', items: [], created_at: '2026-03-28',
    shipping_provider: 'dpd', tracking_number: 'TRACK', shipping_shipment_id: 'TEST', shipping_status: 'pre_transit' };
  const writes: string[] = [];
  await page.route('**/api/admin/sales-channels/google-shopping*', r => r.fulfill({json: {
    view: 'google-shopping', as_of: '2026-03-29T12:00:00Z', connected: false, items: [], total: 0, page: 1, last_page: 1,
    item_count: 0, product_count: 0, live_count: 0, orders: { total: 1, sales_pence: 1700, awaiting_dispatch: 1,
      unreconciled: 0, filters, recent: [{ id: 701, number: 'ORDER-701', date: '2026-03-28', total_pence: 1700, status: 'processing' }] },
  }}));
  await page.route('**/api/admin/orders**', r => {
    const url = new URL(r.request().url());
    if (r.request().method() !== 'GET') writes.push(url.pathname);
    if (url.pathname.endsWith('/orders')) {
      for (const [key, value] of Object.entries(filters)) expect(url.searchParams.get(key)).toBe(value);
      return r.fulfill({ json: { data: [order], total: 1, last_page: 1 } });
    }
    return r.fulfill({json: order});
  });
  await page.goto('/admin/sales-channels?view=google-shopping');
  await page.getByRole('link', { name: /ORDER-701/ }).click();
  const dialog = page.getByRole('dialog', {name:'Order #ORDER-701'});
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText('Website');
  await expect(dialog).toContainText('Google free listings');
  await dialog.getByLabel('Close order').click();
  await page.getByRole('link', {name: 'View orders'}).click();
  await expect(page.getByLabel('Sales channel', {exact:true})).toHaveValue('google_free');
  await page.getByRole('button', {name:'ORDER-701', exact:true}).click();
  await expect(dialog).toBeVisible();
  await page.reload();
  await expect(dialog).toBeVisible();
  await dialog.getByLabel('Close order').click();
  await expect(page).not.toHaveURL(/order=701/);
  await expect(page.getByLabel('Sales channel', {exact:true})).toHaveValue('google_free');
  expect(writes).toEqual([]);
});

test('the visible channel filter matches the origin in the normal order dialog for each source', async ({page}) => {
  await loginAdmin(page.request);
  const sources = [
    ['website', 'Website', 'website', '', 'Website'],
    ['amazon-uk', 'Amazon UK', 'amazon-uk', '', 'Amazon UK'],
    ['ebay-uk', 'eBay UK', 'ebay-uk', '', 'eBay UK'],
    ['google-ads', 'Google Ads', 'website', 'google_ads_shopping', 'Google Ads'],
    ['google_free', 'Google free listings', 'website', 'google_free', 'Google free listings'],
  ];
  const rows = sources.map(([, , channel, attribution], index) => ({
    id: 910 + index, order_channel: channel, order_attribution: attribution || null,
    order_number: 'TEST-' + (910 + index), total: '17.00', status: 'processing', payment_status: 'paid',
    fulfilment_owner:'seller', created_at:'2026-12-21T10:00:00Z', items: [],
  }));
  await page.route('**/api/admin/orders**', route => {
    const url = new URL(route.request().url());
    if (route.request().method() !== 'GET') throw Error('Opening an order must not post any changes.');
    if (url.pathname.endsWith('/orders')) {
      const channel = url.searchParams.get('channel');
      const referral = url.searchParams.get('attribution');
      const data = rows.filter(row => (!channel || row.order_channel === channel) &&
        (!referral || row.order_attribution === referral));
      return route.fulfill({json:{data, total:data.length, last_page:1}});
    }
    return route.fulfill({json: rows.find(row => url.pathname.endsWith('/' + row.id))});
  });
  await page.goto('/admin/orders');
  const select = page.getByRole('combobox', {name: 'Sales channel'});
  await expect(select).toBeVisible();
  await expect(page.locator('label').filter({hasText: 'Sales channel'}).first()).toBeVisible();
  for (const [index, [value, , channel, attribution, label]] of sources.entries()) {
    await select.selectOption(value);
    const number = rows[index].order_number;
    const row = page.getByRole('row').filter({hasText:number});
    await expect(row).toContainText(label);
    await expect(page.locator('tbody tr')).toHaveCount(attribution ? 1 : rows.filter(r => r.order_channel === channel).length);
    await row.getByRole('button', {name: 'View order ' + number}).click();
    const dialog = page.getByRole('dialog',{name:'Order #' + number});
    await expect(dialog).toContainText('Sales channel');
    await expect(dialog).toContainText(label);
    if (attribution) await expect(dialog).toContainText('Website');
    await dialog.getByLabel('Close order').click();
    await expect(dialog).not.toBeVisible();
    await expect(select).toHaveValue(value);
  }
});

test('independent offers keep the right size, stock and price through shipping edits and a reload', async ({ page }) => {
  await loginAdmin(page.request);
  const created = await page.request.post(admin + '/products', { data: {
    name: 'Size matrix sink', product_code: 'CHANNEL-SINK', price: '£75.00', active: true,
    track_stock: true, variant_mode: 'legacy', image: '/images/baffle-filter.jpg',
    variant_table_columns: { dimension_unit: 'mm', size: [], general: [], combination: [] },
    variants: [
      { option: 'Size', value: '200 x 200 x 195mm', price: '£75.00', stock: 8, shipping_length_cm: 20, shipping_width_cm: 20, shipping_height_cm: 19.5 },
      { option: 'Size', value: '250 x 250 x 195mm', price: '£85.00', stock: 6, safety_stock: 1 },
      { option: 'Size', value: '300 x 200 x 195mm', price: '£85.00', stock: 4 },
    ],
  } });
  expect(created.status(), await created.text()).toBe(201);
  const product = await created.json();
  const [first, second, third] = product.variants;
  await page.goto('/admin/products');
  const edit = page.getByRole('button', { name: 'Edit Size matrix sink', exact: true });
  await edit.click();
  const editor = page.getByRole('dialog', { name: 'Edit Product' });
  const field = (label: string) => editor.getByLabel(label, { exact: true });
  const offer = (sku: string, channel: string) => field(`Offer ${sku} on ${channel} UK`);
  const stock = (sku: string, channel: string) => field(`${channel} UK stock for ${sku}`);
  const price = (sku: string, channel: string) => field(`${channel} UK price in pounds for ${sku}`);
  const content = editor.locator('#product-variants');
  const picker = editor.getByRole('combobox', { name: 'Product or size' });
  const offers = editor.getByText('Marketplace prices and stock', { exact: true });
  const firstRow = content.getByRole('group', { name: `Shipping for ${first.sku}`, exact: true });
  await expect(content.getByRole('tab')).toHaveCount(0);
  await expect(firstRow.getByLabel('Length (mm)')).toHaveValue('200');
  await expect(content.getByLabel(`Physical stock for ${first.sku}`, { exact: true })).toHaveValue('8');
  await offers.click();
  await picker.selectOption(first.item_id);
  await offer(first.sku, 'Amazon').click();
  await offer(first.sku, 'eBay').click();
  await expect(stock(first.sku, 'Amazon')).toHaveValue('8');
  await expect(stock(first.sku, 'eBay')).toHaveValue('8');
  await expect(price(first.sku, 'Amazon')).toHaveValue('75.00');
  await price(first.sku, 'Amazon').fill('89.99');
  await price(first.sku, 'eBay').fill('84.99');
  await stock(first.sku, 'Amazon').fill('2');
  await stock(first.sku, 'eBay').fill('3');
  const allAmazon = field('Amazon UK for all sizes');
  await allAmazon.click();
  await expect(stock(first.sku, 'Amazon')).toHaveValue('2');
  await picker.selectOption(second.item_id);
  await expect(offer(second.sku, 'Amazon')).toHaveAttribute('aria-pressed', 'true');
  await picker.selectOption(third.item_id);
  await expect(offer(third.sku, 'Amazon')).toHaveAttribute('aria-pressed', 'true');
  await offer(third.sku, 'Amazon').click();
  await expect(allAmazon).toBeChecked({ indeterminate: true });
  await offer(third.sku, 'eBay').click();
  await picker.selectOption(second.item_id);
  await stock(second.sku, 'Amazon').fill('20');
  await expect(stock(second.sku, 'Amazon')).toHaveValue('5');
  await editor.getByRole('button', { name: `Use all available stock for Amazon UK · ${second.sku}` }).click();
  await field(`Physical stock for ${second.sku}`).fill('10');
  await expect(stock(second.sku, 'Amazon')).toHaveValue('9');
  await picker.selectOption(third.item_id);
  await expect(price(third.sku, 'eBay')).toHaveValue('85.00');
  await stock(third.sku, 'eBay').fill('0');
  await expect(firstRow.getByLabel('Length (mm)')).toHaveValue('200');
  await firstRow.getByLabel('Weight (kg)').fill('2.45');
  await field(`Own parcel for ${first.sku}`).check();
  await picker.selectOption(first.item_id);
  await expect(price(first.sku, 'Amazon')).toHaveValue('89.99');
  await expect(price(first.sku, 'eBay')).toHaveValue('84.99');
  await expect(editor.getByRole('region', { name: 'Sales channels' })).not.toContainText('2/3');
  const saving = page.waitForResponse(r => r.request().method() === 'PUT' && r.url().endsWith('/admin/products/' + product.id));
  await editor.getByRole('button', { name: 'Save Product', exact: true }).click();
  const response = await saving;
  expect(response.status(), await response.text()).toBe(200);
  const saved = await response.json();
  expect(saved.variants[0]).toMatchObject({ item_id: first.item_id, stock: 8, shipping_weight_kg: 2.45, ships_separately: true });
  expect(saved.variants[1]).toMatchObject({ item_id: second.item_id, stock: 10 });
  expect(saved.variants[2]).toMatchObject({ item_id: third.item_id, stock: 4 });
  await expect(editor).toHaveCount(0);
  await page.reload();
  await edit.click();
  await offers.click();
  await picker.selectOption(first.item_id);
  await expect(price(first.sku, 'Amazon')).toHaveValue('89.99');
  await expect(price(first.sku, 'eBay')).toHaveValue('84.99');
  await expect(stock(first.sku, 'Amazon')).toHaveValue('2');
  await expect(stock(first.sku, 'eBay')).toHaveValue('3');
  await picker.selectOption(second.item_id);
  await expect(stock(second.sku, 'Amazon')).toHaveValue('9');
  await expect(offer(second.sku, 'eBay')).toHaveAttribute('aria-pressed', 'false');
  await picker.selectOption(third.item_id);
  await expect(stock(third.sku, 'eBay')).toHaveValue('0');
  await expect(offer(third.sku, 'Amazon')).toHaveAttribute('aria-pressed', 'false');
  await picker.selectOption(first.item_id);
  await page.setViewportSize({ width: 390, height: 844 });
  expect(await content.evaluate(el => el.scrollWidth - el.clientWidth)).toBe(0);
  await expect(price(first.sku, 'Amazon')).toHaveValue('89.99');
  expect(await editor.evaluate(el => el.scrollWidth - el.clientWidth)).toBe(0);
  await expect(firstRow.getByLabel('Length (mm)')).toHaveValue('200');
  await expect(field(`Own parcel for ${first.sku}`)).toBeChecked();
  await expect(firstRow.getByLabel('Weight (kg)')).toHaveValue('2.45');
});
