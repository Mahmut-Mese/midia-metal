import { test, expect, API_BASE, seededAdmin } from './support/fixtures';

test('admin separates Tuffnells cancellation from manual carriers and retrieves Palletways labels', async ({ page }) => {
  // UI contract test: order and carrier responses are fixtures. No real shipment
  // or cancellation is created; HTTP integration is covered by backend tests.
  const adminApi = API_BASE.replace(/\/v1$/, '/admin');
  const login = await page.request.post(`${adminApi}/login`, { data: { email: 'admin@midiametal.com', password: 'password' } });
  expect(login.ok()).toBeTruthy();
  const order = {
    id: 987654, order_number: 'CARRIER-UI-TEST', customer_name: 'Carrier UI Test', customer_email: 'qa@example.com',
    created_at: '2026-12-04T10:00:00Z', status: 'processing', payment_status: 'paid',
    total: 130, subtotal: 10, shipping_cost: 120, discount_amount: 0, tax_amount: 0, items: [],
    shipping_provider: 'direct_carriers', shipping_carrier: 'DPD + Palletways + Tuffnells', shipping_status: 'pre_transit',
    shipping_metadata: { mode: 'live', shipments: [
      { provider: 'dpd', carrier: 'DPD', shipment_id: 'dpd-1', tracking_number: 'DPD-TEST', status: 'pre_transit' },
      { provider: 'palletways', carrier: 'Palletways', shipment_id: '123456789', tracking_number: '3000000001', status: 'in_transit', tracking_detail: 'Arrived at depot' },
      { provider: 'tuffnells', carrier: 'Tuffnells', shipment_id: 'tuffnells-1', tracking_number: 'TN0481290377', status: 'pre_transit' },
    ] as Record<string, unknown>[] },
  };
  let cancellations = 0;
  let labelRetrievals = 0;
  await page.route('**/api/admin/orders**', async route => {
    const url = new URL(route.request().url());
    if (url.pathname.endsWith('/shipping/track')) {
      expect(route.request().method()).toBe('POST');
      await route.fulfill({ json: order });
    } else if (url.pathname.endsWith('/shipping/void')) {
      expect(route.request().method()).toBe('POST');
      expect(route.request().postDataJSON()).toEqual({ carrier: 'tuffnells' });
      cancellations++;
      order.shipping_metadata.shipments[2].status = 'voided';
      await route.fulfill({ json: order });
    } else if (url.pathname.endsWith('/shipping/palletways/labels')) {
      expect(route.request().method()).toBe('POST');
      labelRetrievals++;
      Object.assign(order.shipping_metadata.shipments[1], { label_path: 'shipping-labels/palletways/test.pdf', label_disk: 'local', label_review_required: true });
      await route.fulfill({ json: order });
    } else if (url.pathname.endsWith(`/orders/${order.id}`)) {
      await route.fulfill({ json: order });
    } else if (url.pathname.endsWith('/orders')) {
      await route.fulfill({ json: { data: [order], total: 1, last_page: 1 } });
    } else {
      await route.continue();
    }
  });
  await page.goto('/admin/orders');
  const viewOrder = page.getByRole('button', { name: 'View order CARRIER-UI-TEST', exact: true });
  await viewOrder.click();
  await expect(page.getByRole('button', { name: 'Close order' })).toBeFocused();
  const statuses = page.getByRole('region', { name: 'Order & payment' });
  await expect(statuses.getByText('Processing', { exact: true })).toBeVisible();
  await expect(statuses.getByText('Paid', { exact: true })).toBeVisible();
  await expect(statuses.getByRole('combobox')).toHaveCount(0);
  await expect(page.getByText('To cancel, use your DPD account or contact your account representative.')).toBeVisible();
  await expect(page.getByText('To cancel, contact your Palletways depot with this consignment number.')).toBeVisible();
  await expect(page.getByText('Carrier update: Arrived at depot')).toBeVisible();
  page.once('dialog', async dialog => {
    expect(dialog.message()).toContain('Tuffnells booking');
    expect(dialog.message()).not.toContain('request a refund');
    await dialog.accept();
  });
  await page.getByRole('button', { name: 'Cancel Tuffnells booking', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Cancel Tuffnells booking', exact: true })).toHaveCount(0);
  await expect(page.getByRole('article', { name: 'Parcel 3', exact: true }).getByText('Status: Cancelled', { exact: true })).toBeVisible();
  expect(cancellations).toBe(1);
  expect(order.shipping_metadata.shipments[0].status).toBe('pre_transit');
  expect(order.shipping_metadata.shipments[1].status).toBe('in_transit');
  await page.getByRole('button', { name: 'Retrieve Palletways labels', exact: true }).click();
  await expect(page.getByText(/Open and check this PDF before printing/)).toBeVisible();
  await expect(page.getByRole('link', { name: 'Download Palletways label' })).toHaveAttribute('href', /\/shipping\/label\/download\?shipment=1$/);
  const download = page.getByRole('button', { name: 'Download shipping label', exact: true });
  await page.mouse.move(0, 0);
  await expect(download).toHaveCSS('background-color', 'rgb(64, 64, 64)');
  await download.hover();
  await expect(download).toHaveCSS('background-color', 'rgb(38, 38, 38)');
  expect(labelRetrievals).toBe(1);
  await page.screenshot({ path: 'output/carrier-completion/admin-carrier-operations.png', fullPage: true });
  const refreshed = page.waitForResponse(response => response.url().includes('/api/admin/orders?page='));
  await page.keyboard.press('Escape');
  await refreshed;
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(viewOrder).toBeFocused();
});

test('Palletways label recovery and refunds do not dispatch or open a cancellation form', async ({ page }) => {
  const adminApi = API_BASE.replace(/\/v1$/, '/admin');
  const login = await page.request.post(`${adminApi}/login`, { data: { email: 'admin@midiametal.com', password: 'password' } });
  expect(login.ok()).toBeTruthy();
  const task = {
    required: true, token: 'a'.repeat(64), consignments: [{ reference: 'MM-TEST', draft: true, uncertain: false }],
    response: null, recorded_at: null,
  };
  const order = {
    id: 706, order_number: 'PALLET-TEST', customer_name: 'Test Customer', customer_email: 'customer@example.invalid',
    created_at: '2026-12-04T10:00:00Z', status: 'processing', payment_status: 'paid', stripe_payment_intent_id: 'pi_test',
    total: 130, subtotal: 10, shipping: 120, discount_amount: 0, tax_amount: 0, items: [],
    shipping_provider: 'direct_carriers', shipping_carrier: 'Palletways', shipping_status: 'pre_transit',
    dpd_pickup: null, can_mark_dpd_ready: false, palletways_booking_mode: 'confirm', can_book_palletways: true,
    palletways_cancellation: null as typeof task | null,
    shipping_metadata: {
      mode: 'live', selected_delivery_option: { carrier_options: { palletways: {} } },
      shipments: [] as Record<string, unknown>[],
    },
  };
  const posts: string[] = [];
  await page.route('**/api/admin/orders**', async route => {
    const request = route.request();
    const path = new URL(request.url()).pathname.replace('/api/admin/orders', '');
    if (path === '') return route.fulfill({ json: { data: [order], total: 1, last_page: 1 } });
    if (request.method() === 'POST') posts.push(path);
    if (path === '/706/shipping/label') {
      expect(request.postDataJSON()).toEqual({ palletways_draft: true });
      order.shipping_metadata.shipments.push({
        provider: 'palletways', carrier: 'Palletways', shipment_id: '12345', requires_confirmation: true,
        status: 'pre_transit', consignment_reference: 'MM-TEST',
      });
      return route.fulfill({ status: 422, json: { message: 'Label is not ready.' } });
    }
    if (path === '/706/shipping/palletways/labels') {
      const shipment = order.shipping_metadata.shipments[0];
      if (shipment.label_path) expect(request.postDataJSON()).toEqual({ force_refresh: true });
      else expect(request.postData()).toBeNull();
      Object.assign(shipment, { label_path: 'shipping-labels/palletways/test.pdf', label_review_required: true });
    } else if (path === '/706/refund') {
      Object.assign(order, { status: 'cancelled', payment_status: 'refunded', can_book_palletways: false, palletways_cancellation: task });
      return route.fulfill({ json: { order, message: 'Refund processed. Palletways still needs manual cancellation. Check the shipping details.' } });
    } else {
      expect(['/706', '/706/shipping/track']).toContain(path);
    }
    return route.fulfill({ json: order });
  });
  await page.goto('/admin/orders');
  const open = page.getByRole('button', { name: 'View order PALLET-TEST' });
  await open.click();
  const dispatch = page.getByRole('button', { name: 'Book and send to depot' });
  page.once('dialog', async dialog => {
    expect(dialog.message()).toContain('Charges may apply');
    await dialog.dismiss();
  });
  await dispatch.click();
  expect(posts).toEqual([]);
  page.once('dialog', async dialog => {
    expect(dialog.message()).toContain('portal draft');
    await dialog.accept();
  });
  await page.getByRole('button', { name: 'Create Palletways draft' }).click();
  const shipping = page.getByRole('region', { name: 'Shipping', exact: true });
  await expect(shipping.getByText('Consignment: MM-TEST')).toBeVisible();
  await expect(shipping).not.toContainText(/Delete it in the portal|Confirm it there/);
  await expect(dispatch).toHaveCount(0);
  await shipping.getByRole('button', { name: 'Retrieve Palletways labels' }).click();
  const refresh = shipping.getByRole('button', { name: 'Refresh Palletways labels' });
  await expect(refresh).toBeVisible();
  page.once('dialog', dialog => dialog.accept());
  await refresh.click();
  await expect(refresh).toBeEnabled();
  expect(posts.filter(p => p.endsWith('/label'))).toHaveLength(1);
  expect(posts.filter(p => p.endsWith('/labels'))).toHaveLength(2);

  page.once('dialog', dialog => dialog.accept());
  await page.getByRole('button', { name: 'Full Refund via Stripe', exact: true }).click();
  await expect(page.getByRole('region', { name: 'Order & payment' }).getByText('Refunded', { exact: true })).toBeVisible();
  await expect(refresh).toBeEnabled();
  await expect(page.getByRole('region', { name: 'Palletways cancellation' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: /Record cancellation|Check status|send to depot/i })).toHaveCount(0);
  await expect(page.getByText(/Palletways cancellation required|Palletways still|Confirm it there/)).toHaveCount(0);
  expect(posts.filter(path => path.endsWith('/refund'))).toHaveLength(1);
  await page.getByRole('button', { name: 'Close order' }).click();
  Object.assign(order, { can_book_palletways: false, palletways_cancellation: null, status: 'pending', payment_status: 'pending' });
  order.shipping_metadata.shipments = [];
  await open.click();
  await expect(page.getByText(/New Palletways bookings require payment/)).toBeVisible();
  await expect(dispatch).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Create Palletways draft' })).toHaveCount(0);
});

for (const scenario of ['confirm', 'delete', 'refunded draft'] as const) {
  test(`Palletways checks uncertain drafts automatically and requires approval for changes (${scenario})`, async ({ page }) => {
    const refunded = scenario === 'refunded draft';
    const action = scenario === 'confirm' ? 'confirm' : 'delete';
    const adminApi = API_BASE.replace(/\/v1$/, '/admin');
    const login = await page.request.post(`${adminApi}/login`, { data: seededAdmin });
    expect(login.ok()).toBeTruthy();

    const reference = 'MM0123456789abcdef0123';
    const draft = {
      reference, pending_action: null as typeof action | null, can_confirm: true, can_delete: true,
      weight_kg: 111, lifts: 1, units: { HP: 1 },
    };
    const order = {
      id: 707, order_number: 'DRAFT-707', customer_name: 'Draft Customer', customer_email: 'draft@example.invalid',
      company_name: 'Draft Delivery Ltd',
      created_at: '2026-12-16T09:00:00Z', payment_status: 'paid', status: 'processing',
      total: 175.95, subtotal: 100, shipping: 75.95, discount_amount: 0, tax_amount: 0, items: [],
      dpd_pickup: null, can_mark_dpd_ready: false, can_book_palletways: true, palletways_booking_mode: 'confirm',
      palletways_draft: draft as typeof draft | null, shipping_provider: 'direct_carriers',
      shipping_carrier: 'Palletways', shipping_status: 'pre_transit',
      shipping_metadata: {
        mode: 'live', selected_delivery_option: { carrier_options: { palletways: {
          parcels: [{ reference: 'P1', length: 120, width: 110, height: 107, weight: 110.15, distance_unit: 'cm', mass_unit: 'kg' }],
          price_breakdown: {
          fuel_policy: 'merchant_estimate', fuel_basis: 'base_carriage', fuel_percent: 10, fuel_basis_amount: 64.5, fuel: 6.45,
        } } } },
        shipments: [{
          provider: 'palletways', carrier: 'Palletways', shipment_id: '123456789', consignment_reference: reference,
          requires_confirmation: true, tracking_number: null as string | null, status: 'pre_transit',
        }],
      },
    };
    if (refunded) {
      Object.assign(order, {
        payment_status: 'refunded', status: 'cancelled', can_book_palletways: false,
        palletways_cancellation: {
          required: true, token: 'cancel-draft', consignments: [{ reference, draft: false, uncertain: true }],
        },
      });
      Object.assign(draft, { pending_action: 'delete', can_confirm: false, can_delete: false, delete_verification: 'unverified' });
    }
    const requests: unknown[] = [];
    await page.route('**/api/admin/orders**', async route => {
      const request = route.request();
      const path = new URL(request.url()).pathname.replace('/api/admin/orders', '');
      if (path === '') return route.fulfill({ json: { data: [order], total: 1, last_page: 1 } });
      if (path === '/707' || path === '/707/shipping/track') return route.fulfill({ json: order });
      expect(path).toBe('/707/shipping/palletways/draft');
      expect(request.method()).toBe('POST');
      const body = request.postDataJSON();
      requests.push(body);
      if (refunded) {
        if (requests.length === 1) {
          expect(body).toEqual({ action: 'check', reference });
          Object.assign(draft, { can_delete: true, delete_verification: 'outstanding', delete_version: 1 });
          return route.fulfill({ json: { state: 'pending', order } });
        }
        expect(body).toEqual({ action: 'delete', reference, delete_version: 1 });
        Object.assign(order, { palletways_draft: null, palletways_draft_deleted: true, palletways_cancellation: null, shipping_status: 'voided' });
        order.shipping_metadata.shipments = [];
        return route.fulfill({ json: { state: 'deleted', order } });
      }
      if (requests.length === 1) {
        expect(body).toEqual({ action, reference });
        Object.assign(draft, { pending_action: action, can_confirm: false, can_delete: false });
        return route.fulfill({ json: { state: 'pending', order } });
      }
      expect(body).toEqual({ action: 'check', reference });
      order.palletways_draft = null;
      if (action === 'confirm') {
        Object.assign(order.shipping_metadata.shipments[0], { requires_confirmation: false, tracking_number: '3000000789' });
        return route.fulfill({ json: { state: 'confirmed', order } });
      }
      order.shipping_metadata.shipments = [];
      order.shipping_status = 'voided';
      return route.fulfill({ json: { state: 'deleted', order } });
    });

    await page.goto('/admin/orders');
    await page.getByRole('button', { name: 'View order DRAFT-707' }).click();
    const panel = page.getByRole('region', { name: 'Palletways draft', exact: true });
    const fuel = page.getByRole('region', { name: 'Palletways fuel', exact: true });
    const send = panel.getByRole('button', { name: 'Confirm and send to depot' });
    const discard = panel.getByRole('button', { name: 'Delete draft' });
    const create = page.getByRole('button', { name: 'Create Palletways draft' });
    if (refunded) {
      await expect(discard).toBeEnabled();
      expect(requests).toEqual([{ action: 'check', reference }]);
      await expect(panel.getByRole('button')).toHaveCount(1);
      await expect(page.getByRole('region', { name: 'Palletways cancellation' })).toHaveCount(0);
      await expect(page.getByRole('button', { name: /Record cancellation|Check status|send to depot/i })).toHaveCount(0);
      await expect(page.getByText(/Palletways cancellation required|Palletways still|before deleting it|Check status/i)).toHaveCount(0);
      await expect(panel).not.toContainText(/retry/i);
      await page.setViewportSize({ width: 390, height: 844 });
      await expect(discard).toBeVisible();
      expect(await panel.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
      page.once('dialog', dialog => dialog.accept());
      await discard.click();
      await expect(page.getByText('Draft deleted', { exact: true })).toBeVisible();
      await expect(create).toHaveCount(0);
      await expect(page.getByRole('button', { name: 'Book and send to depot' })).toHaveCount(0);
      expect(requests).toHaveLength(2);
      return;
    }
    await expect(panel.getByText('Draft saved – Awaiting confirmation', { exact: true })).toBeVisible();
    await expect(page.getByText('Draft Delivery Ltd', { exact: true })).toBeVisible();
    await expect(page.getByText(/120 × 110 × 107 cm/)).toBeVisible();
    await expect(page.getByText(/Check this wider base with the depot/)).toBeVisible();
    await expect(panel).toContainText(reference);
    await expect(panel).toContainText('1 lift · 1 × HP · 111 kg');
    await expect(create).toHaveCount(0);
    await expect(send).toBeEnabled();
    await expect(discard).toBeEnabled();
    await expect(panel.getByRole('button')).toHaveCount(2);
    await expect(panel).not.toContainText(/Check status|Outstanding Consignments|Outstanding Cons\./);
    if (action === 'delete') {
      await page.setViewportSize({ width: 390, height: 844 });
      await expect(fuel).toContainText('Merchant estimate');
      await expect(fuel).toContainText('10% of £64.50 for carriage only');
      await expect(fuel).toContainText('£6.45');
      await fuel.getByText('Compare with depot invoice').click();
      await fuel.getByLabel(/Invoiced fuel/).fill('6.50');
      await expect(fuel.getByRole('status')).toContainText('£0.05 above');
      for (const section of [panel, fuel]) {
        expect(await section.evaluate(el => el.scrollWidth <= el.clientWidth && el.getBoundingClientRect().right <= window.innerWidth)).toBe(true);
      }
    }

    const button = action === 'confirm' ? send : discard;
    let prompt = '';
    page.once('dialog', dialog => { prompt = dialog.message(); return dialog.dismiss(); });
    await button.click();
    expect(prompt).toContain(reference);
    expect(prompt).toContain(action === 'confirm' ? 'Charges may apply' : 'payment unchanged');
    expect(requests).toEqual([]);
    page.once('dialog', dialog => dialog.accept());
    await button.click();
    await expect(panel).toHaveCount(0);
    if (action === 'confirm') {
      await expect(page.getByText('3000000789', { exact: true })).toBeVisible();
      await expect(create).toHaveCount(0);
    } else {
      await expect(create).toBeEnabled();
      await expect(page.getByRole('region', { name: 'Order & payment' }).getByText('Paid', { exact: true })).toBeVisible();
    }
    expect(requests).toEqual([{ action, reference }, { action: 'check', reference }]);
  });
}
