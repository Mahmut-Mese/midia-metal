import { beforeEach, describe, expect, it, vi } from 'vitest';
import { apiFetch } from './api';
import { initialiseOrderConfirmation } from './order-confirmation';

vi.mock('./api', () => ({ apiFetch: vi.fn() }));
const fixture = {
  order_number: 'ORD-TEST', created_at: '2026-10-16T00:00:00Z', payment_method: 'bank_transfer',
  payment_status: 'pending', total: 100, items: [{ name: 'Metal sheet', quantity: 1 }],
  bank_transfer_details: { account_name: 'Test Business', sort_code: '108800', account_number: '00012345', reference: 'STRIPE-REF', amount_remaining: 4000, hosted_instructions_url: 'https://payments.stripe.com/test/instructions' },
};
const mount = () => {
  document.body.innerHTML = `<span id="order-payment-status"></span><button id="refresh-payment-status"></button>
    <span id="order-number"></span><span id="order-date"></span><span id="payment-method"></span>
    <span id="order-total"></span><div id="order-items"></div><section id="bank-transfer-details" class="hidden">
    <p id="transfer-message"></p><dl id="transfer-fields"></dl><a id="transfer-link" class="hidden"></a></section>`;
  initialiseOrderConfirmation();
};
describe('order confirmation', () => {
  beforeEach(() => { vi.resetAllMocks(); sessionStorage.clear(); window.history.replaceState(null, '', '/thank-you?order=ORD-TEST&token=signed-test'); });
  it('shows the reference and amount for a direct transfer without saved bank details', async () => {
    vi.mocked(apiFetch).mockResolvedValue({
      ...fixture, bank_transfer_details: { provider: 'manual', reference: fixture.order_number, currency: 'gbp', amount_remaining: 10000 },
    });
    mount();
    await vi.waitFor(() => expect(document.getElementById('order-payment-status')).toHaveTextContent('Awaiting payment'));
    expect(document.getElementById('payment-method')).toHaveTextContent('Bank Transfer');
    expect(document.getElementById('bank-transfer-details')).not.toHaveClass('hidden');
    expect(document.getElementById('transfer-message')).toHaveTextContent('We will contact you to arrange payment by bank transfer.');
    expect(Array.from(document.querySelectorAll('#transfer-fields dd'), el => el.textContent)).toEqual(['ORD-TEST', '£100.00']);
    expect(document.getElementById('transfer-link')).not.toHaveAttribute('href');
    expect(document.body.textContent).not.toMatch(/stripe|undefined|NaN/i);
  });
  it('uses the supplied account for a direct transfer and ignores hosted links', async () => {
    vi.mocked(apiFetch).mockResolvedValue({
      ...fixture, bank_transfer_details: { ...fixture.bank_transfer_details, provider: 'manual', reference: fixture.order_number, bank_name: 'Example Bank' },
    });
    mount();
    await vi.waitFor(() => expect(document.getElementById('transfer-message')).toHaveTextContent('Use the account details'));
    expect(document.getElementById('transfer-message')).toHaveTextContent('After payment, please email or call us and quote your order number.');
    expect(Array.from(document.querySelectorAll('#transfer-fields dd'), el => el.textContent))
      .toEqual(['Example Bank', 'Test Business', '108800', '00012345', 'ORD-TEST', '£40.00']);
    expect(document.getElementById('transfer-link')).not.toHaveAttribute('href');
  });
  it('warns customers against paying into a test account', async () => {
    vi.mocked(apiFetch).mockResolvedValue({
      ...fixture, bank_transfer_details: { ...fixture.bank_transfer_details, provider: 'manual', test_only: true, reference: fixture.order_number },
    });
    mount();
    await vi.waitFor(() => expect(document.getElementById('transfer-message')).toHaveTextContent('Test only. Do not send money.'));
    expect(document.getElementById('transfer-fields')).toHaveTextContent('ORD-TEST');
    expect(document.getElementById('transfer-link')).not.toHaveAttribute('href');
    expect(document.body.textContent).not.toContain('make your bank transfer');
  });
  it('shows the remaining amount and Stripe reference and recovers after a refresh', async () => {
    vi.mocked(apiFetch).mockResolvedValue(fixture);
    mount();
    await vi.waitFor(() => expect(document.getElementById('transfer-fields')?.textContent).toContain('£40.00'));
    expect(document.getElementById('transfer-fields')?.textContent).toContain('STRIPE-REF');
    expect(document.getElementById('transfer-message')).not.toHaveTextContent('email or call');
    expect(document.getElementById('transfer-link')).toHaveAttribute('href', fixture.bank_transfer_details.hosted_instructions_url);
    expect(window.location.search).toBe('');
    mount();
    await vi.waitFor(() => expect(apiFetch).toHaveBeenCalledTimes(2));
    expect(document.getElementById('order-number')?.textContent).toBe('ORD-TEST');
  });
  it('replaces pending instructions with paid status after server confirmation', async () => {
    vi.mocked(apiFetch).mockResolvedValueOnce(fixture).mockResolvedValueOnce({ ...fixture, payment_status: 'paid', bank_transfer_details: null });
    mount();
    await vi.waitFor(() => expect(document.getElementById('order-payment-status')?.textContent).toBe('Awaiting payment'));
    document.getElementById('refresh-payment-status')?.click();
    await vi.waitFor(() => expect(document.getElementById('order-payment-status')?.textContent).toBe('Payment received'));
    expect(document.getElementById('bank-transfer-details')).toHaveClass('hidden');
  });
  it('does not fetch or invent order data without a confirmation token', () => {
    window.history.replaceState(null, '', '/thank-you');
    mount();
    expect(apiFetch).not.toHaveBeenCalled();
    expect(document.getElementById('order-payment-status')?.textContent).toContain('unavailable');
  });
});
