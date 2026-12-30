import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { toast } from 'sonner';
import { apiFetch } from '@/lib/api';
import type { DpdPickup } from '@/types/order';
import AdminOrders from './AdminOrders';

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn(), getResolvedApiUrl: () => '/api' }));
const fetchMock = vi.mocked(apiFetch);
const order = (id: number, name: string) => ({ id, order_number: `ORDER-${id}`, customer_name: name, customer_email: 'qa@example.com', created_at: '2026-10-22', total: '10.00', status: 'pending', payment_status: 'pending' });

describe('order sales channels', () => {
  beforeEach(() => fetchMock.mockReset());
  afterEach(() => {
    cleanup();
    vi.useRealTimers();
  });

  it.each([
    [undefined, undefined, 'Website', null],
    ['amazon-uk', undefined, 'Amazon UK', null],
    ['ebay-uk', undefined, 'eBay UK', null],
    ['website', 'google_free', 'Website', 'via Google free listings'],
    ['website', 'google_ads_shopping', 'Website', 'via Google Ads'],
  ])('shows the source on the row and in the original dialog for %s / %s', async (source, attribution, label, via) => {
    const record = { ...order(1, 'Buyer'), order_channel: source, order_attribution: attribution };
    fetchMock.mockResolvedValueOnce({ data: [record], total: 1, last_page: 1 }).mockResolvedValueOnce(record);
    render(<AdminOrders />);
    const row = await screen.findByRole('row', { name: /ORDER-1/ });
    fireEvent.click(within(row).getByRole('button', { name: 'ORDER-1' }));
    const dialog = await screen.findByRole('dialog', { name: 'Order #ORDER-1' });
    for (const element of [row, dialog]) {
      expect(within(element).getByText('Sales channel')).toBeVisible();
      expect(within(element).getByText(label)).toBeVisible();
      if (via) expect(within(element).getByText(via)).toBeVisible();
      else expect(within(element).queryByText(/^via Google/)).toBeNull();
    }
    expect(fetchMock.mock.calls.map(([url]) => url)).toEqual(['/admin/orders?page=1', '/admin/orders/1']);
  });

  it.each(['amazon-uk', 'ebay-uk'])('shows the website detail layout with only permitted fields for %s', async channel => {
    const record = {
      ...order(1, 'Private account'), order_channel: channel, fulfilment_owner: 'seller',
      external_order_ref: 'TEST-REF-1234', ship_by: '2026-07-07T14:30:00Z', placed_at: '2026-07-05T10:00:00Z',
      status: 'delivered', payment_status: 'partially_refunded', tracking_acknowledgement: 'confirmed',
      marketplace_customer: { name: 'Example recipient', email: 'relay@example.invalid', phone: 'Test phone',
        shipping_address: 'Workshop 1, Example Road', notes: 'Side entrance' },
      customer_phone: 'Private telephone', company_name: 'Private company', notes: 'Private note',
      shipping_address: 'Private destination', billing_address: 'Private billing',
      shipping_metadata: { fulfilment_method: 'click_collect', selected_delivery_option: { service: 'Private service' } },
      bank_transfer_details: { account_name: 'Private banking' }, can_confirm_bank_payment: true,
      customer_requests: [{ id: 1 }], stripe_receipt_url: '/private', stripe_payment_intent_id: 'secret',
    };
    fetchMock.mockResolvedValueOnce({ data: [record], total: 1, last_page: 1 }).mockResolvedValueOnce(record);
    render(<AdminOrders />);
    const row = await screen.findByRole('row', { name: /ORDER-1/ });
    fireEvent.click(within(row).getByRole('button', { name: 'ORDER-1' }));
    const dialog = within(await screen.findByRole('dialog', { name: 'Order #ORDER-1' }));
    const customer = within(dialog.getByRole('region', { name: 'Customer Details' }));
    for (const value of [...Object.values(record.marketplace_customer), 'Delivery']) {
      expect(customer.getByText(value)).toBeVisible();
    }
    const payment = within(dialog.getByRole('region', { name: 'Order & payment' }));
    expect(payment.getByText('Delivered')).toHaveClass('bg-green-100');
    expect(payment.getByText('Partially Refunded')).toHaveClass('bg-yellow-100');
    for (const value of ['TEST-REF-1234', 'Midia', '5 Jul 2026, 11:00 UK', '7 Jul 2026, 15:30 UK', 'Confirmed by marketplace']) {
      expect(payment.getByText(value)).toBeVisible();
    }
    expect(payment.getByText(/in the seller portal/)).toBeVisible();
    expect(dialog.queryByText(/Private|qa@example.com|Stripe|Bank transfer|Refund Requests|Click & Collect/i)).toBeNull();
    expect(dialog.queryByRole('combobox')).toBeNull();
    expect(dialog.queryByRole('button', { name: /refund|bank payment/i })).toBeNull();
    expect(within(row).queryByText('Example recipient')).toBeNull();
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });

  it('loads the authorised recipient only while processing and removes it after dispatch', async () => {
    const record = { ...order(1, 'Private buyer'), order_channel: 'amazon-uk', fulfilment_owner: 'seller', status: 'processing',
      can_load_marketplace_customer: true, dispatch: { state: 'labelled', simulated: false, tracking: '12345678' } };
    const list = { data: [record], total: 1, last_page: 1 };
    fetchMock.mockResolvedValueOnce(list).mockResolvedValueOnce(record)
      .mockResolvedValueOnce({ marketplace_customer: { name: 'Live recipient', email: ' ', shipping_address: 'Delivery address' } })
      .mockResolvedValueOnce(record).mockResolvedValueOnce(list)
      .mockResolvedValueOnce({ ...record, status: 'shipped', dispatch: { ...record.dispatch, state: 'confirmed' } }).mockResolvedValueOnce(list);
    render(<AdminOrders />);
    const row = await screen.findByRole('row', { name: /ORDER-1/ });
    fireEvent.click(within(row).getByRole('button', { name: 'ORDER-1' }));
    const dialog = within(await screen.findByRole('dialog', { name: 'Order #ORDER-1' }));
    const customer = within(dialog.getByRole('region', { name: 'Customer Details' }));
    expect(await customer.findByText('Live recipient')).toBeVisible();
    expect(customer.getByText('Delivery address')).toBeVisible();
    expect(customer.getAllByText('Unavailable')).toHaveLength(3);
    expect(fetchMock).toHaveBeenCalledWith('/admin/orders/1/channel-customer', expect.objectContaining({ cache: 'no-store' }));
    await act(async () => { fireEvent.click(dialog.getByRole('button', { name: 'Refresh tracking' })); });
    expect(customer.getByText('Live recipient')).toBeVisible();
    await act(async () => { fireEvent.click(dialog.getByRole('button', { name: 'Refresh tracking' })); });
    expect(customer.getAllByText('Unavailable')).toHaveLength(5);
    expect(fetchMock.mock.calls.filter(([url]) => url.endsWith('channel-customer'))).toHaveLength(1);
  });

  it('discards a late response after closing and safely handles a failed customer lookup', async () => {
    const record = { ...order(1, 'Private buyer'), order_channel: 'ebay-uk', fulfilment_owner: 'seller', status: 'processing',
      can_load_marketplace_customer: true };
    let resolveFirst!: (value: unknown) => void;
    const first = new Promise(resolve => { resolveFirst = resolve; });
    fetchMock.mockResolvedValueOnce({ data: [record], total: 1, last_page: 1 }).mockResolvedValueOnce(record)
      .mockReturnValueOnce(first).mockResolvedValueOnce(record).mockRejectedValueOnce(new Error('Private provider response'));
    render(<AdminOrders />);
    const open = await screen.findByRole('button', { name: 'ORDER-1' });
    fireEvent.click(open);
    const dialog = within(await screen.findByRole('dialog', { name: 'Order #ORDER-1' }));
    expect(dialog.getAllByText('Loading…')).toHaveLength(5);
    const signal = fetchMock.mock.calls[2][1]?.signal;
    fireEvent.click(dialog.getByRole('button', { name: 'Close order' }));
    expect(signal?.aborted).toBe(true);
    fireEvent.click(open);
    const reopened = within(await screen.findByRole('dialog', { name: 'Order #ORDER-1' }));
    await act(async () => { resolveFirst({ marketplace_customer: { name: 'Stale buyer' } }); });
    const customer = within(reopened.getByRole('region', { name: 'Customer Details' }));
    expect(customer.getAllByText('Unavailable')).toHaveLength(5);
    expect(reopened.queryByText(/Private|Stale|qa@example.com/)).toBeNull();
    expect(fetchMock).toHaveBeenCalledTimes(5);
  });

  it('uses website pickup controls for a seller parcel and refreshes the dispatch after a scan', async () => {
    const dispatch = { state: 'ready', simulated: true, parcel: { length: 51.5, width: 51.5, height: 6.7, weight: 1.65 } };
    const record = { ...order(1, 'Seller'), order_channel: 'amazon-uk', fulfilment_owner: 'seller', status: 'processing', payment_status: 'paid', dispatch };
    const labelled = { ...record, dispatch: { ...dispatch, state: 'labelled', tracking: 'TEST-123' }, can_mark_dpd_ready: true, dpd_pickup: null };
    const ready = { ...labelled, can_mark_dpd_ready: false, dpd_pickup: { status: 'ready' } };
    const shipped = { ...ready, status: 'shipped', dispatch: { ...ready.dispatch, state: 'confirmed' }, dpd_pickup: { status: 'booked' } };
    const list = (row: typeof record) => ({ data: [row], total: 1, last_page: 1 });
    fetchMock.mockResolvedValueOnce(list(record)).mockResolvedValueOnce({ ...record, marketplace_customer: { name: 'Practice recipient' } })
      .mockResolvedValueOnce(labelled).mockResolvedValueOnce(list(labelled))
      .mockResolvedValueOnce({ order: ready }).mockResolvedValueOnce(list(ready))
      .mockResolvedValueOnce({ order: labelled }).mockResolvedValueOnce(list(labelled))
      .mockResolvedValueOnce({ order: ready }).mockResolvedValueOnce(list(ready))
      .mockResolvedValueOnce(shipped).mockResolvedValueOnce(list(shipped));
    render(<AdminOrders />);
    fireEvent.click(await screen.findByRole('button', { name: 'ORDER-1' }));
    const dialog = within(await screen.findByRole('dialog', { name: 'Order #ORDER-1' }));
    expect(dialog.getByText('Simulation only.')).toBeVisible();
    expect(dialog.getByText('Practice recipient')).toBeVisible();
    expect(dialog.queryByRole('button', { name: /refund/i })).toBeNull();
    const book = dialog.getByRole('button', { name: 'Create test label' });
    expect(book).toBeDisabled();
    fireEvent.click(dialog.getByRole('checkbox'));
    fireEvent.click(book);
    expect(await dialog.findByRole('link', { name: 'Download test label' })).toHaveAttribute('href', '/api/admin/orders/1/channel-label');
    expect(dialog.queryByRole('checkbox')).toBeNull();
    expect(dialog.queryByText(/handover|submitted to DPD/i)).toBeNull();
    expect(dialog.getByText(/30 seconds.*1 minute.*2 minutes/)).toBeVisible();
    fireEvent.click(dialog.getByRole('button', { name: 'Mark ready for pickup' }));
    expect(dialog.getByRole('button', { name: 'Refresh tracking' })).toBeDisabled();
    await screen.findByText('DPD pickup · Ready for booking');
    fireEvent.click(dialog.getByRole('button', { name: 'Cancel pickup' }));
    await screen.findByText('DPD pickup · Awaiting readiness');
    fireEvent.click(dialog.getByRole('button', { name: 'Mark ready for pickup' }));
    await screen.findByText('DPD pickup · Ready for booking');
    fireEvent.click(dialog.getByRole('button', { name: 'Refresh tracking' }));
    expect(await within(dialog.getByRole('region', { name: 'Order & payment' })).findByText('Shipped')).toBeVisible();
    expect(dialog.getByText('Practice recipient')).toBeVisible();
    expect(dialog.queryByRole('button', { name: 'Cancel pickup' })).toBeNull();
    expect(dialog.queryByRole('link', { name: 'Download test label' })).toBeNull();
    const posts = fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST');
    expect(posts.map(([url, options]) => [url, options?.body && JSON.parse(String(options.body))])).toEqual([
      ['/admin/orders/1/channel-dispatch', { action: 'book', confirmed: true }],
      ['/admin/orders/1/shipping/pickup/ready', undefined],
      ['/admin/orders/1/shipping/pickup/cancel', { expected_status: 'ready', reference: null }],
      ['/admin/orders/1/shipping/pickup/ready', undefined],
      ['/admin/orders/1/channel-dispatch', { action: 'refresh' }],
    ]);
  });

  it('polls only visible simulated pickups through delivery and stops once delivered', async () => {
    const ready = { ...order(2, 'Seller'), order_channel: 'ebay-uk', fulfilment_owner: 'seller', status: 'processing', payment_status: 'paid',
      dispatch: { state: 'labelled', simulated: true, tracking: 'TEST-123' }, can_mark_dpd_ready: false, dpd_pickup: { status: 'ready' } };
    const booked = { ...ready, dpd_pickup: { status: 'booked' } };
    const shipped = { ...booked, status: 'shipped', dispatch: { ...booked.dispatch, state: 'confirmed' } };
    const delivered = { ...shipped, status: 'delivered' };
    const list = { data: [ready], total: 1, last_page: 1 };
    fetchMock.mockResolvedValueOnce(list).mockResolvedValueOnce(ready)
      .mockResolvedValueOnce(booked).mockResolvedValueOnce(list)
      .mockResolvedValueOnce(shipped).mockResolvedValueOnce(list)
      .mockResolvedValueOnce(delivered).mockResolvedValueOnce(list);
    render(<AdminOrders />);
    const open = await screen.findByRole('button', { name: 'ORDER-2' });
    vi.useFakeTimers();
    await act(async () => { fireEvent.click(open); });
    const dialog = within(screen.getByRole('dialog', { name: 'Order #ORDER-2' }));
    const tick = () => act(async () => { await vi.advanceTimersByTimeAsync(15_000); });
    const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
    try {
      await tick();
      expect(fetchMock).toHaveBeenCalledTimes(2);
    } finally {
      hidden.mockRestore();
    }
    await tick();
    expect(dialog.getByText('Booked')).toBeVisible();
    await tick();
    expect(within(dialog.getByRole('region', { name: 'Order & payment' })).getByText('Shipped')).toBeVisible();
    expect(dialog.queryByRole('button', { name: 'Cancel pickup' })).toBeNull();
    await tick();
    expect(within(dialog.getByRole('region', { name: 'Order & payment' })).getByText('Delivered')).toBeVisible();
    expect(dialog.queryByRole('button', { name: 'Refresh tracking' })).toBeNull();
    await tick();
    expect(fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST')).toEqual(
      Array(3).fill(['/admin/orders/2/channel-dispatch', expect.objectContaining({ body: JSON.stringify({ action: 'refresh' }) })])
    );
  });

  it('never polls real seller orders and lets staff refresh DPD tracking manually', async () => {
    const booked = { ...order(3, 'Seller'), order_channel: 'ebay-uk', fulfilment_owner: 'seller', status: 'processing', payment_status: 'paid',
      dispatch: { state: 'labelled', simulated: false, tracking: '123456' }, dpd_pickup: { status: 'booked' }, tracking_number: '123456' };
    const list = { data: [booked], total: 1, last_page: 1 };
    fetchMock.mockResolvedValueOnce(list).mockResolvedValueOnce(booked)
      .mockResolvedValueOnce({ ...booked, status: 'shipped', dispatch: { ...booked.dispatch, state: 'queued' } }).mockResolvedValueOnce(list);
    render(<AdminOrders />);
    const open = await screen.findByRole('button', { name: 'ORDER-3' });
    vi.useFakeTimers();
    await act(async () => { fireEvent.click(open); });
    const dialog = within(screen.getByRole('dialog', { name: 'Order #ORDER-3' }));
    expect(dialog.getByText(/scans the parcel/)).toBeVisible();
    await act(async () => { await vi.advanceTimersByTimeAsync(60_000); });
    expect(fetchMock).toHaveBeenCalledTimes(2);
    await act(async () => { fireEvent.click(dialog.getByRole('button', { name: 'Refresh tracking' })); });
    expect(dialog.getByText('Tracking queued')).toBeVisible();
    expect(dialog.queryByRole('button', { name: 'Cancel pickup' })).toBeNull();
    await act(async () => { await vi.advanceTimersByTimeAsync(60_000); });
    expect(fetchMock).toHaveBeenCalledTimes(4);
  });

  it('keeps externally fulfilled orders read-only even if a shipping action is present', async () => {
    const record = { ...order(2, 'Seller'), order_channel: 'ebay-uk', fulfilment_owner: 'marketplace', dispatch: { state: 'ready' },
      status: 'processing', can_load_marketplace_customer: true };
    fetchMock.mockResolvedValueOnce({ data: [record], total: 1, last_page: 1 }).mockResolvedValueOnce(record);
    render(<AdminOrders />);
    fireEvent.click(await screen.findByRole('button', { name: 'ORDER-2' }));
    const dialog = within(await screen.findByRole('dialog', { name: 'Order #ORDER-2' }));
    expect(dialog.getByText(/marketplace handles delivery/)).toBeVisible();
    expect(within(dialog.getByRole('region', { name: 'Customer Details' })).getAllByText('Unavailable')).toHaveLength(5);
    expect(dialog.getByRole('region', { name: 'Order & payment' })).toBeVisible();
    expect(dialog.queryByRole('checkbox')).toBeNull();
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });

  it('labels the channel selector and sends marketplace, free and paid filters alongside search and status', async () => {
    fetchMock.mockResolvedValue({ data: [], total: 0, last_page: 1 });
    render(<AdminOrders />);
    const filter = screen.getByRole('combobox', { name: 'Sales channel' });
    expect(screen.getByText('Sales channel')).toBeVisible();
    await screen.findByText('No orders found.');
    fireEvent.change(screen.getByLabelText('Search orders'), { target: { value: 'buyer' } });
    fireEvent.change(screen.getByLabelText('Order status'), { target: { value: 'processing' } });
    for (const [value, scope] of [
      ['amazon-uk', '&channel=amazon-uk'],
      ['ebay-uk', '&channel=ebay-uk'],
      ['google-shopping', '&channel=website&attribution=google_shopping'],
      ['google_free', '&channel=website&attribution=google_free'],
      ['google-ads', '&channel=website&attribution=google_ads_shopping'],
      ['website', '&channel=website'],
      ['', ''],
    ]) {
      fireEvent.change(filter, { target: { value } });
      await waitFor(() => expect(fetchMock).toHaveBeenLastCalledWith(`/admin/orders?page=1${scope}&search=buyer&status=processing`));
    }
  });

  it('retains the dates and status when moving between paid and free website referrals without leaking search text into links', async () => {
    const navigate = vi.fn();
    const params = new URLSearchParams('channel=website&attribution=google_ads_shopping&from=2026-10-21&through=2026-10-25&status=pending');
    fetchMock.mockResolvedValue({ data: [], total: 0, last_page: 1 });
    render(<AdminOrders route={{ params, navigate, close: vi.fn(), fromSales: true }} />);
    const filter = screen.getByRole('combobox', { name: 'Sales channel' });
    expect(filter).toHaveValue('google-ads');
    await screen.findByText('No orders found.');
    expect(fetchMock).toHaveBeenLastCalledWith('/admin/orders?page=1&channel=website&attribution=google_ads_shopping&from=2026-10-21&through=2026-10-25&status=pending');
    fireEvent.change(screen.getByLabelText('Search orders'), { target: { value: 'buyer' } });
    fireEvent.change(filter, { target: { value: 'google_free' } });
    expect(navigate).toHaveBeenCalledWith({ search: 'channel=website&attribution=google_free&status=pending&from=2026-10-21&through=2026-10-25' }, { replace: true });
  });
});

