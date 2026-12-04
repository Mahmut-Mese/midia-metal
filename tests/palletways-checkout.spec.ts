import { test, expect, seedCheckout, mockCheckoutApi, hydrated } from './support/fixtures';

// Browser contract tests use fixed service responses. Backend tests separately
// verify tariff arithmetic, postcode rules and the real gateway request shape.
for (const width of [1440, 390]) {
  test(`pallet delivery service selection and manual quote fallback at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1000 });
    await seedCheckout(page, false);
    await mockCheckoutApi(page);
    const notes = 'Kerbside delivery with tail-lift. A level, hard surface and clear vehicle access are required. Delivery timing is confirmed after dispatch.';
    await page.route('**/api/v1/shipping/options', async route => {
      const body = route.request().postDataJSON();
      if (body.shipping_postcode.replace(/\s/g, '').startsWith('CB2')) {
        await route.fulfill({ status: 422, json: { message: 'Delivery is currently unavailable for this basket. Please contact us for a delivery quote or choose click & collect.' } });
        return;
      }
      await route.fulfill({ json: { fulfilment_method: 'delivery', options: [
        { quote_token: 'pallet-economy', provider: 'direct_carriers', carrier: 'Palletways', service: 'Economy pallet delivery (tail-lift included)', rate: 87.3, currency: 'GBP', delivery_notes: notes },
        { quote_token: 'pallet-premium', provider: 'direct_carriers', carrier: 'Palletways', service: 'Premium pallet delivery (tail-lift included)', rate: 94.2, currency: 'GBP', delivery_notes: notes },
      ] } });
    });
    await page.goto('/checkout');
    await hydrated(page);
    const proceed = page.getByRole('button', { name: 'Proceed to payment', exact: true });
    await expect(proceed).toBeDisabled();
    await page.getByLabel('Street Address *', { exact: true }).fill('10 High Street');
    await page.getByLabel('Town / City *', { exact: true }).fill('Ilford');
    await page.getByLabel('Postcode *', { exact: true }).fill('IG6 3UG');
    const economy = page.getByRole('radio', { name: 'Economy pallet delivery (tail-lift included) by Palletways', exact: true });
    const premium = page.getByRole('radio', { name: 'Premium pallet delivery (tail-lift included) by Palletways', exact: true });
    await expect(economy).toBeChecked();
    await expect(page.getByText(notes, { exact: true }).first()).toBeVisible();
    await expect(proceed).toBeEnabled();
    const total = page.getByText('Total', { exact: true }).locator('..');
    await expect(total).toContainText('£137.30');
    await premium.check();
    await expect(total).toContainText('£144.20');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.getByLabel('Postcode *', { exact: true }).fill('CB2 1AA');
    await expect(page.getByText(/Please contact us for a delivery quote or choose click & collect/).first()).toBeVisible();
    await expect(page.getByRole('link', { name: 'Request a delivery quote', exact: true })).toHaveAttribute('href', '/contact');
    await expect(proceed).toBeDisabled();
    await expect(economy).toHaveCount(0);
    await page.getByRole('button', { name: /Click & Collect Collect your order/ }).click();
    await expect(page.getByText('Click & Collect: £0.00', { exact: true })).toBeVisible();
    await expect(total).toContainText('£50.00');
    await expect(proceed).toBeEnabled();
  });
}
