import { test, expect, seedCheckout, mockCheckoutApi, hydrated, paymentSetup } from './support/fixtures';

// Browser contract tests use fixed service responses. Backend tests separately
// verify tariff arithmetic, postcode rules and the real gateway request shape.
for (const width of [1440, 390]) {
  test(`pallet and DPD delivery selection and specific delivery warnings at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 1000 });
    await seedCheckout(page, false);
    await mockCheckoutApi(page);
    const notes = 'Kerbside delivery with tail-lift. A level, hard surface and clear vehicle access are required. Delivery timing is confirmed after dispatch.';
    const weekdayNote = 'Expected Wednesday 9 to Thursday 10 December';
    const saturdayNote = 'Expected Saturday 12 December';
    const postcodeWarning = 'Palletways requires a manual delivery quote for this postcode. Please contact us for a delivery quote.';
    const dpdWarning = 'The DPD delivery account is not configured. Please contact us for a delivery quote or choose click & collect.';
    const fuelWarning = 'Palletways fuel-surcharge terms have not been confirmed. Please contact us for a delivery quote.';
    let quoteFailure: { code: string; carrier: string; message: string } | null = null;
    let dpdDelivery = false;
    let palletQuote = 0;
    await page.route('**/api/v1/shipping/options', async route => {
      const body = route.request().postDataJSON();
      if (quoteFailure) {
        await route.fulfill({ status: 422, json: quoteFailure });
        return;
      }
      if (body.shipping_postcode.replace(/\s/g, '').startsWith('CB2')) {
        await route.fulfill({ status: 422, json: { code: 'palletways_postcode_manual_quote', carrier: 'palletways', message: postcodeWarning } });
        return;
      }
      if (dpdDelivery) {
        await route.fulfill({ json: { fulfilment_method: 'delivery', options: [
          { quote_token: 'dpd-weekday', provider: 'direct_carriers', carrier: 'DPD Local', service: 'DPD weekday delivery', rate: 6.03, currency: 'GBP', delivery_notes: weekdayNote },
          { quote_token: 'dpd-saturday', provider: 'direct_carriers', carrier: 'DPD Local', service: 'DPD Saturday delivery', rate: 11.85, currency: 'GBP', delivery_notes: saturdayNote },
        ] } });
        return;
      }
      palletQuote++;
      await route.fulfill({ json: { fulfilment_method: 'delivery', options: [
        { quote_token: `pallet-economy-${palletQuote}`, provider: 'direct_carriers', carrier: 'Palletways', carrier_options: { palletways: { service_code: 'B', surcharge_code: 'B' } }, service: 'Economy pallet delivery (tail-lift included)', rate: 72.75, currency: 'GBP', delivery_notes: notes },
        { quote_token: `pallet-premium-${palletQuote}`, provider: 'direct_carriers', carrier: 'Palletways', carrier_options: { palletways: { service_code: 'A', surcharge_code: 'A' } }, service: 'Premium pallet delivery (tail-lift included)', rate: 78.5, currency: 'GBP', delivery_notes: notes },
      ] } });
    });
    await page.goto('/checkout');
    await hydrated(page);
    const proceed = page.getByRole('button', { name: 'Proceed to payment', exact: true });
    await expect(proceed).toBeDisabled();
    const company = page.getByLabel('Company name (optional)', { exact: true });
    await expect(company).not.toHaveAttribute('required', '');
    await company.fill('  Smith & Co. Ltd  ');
    await page.getByLabel('Street Address *', { exact: true }).fill('10 High Street');
    await page.getByLabel('Town / City *', { exact: true }).fill('Ilford');
    await page.getByLabel('Postcode *', { exact: true }).fill('IG6 3UG');
    const economy = page.getByRole('radio', { name: 'Economy pallet delivery (tail-lift included) by Palletways', exact: true });
    const premium = page.getByRole('radio', { name: 'Premium pallet delivery (tail-lift included) by Palletways', exact: true });
    await expect(economy).toBeChecked();
    await expect(page.getByText(notes, { exact: true }).first()).toBeVisible();
    const total = page.getByText('Total', { exact: true }).locator('..');
    await expect(total).toContainText('£122.75');
    await premium.check();
    await expect(total).toContainText('£128.50');
    const county = page.locator('#checkout-shipping_county');
    await expect(county).toHaveAttribute('required', '');
    await page.getByLabel('First Name *', { exact: true }).fill('Test');
    await page.getByLabel('Last Name *', { exact: true }).fill('Buyer');
    await page.getByLabel('Email Address *', { exact: true }).fill('test@example.invalid');
    const phone = page.getByLabel('Phone *', { exact: true });
    await phone.fill('N/A');
    await proceed.click();
    await expect(county).toBeFocused();
    const oldQuote = palletQuote;
    await county.fill('Essex');
    await proceed.click();
    expect(palletQuote).toBeGreaterThan(oldQuote);
    await expect(premium).toBeChecked();
    await expect(total).toContainText('£128.50');
    await expect(page.getByText('Enter a valid delivery phone number with 7 to 15 digits.')).toBeVisible();
    await phone.fill('07700 900123');
    await expect(proceed).toBeEnabled();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.getByLabel('Postcode *', { exact: true }).fill('CB2 1AA');
    const warning = page.getByRole('alert').filter({ has: page.getByRole('link', { name: 'Request a delivery quote', exact: true }) });
    await expect(warning).toContainText(postcodeWarning);
    await expect(page.getByRole('link', { name: 'Request a delivery quote', exact: true })).toHaveAttribute('href', '/contact');
    await expect(proceed).toBeDisabled();
    await expect(economy).toHaveCount(0);
    await expect(premium).toHaveCount(0);
    await expect(total).toContainText('£50.00');

    // A fresh successful quote must clear the warning and restore selection.
    await page.getByLabel('Postcode *', { exact: true }).fill('IG6 3UG');
    await expect(economy).toBeChecked();
    await expect(warning).toHaveCount(0);
    await expect(proceed).toBeEnabled();

    quoteFailure = { code: 'dpd_credentials_missing', carrier: 'dpd', message: dpdWarning };
    await page.getByLabel('Town / City *', { exact: true }).fill('London');
    await expect(warning).toContainText(dpdWarning);
    await expect(warning).not.toContainText(postcodeWarning);
    await expect(economy).toHaveCount(0);
    await expect(proceed).toBeDisabled();
    await expect(total).toContainText('£50.00');

    quoteFailure = null;
    dpdDelivery = true;
    await page.getByLabel('Town / City *', { exact: true }).fill('Ilford');
    const dpd = page.getByRole('radio', { name: 'DPD weekday delivery by DPD Local', exact: true });
    const saturday = page.getByRole('radio', { name: 'DPD Saturday delivery by DPD Local', exact: true });
    await expect(dpd).toBeChecked();
    await expect(county).not.toHaveAttribute('required', '');
    await expect(saturday).not.toBeChecked();
    await expect(page.getByRole('button').filter({ has: dpd }).getByText(weekdayNote, { exact: true })).toBeVisible();
    await expect(page.getByRole('button').filter({ has: saturday }).getByText(saturdayNote, { exact: true })).toBeVisible();
    await expect(warning).toHaveCount(0);
    await expect(proceed).toBeEnabled();
    await expect(total).toContainText('£56.03');
    await saturday.check();
    await expect(dpd).not.toBeChecked();
    await expect(page.getByText('DPD Saturday delivery: £11.85', { exact: true })).toBeVisible();
    await expect(total).toContainText('£61.85');

    quoteFailure = { code: 'palletways_fuel_unconfirmed', carrier: 'palletways', message: fuelWarning };
    await page.getByLabel('Town / City *', { exact: true }).fill('London');
    await expect(warning).toContainText(fuelWarning);
    await expect(warning).not.toContainText(dpdWarning);
    await expect(proceed).toBeDisabled();
    await expect(dpd).toHaveCount(0);
    await expect(saturday).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

    await page.getByRole('button', { name: /Click & Collect Collect your order/ }).click();
    await expect(company).toHaveCount(0);
    await expect(county).not.toHaveAttribute('required', '');
    await expect(warning).toHaveCount(0);
    await expect(page.getByText('Click & Collect: £0.00', { exact: true })).toBeVisible();
    await expect(total).toContainText('£50.00');
    await expect(proceed).toBeEnabled();

    // Returning to delivery must carry the company through to the same pallet payment.
    quoteFailure = null;
    dpdDelivery = false;
    await page.getByLabel('Town / City *', { exact: true }).fill('Ilford');
    await page.getByRole('button', { name: /^Delivery We'll deliver/ }).click();
    await expect(economy).toBeChecked();
    await expect(total).toContainText('£122.75');
    await page.route('**/api/v1/payment/intent', route => route.fulfill({ json: { ...paymentSetup, amount: 122.75 } }));
    const intent = page.waitForRequest(request => request.url().endsWith('/api/v1/payment/intent') && request.method() === 'POST');
    await proceed.click();
    await expect(page).toHaveURL(/\/payment$/);
    await page.getByRole('radio', { name: /^Credit/ }).check();
    expect((await intent).postDataJSON()).toMatchObject({
      customer_name: 'Test Buyer', shipping_company_name: 'Smith & Co. Ltd',
      shipping_option_token: `pallet-economy-${palletQuote}`, fulfilment_method: 'delivery',
    });
  });
}
