import { test, expect, seedCheckout, mockCheckoutApi, confirmation, cartItem } from './support/fixtures';

const bankUnavailable = 'Bank transfer is currently unavailable. Please choose card payment.';
const orderResponse = { confirmation: { order: confirmation.order_number, token: 'confirmation-token-123' } };

for (const authenticated of [false, true]) {
  test.describe(`${authenticated ? 'Customer' : 'Guest'} bank transfer`, () => {
    let cardRequests: string[];

    test.beforeEach(async ({ page }) => {
      cardRequests = [];
      page.on('request', request => {
        const { hostname, pathname } = new URL(request.url());
        if (/(^|\.)stripe\.(com|network)$/.test(hostname)
          || /\/api\/v1\/(payment\/(intent|status)|customer\/payment-methods)$/.test(pathname)
          || /\/CardPayment[.-]/.test(pathname)) cardRequests.push(request.url());
      });
      await seedCheckout(page);
      await mockCheckoutApi(page, authenticated);
      await page.route('**/api/v1/orders/confirmation?*', route => route.fulfill({ json: {
        ...confirmation,
        bank_transfer_details: {
          provider: 'manual', account_name: 'Midia Metal Ltd', sort_code: '12-34-56', account_number: '12345678',
          reference: confirmation.order_number, amount_remaining: 5650,
        },
      } }));
    });

    test.afterEach(() => { expect(cardRequests).toEqual([]); });

    test('submits one direct order without loading card services and shows the order number as the reference', async ({ page }) => {
      const orders: Record<string, unknown>[] = [];
      await page.route('**/api/v1/orders', async route => {
        orders.push(route.request().postDataJSON());
        await route.fulfill({ status: 201, json: orderResponse });
      });
      await page.goto('/payment');
      await expect(page.getByRole('radio', { name: /^Credit/ })).not.toBeChecked();
      const bank = page.getByRole('radio', { name: /^Bank Transfer/ });
      await expect(bank).not.toBeChecked();
      await bank.check();
      await expect(page.locator('main')).not.toContainText(/stripe/i);
      await page.getByRole('button', { name: 'Place order' }).click();
      await expect(page.locator('#order-number')).toHaveText('ORD-BANK-123');
      await expect(page).toHaveURL(/\/thank-you$/);
      await expect(page.locator('#order-payment-status')).toHaveText('Awaiting payment');
      await expect(page.locator('#transfer-fields')).toContainText(confirmation.order_number);
      await expect(page.locator('#transfer-link')).toBeHidden();
      expect(orders).toHaveLength(1);
      expect(orders[0]).toMatchObject({
        customer_name: 'Jane Smith', customer_email: 'jane@example.com', customer_phone: '07123456789',
        fulfilment_method: 'delivery', shipping_option_token: 'shiptok_123', payment_method: 'bank_transfer',
        notes: 'Ring the gate bell', expected_total: 56.5,
        payment_attempt_id: expect.stringMatching(/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i),
        items: [{ product_id: 101, quantity: 2, selected_variants: cartItem.selected_variants }],
      });
      for (const key of ['stripe_payment_intent_id', 'payment_token', 'save_card', 'is_business', 'company_name', 'company_vat_number']) {
        expect(orders[0]).not.toHaveProperty(key);
      }
      const state = await page.evaluate(() => ({
        checkout: sessionStorage.getItem('checkoutForm'), stripe: sessionStorage.getItem('stripeCheckout'),
        bank: sessionStorage.getItem('bankCheckout'), cart: localStorage.getItem('midia_cart'),
        confirmation: JSON.parse(sessionStorage.getItem('orderConfirmation')!),
      }));
      expect(state).toEqual({ checkout: null, stripe: null, bank: null, cart: '[]', confirmation: orderResponse.confirmation });
    });

    for (const failure of ['422', '500', 'network'] as const) {
      test(`preserves checkout after ${failure} and retries the same bank order`, async ({ page }) => {
        const orders: Record<string, unknown>[] = [];
        await page.route('**/api/v1/orders', async route => {
          orders.push(route.request().postDataJSON());
          if (orders.length > 1) {
            await route.fulfill({ status: 201, json: orderResponse });
          } else if (failure === 'network') {
            await route.abort('failed');
          } else if (failure === '422') {
            await route.fulfill({ status: 422, json: { errors: { payment_method: [bankUnavailable] } } });
          } else {
            await route.fulfill({ status: 500, json: { message: 'Internal server error.' } });
          }
        });
        await page.goto('/payment');
        const bank = page.getByRole('radio', { name: /^Bank Transfer/ });
        await bank.check();
        const submit = page.getByRole('button', { name: 'Place order' });
        await submit.click();
        await expect(page.locator('[data-sonner-toast][data-type="error"]').first()).toBeVisible();
        if (failure === '422') await expect(page.locator('main [role="alert"]')).toHaveText(bankUnavailable);
        await expect(page).toHaveURL(/\/payment$/);
        await expect(submit).toBeEnabled();
        await expect(page.getByRole('button', { name: 'Complete order confirmation' })).toHaveCount(0);
        expect(orders).toHaveLength(1);
        const state = await page.evaluate(() => ({
          checkout: JSON.parse(sessionStorage.getItem('checkoutForm')!),
          cart: JSON.parse(localStorage.getItem('midia_cart')!),
          stripe: sessionStorage.getItem('stripeCheckout'),
          bank: JSON.parse(sessionStorage.getItem('bankCheckout')!),
        }));
        expect(state.checkout.email).toBe('jane@example.com');
        expect(state.cart[0]).toMatchObject({ id: 'product-1', qty: 2 });
        expect(state.stripe).toBeNull();
        expect(state.bank.attempt).toEqual(orders[0].payment_attempt_id);
        if (failure === 'network') {
          await page.reload();
          await bank.check();
        }
        await submit.click();
        await expect(page.locator('#order-number')).toHaveText('ORD-BANK-123');
        expect(orders).toHaveLength(2);
        expect(orders[1]).toEqual(orders[0]);
      });
    }
  });
}
