import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { toast } from 'sonner';
import { apiFetch } from '@/lib/api';
import { $cart, clearCart } from '@/stores/cart';
import { $customer, $isAuthLoading, $authError } from '@/stores/auth';
import PaymentIsland from './PaymentIsland';

const availability = vi.hoisted(() => ({ blocked: false, checking: false, error: '', issues: [] as string[], refresh: vi.fn() }));
vi.mock('@/hooks/use-cart-availability', () => ({ useCartAvailability: () => availability }));
vi.mock('@/components/CardPayment', () => ({ default: () => <div>Card payment ready</div> }));
vi.mock('@/lib/api', async importOriginal => ({ ...await importOriginal<typeof import('@/lib/api')>(), apiFetch: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('@stripe/react-stripe-js', () => ({
  Elements: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
  PaymentElement: () => <div>Secure payment fields</div>,
  useStripe: () => null,
  useElements: () => null,
}));

beforeEach(() => {
  clearCart();
  availability.blocked = false;
  availability.issues = [];
  vi.resetAllMocks();
  sessionStorage.clear();
  vi.stubGlobal('crypto', { randomUUID: () => 'test-attempt' });
  $customer.set(null);
  $isAuthLoading.set(false);
  $authError.set(null);
  $cart.set([{ id: 'fan', product_id: 1, name: 'Fan', image: '/fan.png', price: 12.5, qty: 1 }]);
  sessionStorage.setItem('checkoutForm', JSON.stringify({
    firstName: 'Test', lastName: 'Buyer', email: 'test@example.test', phone: '0123456789',
    shipping_address: '12 Test Road', shipping_city: 'London', shipping_postcode: 'SW1A 1AA', shipping_country: 'United Kingdom',
    billingSameAsShipping: true, fulfillmentMethod: 'delivery', shippingOptionToken: 'test-quote', selectedShippingOption: { service: 'Delivery', rate: 6.5 },
  }));
});

afterEach(() => { cleanup(); clearCart(); sessionStorage.clear(); vi.unstubAllGlobals(); });

it('reuses the same attempt after a lost response reserved the last unit', async () => {
  const attempts: string[] = [];
  vi.mocked(apiFetch).mockImplementation(async (endpoint, options) => {
    if (endpoint === '/v1/payment/intent') {
      attempts.push(JSON.parse(options!.body as string).payment_attempt_id);
      if (attempts.length === 1) throw new Error('Connection lost');
      return { stock_reserved: true, client_secret: 'secret', payment_intent_id: 'pi_retry', payment_token: 'token', amount: 19 };
    }
    if (endpoint === '/v1/payment/status') return { status: 'requires_payment_method', stock_reserved: true };
    throw new Error('Unexpected call');
  });
  const first = render(<PaymentIsland />);
  fireEvent.click(screen.getByRole('radio', { name: /^Credit/ }));
  await screen.findByRole('alert');
  first.unmount();
  availability.blocked = true;
  availability.issues = ['Fan is out of stock.'];
  vi.stubGlobal('crypto', { randomUUID: () => 'new-attempt' });
  render(<PaymentIsland />);
  fireEvent.click(screen.getByRole('radio', { name: /^Credit/ }));
  await screen.findByText('Card payment ready');
  expect(attempts).toEqual(['test-attempt', 'test-attempt']);
});

it.each(['canceled', 'processing', 'succeeded'])('handles a %s card when switching away from a reserved basket', async status => {
  vi.mocked(apiFetch).mockImplementation(async (endpoint, options) => {
    const payload = JSON.parse(options!.body as string);
    if (endpoint === '/v1/payment/intent') return {
      stock_reserved: true, client_secret: 'secret', payment_intent_id: 'pi_stock', payment_token: 'token', amount: 19,
    };
    if (endpoint === '/v1/payment/status') return payload.release_reservation
      ? { status, stock_reserved: status !== 'canceled' } : { status: 'requires_payment_method', stock_reserved: true };
    throw new Error('Unexpected call');
  });
  const first = render(<PaymentIsland />);
  fireEvent.click(screen.getByRole('radio', { name: /^Credit/ }));
  await screen.findByText('Card payment ready');
  first.unmount();

  // On reload the public stock count shows zero because this payment holds the last unit.
  availability.blocked = true;
  availability.issues = ['Fan is out of stock.'];
  render(<PaymentIsland />);
  await screen.findByText('Card payment ready');
  expect(screen.queryByText('Fan is out of stock.')).toBeNull();
  availability.blocked = false;
  fireEvent.click(screen.getByRole('radio', { name: /^Bank Transfer/ }));
  await waitFor(() => expect(vi.mocked(apiFetch).mock.calls.at(-1)?.[1]?.body).toContain('"release_reservation":true'));
  if (status === 'canceled') {
    expect(await screen.findByRole('button', { name: 'Place order' })).toBeEnabled();
    expect(sessionStorage.getItem('stripeCheckout')).toBeNull();
    expect(availability.refresh).toHaveBeenCalledOnce();
  } else {
    if (status === 'processing') expect(await screen.findByRole('alert')).toHaveTextContent('pending');
    else expect(await screen.findByRole('button', { name: 'Complete order confirmation' })).toBeEnabled();
    expect(screen.queryByRole('button', { name: 'Place order' })).toBeNull();
    expect(sessionStorage.getItem('stripeCheckout')).not.toBeNull();
  }
});

it('clears a failed card setup when switching to bank and displays direct bank order errors', async () => {
  const cardError = 'Card payment is currently unavailable. Please try again later.';
  const bankError = 'Bank transfer is currently unavailable. Please choose card payment.';
  const requestedMethods: string[] = [];
  vi.mocked(apiFetch).mockImplementation(async (endpoint, options) => {
    if (endpoint === '/v1/payment/intent' || endpoint === '/v1/orders') {
      const payload = JSON.parse(options!.body as string);
      requestedMethods.push(payload.payment_method);
      throw new Error(endpoint === '/v1/payment/intent' ? cardError : bankError);
    }
    throw new Error(`Unexpected request: ${endpoint}`);
  });
  render(<PaymentIsland />);
  fireEvent.click(screen.getByRole('radio', { name: /^Credit/ }));
  expect(await screen.findByRole('alert')).toHaveTextContent(cardError);

  fireEvent.click(screen.getByRole('radio', { name: /^Bank Transfer/ }));
  expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  const bankButton = screen.getByRole('button', { name: 'Place order' });
  expect(bankButton).toBeEnabled();
  fireEvent.click(bankButton);

  await waitFor(() => expect(toast.error).toHaveBeenCalledWith(bankError));
  expect(screen.getByRole('alert')).toHaveTextContent(bankError);
  expect(requestedMethods).toEqual(['card', 'bank_transfer']);
  expect(screen.queryByText(cardError)).not.toBeInTheDocument();
  expect(bankButton).toBeEnabled();
  expect(vi.mocked(apiFetch).mock.calls.map(([endpoint]) => endpoint)).toEqual(['/v1/payment/intent', '/v1/orders']);
  expect($cart.get()).toHaveLength(1);
  expect(sessionStorage.getItem('checkoutForm')).not.toBeNull();
  fireEvent.click(screen.getByRole('radio', { name: /^Credit/ }));
  await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent(cardError));
  expect(screen.queryByText(bankError)).not.toBeInTheDocument();
});
