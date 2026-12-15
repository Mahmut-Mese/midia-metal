import { test, expect, API_BASE } from './support/fixtures';

test('admin separates FedEx cancellation from manual carriers and retrieves Palletways labels', async ({ page }) => {
  // UI contract test: order and carrier responses are fixtures. No real shipment
  // or cancellation is created; HTTP integration is covered by backend tests.
  const adminApi = API_BASE.replace(/\/v1$/, '/admin');
  const login = await page.request.post(`${adminApi}/login`, { data: { email: 'admin@midiametal.com', password: 'password' } });
  expect(login.ok()).toBeTruthy();
  const order = {
    id: 987654, order_number: 'CARRIER-UI-TEST', customer_name: 'Carrier UI Test', customer_email: 'qa@example.com',
    created_at: '2026-12-04T10:00:00Z', status: 'processing', payment_status: 'paid',
    total: 130, subtotal: 10, shipping_cost: 120, discount_amount: 0, tax_amount: 0, items: [],
    shipping_provider: 'direct_carriers', shipping_carrier: 'DPD + Palletways + FedEx', shipping_status: 'pre_transit',
    shipping_metadata: { mode: 'live', shipments: [
      { provider: 'dpd', carrier: 'DPD', shipment_id: 'dpd-1', tracking_number: 'DPD-TEST', status: 'pre_transit' },
      { provider: 'palletways', carrier: 'Palletways', shipment_id: '123456789', tracking_number: '3000000001', status: 'in_transit', tracking_detail: 'Arrived at depot' },
      { provider: 'fedex', carrier: 'FedEx', shipment_id: 'fedex-1', tracking_number: 'FEDEX-TEST', status: 'pre_transit' },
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
      expect(route.request().postDataJSON()).toEqual({ carrier: 'fedex' });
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
  await page.getByRole('button', { name: 'View order CARRIER-UI-TEST', exact: true }).click();
  const statuses = page.getByRole('region', { name: 'Order & payment' });
  await expect(statuses.getByText('Processing', { exact: true })).toBeVisible();
  await expect(statuses.getByText('Paid', { exact: true })).toBeVisible();
  await expect(statuses.getByRole('combobox')).toHaveCount(0);
  await expect(page.getByText('To cancel, use your DPD account or contact your account representative.')).toBeVisible();
  await expect(page.getByText('To cancel, contact your Palletways depot with this consignment number.')).toBeVisible();
  await expect(page.getByText('Carrier update: Arrived at depot')).toBeVisible();
  page.once('dialog', async dialog => {
    expect(dialog.message()).toContain('FedEx shipments');
    expect(dialog.message()).not.toContain('request a refund');
    await dialog.accept();
  });
  await page.getByRole('button', { name: 'Cancel FedEx shipments', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Cancel FedEx shipments', exact: true })).toHaveCount(0);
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
});

test('Palletways portal draft, label recovery and cancellation stay separate from dispatch', async ({ page }) => {
  const adminApi = API_BASE.replace(/\/v1$/, '/admin');
  const login = await page.request.post(`${adminApi}/login`, { data: { email: 'admin@midiametal.com', password: 'password' } });
  expect(login.ok()).toBeTruthy();
  const task = {
    required: true, token: 'a'.repeat(64), consignments: [{ reference: 'MM-TEST', draft: true, uncertain: false }],
    response: null as string | null, recorded_at: null as string | null,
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
      return route.fulfill({ json: { order, message: 'Check the shipping details.' } });
    } else if (path === '/706/shipping/palletways/cancellation') {
      expect(request.postDataJSON()).toEqual({ token: task.token, response: 'Deleted in portal' });
      Object.assign(task, { required: false, recorded_at: '2026-12-04T12:00:00Z', response: 'Deleted in portal' });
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
  await expect(page.getByText(/Delete it in the portal/)).toBeVisible();
  await expect(dispatch).toHaveCount(0);
  const shipping = page.getByRole('region', { name: 'Shipping', exact: true });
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
  const panel = page.getByRole('region', { name: 'Palletways cancellation' });
  await expect(panel.getByText(/Delete the draft/)).toBeVisible();
  await expect(shipping.getByText(/Confirm it there/)).toHaveCount(0);
  const record = panel.getByRole('button', { name: 'Record cancellation' });
  await expect(record).toBeDisabled();
  await panel.getByRole('textbox').fill('Deleted in portal');
  await expect(record).toBeDisabled();
  await panel.getByRole('checkbox').check();
  await record.click();
  await expect(shipping.getByText('Palletways cancellation recorded')).toBeVisible();
  await expect(shipping.getByText('Deleted in portal')).toBeVisible();
  await page.getByRole('button', { name: 'Close order' }).click();
  Object.assign(order, { can_book_palletways: false, palletways_cancellation: null, status: 'pending', payment_status: 'pending' });
  order.shipping_metadata.shipments = [];
  await open.click();
  await expect(page.getByText(/New Palletways bookings require payment/)).toBeVisible();
  await expect(dispatch).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Create Palletways draft' })).toHaveCount(0);
});
