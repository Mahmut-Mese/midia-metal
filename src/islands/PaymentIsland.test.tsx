import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { loadStripe } from '@stripe/stripe-js/pure';
import { apiFetch } from '@/lib/api';
import { $cart, $coupon, clearCart } from '@/stores/cart';
import { $customer, $isAuthLoading, $authError } from '@/stores/auth';
import type { AppliedCoupon } from '@/types/cart';
import PaymentIsland from './PaymentIsland';

vi.mock('@/hooks/use-cart-availability', () => ({ useCartAvailability: () => ({ blocked: false, checking: false, error: '', issues: [], refresh: vi.fn() }) }));
vi.mock('@/lib/api', async importOriginal => ({ ...await importOriginal<typeof import('@/lib/api')>(), apiFetch: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('@stripe/stripe-js/pure', () => ({ loadStripe: vi.fn() }));
vi.mock('@stripe/react-stripe-js', () => ({
  Elements: ({ children }: { children: React.ReactNode }) => <div data-testid="stripe-elements">{children}</div>,
  PaymentElement: () => <div>Secure payment fields</div>,
  useStripe: () => null,
  useElements: () => null,
}));
const coupon: AppliedCoupon = { code: 'SAVE10', type: 'percentage', value: 10, discount: 6.25, message: '10% discount applied!' };
const setup = { client_secret: 'test-client-secret', payment_intent_id: 'pi_test', payment_token: 'test-token', amount: 17.75 };

beforeEach(() => {
  clearCart();
  vi.resetAllMocks();
  vi.stubEnv('PUBLIC_STRIPE_KEY', '');
  sessionStorage.clear();
  vi.stubGlobal('crypto', { randomUUID: () => 'test-attempt' });
  $customer.set(null);
  $isAuthLoading.set(false);
  $authError.set(null);
  $cart.set([{ id: 'fan', product_id: 1, name: 'Fan', image: '/fan.png', price: 12.5, qty: 1 }]);
  $coupon.set(coupon);
  sessionStorage.setItem('checkoutForm', JSON.stringify({
    firstName: 'Test', lastName: 'Buyer', email: 'test@example.test', phone: '0123456789',
    shipping_address: '12 Test Road', shipping_city: 'London', shipping_postcode: 'SW1A 1AA', shipping_country: 'United Kingdom',
    billingSameAsShipping: true, fulfillmentMethod: 'delivery', shippingOptionToken: 'test-quote', selectedShippingOption: { service: 'Delivery', rate: 6.5 },
  }));
});
afterEach(() => { cleanup(); clearCart(); sessionStorage.clear(); vi.unstubAllGlobals(); vi.unstubAllEnvs(); });

it('keeps bank transfer available if the card script cannot load', async () => {
  vi.stubEnv('PUBLIC_STRIPE_KEY', 'pk_test_local');
  vi.mocked(loadStripe).mockRejectedValue(new Error('Script blocked'));
  $coupon.set(null);
  vi.mocked(apiFetch).mockImplementation(async endpoint => {
    if (endpoint === '/v1/payment/intent') return { ...setup, amount: 19 };
    if (endpoint === '/v1/payment/status') return { status: 'requires_payment_method' };
    throw new Error(`Unexpected request: ${endpoint}`);
  });
  render(<PaymentIsland />);
  fireEvent.click(screen.getByRole('radio', { name: /^Credit/ }));
  expect(await screen.findByRole('alert')).toHaveTextContent('The secure card form could not load');
  expect(screen.queryByTestId('stripe-elements')).not.toBeInTheDocument();
  fireEvent.click(screen.getByText('Bank Transfer', { selector: 'p' }));
  expect(screen.getByRole('button', { name: 'Place order' })).toBeEnabled();
});

it('waits for the current coupon amount before enabling bank submission or starting card payment', async () => {
  let resolve!: (value: AppliedCoupon) => void;
  const validation = new Promise<AppliedCoupon>(yes => { resolve = yes; });
  vi.mocked(apiFetch).mockImplementation(async endpoint => {
    if (endpoint === '/v1/coupons/apply') return validation;
    if (endpoint === '/v1/payment/intent') return setup;
    if (endpoint === '/v1/payment/status') return { status: 'requires_payment_method' };
    throw new Error(`Unexpected request: ${endpoint}`);
  });
  render(<PaymentIsland />);
  expect(screen.getByRole('status')).toHaveTextContent('Checking your coupon');
  expect(screen.queryByText('−£6.25')).not.toBeInTheDocument();
  expect(screen.queryByTestId('stripe-elements')).not.toBeInTheDocument();
  fireEvent.click(screen.getByText('Bank Transfer', { selector: 'p' }));
  expect(screen.queryByRole('button', { name: 'Place order' })).not.toBeInTheDocument();
  expect(apiFetch).toHaveBeenCalledTimes(1);
  fireEvent.click(screen.getByText('Credit / Debit Card'));
  await act(async () => { resolve({ ...coupon, discount: 1.25 }); });
  expect(screen.getByText('−£1.25')).toBeInTheDocument();
  expect(screen.getByText('£17.75')).toBeInTheDocument();
  await waitFor(() => expect(screen.getByTestId('stripe-elements')).toBeInTheDocument());
  expect(screen.getByRole('button', { name: 'Pay £17.75 Securely' })).toBeInTheDocument();
});

it('does not expose Stripe confirmation when the authoritative payment amount differs from the displayed total', async () => {
  vi.mocked(apiFetch).mockImplementation(async endpoint => {
    if (endpoint === '/v1/coupons/apply') return { ...coupon, discount: 1.25 };
    if (endpoint === '/v1/payment/intent') return { ...setup, amount: 18.75 };
    throw new Error(`Unexpected request: ${endpoint}`);
  });
  render(<PaymentIsland />);
  fireEvent.click(screen.getByRole('radio', { name: /^Credit/ }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Your order total has changed');
  expect(screen.queryByTestId('stripe-elements')).not.toBeInTheDocument();
  expect(screen.queryByRole('button', { name: /Pay .* Securely/ })).not.toBeInTheDocument();
  expect(vi.mocked(apiFetch).mock.calls.map(([path]) => path)).not.toContain('/v1/payment/status');
});

it('accepts an old business draft without a company name and excludes retired fields from payment setup', async () => {
  $coupon.set(null);
  const draft = JSON.parse(sessionStorage.getItem('checkoutForm')!);
  sessionStorage.setItem('checkoutForm', JSON.stringify({ ...draft, isBusiness: true, company: '', companyVat: 'GB123456789' }));
  vi.mocked(apiFetch).mockImplementation(async endpoint => {
    if (endpoint === '/v1/payment/intent') return { ...setup, amount: 19 };
    if (endpoint === '/v1/payment/status') return { status: 'requires_payment_method' };
    throw new Error(`Unexpected request: ${endpoint}`);
  });
  render(<PaymentIsland />);
  fireEvent.click(screen.getByRole('radio', { name: /^Credit/ }));
  expect(await screen.findByRole('button', { name: 'Pay £19.00 Securely' })).toBeInTheDocument();
  const [, request] = vi.mocked(apiFetch).mock.calls.find(([path]) => path === '/v1/payment/intent')!;
  const payload = JSON.parse(request!.body as string);
  expect(payload).toMatchObject({ customer_email: draft.email, payment_method: 'card', shipping_option_token: 'test-quote' });
  expect(payload).not.toHaveProperty('is_business');
  expect(payload).not.toHaveProperty('company_name');
  expect(payload).not.toHaveProperty('company_vat_number');
  expect(payload).not.toHaveProperty('shipping_company_name');
  expect(JSON.parse(sessionStorage.getItem('checkoutForm')!)).toEqual({ ...draft, postcode: '' });
});

it('sends the same validated pallet contact and address for payment and order confirmation', async () => {
  $coupon.set(null);
  const draft = JSON.parse(sessionStorage.getItem('checkoutForm')!);
  draft.shipping_county = 'Greater London';
  draft.shipping_company_name = '  Smith & Co.  ';
  draft.selectedShippingOption.carrier_options = { palletways: { service_code: 'B' } };
  sessionStorage.setItem('checkoutForm', JSON.stringify(draft));
  vi.mocked(apiFetch).mockImplementation(async endpoint => {
    if (endpoint === '/v1/payment/intent') return { ...setup, amount: 19 };
    if (endpoint === '/v1/payment/status') return { status: 'succeeded' };
    if (endpoint === '/v1/orders') throw new Error('Simulated response timeout');
    throw new Error(`Unexpected request: ${endpoint}`);
  });
  render(<PaymentIsland />);
  fireEvent.click(screen.getByRole('radio', { name: /^Credit/ }));
  fireEvent.click(await screen.findByRole('button', { name: 'Complete order confirmation' }));
  await waitFor(() => expect(vi.mocked(apiFetch).mock.calls.some(([path]) => path === '/v1/orders')).toBe(true));
  for (const endpoint of ['/v1/payment/intent', '/v1/payment/status', '/v1/orders']) {
    const [, request] = vi.mocked(apiFetch).mock.calls.find(([path]) => path === endpoint)!;
    expect(JSON.parse(request!.body as string)).toMatchObject({
      customer_phone: draft.phone, shipping_address_line1: draft.shipping_address, shipping_city: draft.shipping_city,
      shipping_company_name: 'Smith & Co.',
      shipping_county: draft.shipping_county, billing_county: draft.shipping_county, shipping_option_token: draft.shippingOptionToken,
    });
  }
});

it.each([false, true])('preserves a confirmed legacy payment only when the remaining checkout still matches (changed: %s)', async changed => {
  $coupon.set(null);
  vi.mocked(apiFetch).mockImplementation(async endpoint => {
    if (endpoint === '/v1/payment/intent') return { ...setup, amount: 19 };
    if (endpoint === '/v1/payment/status') return { status: 'requires_payment_method' };
    throw new Error(`Unexpected request: ${endpoint}`);
  });
  const firstRender = render(<PaymentIsland />);
  fireEvent.click(screen.getByRole('radio', { name: /^Credit/ }));
  await screen.findByRole('button', { name: 'Pay £19.00 Securely' });
  firstRender.unmount();

  const saved = JSON.parse(sessionStorage.getItem('stripeCheckout')!);
  const [payload, ...context] = JSON.parse(saved.key);
  saved.key = JSON.stringify([{ ...payload, is_business: true, company_name: 'Legacy Ltd', company_vat_number: 'GB123456789' }, ...context]);
  saved.confirmed = true;
  sessionStorage.setItem('stripeCheckout', JSON.stringify(saved));
  if (changed) {
    const draft = JSON.parse(sessionStorage.getItem('checkoutForm')!);
    sessionStorage.setItem('checkoutForm', JSON.stringify({ ...draft, shipping_address: '99 Changed Road' }));
  }
  vi.mocked(apiFetch).mockClear();
  render(<PaymentIsland />);

  if (changed) {
    expect(screen.getByRole('radio', { name: /^Credit/ })).not.toBeChecked();
    expect(apiFetch).not.toHaveBeenCalled();
    expect(JSON.parse(sessionStorage.getItem('stripeCheckout')!).confirmed).toBe(true);
    expect(screen.queryByRole('button', { name: 'Complete order confirmation' })).not.toBeInTheDocument();
  } else {
    expect(await screen.findByRole('button', { name: 'Complete order confirmation' })).toBeEnabled();
    expect(apiFetch).not.toHaveBeenCalled();
    const restored = JSON.parse(sessionStorage.getItem('stripeCheckout')!);
    expect(restored).toMatchObject({ attempt: saved.attempt, setup: saved.setup, confirmed: true });
    expect(restored.key).toBe(JSON.stringify([payload, ...context]));
  }
});

it('submits a signed-in bank order directly, reuses the attempt on reload and rotates it if the basket changes', async () => {
  vi.stubEnv('PUBLIC_STRIPE_KEY', 'pk_test_local');
  const randomUUID = vi.fn().mockReturnValueOnce('attempt-one').mockReturnValueOnce('attempt-two');
  vi.stubGlobal('crypto', { randomUUID });
  $customer.set({
    id: 5, name: 'Test Buyer', email: 'test@example.test', phone: null, address: null, city: null, postcode: null, country: 'United Kingdom',
  });
  $coupon.set(null);
  vi.mocked(apiFetch).mockRejectedValue(new Error('Simulated timeout'));

  const first = render(<PaymentIsland />);
  expect(screen.getByRole('radio', { name: /^Credit/ })).not.toBeChecked();
  expect(screen.getByRole('radio', { name: /^Bank Transfer/ })).not.toBeChecked();
  const chooseBank = () => fireEvent.click(screen.getByRole('radio', { name: /^Bank Transfer/ }));
  const submit = async () => {
    fireEvent.click(screen.getByRole('button', { name: 'Place order' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Simulated timeout');
    expect(screen.queryByRole('button', { name: 'Complete order confirmation' })).not.toBeInTheDocument();
  };
  chooseBank();
  expect(screen.getByText(/We’ll also email them to you/)).toBeVisible();
  expect(screen.queryByText(/Stripe/i)).not.toBeInTheDocument();
  expect(apiFetch).not.toHaveBeenCalled();
  await submit();
  first.unmount();

  render(<PaymentIsland />);
  chooseBank();
  await submit();
  act(() => $cart.set([{ ...$cart.get()[0], qty: 2 }]));
  await submit();

  expect(loadStripe).not.toHaveBeenCalled();
  expect(sessionStorage.getItem('stripeCheckout')).toBeNull();
  expect(randomUUID).toHaveBeenCalledTimes(2);
  const calls = vi.mocked(apiFetch).mock.calls;
  expect(calls.map(([endpoint]) => endpoint)).toEqual(['/v1/orders', '/v1/orders', '/v1/orders']);
  const [order, retry, changed] = calls.map(([, options]) => JSON.parse(options!.body as string));
  expect(order).toMatchObject({
    payment_method: 'bank_transfer', payment_attempt_id: 'attempt-one', expected_total: 19,
    items: [{ product_id: 1, quantity: 1 }], shipping_option_token: 'test-quote',
  });
  for (const key of ['save_card', 'payment_token', 'stripe_payment_intent_id']) expect(order).not.toHaveProperty(key);
  expect(retry).toEqual(order);
  expect(changed).toMatchObject({ payment_attempt_id: 'attempt-two', expected_total: 31.5 });
});

it('waits for a restored coupon and recovers an existing card charge without a new intent', async () => {
  vi.mocked(apiFetch).mockImplementation(async endpoint => {
    if (endpoint === '/v1/coupons/apply') return { ...coupon, discount: 1.25 };
    if (endpoint === '/v1/payment/intent') return setup;
    if (endpoint === '/v1/payment/status') return { status: 'requires_payment_method' };
    throw new Error(`Unexpected request: ${endpoint}`);
  });
  const first = render(<PaymentIsland />);
  fireEvent.click(screen.getByRole('radio', { name: /^Credit/ }));
  await screen.findByRole('button', { name: 'Pay £17.75 Securely' });
  first.unmount();

  const items = $cart.get();
  clearCart();
  $cart.set(items);
  $coupon.set(coupon);
  let resolve!: (value: AppliedCoupon) => void;
  const validation = new Promise<AppliedCoupon>(yes => { resolve = yes; });
  vi.mocked(apiFetch).mockClear().mockImplementation(async endpoint => {
    if (endpoint === '/v1/coupons/apply') return validation;
    if (endpoint === '/v1/payment/status') return { status: 'succeeded' };
    throw new Error(`Unexpected request: ${endpoint}`);
  });
  render(<PaymentIsland />);
  expect(screen.getByRole('status')).toHaveTextContent('Checking your coupon');
  expect(screen.getByRole('radio', { name: /^Bank Transfer/ })).toBeDisabled();
  await act(async () => { resolve({ ...coupon, discount: 1.25 }); });
  expect(await screen.findByRole('button', { name: 'Complete order confirmation' })).toBeEnabled();
  expect(vi.mocked(apiFetch).mock.calls.map(([path]) => path)).toEqual(['/v1/coupons/apply', '/v1/payment/status']);
  expect(screen.getByRole('radio', { name: /^Bank Transfer/ })).toBeDisabled();
  expect(JSON.parse(sessionStorage.getItem('stripeCheckout')!).confirmed).toBe(true);
});