describe('admin order access beyond the first page', () => {
  beforeEach(() => fetchMock.mockReset());
  afterEach(cleanup);

  it('loads the next page and searches all orders from page one', async () => {
    fetchMock.mockResolvedValueOnce({ data: [order(16, 'Recent buyer')], total: 16, last_page: 2 })
      .mockResolvedValueOnce({ data: [order(1, 'Older buyer')], total: 16, last_page: 2 })
      .mockResolvedValueOnce({ data: [order(1, 'Older buyer')], total: 1, last_page: 1 });
    render(<AdminOrders />);
    await screen.findByText('Recent buyer');
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    await screen.findByText('Older buyer');
    expect(fetchMock).toHaveBeenLastCalledWith('/admin/orders?page=2');
    fireEvent.change(screen.getByRole('textbox', { name: 'Search orders' }), { target: { value: 'Older' } });
    await waitFor(() => expect(fetchMock).toHaveBeenLastCalledWith('/admin/orders?page=1&search=Older'));
    await screen.findByText('Page 1 of 1 · 1 orders');
    expect(screen.getByRole('button', { name: 'Next' })).toBeDisabled();
  });

  it('sends the status with the search and allows retry after a failure', async () => {
    fetchMock.mockResolvedValueOnce({ data: [], total: 0, last_page: 1 })
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce({ data: [], total: 0, last_page: 1 });
    render(<AdminOrders />);
    await screen.findByText('No orders found.');
    fireEvent.change(screen.getByRole('textbox', { name: 'Search orders' }), { target: { value: 'buyer' } });
    fireEvent.change(screen.getByRole('combobox', { name: 'Order status' }), { target: { value: 'shipped' } });
    await screen.findByRole('alert');
    expect(fetchMock).toHaveBeenLastCalledWith('/admin/orders?page=1&search=buyer&status=shipped');
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    await screen.findByText('No orders found.');
  });
});

