import { test, expect, API_BASE } from './support/fixtures';

test('admin saves shipping measurements and divider identity, and a mixed basket uses three carriers', async ({ page }) => {
  // The harness starts a fresh SQLite database and explicitly enables test shipping.
  // No developer catalogue or live carrier account is used by this regression.
  const adminApi = API_BASE.replace(/\/v1$/, '/admin');
  const login = await page.request.post(`${adminApi}/login`, {
    data: { email: 'admin@midiametal.com', password: 'password' },
  });
  expect(login.ok()).toBeTruthy();

  async function createProduct(name: string, shipping: Record<string, unknown>) {
    const response = await page.request.post(`${adminApi}/products`, { data: {
      name, price: '£10.00', active: true, image: '/images/baffle-filter.jpg',
      variant_mode: 'legacy', shipping_class: 'standard', is_divider_bar: false,
      shipping_weight_kg: 2, shipping_length_cm: 30, shipping_width_cm: 20, shipping_height_cm: 10,
      variants: [{ option: 'Size', value: 'Standard', price: '£10.00' }],
      ...shipping,
    } });
    expect(response.status(), await response.text()).toBe(201);
    return response.json();
  }

  const divider = await createProduct('Carrier regression divider bar', {});
  const standard = await createProduct('Carrier regression small item', {});
  const oversized = await createProduct('Carrier regression large item', {
    shipping_weight_kg: 50, shipping_length_cm: 130, shipping_width_cm: 80, shipping_height_cm: 80,
  });

  await page.goto('/admin/products');
  await page.getByRole('button', { name: `Edit ${divider.name}`, exact: true }).click();
  const dividerCheckbox = page.getByRole('checkbox', { name: 'Divider bar — ship with FedEx', exact: true });
  await expect(dividerCheckbox).not.toBeChecked();
  await dividerCheckbox.check();
  await page.getByRole('spinbutton', { name: 'Product weight (kg)', exact: true }).fill('3.25');
  await page.getByRole('spinbutton', { name: 'Product length (cm)', exact: true }).fill('175');
  await page.getByRole('spinbutton', { name: 'Product width (cm)', exact: true }).fill('4');
  await page.getByRole('spinbutton', { name: 'Product height (cm)', exact: true }).fill('3');
  await page.getByRole('checkbox', { name: 'Pack separately', exact: true }).check();
  await page.getByRole('combobox', { name: 'Shipping class', exact: true }).selectOption('freight');

  const saveResponse = page.waitForResponse(response =>
    response.url().endsWith(`/api/admin/products/${divider.id}`) && response.request().method() === 'PUT');
  await page.getByRole('button', { name: 'Save Product', exact: true }).click();
  const savedResponse = await saveResponse;
  expect(savedResponse.ok(), await savedResponse.text()).toBeTruthy();
  expect(await savedResponse.json()).toMatchObject({
    is_divider_bar: true, shipping_weight_kg: 3.25, shipping_length_cm: 175,
    shipping_width_cm: 4, shipping_height_cm: 3, ships_separately: true, shipping_class: 'freight',
  });

  await page.reload();
  await page.getByRole('button', { name: `Edit ${divider.name}`, exact: true }).click();
  await expect(dividerCheckbox).toBeChecked();
  await expect(page.getByRole('spinbutton', { name: 'Product weight (kg)', exact: true })).toHaveValue('3.25');
  await expect(page.getByRole('spinbutton', { name: 'Product length (cm)', exact: true })).toHaveValue('175');
  await expect(page.getByRole('spinbutton', { name: 'Product width (cm)', exact: true })).toHaveValue('4');
  await expect(page.getByRole('spinbutton', { name: 'Product height (cm)', exact: true })).toHaveValue('3');
  await expect(page.getByRole('checkbox', { name: 'Pack separately', exact: true })).toBeChecked();
  await expect(page.getByRole('combobox', { name: 'Shipping class', exact: true })).toHaveValue('freight');

  const optionsResponse = await page.request.post(`${API_BASE}/shipping/options`, { data: {
    shipping_address_line1: '123 High Street', shipping_city: 'London', shipping_postcode: 'SW1A 1AA', shipping_country: 'GB',
    items: [divider, standard, oversized].map(product => ({
      product_id: product.id, quantity: 1, selected_variants: { Size: { option: 'Size', value: 'Standard' } },
    })),
  } });
  expect(optionsResponse.ok(), await optionsResponse.text()).toBeTruthy();
  const { options } = await optionsResponse.json();
  expect(options).toHaveLength(1);
  expect(options[0].mode).toBe('mock');
  expect(Object.keys(options[0].carrier_options).sort()).toEqual(['dpd', 'fedex', 'palletways']);
  expect(options[0].carrier_options.fedex.parcels[0].ships_separately).toBe(true);
  for (const [carrier, product] of [['fedex', divider], ['dpd', standard], ['palletways', oversized]] as const) {
    const carrierParcels = options[0].carrier_options[carrier].parcels;
    expect(carrierParcels).toHaveLength(1);
    expect(carrierParcels[0].carrier).toBe(carrier);
    expect(carrierParcels[0].items.map((item: { product_id: number }) => item.product_id)).toEqual([product.id]);
  }
});
