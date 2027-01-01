import { test, expect, API_BASE, loginAdmin } from './support/fixtures';

test.use({ trace: 'off' });

test('admin edits variant measurements without a product shipping panel and a mixed basket uses three carriers', async ({ page }) => {
  // The harness starts a fresh SQLite database and explicitly enables test shipping.
  // No developer catalogue or live carrier account is used by this regression.
  const adminApi = API_BASE.replace(/\/v1$/, '/admin');
  await loginAdmin(page.request);

  async function createProduct(name: string, shipping: Record<string, unknown>) {
    const response = await page.request.post(`${adminApi}/products`, { data: {
      name, product_code: name.toUpperCase().replaceAll(' ', '-'), price: '£10.00', active: true, image: '/images/baffle-filter.jpg',
      variant_mode: 'legacy', shipping_class: 'standard',
      shipping_weight_kg: 2, shipping_length_cm: 30, shipping_width_cm: 20, shipping_height_cm: 10,
      variants: [{ option: 'Size', value: 'Standard', price: '£10.00' }],
      ...shipping,
    } });
    expect(response.status(), await response.text()).toBe(201);
    return response.json();
  }

  const divider = await createProduct('Carrier regression divider bar', {
    shipping_length_cm: 80,
    variants: [{ option: 'Size', value: 'Standard', price: '£10.00', shipping_class: 'standard' }],
  });
  const standard = await createProduct('Carrier regression small item', {});
  const oversized = await createProduct('Carrier regression large item', {
    shipping_class: 'freight', shipping_weight_kg: 50, shipping_length_cm: 130, shipping_width_cm: 80, shipping_height_cm: 80,
  });

  await page.goto('/admin/products');
  const shippingPanel = page.getByRole('group', { name: 'Shipping', exact: true });
  await page.getByRole('button', { name: 'Add Product', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'New Product' })).toBeVisible();
  await expect(shippingPanel).toHaveCount(0);
  await page.getByRole('button', { name: 'Cancel', exact: true }).click();

  const editDivider = page.getByRole('button', { name: `Edit ${divider.name}`, exact: true });
  await editDivider.click();
  const row = page.getByRole('group', { name: `Shipping for ${divider.variants[0].sku}`, exact: true });
  await expect(row.getByLabel(`Website price in pounds for ${divider.variants[0].sku}`, { exact: true })).toHaveValue('10.00');
  const weight = row.getByRole('spinbutton', { name: 'Weight (kg)' });
  const length = row.getByRole('spinbutton', { name: 'Length (cm)' });
  const width = row.getByRole('spinbutton', { name: 'Width (cm)' });
  const height = row.getByRole('spinbutton', { name: 'Height (cm)' });
  const ownParcel = row.getByRole('checkbox');
  await expect(length).toHaveAttribute('placeholder', '80');
  await expect(shippingPanel).toHaveCount(0);
  await expect(page.getByRole('checkbox', { name: /divider bar/i })).toHaveCount(0);
  await weight.fill('3.25');
  await length.fill('175');
  await width.fill('4');
  await height.fill('3');
  await ownParcel.check();
  await expect(row.getByRole('combobox', { name: 'Measurement unit' })).toHaveValue('cm');
  await expect(row.getByRole('combobox')).toHaveCount(1);
  await expect(page.getByText('Delivery Type', { exact: true })).toHaveCount(0);

  const saveResponse = page.waitForResponse(response =>
    response.url().endsWith(`/api/admin/products/${divider.id}`) && response.request().method() === 'PUT');
  await page.getByRole('button', { name: 'Save Product', exact: true }).click();
  const savedResponse = await saveResponse;
  expect(savedResponse.ok(), await savedResponse.text()).toBeTruthy();
  const saved = await savedResponse.json();
  expect(saved).not.toHaveProperty('is_divider_bar');
  expect(saved).toMatchObject({
    shipping_weight_kg: 2, shipping_length_cm: 80, shipping_width_cm: 20, shipping_height_cm: 10,
    ships_separately: false, shipping_class: 'standard',
  });
  expect(saved.variants[0]).toMatchObject({
    shipping_weight_kg: 3.25, shipping_length_cm: 175,
    shipping_width_cm: 4, shipping_height_cm: 3, ships_separately: true, shipping_class: 'standard',
  });

  await page.reload();
  await editDivider.click();
  await expect(weight).toHaveValue('3.25');
  await expect(length).toHaveValue('175');
  await expect(width).toHaveValue('4');
  await expect(height).toHaveValue('3');
  await expect(ownParcel).toBeChecked();
  await expect(row.getByRole('combobox', { name: 'Measurement unit' })).toHaveValue('cm');
  await expect(row.getByRole('combobox')).toHaveCount(1);
  await expect(shippingPanel).toHaveCount(0);

  const optionsResponse = await page.request.post(`${API_BASE}/shipping/options`, { data: {
    shipping_address_line1: '123 High Street', shipping_city: 'London', shipping_postcode: 'SW1A 1AA', shipping_country: 'GB',
    items: [saved, standard, oversized].map(product => ({
      product_id: product.id, quantity: 1, selected_variants: { Size: { option: 'Size', value: product.variants[0].value } },
    })),
  } });
  expect(optionsResponse.ok(), await optionsResponse.text()).toBeTruthy();
  const { options } = await optionsResponse.json();
  expect(options).toHaveLength(1);
  expect(options[0].mode).toBe('mock');
  expect(Object.keys(options[0].carrier_options).sort()).toEqual(['dpd', 'palletways', 'tuffnells']);
  expect(options[0].carrier_options.tuffnells.parcels[0].ships_separately).toBe(true);
  for (const [carrier, product] of [['tuffnells', divider], ['dpd', standard], ['palletways', oversized]] as const) {
    const carrierParcels = options[0].carrier_options[carrier].parcels;
    expect(carrierParcels).toHaveLength(1);
    expect(carrierParcels[0].carrier).toBe(carrier);
    expect(carrierParcels[0].items.map((item: { product_id: number }) => item.product_id)).toEqual([product.id]);
  }
});