describe('admin shipping and DPD pickup', () => {
  const pickupOrder = (pickup: DpdPickup | null, canMarkReady = false, id = 1) => ({
    ...order(id, 'Warehouse buyer'), payment_status: 'paid', dpd_pickup: pickup, can_mark_dpd_ready: canMarkReady,
  });
  const page = (...orders: ReturnType<typeof pickupOrder>[]) => ({ data: orders, total: orders.length, last_page: 1 });
  const open = async (record: ReturnType<typeof pickupOrder>, ...trackingResponses: unknown[]) => {
    fetchMock.mockResolvedValueOnce(page(record)).mockResolvedValueOnce(record);
    for (const response of trackingResponses) fetchMock.mockResolvedValueOnce(response);
    render(<AdminOrders canManagePayments />);
    fireEvent.click(await screen.findByRole('button', { name: 'View order ORDER-1' }));
    await screen.findByRole('heading', { name: 'Order #ORDER-1' });
  };
  const expectLabelDownload = (url: string, name = 'Download shipping label') => {
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    fireEvent.click(screen.getByRole('button', { name }));
    expect(click).toHaveBeenCalledTimes(1);
    expect(click.mock.contexts[0]).toHaveAttribute('href', url);
    expect(click.mock.contexts[0]).toHaveAttribute('download');
    click.mockRestore();
  };
  beforeEach(() => fetchMock.mockReset());
  afterEach(() => { cleanup(); vi.restoreAllMocks(); });

  const draft = {
    reference: 'MM-TEST', pending_action: 'delete', delete_verification: 'unverified',
    can_confirm: false, can_delete: false, weight_kg: 51, lifts: 1, units: { MQP: 1 },
  };
  const cancellation = {
    required: true, token: 'cancel-1', response: null, recorded_at: null,
    consignments: [{ reference: draft.reference, draft: false, uncertain: true }],
  };
  const cancelledOrder = {
    ...pickupOrder(null), status: 'cancelled', payment_status: 'refunded', can_book_palletways: false,
    palletways_booking_mode: 'confirm', palletways_draft: draft, palletways_cancellation: cancellation,
    shipping_metadata: {
      mode: 'live', selected_delivery_option: { carrier_options: { palletways: {} } },
      shipments: [{ provider: 'palletways', shipment_id: '123', status: 'pre_transit', requires_confirmation: true }],
    },
  };

  const draftEndpoint = '/admin/orders/1/shipping/palletways/draft';
  const draftCheck = [draftEndpoint, { method: 'POST', body: JSON.stringify({ action: 'check', reference: draft.reference }) }];
  const posts = () => fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST');
  const pendingTuffnells = {
    ...pickupOrder(null), status: 'processing', can_book_tuffnells: false,
    tuffnells_booking: { state: 'awaiting_payment', reference: 'ORDER-1', total_pence: 1284, checkout_url: 'https://checkout.stripe.com/c/pay/cs_test_booking' },
    shipping_metadata: { mode: 'live', selected_delivery_option: { carrier_options: { tuffnells: {} }, parcel_summary: { parcel_count: 2 } } },
  };
  const bookedTuffnells = {
    ...pendingTuffnells,
    tuffnells_booking: { state: 'booked', reference: 'ORDER-1', tracking_number: 'TN0481290377' },
    shipping_metadata: {
      ...pendingTuffnells.shipping_metadata,
      shipments: [1, 2].map(n => ({
        provider: 'tuffnells', status: 'pre_transit', parcel_reference: `parcel-${n}`, shipment_id: 'TN0481290377',
        tracking_number: 'TN0481290377', label_path: n === 1 ? 'shipping-labels/tuffnells/1.pdf' : null,
      })),
    },
  };

  it('confirms a live collection, then offers payment and links the existing booking without retrying', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true);
    const unbooked = { ...pendingTuffnells, can_book_tuffnells: true, tuffnells_booking: null };
    await open(unbooked);
    const book = screen.getByRole('button', { name: 'Book delivery' });
    fireEvent.click(book);
    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('Tuffnells booking including collection'));
    expect(posts()).toEqual([]);
    fetchMock.mockResolvedValueOnce(pendingTuffnells).mockResolvedValueOnce(page(pendingTuffnells));
    fireEvent.click(book);
    const link = await screen.findByRole('link', { name: 'Pay Tuffnells £12.84' });
    expect(link).toHaveAttribute('href', pendingTuffnells.tuffnells_booking.checkout_url);
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    expect(screen.queryByRole('button', { name: /Create shipping label|Book delivery|Cancel Tuffnells/ })).toBeNull();
    const input = screen.getByRole('textbox', { name: /Tuffnells tracking number/ });
    const attach = screen.getByRole('button', { name: 'Link booking' });
    fireEvent.change(input, { target: { value: 'wrong' } });
    expect(attach).toBeDisabled();
    fireEvent.change(input, { target: { value: ' tn0481290377 ' } });
    fetchMock.mockResolvedValueOnce(bookedTuffnells).mockResolvedValueOnce(page(bookedTuffnells));
    fireEvent.click(attach);
    expect(await screen.findByText(/attach one copy at each end/)).toBeVisible();
    expect(screen.queryByRole('link', { name: /Pay Tuffnells/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /Create shipping label|Book delivery/ })).toBeNull();
    expect(screen.getAllByRole('link', { name: 'Download Tuffnells label' })).toHaveLength(1);
    expect(posts()).toEqual([
      ['/admin/orders/1/shipping/label', { method: 'POST', body: undefined }],
      ['/admin/orders/1/shipping/tuffnells/confirm', { method: 'POST', body: '{"tracking_number":"TN0481290377"}' }],
    ]);
  });

  it('searches for an uncertain booking without resubmitting it or requesting a payment', async () => {
    const needsReview = { ...pendingTuffnells, tuffnells_booking: { ...pendingTuffnells.tuffnells_booking, state: 'needs_review' } };
    await open(needsReview);
    expect(screen.queryByRole('button', { name: /Create shipping label|Book delivery/ })).toBeNull();
    expect(screen.queryByRole('link', { name: /Pay Tuffnells/ })).toBeNull();
    fetchMock.mockResolvedValueOnce(bookedTuffnells).mockResolvedValueOnce(page(bookedTuffnells));
    fireEvent.click(screen.getByRole('button', { name: 'Find and link booking' }));
    expect(await screen.findByRole('button', { name: 'Download shipping label' })).toBeVisible();
    expect(posts()).toEqual([
      ['/admin/orders/1/shipping/tuffnells/confirm', { method: 'POST', body: '{"find_by_reference":true}' }],
    ]);
  });

  it('keeps an unmatched payment pending and never creates a second booking', async () => {
    const failure = vi.spyOn(toast, 'error').mockReturnValue(1);
    await open(pendingTuffnells);
    fetchMock.mockRejectedValueOnce(new Error('No matching Tuffnells consignment found yet.')).mockResolvedValueOnce(pendingTuffnells);
    fireEvent.click(screen.getByRole('button', { name: 'Find and link booking' }));
    await waitFor(() => expect(failure).toHaveBeenCalledWith('No matching Tuffnells consignment found yet.'));
    expect(await screen.findByRole('link', { name: /Pay Tuffnells/ })).toHaveAttribute('href', pendingTuffnells.tuffnells_booking.checkout_url);
    expect(screen.queryByRole('button', { name: /Book delivery|Create shipping label/ })).toBeNull();
    expect(posts()).toEqual([
      ['/admin/orders/1/shipping/tuffnells/confirm', { method: 'POST', body: '{"find_by_reference":true}' }],
    ]);
  });

  it.each([1582, undefined])('requires manual acceptance of a new price (%s) before linking, with no retry or old payment link', async new_total_pence => {
    const changed = { ...pendingTuffnells, tuffnells_booking: { ...pendingTuffnells.tuffnells_booking, state: 'price_changed', new_total_pence } };
    await open(changed);
    expect(screen.getByRole('heading', { name: 'Tuffnells price changed' })).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Find and link booking' })).toBeNull();
    const notice = screen.getByText(/book manually in your Tuffnells account with the same order reference/);
    expect(notice).toHaveTextContent(new_total_pence ? 'Review the new price of £15.82 (originally £12.84)' : 'Review the new price (originally £12.84)');
    expect(screen.queryByRole('button', { name: /Create shipping label|Book delivery/ })).toBeNull();
    expect(screen.queryByRole('link', { name: /Pay Tuffnells/ })).toBeNull();
    fireEvent.change(screen.getByRole('textbox', { name: /Tuffnells tracking number/ }), { target: { value: 'TN0481290377' } });
    fetchMock.mockResolvedValueOnce(bookedTuffnells).mockResolvedValueOnce(page(bookedTuffnells));
    fireEvent.click(screen.getByRole('button', { name: 'Link booking' }));
    expect(await screen.findByRole('link', { name: 'Download Tuffnells label' })).toBeVisible();
    expect(posts()).toEqual([
      ['/admin/orders/1/shipping/tuffnells/confirm', { method: 'POST', body: '{"tracking_number":"TN0481290377"}' }],
    ]);
  });

  it('prevents payment and dispatch for a refunded order', async () => {
    await open({ ...pendingTuffnells, payment_status: 'refunded', status: 'cancelled' });
    expect(screen.queryByRole('link', { name: /Pay Tuffnells/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /Link booking|Create shipping label|Book delivery/ })).toBeNull();
    expect(posts()).toEqual([]);
  });

  it.each(['http://checkout.stripe.com/c/pay/123', 'https://checkout.stripe.com.attacker.invalid/c/pay/123', 'https://other@checkout.stripe.com/c/pay/123', 'javascript:alert(1)'])(
    'rejects an invalid carrier payment link %s and offers manual reconciliation', async checkout_url => {
      const invalid = { ...pendingTuffnells, tuffnells_booking: { ...pendingTuffnells.tuffnells_booking, checkout_url } };
      await open(invalid);
      expect(screen.queryByRole('link', { name: /Pay Tuffnells/ })).toBeNull();
      expect(screen.getByRole('button', { name: 'Link booking' })).toBeVisible();
      expect(screen.queryByRole('button', { name: /Create shipping label|Book delivery/ })).toBeNull();
      expect(posts()).toEqual([]);
    },
  );

  it.each([false, true])('recovers missing labels without repeating the booking (stale path: %s)', async stalePath => {
    const missing = {
      ...bookedTuffnells,
      tuffnells_booking: { ...bookedTuffnells.tuffnells_booking, needs_label: true },
      shipping_metadata: stalePath ? bookedTuffnells.shipping_metadata
        : { ...bookedTuffnells.shipping_metadata, shipments: bookedTuffnells.shipping_metadata.shipments.map(s => ({ ...s, label_path: null })) },
    };
    await open(missing, missing);
    const retrieve = screen.getByRole('button', { name: 'Retrieve Tuffnells labels' });
    expect(screen.queryByRole('button', { name: 'Download shipping label' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Download Tuffnells label' })).toBeNull();
    await waitFor(() => expect(retrieve).toBeEnabled());
    const confirm = vi.spyOn(window, 'confirm');
    fetchMock.mockResolvedValueOnce(bookedTuffnells).mockResolvedValueOnce(bookedTuffnells).mockResolvedValueOnce(page(bookedTuffnells));
    fireEvent.click(retrieve);
    expect(await screen.findByRole('button', { name: 'Download shipping label' })).toBeVisible();
    expect(confirm).not.toHaveBeenCalled();
    expect(posts().filter(([url]) => url.endsWith('/shipping/label'))).toHaveLength(1);
  });

  it('does not offer to book or print labels after Tuffnells has collected the parcels', async () => {
    const collected = {
      ...bookedTuffnells, tuffnells_booking: { ...bookedTuffnells.tuffnells_booking, needs_label: false },
      shipping_metadata: { ...bookedTuffnells.shipping_metadata, shipments: bookedTuffnells.shipping_metadata.shipments.map(s => ({ ...s, status: 'in_transit', label_path: null })) },
    };
    await open(collected, collected);
    expect(screen.queryByRole('button', { name: /Create shipping label|Book delivery|Retrieve Tuffnells labels|Cancel Tuffnells booking/ })).toBeNull();
    expect(posts()).toEqual([['/admin/orders/1/shipping/track', { method: 'POST' }]]);
  });

  it('blocks a new booking when Tuffnells has not been enabled', async () => {
    const unbooked = { ...pendingTuffnells, tuffnells_booking: null };
    await open(unbooked);
    expect(screen.getByText('Tuffnells booking is disabled for this account.')).toBeVisible();
    expect(screen.queryByRole('button', { name: /Create shipping label|Book delivery/ })).toBeNull();
    expect(posts()).toEqual([]);
  });

  it('only cancels Tuffnells after confirmation and does not rebook voided parcels', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true);
    await open(bookedTuffnells, bookedTuffnells);
    const cancel = screen.getByRole('button', { name: 'Cancel Tuffnells booking' });
    await waitFor(() => expect(cancel).toBeEnabled());
    fireEvent.click(cancel);
    expect(confirm).toHaveBeenCalledWith(expect.stringContaining("customer's payment stay unchanged"));
    expect(posts()).toHaveLength(1); // Initial tracking only.
    const cancelled = {
      ...bookedTuffnells, tuffnells_booking: { ...bookedTuffnells.tuffnells_booking, state: 'voided' },
      shipping_metadata: { ...bookedTuffnells.shipping_metadata, shipments: bookedTuffnells.shipping_metadata.shipments.map(s => ({ ...s, status: 'voided' })) },
    };
    fetchMock.mockResolvedValueOnce(cancelled).mockResolvedValueOnce(page(cancelled));
    fireEvent.click(cancel);
    await waitFor(() => expect(cancel).not.toBeInTheDocument());
    expect(posts()[1]).toEqual(['/admin/orders/1/shipping/void', { method: 'POST', body: '{"carrier":"tuffnells"}' }]);
    expect(screen.queryByRole('button', { name: /Download shipping label|Create shipping label|Book delivery/ })).toBeNull();
  });
  const outstanding = {
    ...cancelledOrder, palletways_draft: { ...draft, delete_verification: 'outstanding', can_delete: true, delete_version: 1 },
  };
  const expectNoManualControls = () => {
    expect(screen.queryByRole('region', { name: 'Palletways cancellation' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Record cancellation|Check status/i })).toBeNull();
    expect(screen.queryByText(/Palletways cancellation required|Palletways draft outstanding|Palletways still|before deleting it/i)).toBeNull();
  };

  it('checks an uncertain deletion on open and only deletes the verified outstanding draft on approval', async () => {
    const success = vi.spyOn(toast, 'success');
    const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true);
    await open(cancelledOrder, { state: 'pending', order: outstanding });
    const panel = within(screen.getByRole('region', { name: 'Palletways draft' }));
    const discard = await panel.findByRole('button', { name: 'Delete draft' });
    expect(discard).toBeEnabled();
    expect(panel.getAllByRole('button')).toEqual([discard]);
    expect(panel.queryByRole('alert')).toBeNull();
    expectNoManualControls();
    expect(success).not.toHaveBeenCalled();

    fireEvent.click(discard);
    expect(confirm).toHaveBeenCalledWith(expect.stringContaining(draft.reference));
    expect(posts()).toEqual([draftCheck]);
    const removed = {
      ...cancelledOrder, palletways_draft: null, palletways_draft_deleted: true, palletways_cancellation: null, shipping_status: 'voided',
      shipping_metadata: { ...cancelledOrder.shipping_metadata, shipments: [] },
    };
    fetchMock.mockResolvedValueOnce({ state: 'deleted', order: removed }).mockResolvedValueOnce(page(removed));
    fireEvent.click(discard);
    expect(await screen.findByText('Draft deleted')).toBeVisible();
    expect(screen.queryByText('Palletways draft outstanding')).toBeNull();
    expect(screen.queryByRole('region', { name: 'Palletways draft' })).toBeNull();
    expect(posts()).toEqual([
      draftCheck, [draftEndpoint, { method: 'POST', body: JSON.stringify({ action: 'delete', reference: draft.reference, delete_version: 1 }) }],
    ]);
  });

  it('shows a single Delete draft action instead of manual cancellation for an unsent draft', async () => {
    const unsent = {
      ...cancelledOrder, palletways_draft_deleted: true,
      palletways_draft: { ...draft, pending_action: null, delete_verification: null, can_delete: true },
      palletways_cancellation: { ...cancellation, consignments: [{ reference: draft.reference, draft: true, uncertain: false }] },
    };
    await open(unsent);
    expect(screen.getByRole('button', { name: 'Delete draft' })).toBeEnabled();
    expect(screen.queryByText('Draft deleted')).toBeNull();
    expect(screen.queryByRole('region', { name: 'Palletways cancellation' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Confirm and send to depot' })).toBeNull();
  });

  it.each([
    { reason: 'missing', savedDraft: { ...draft, missing: true, delete_verification: 'missing' }, consignments: cancellation.consignments },
    { reason: 'confirmed', savedDraft: null, consignments: [{ reference: draft.reference, draft: false, uncertain: false }] },
    { reason: 'additional', savedDraft: outstanding.palletways_draft,
      consignments: [...cancellation.consignments, { reference: 'MM-OTHER', draft: false, uncertain: false }] },
  ])('omits the cancellation screen for $reason consignments', async ({ reason, savedDraft, consignments }) => {
    const record = { ...cancelledOrder, palletways_draft: savedDraft, palletways_cancellation: { ...cancellation, consignments } };
    await open(record, { state: 'pending', order: record });
    expectNoManualControls();
    if (!savedDraft?.can_delete) expect(screen.queryByRole('button', { name: 'Delete draft' })).toBeNull();
    expect(posts()).toEqual(reason === 'missing' ? [draftCheck] : []);
  });

  it('keeps unverified actions blocked when a check fails, and checks once on the next open', async () => {
    const warning = vi.spyOn(toast, 'warning');
    const success = vi.spyOn(toast, 'success');
    const record = {
      ...pickupOrder(null), palletways_booking_mode: 'confirm', can_book_palletways: true,
      palletways_draft: draft, shipping_metadata: { mode: 'live', shipments: [], selected_delivery_option: { carrier_options: { palletways: {} } } },
    };
    fetchMock.mockResolvedValueOnce(page(record)).mockResolvedValueOnce(record).mockRejectedValueOnce(new Error('offline'));
    render(<AdminOrders />);
    fireEvent.click(await screen.findByRole('button', { name: 'View order ORDER-1' }));
    expect(await screen.findByText('Deletion unverified')).toBeVisible();
    expectNoManualControls();
    expect(screen.queryByRole('button', { name: /Delete draft|Confirm and send|Book and send|Create Palletways draft/ })).toBeNull();
    expect(posts()).toEqual([draftCheck]);

    fetchMock.mockResolvedValueOnce(record).mockResolvedValueOnce(page(record));
    fireEvent.click(screen.getByRole('button', { name: 'Close order' }));
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(5));
    expect(posts()).toEqual([draftCheck]);
    const removed = { ...record, palletways_draft: null, palletways_draft_deleted: true };
    fetchMock.mockResolvedValueOnce(record).mockResolvedValueOnce({ state: 'deleted', order: removed });
    fireEvent.click(await screen.findByRole('button', { name: 'View order ORDER-1' }));
    expect(await screen.findByText('Draft deleted')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Create Palletways draft' })).toBeEnabled();
    expect(warning).not.toHaveBeenCalled();
    expect(success).not.toHaveBeenCalled();
    expect(posts()).toEqual([draftCheck, draftCheck]);
  });

  it('does not repeat a deletion or show the old warning when the follow-up lookup is inconclusive', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    const warning = vi.spyOn(toast, 'warning');
    await open(outstanding);
    fetchMock.mockResolvedValueOnce({ state: 'pending', order: cancelledOrder })
      .mockResolvedValueOnce({ state: 'pending', order: cancelledOrder }).mockResolvedValueOnce(page(cancelledOrder));
    fireEvent.click(screen.getByRole('button', { name: 'Delete draft' }));
    expect(await screen.findByText('Deletion unverified')).toBeVisible();
    expectNoManualControls();
    expect(screen.queryByRole('button', { name: 'Delete draft' })).toBeNull();
    expect(warning).not.toHaveBeenCalled();
    expect(posts()).toEqual([
      [draftEndpoint, { method: 'POST', body: JSON.stringify({ action: 'delete', reference: draft.reference, delete_version: 1 }) }],
      draftCheck,
    ]);
  });

  it('cannot dispatch or create a replacement while a pending dispatch is being checked', async () => {
    const record = {
      ...pickupOrder(null), palletways_booking_mode: 'confirm', can_book_palletways: true,
      palletways_draft: { ...draft, pending_action: 'confirm', delete_verification: null },
      shipping_metadata: { mode: 'live', shipments: [], selected_delivery_option: { carrier_options: { palletways: {} } } },
    };
    let finish!: (result: unknown) => void;
    const check = new Promise(resolve => { finish = resolve; });
    await open(record, check);
    expect(screen.getByText('Dispatch unverified')).toBeVisible();
    expectNoManualControls();
    expect(screen.queryByRole('button', { name: /Delete draft|send to depot|Create Palletways draft/i })).toBeNull();
    fetchMock.mockResolvedValueOnce(record).mockResolvedValueOnce(page(record));
    fireEvent.click(screen.getByRole('button', { name: 'Close order' }));
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(5));
    finish({ state: 'confirmed', order: { ...record, palletways_draft: null } });
    await check;
    expect(screen.queryByRole('heading', { name: 'Order #ORDER-1' })).toBeNull();
    expect(posts()).toEqual([draftCheck]);
  });

  it('opens and closes with current tracking and pickup, and shows the carrier number read-only', async () => {
    const shipment = {
      carrier: 'DPD', provider: 'dpd', service: 'DPD Test Delivery', status: 'pre_transit',
      shipment_id: 'ship-123', tracking_number: 'DPD123', label_path: 'shipping-labels/dpd.pdf',
      tracking_url: 'https://www.dpd.co.uk/tracking/DPD123',
    };
    const record = {
      ...pickupOrder({ status: 'ready', parcel_count: 1, order_count: 1 }), status: 'processing', tracking_number: 'DPD123',
      shipping_metadata: { mode: 'mock', shipments: [shipment] },
    };
    const tracked = { ...record, shipping_status: 'in_transit', dpd_pickup: { status: 'booked' as const, reference: 'COLL-1' } };
    await open(record, tracked);
    const statuses = within(screen.getByRole('region', { name: 'Order & payment' }));
    expect(statuses.getByText('Processing')).toBeVisible();
    expect(statuses.getByText('Paid')).toBeVisible();
    expect(statuses.queryByRole('combobox')).toBeNull();
    const shipping = within(screen.getByRole('region', { name: 'Shipping' }));
    expect(shipping.getByText('DPD Test Delivery')).toBeVisible();
    expect(await shipping.findByText('in transit')).toBeVisible();
    expect(shipping.getByText('ship-123')).toBeVisible();
    expect(shipping.queryByRole('button', { name: 'Create shipping label' })).toBeNull();
    expectLabelDownload('/api/admin/orders/1/shipping/label/download?shipment=0');
    expect(shipping.getByRole('link', { name: 'Track DPD shipment' })).toHaveAttribute('href', shipment.tracking_url);
    expect(shipping.getByRole('button', { name: 'Cancel shipment' })).toBeVisible();
    expect(shipping.getByRole('button', { name: 'Cancel pickup' })).toBeVisible();
    expect(shipping.getByText('DPD123')).toBeVisible();
    expect(shipping.queryByRole('textbox')).toBeNull();
    expect(shipping.queryByRole('button', { name: /refresh/i })).toBeNull();
    expect(shipping.queryByText(/Tuffnells/)).toBeNull();
    expect(shipping.getByText('Pickup reference: COLL-1')).toBeVisible();
    const cancelled = { ...tracked, dpd_pickup: { status: 'cancelled' as const, reference: 'COLL-1' } };
    fetchMock.mockResolvedValueOnce(tracked).mockResolvedValueOnce(cancelled).mockResolvedValueOnce(page(cancelled));
    fireEvent.click(screen.getByRole('button', { name: 'Close order' }));
    await screen.findByText('DPD pickup · Cancelled');
    expect(screen.queryByRole('region', { name: 'Shipping' })).toBeNull();
    expect(fetchMock.mock.calls.filter(([url]) => url === '/admin/orders/1/shipping/track')).toEqual([
      ['/admin/orders/1/shipping/track', { method: 'POST' }], ['/admin/orders/1/shipping/track', { method: 'POST' }],
    ]);
  });

  it.each(['fulfilment_method', 'fulfillment_method'])('lets staff change only the order status on a collection (%s)', async (methodKey) => {
    const record = { ...pickupOrder(null), shipping_metadata: { [methodKey]: 'click_collect' } };
    await open(record);
    const statuses = within(screen.getByRole('region', { name: 'Order & payment' }));
    const select = statuses.getByRole('combobox', { name: 'Order Status' });
    expect(statuses.getAllByRole('combobox')).toEqual([select]);
    expect(statuses.getByText('Paid')).toBeVisible();
    expect(within(select).queryByRole('option', { name: 'Shipped' })).toBeNull();
    const updated = { ...record, status: 'ready_for_collection' };
    fetchMock.mockResolvedValueOnce(updated).mockResolvedValueOnce(page(updated));
    fireEvent.change(select, { target: { value: 'ready_for_collection' } });
    await waitFor(() => expect(select).toHaveValue('ready_for_collection'));
    expect(fetchMock).toHaveBeenCalledWith('/admin/orders/1', { method: 'PUT', body: JSON.stringify({ status: 'ready_for_collection' }) });
    expect(statuses.getByText('Paid')).toBeVisible();
  });

  it('records a pending bank refund through its own action', async () => {
    const record = { ...pickupOrder(null), status: 'cancelled', payment_method: 'direct bank transfer', payment_status: 'manual_refund_pending' };
    await open(record);
    const statuses = within(screen.getByRole('region', { name: 'Order & payment' }));
    expect(statuses.queryByRole('combobox')).toBeNull();
    const updated = { ...record, payment_status: 'refunded' };
    fetchMock.mockResolvedValueOnce(updated).mockResolvedValueOnce(page(updated));
    fireEvent.click(statuses.getByRole('button', { name: 'Confirm bank refund sent' }));
    expect(await statuses.findByText('Refunded')).toBeVisible();
    expect(statuses.queryByRole('button', { name: 'Confirm bank refund sent' })).toBeNull();
    expect(fetchMock).toHaveBeenCalledWith('/admin/orders/1/confirm-bank-refund', { method: 'POST' });
  });

  it('preserves carrier tracking when an older order has no primary number', async () => {
    const record = {
      ...pickupOrder(null), tracking_number: null,
      shipping_metadata: { shipments: [{ carrier: 'DPD', tracking_number: 'CARRIER-ONLY' }] },
    };
    await open(record, record);
    const shipping = within(screen.getByRole('region', { name: 'Shipping' }));
    expect(shipping.getByText('CARRIER-ONLY')).toBeVisible();
    expect(shipping.queryByRole('textbox')).toBeNull();
  });

  it.each([false, true])('requires a usable label before queuing a DPD order (voided label: %s)', async (voided) => {
    const warning = 'Create the shipping label for every DPD parcel before marking this order ready for pickup.';
    const record = {
      ...pickupOrder(voided ? { status: 'ready' } : null), dpd_ready_warning: warning,
      shipping_metadata: { shipments: voided ? [{ provider: 'dpd', status: 'voided', shipment_id: 'old', label_path: 'old.txt' }] : [] },
    };
    await open(record);
    const shipping = within(screen.getByRole('region', { name: 'Shipping' }));
    expect(shipping.getByText('Shipping status').nextElementSibling).toHaveTextContent(voided ? 'Cancelled' : '—');
    expect(shipping.getByText('Shipping label required')).toBeVisible();
    expect(screen.getByText('DPD pickup · Shipping label required')).toBeVisible();
    expect(shipping.queryByRole('button', { name: 'Download shipping label' })).toBeNull();
    fireEvent.click(shipping.getByRole('button', { name: 'Mark ready for pickup' }));
    expect(shipping.getByRole('alert')).toHaveTextContent(warning);
    expect(fetchMock).toHaveBeenCalledTimes(2);

    const labelled = {
      ...pickupOrder(null, true), dpd_ready_warning: null, tracking_number: 'DPD-NEW', shipping_shipment_id: 'new',
      shipping_metadata: { shipments: [{ provider: 'dpd', status: 'pre_transit', shipment_id: 'new', tracking_number: 'DPD-NEW', label_path: 'shipping/labels/new.txt' }] },
    };
    const ready = { ...labelled, can_mark_dpd_ready: false, dpd_pickup: { status: 'ready' as const } };
    fetchMock.mockResolvedValueOnce(labelled).mockResolvedValueOnce(labelled).mockResolvedValueOnce(page(labelled))
      .mockResolvedValueOnce({ order: ready }).mockResolvedValueOnce(page(ready));
    fireEvent.click(shipping.getByRole('button', { name: 'Create shipping label' }));
    expect(await shipping.findByRole('button', { name: 'Download shipping label' })).toBeVisible();
    expect(shipping.queryByRole('button', { name: 'Create shipping label' })).toBeNull();
    await waitFor(() => expect(shipping.getByRole('button', { name: 'Mark ready for pickup' })).toBeEnabled());
    expect(within(shipping.getByRole('region', { name: 'DPD pickup' })).getByRole('status')).toHaveTextContent('Awaiting readiness');
    expect(screen.getByText('DPD pickup · Awaiting readiness')).toBeVisible();
    expect(shipping.queryByRole('alert')).toBeNull();
    expect(fetchMock.mock.calls.some(([url]) => url.endsWith('/pickup/ready'))).toBe(false);
    fireEvent.click(shipping.getByRole('button', { name: 'Mark ready for pickup' }));
    await screen.findByText('DPD pickup · Ready for booking');
    expect(fetchMock).toHaveBeenCalledWith('/admin/orders/1/shipping/pickup/ready', { method: 'POST' });
  });

  const testParcels = ['parcel_1', 'parcel_2'].map(parcel_reference => ({
    provider: 'dpd', shipment_id: 'qa-booking', parcel_reference, status: 'pre_transit', tracking_number: '15501234567890',
    dpd_test_label: true, label_path: 'shipping-labels/dpd/1/test.html', label_disk: 'local',
  }));

  it('reloads a saved DPD test booking after a label error and retrieves one document for both parcels', async () => {
    const record = {
      ...pickupOrder(null), dpd_ready_warning: 'Create labels before pickup.',
      shipping_metadata: {
        mode: 'live', selected_delivery_option: { carrier_options: { dpd: {} }, parcel_summary: { parcel_count: 2 } },
      },
    };
    const pending = {
      ...record, can_retrieve_dpd_test_labels: true,
      shipping_metadata: { ...record.shipping_metadata, dpd_booking: { shipment_id: 'qa-booking' } },
    };
    const complete = {
      ...pending, can_retrieve_dpd_test_labels: false, can_mark_dpd_ready: true, dpd_ready_warning: null,
      shipping_metadata: { ...pending.shipping_metadata, shipments: testParcels },
    };
    await open(record);
    const shipping = within(screen.getByRole('region', { name: 'Shipping' }));
    fetchMock.mockRejectedValueOnce(new Error('No usable label.')).mockResolvedValueOnce(pending);
    fireEvent.click(shipping.getByRole('button', { name: 'Create shipping label' }));
    const retrieve = await shipping.findByRole('button', { name: 'Retrieve DPD test labels' });
    expect(retrieve).toHaveAccessibleDescription(/DPD saved this test shipment/);
    expect(shipping.getByText('qa-booking')).toBeVisible();
    expect(shipping.queryByRole('button', { name: /pickup|create shipping label/i })).toBeNull();
    expect(shipping.queryByRole('region', { name: 'DPD pickup' })).toBeNull();
    expect(posts()).toHaveLength(1);

    fetchMock.mockResolvedValueOnce(complete).mockResolvedValueOnce(page(complete));
    fireEvent.click(retrieve);
    const download = await shipping.findByRole('button', { name: 'Download DPD test labels' });
    expect(download).toHaveAccessibleDescription(/Test only.*all DPD parcels/);
    expect(shipping.getByText('Parcels (2)')).toBeVisible();
    expect(shipping.getAllByText('Tracking: 15501234567890')).toHaveLength(2);
    expect(shipping.queryByRole('link', { name: /download/i })).toBeNull();
    expect(shipping.queryByRole('button', { name: /create shipping label|retrieve/i })).toBeNull();
    expect(shipping.getByRole('button', { name: 'Mark ready for pickup' })).toHaveAccessibleDescription(/queues a test pickup only/);
    expect(screen.getByText('DPD pickup · Awaiting readiness')).toBeVisible();
    expectLabelDownload('/api/admin/orders/1/shipping/label/download?shipment=0', 'Download DPD test labels');
    expect(posts()).toEqual([
      ['/admin/orders/1/shipping/label', { method: 'POST', body: undefined }],
      ['/admin/orders/1/shipping/label', { method: 'POST', body: JSON.stringify({ dpd_test_labels_only: true }) }],
    ]);
  });

  const labelledTestOrder = {
    ...pickupOrder(null, true), can_retrieve_dpd_test_labels: false, dpd_ready_warning: null,
    shipping_metadata: { mode: 'live', shipments: testParcels },
  };

  const pendingTransfer = {
    ...pickupOrder(null, true), payment_method: 'bank_transfer', payment_status: 'pending', status: 'processing',
    dpd_pickup_payment_confirmation_required: true,
    shipping_metadata: { shipments: [{ provider: 'dpd', shipment_id: 'one', tracking_number: 'DPD-1', status: 'pre_transit',
      label_path: 'shipping-labels/dpd/1/one.html' }] },
  };
  const confirmPayment = ['/admin/orders/1/shipping/pickup/ready', { method: 'POST', body: JSON.stringify({ payment_received: true }) }];

  it('hides Super Admin controls and financial details while retaining fulfilment access', async () => {
    const record = {
      ...pendingTransfer, can_confirm_bank_payment: true, billing_address: 'Private billing',
      bank_transfer_details: { account_number: 'Private bank' }, stripe_receipt_url: '/receipt',
      customer_requests: [{ id: 1, request_status: 'pending', reason: 'Private claim' }],
    };
    fetchMock.mockResolvedValueOnce(page(record)).mockResolvedValueOnce(record);
    render(<AdminOrders canManagePayments={false} />);
    fireEvent.click(await screen.findByRole('button', { name: 'View order ORDER-1' }));
    const dialog = within(await screen.findByRole('dialog', { name: 'Order #ORDER-1' }));
    expect(dialog.getByText(/Super Admin must confirm payment/)).toBeVisible();
    expect(dialog.queryByRole('button', { name: /Confirm bank|Mark ready|refund|request/i })).toBeNull();
    expect(dialog.queryByText(/Private|Stripe Receipt/)).toBeNull();
    expect(dialog.getByRole('region', { name: 'Shipping' })).toBeVisible();
  });

  it('records a direct bank payment only after checking the amount and keeps pickup separate', async () => {
    const record = {
      ...pendingTransfer, can_confirm_bank_payment: true, shipping_metadata: labelledTestOrder.shipping_metadata,
      bank_transfer_details: { provider: 'manual', reference: 'ORDER-1', account_name: 'Test account' },
    };
    const paid = { ...record, payment_status: 'paid', can_confirm_bank_payment: false, dpd_pickup_payment_confirmation_required: false };
    const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true);
    await open(record);
    expect(screen.getByText('Payment reference')).toBeVisible();
    expect(screen.queryByText(/Stripe/)).toBeNull();
    const receipt = screen.getByRole('button', { name: 'Confirm bank payment received' });
    fireEvent.click(receipt);
    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('£10.00 for ORDER-1'));
    expect(posts()).toEqual([]);
    fetchMock.mockResolvedValueOnce(paid).mockResolvedValueOnce(page(paid));
    fireEvent.click(receipt);
    expect(await within(screen.getByRole('region', { name: 'Order & payment' })).findByText('Paid')).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Confirm bank payment received' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Mark ready for pickup' })).toBeEnabled();
    expect(posts()).toEqual([['/admin/orders/1/confirm-bank-payment', {
      method: 'POST', body: JSON.stringify({ payment_received: true, amount_pence: 1000 }),
    }]]);
  });

  it.each([false, true])('acknowledges cash or card payment in one click and keeps bank transfer pending (combined label %s)', async combined => {
    const record = combined ? { ...pendingTransfer, shipping_metadata: labelledTestOrder.shipping_metadata } : pendingTransfer;
    const queued = {
      ...record, can_mark_dpd_ready: false, dpd_pickup_payment_confirmation_required: false,
      dpd_pickup: { status: 'ready' as const, parcel_count: combined ? 2 : 1 },
    };
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    await open(record, ...(combined ? [] : [record]));
    const shipping = within(screen.getByRole('region', { name: 'Shipping' }));
    const ready = shipping.getByRole('button', { name: 'Mark ready for pickup' });
    await waitFor(() => expect(ready).toBeEnabled());
    expect(ready).toHaveAccessibleDescription(/Bank transfer pending.*only after receiving payment by bank transfer, cash or card.*payment status unchanged/);
    if (combined) expect(ready).toHaveAccessibleDescription(/queues a test pickup only/);
    expect(shipping.queryByText(/Pickup is unavailable|Only paid orders/)).toBeNull();
    expect(shipping.getAllByRole('button', { name: /download/i })).toHaveLength(1);
    fetchMock.mockResolvedValueOnce({ order: queued }).mockResolvedValueOnce(page(queued))
      .mockResolvedValueOnce({ order: record }).mockResolvedValueOnce(page(record));
    fireEvent.click(ready);
    await screen.findByText('DPD pickup · Ready for booking');
    expect(confirm).not.toHaveBeenCalled();
    const pickup = within(shipping.getByRole('region', { name: 'DPD pickup' }));
    expect(pickup.getByRole('status')).toHaveTextContent('Ready for booking');
    expect(pickup.getByText(combined ? '2 parcels' : '1 parcel')).toBeVisible();
    expect(pickup.getByText(/daily at 1:55 pm UK time/)).toBeVisible();
    expect(shipping.getByText(/DPD pickup is authorised.*still pending/)).toBeVisible();
    expect(shipping.queryByText(/Pickup is unavailable|only after receiving/)).toBeNull();
    expect(within(screen.getByRole('region', { name: 'Order & payment' })).getByText('Pending')).toBeVisible();
    fireEvent.click(pickup.getByRole('button', { name: 'Cancel pickup' }));
    await screen.findByText('DPD pickup · Awaiting readiness');
    expect(shipping.getByRole('button', { name: 'Mark ready for pickup' })).toHaveAccessibleDescription(/cash or card/);
    expect(posts()).toEqual([
      ...(combined ? [] : [['/admin/orders/1/shipping/track', { method: 'POST' }]]),
      confirmPayment,
      ['/admin/orders/1/shipping/pickup/cancel', { method: 'POST', body: JSON.stringify({ expected_status: 'ready', reference: null }) }],
    ]);
  });

  it('keeps cash or card acknowledgement available after label creation if tracking fails', async () => {
    await open(pickupOrder(null));
    const queued = {
      ...pendingTransfer, can_mark_dpd_ready: false, dpd_pickup_payment_confirmation_required: false,
      dpd_pickup: { status: 'ready' as const, parcel_count: 1 },
    };
    fetchMock.mockResolvedValueOnce(pendingTransfer).mockRejectedValueOnce(new Error('Tracking unavailable'))
      .mockResolvedValueOnce(page(pendingTransfer)).mockResolvedValueOnce({ order: queued }).mockResolvedValueOnce(page(queued));
    fireEvent.click(screen.getByRole('button', { name: 'Create shipping label' }));
    await screen.findByText(/Carrier tracking is unavailable/);
    const ready = screen.getByRole('button', { name: 'Mark ready for pickup' });
    await waitFor(() => expect(ready).toBeEnabled());
    expect(ready).toHaveAccessibleDescription(/cash or card/);
    fireEvent.click(ready);
    await screen.findByText('DPD pickup · Ready for booking');
    expect(posts()).toEqual([
      ['/admin/orders/1/shipping/label', { method: 'POST', body: undefined }],
      ['/admin/orders/1/shipping/track', { method: 'POST' }],
      confirmPayment,
    ]);
  });

  it('does not offer pickup for an unpaid card order with a single DPD label', async () => {
    const record = { ...pendingTransfer, payment_method: 'card', can_mark_dpd_ready: false, dpd_pickup_payment_confirmation_required: false };
    await open(record, record);
    expect(screen.queryByRole('button', { name: /pickup/i })).toBeNull();
    expect(screen.queryByText(/cash or card/)).toBeNull();
  });

  it('queues both DPD test parcels after creating one document and lets staff remove them before booking', async () => {
    await open(pickupOrder(null));
    const ready = { ...labelledTestOrder, can_mark_dpd_ready: false, dpd_pickup: { status: 'ready' as const, parcel_count: 2, order_count: 1 } };
    fetchMock.mockResolvedValueOnce(labelledTestOrder).mockResolvedValueOnce(page(labelledTestOrder))
      .mockResolvedValueOnce({ order: ready }).mockResolvedValueOnce(page(ready))
      .mockResolvedValueOnce({ order: labelledTestOrder }).mockResolvedValueOnce(page(labelledTestOrder));

    const shipping = within(screen.getByRole('region', { name: 'Shipping' }));
    fireEvent.click(shipping.getByRole('button', { name: 'Create shipping label' }));
    const mark = await shipping.findByRole('button', { name: 'Mark ready for pickup' });
    await waitFor(() => expect(mark).toBeEnabled());
    expect(mark).toHaveAccessibleDescription(/queues a test pickup only/);
    fireEvent.click(mark);
    await screen.findByText('DPD pickup · Ready for booking');
    const pickup = within(shipping.getByRole('region', { name: 'DPD pickup' }));
    expect(pickup.getByText('2 parcels')).toBeVisible();
    expect(shipping.queryByRole('button', { name: 'Mark ready for pickup' })).toBeNull();
    expect(shipping.getAllByRole('button', { name: /download/i })).toHaveLength(1);
    expect(shipping.queryByRole('link', { name: /download/i })).toBeNull();
    fireEvent.click(pickup.getByRole('button', { name: 'Cancel pickup' }));
    await screen.findByText('DPD pickup · Awaiting readiness');
    expect(shipping.getByRole('button', { name: 'Mark ready for pickup' })).toBeEnabled();
    expect(posts()).toEqual([
      ['/admin/orders/1/shipping/label', { method: 'POST', body: undefined }],
      ['/admin/orders/1/shipping/pickup/ready', { method: 'POST' }],
      ['/admin/orders/1/shipping/pickup/cancel', { method: 'POST', body: JSON.stringify({ expected_status: 'ready', reference: null }) }],
    ]);
  });

  it.each(['pending', 'paid'])('keeps the combined test label available when pickup is disallowed (payment %s)', async payment_status => {
    await open({ ...labelledTestOrder, payment_status, can_mark_dpd_ready: false });
    const shipping = within(screen.getByRole('region', { name: 'Shipping' }));
    expect(shipping.getByRole('button', { name: 'Download DPD test labels' })).toBeVisible();
    expect(shipping.queryByRole('button', { name: /pickup/i })).toBeNull();
    expect(shipping.queryByRole('region', { name: 'DPD pickup' })).toBeNull();
    if (payment_status === 'pending') expect(shipping.getByText(/Payment is pending/)).toBeVisible();
    else expect(shipping.queryByText(/Payment is pending/)).toBeNull();
    expect(posts()).toEqual([]);
  });

  it('keeps the other carrier’s label and tracking available alongside one shared DPD test document', async () => {
    const record = {
      ...pickupOrder(null), shipping_metadata: { shipments: [
        { provider: 'tuffnells', shipment_id: 'other', label_path: 'shipping-labels/tuffnells/1.pdf' },
        ...testParcels,
      ] },
    };
    await open(record, record);
    const shipping = within(screen.getByRole('region', { name: 'Shipping' }));
    expect(shipping.getByRole('link', { name: 'Download Tuffnells label' })).toHaveAttribute('href', '/api/admin/orders/1/shipping/label/download?shipment=0');
    expect(shipping.queryByRole('link', { name: /Download DPD/ })).toBeNull();
    expectLabelDownload('/api/admin/orders/1/shipping/label/download?shipment=1', 'Download DPD test labels');
    expect(posts()).toEqual([['/admin/orders/1/shipping/track', { method: 'POST' }]]);
  });

  it.each([false, true])('keeps label creation available until both planned parcels have labels (second shipment recorded: %s)', async (secondRecorded) => {
    const first = { parcel_reference: 'parcel_1', label_path: 'shipping/labels/first.txt' };
    const second = { parcel_reference: 'parcel_2' };
    const record = {
      ...pickupOrder(null), shipping_label_url: 'https://carrier.example/first.pdf',
      shipping_metadata: {
        selected_delivery_option: { parcel_summary: { parcel_count: 2 } },
        shipments: secondRecorded ? [first, second] : [first],
      },
    };
    await open(record);
    const shipping = within(screen.getByRole('region', { name: 'Shipping' }));
    expect(shipping.getByRole('button', { name: 'Download shipping label' })).toBeVisible();
    const complete = {
      ...record,
      shipping_metadata: {
        ...record.shipping_metadata,
        shipments: [first, { ...second, label_url: 'https://carrier.example/second.pdf' }],
      },
    };
    fetchMock.mockResolvedValueOnce(complete).mockResolvedValueOnce(page(complete));
    fireEvent.click(shipping.getByRole('button', { name: 'Create shipping label' }));
    await waitFor(() => expect(shipping.queryByRole('button', { name: 'Create shipping label' })).toBeNull());
    expect(within(shipping.getByRole('article', { name: 'Parcel 2' })).getByRole('link')).toHaveAttribute('href', '/api/admin/orders/1/shipping/label/download?shipment=1');
  });

  it('shares an in-flight tracking request when closing and cannot reopen the closed order', async () => {
    const record = { ...pickupOrder(null), shipping_shipment_id: 'parcel-1', tracking_number: 'DPD123' };
    let finish!: (response: typeof record) => void;
    const pending = new Promise<typeof record>(resolve => { finish = resolve; });
    await open(record, pending);
    expect(screen.getByText('Updating carrier tracking…')).toBeVisible();
    fetchMock.mockResolvedValueOnce(record).mockResolvedValueOnce(page(record));
    fireEvent.click(screen.getByRole('button', { name: 'Close order' }));
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(4));
    finish(record);
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(5));
    expect(screen.queryByRole('heading', { name: 'Order #ORDER-1' })).toBeNull();
    expect(fetchMock.mock.calls.filter(([url]) => url.endsWith('/shipping/track'))).toHaveLength(1);
  });

  it('marks an eligible order ready for the daily run and removes it from the queue before booking', async () => {
    const eligible = { ...pickupOrder(null, true), shipping_label_url: 'https://carrier.example/legacy.pdf' };
    await open(eligible);
    const ready = pickupOrder({ status: 'ready' });
    const removed = pickupOrder(null, true);
    fetchMock.mockResolvedValueOnce({ order: ready }).mockResolvedValueOnce(page(ready))
      .mockResolvedValueOnce({ order: removed }).mockResolvedValueOnce(page(removed));
    expect(screen.getByText(/daily at 1:55 pm UK time/)).toBeVisible();
    const shippingActions = within(screen.getByRole('group', { name: 'Shipping actions' }));
    expect(shippingActions.queryByRole('button', { name: 'Create shipping label' })).toBeNull();
    expectLabelDownload('/api/admin/orders/1/shipping/label/download');
    const markReady = shippingActions.getByRole('button', { name: 'Mark ready for pickup' });
    expect(screen.getAllByRole('button', { name: 'Mark ready for pickup' })).toEqual([markReady]);
    fireEvent.click(markReady);
    await screen.findByText('DPD pickup · Ready for booking');
    expect(fetchMock).toHaveBeenCalledWith('/admin/orders/1/shipping/pickup/ready', { method: 'POST' });
    expect(screen.getByText('Cancelling now removes this order from the pickup queue.')).toBeVisible();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel pickup' }));
    await screen.findByText('DPD pickup · Awaiting readiness');
    expect(fetchMock).toHaveBeenCalledWith('/admin/orders/1/shipping/pickup/cancel', {
      method: 'POST', body: JSON.stringify({ expected_status: 'ready', reference: null }),
    });
    expect(shippingActions.getByRole('button', { name: 'Mark ready for pickup' })).toBeEnabled();
  });

  it('confirms cancellation of the entire shared pickup and refreshes the other orders', async () => {
    const record = pickupOrder({ status: 'booked', reference: 'COLL-17', collection_date: '2026-12-11', order_count: 2, parcel_count: 3 });
    const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true);
    await open(record);
    const panel = within(screen.getByRole('region', { name: 'DPD pickup' }));
    expect(panel.getByText('3 parcels')).toBeVisible();
    expect(panel.getByText('2 orders')).toBeVisible();
    expect(panel.getByText('Collection date: 2026-12-11')).toBeVisible();
    fireEvent.click(panel.getByRole('button', { name: 'Cancel pickup' }));
    expect(confirm).toHaveBeenCalledWith(expect.stringMatching(/COLL-17 for all 2 orders.*Other eligible orders will return to the pickup queue/));
    expect(fetchMock).toHaveBeenCalledTimes(2);
    const cancelled = pickupOrder({ status: 'cancelled', reference: 'COLL-17' }, true);
    fetchMock.mockResolvedValueOnce({ order: cancelled }).mockResolvedValueOnce(page(cancelled, pickupOrder({ status: 'ready' }, false, 2)));
    fireEvent.click(panel.getByRole('button', { name: 'Cancel pickup' }));
    await screen.findByText('DPD pickup · Ready for booking');
    expect(panel.getByText('Cancelled')).toBeVisible();
    expect(fetchMock).toHaveBeenCalledWith('/admin/orders/1/shipping/pickup/cancel', {
      method: 'POST', body: JSON.stringify({ expected_status: 'booked', reference: 'COLL-17' }),
    });
  });

  it('locks stale actions after an uncertain result and can reload status without another mutation', async () => {
    await open(pickupOrder({ status: 'ready' }));
    const review = pickupOrder({ status: 'needs_review', error: 'DPD confirmation pending.' });
    fetchMock.mockRejectedValueOnce(new Error('Connection lost')).mockRejectedValueOnce(new Error('Offline'))
      .mockResolvedValueOnce(page(review)).mockResolvedValueOnce(review).mockResolvedValueOnce(page(review)).mockResolvedValueOnce(review);
    fireEvent.click(screen.getByRole('button', { name: 'Cancel pickup' }));
    await screen.findByText('Status unavailable');
    expect(screen.queryByRole('button', { name: 'Cancel pickup' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Refresh pickup status/ })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Close order' }));
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(7));
    fireEvent.click(screen.getByRole('button', { name: 'View order ORDER-1' }));
    await screen.findByText('Check the pickup in your DPD account before making another request.');
    expect(screen.getByText('DPD confirmation pending.')).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Cancel pickup' })).toBeNull();
    expect(fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST')).toHaveLength(1);
  });

  it('refreshes a queue removal that raced with booking and asks before cancelling the booked pickup', async () => {
    await open(pickupOrder({ status: 'ready' }));
    const booked = pickupOrder({ status: 'booked', reference: 'COLL-18', order_count: 4 });
    fetchMock.mockRejectedValueOnce(new Error('Pickup status changed.')).mockResolvedValueOnce(booked).mockResolvedValueOnce(page(booked));
    fireEvent.click(screen.getByRole('button', { name: 'Cancel pickup' }));
    await screen.findByText('DPD pickup · Booked');
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    fireEvent.click(screen.getByRole('button', { name: 'Cancel pickup' }));
    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('COLL-18 for all 4 orders'));
    expect(fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST')).toHaveLength(1);
  });

  it('rechecks eligibility after a label response omits the admin pickup fields', async () => {
    await open(pickupOrder(null));
    expect(screen.queryByRole('button', { name: 'Mark ready for pickup' })).toBeNull();
    const eligible = pickupOrder(null, true);
    fetchMock.mockResolvedValueOnce(order(1, 'Warehouse buyer')).mockResolvedValueOnce(eligible).mockResolvedValueOnce(page(eligible));
    fireEvent.click(screen.getByRole('button', { name: 'Create shipping label' }));
    await screen.findByRole('button', { name: 'Mark ready for pickup' });
    expect(fetchMock.mock.calls.filter(([path]) => path === '/admin/orders/1')).toHaveLength(2);
  });
});
