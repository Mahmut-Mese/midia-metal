import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ProductDetailIsland from './ProductDetailIsland';
import CustomerSessionIsland from './CustomerSessionIsland';
import { $customer, $isAuthLoading, logoutCustomer, type Customer } from '@/stores/auth';
import { $cart, addToCart } from '@/stores/cart';
import { toast } from 'sonner';
import { trackBasket } from '@/lib/siteMeasurement';

vi.mock('@/lib/siteMeasurement', () => ({ trackBasket: vi.fn() }));

const customer = { id: 2, name: 'Test Customer', email: 'test@example.com' } as Customer;
const product = { id: 58, slug: 'baffle-filters-zm0Y', name: 'Stainless Steel Baffle Filters', price: '£1.00', description: 'Product description', image: '/filter.jpg', gallery: [], reviews: [], variants: [] };
const reply = (data: unknown, status = 200) => ({ ok: status >= 200 && status < 300, status, json: async () => data }) as Response;
let sessionReply: () => Promise<Response>;
let eligibilityReply: () => Promise<Response>;
let submitReply: () => Promise<Response>;
let fetchMock: ReturnType<typeof vi.fn>;

beforeEach(() => {
  vi.mocked(trackBasket).mockClear();
  $cart.set([]);
  logoutCustomer();
  $isAuthLoading.set(true);
  sessionReply = async () => reply(customer);
  eligibilityReply = async () => reply({ can_review: true });
  submitReply = async () => reply({ id: 1, rating: 5, comment: 'Well made.', customer: { name: customer.name }, created_at: '2026-10-18T12:00:00Z' }, 201);
  fetchMock = vi.fn(async (url: string, options?: RequestInit) => {
    if (url.endsWith('/customer/me')) return sessionReply();
    if (url.endsWith('/can-review')) return eligibilityReply();
    if (url.endsWith('/reviews') && options?.method === 'POST') return submitReply();
    if (url.endsWith('/sanctum/csrf-cookie')) return reply({});
    if (url.endsWith('/related') || url.endsWith('/v1/settings')) return reply([]);
    if (url.includes('/v1/products/')) return reply(product);
    throw new Error(`Unexpected request: ${url}`);
  });
  vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => { cleanup(); logoutCustomer(); $cart.set([]); vi.restoreAllMocks(); vi.unstubAllGlobals(); });

it.each(['Add to basket', 'Buy now'])('does not announce a purchase when %s cannot add any more stock', async action => {
  const fixture = { ...product, track_stock: true, stock_quantity: 2 };
  fetchMock.mockImplementation(async (url: string) => reply(url.endsWith('/related') ? [] : fixture));
  addToCart(fixture, 2);
  const success = vi.spyOn(toast, 'success');
  render(<ProductDetailIsland id={fixture.slug} initialProduct={fixture} />);
  const button = await screen.findByRole('button', { name: action });
  fireEvent.click(button);
  await act(async () => {});
  expect($cart.get()[0].qty).toBe(2);
  expect(success).not.toHaveBeenCalled();
  expect(trackBasket).not.toHaveBeenCalled();
});

it('measures only a successful product addition with its numeric ID and quantity', async () => {
  render(<ProductDetailIsland id={product.slug} initialProduct={product} />);
  fireEvent.click(await screen.findByRole('button', { name: 'Add to basket' }));
  await act(async () => {});
  expect(vi.mocked(trackBasket).mock.calls).toEqual([[product.id, 1]]);
});

async function showReviews() {
  await screen.findByRole('button', { name: 'Reviews (0)' });
  fireEvent.click(screen.getByRole('button', { name: 'Reviews (0)' }));
}
function renderPage() {
  return render(<><CustomerSessionIsland /><ProductDetailIsland id={product.slug} initialProduct={product} /></>);
}

it.each([undefined, true, false])('respects the per-product PDF visibility setting (%s)', async enabled => {
  const fixture = { ...product, pdf_download_enabled: enabled };
  fetchMock.mockImplementation(async (url: string) => reply(url.endsWith('/related') ? [] : fixture));
  render(<ProductDetailIsland id={product.slug} initialProduct={fixture} />);
  await screen.findByRole('button', { name: 'Reviews (0)' });
  const button = screen.queryByRole('button', { name: 'Download product information (PDF)' });
  if (enabled === false) expect(button).not.toBeInTheDocument();
  else expect(button).toBeInTheDocument();
});

it('keeps selected combination specifications when a static label collides', async () => {
  const fixture = {
    ...product, specifications: { 'QA finish': 'Brushed' }, variant_mode: 'combination', variant_options: ['Material'],
    variant_table_columns: { combination: [{ key: 'custom:finish', label: 'QA Finish', visible: true, frontendVisible: true }] },
    variants: [
      { attributes: { Material: 'Steel' }, price: 12.5, stock: 5, custom_fields: { finish: 'QA Brushed' } },
      { attributes: { Material: 'Aluminium' }, price: 24.75, stock: 5, custom_fields: { finish: 'QA Polished' } },
    ],
  };
  fetchMock.mockImplementation(async (url: string) => reply(url.endsWith('/related') ? [] : fixture));
  render(<ProductDetailIsland id={product.slug} initialProduct={fixture} />);
  await act(async () => {});
  fireEvent.change(screen.getByRole('combobox'), { target: { value: 'Steel' } });
  expect(await screen.findByText('QA Brushed')).toBeInTheDocument();
  fireEvent.change(screen.getByRole('combobox'), { target: { value: 'Aluminium' } });
  expect(screen.getByText('QA Polished')).toBeInTheDocument();
  expect(screen.queryByText('QA Brushed')).not.toBeInTheDocument();
  expect(screen.getByText('Brushed')).toBeInTheDocument();
});

describe('review form with the shared page session', () => {
  it('opens on a direct load only after the session and purchase checks complete', async () => {
    let resolveSession!: (response: Response) => void;
    sessionReply = () => new Promise<Response>(resolve => { resolveSession = resolve; });
    renderPage();
    await showReviews();
    expect(screen.getByText('Checking eligibility...')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'logged in' })).not.toBeInTheDocument();
    expect(fetchMock.mock.calls.some(([url]) => url.endsWith('/can-review'))).toBe(false);
    await act(async () => resolveSession(reply(customer)));
    expect(await screen.findByRole('button', { name: 'Submit Review' })).toBeInTheDocument();
    expect(fetchMock.mock.calls.filter(([url]) => url.endsWith('/customer/me'))).toHaveLength(1);
  });

  it('rechecks after Astro navigation and works again after a full page reload', async () => {
    let view = renderPage();
    await showReviews();
    await screen.findByRole('button', { name: 'Submit Review' });
    eligibilityReply = async () => reply({ can_review: false, reason: 'not_paid' });
    await act(async () => { document.dispatchEvent(new Event('astro:after-swap')); });
    expect(await screen.findByText(/A paid order is required/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Submit Review' })).not.toBeInTheDocument();
    view.unmount();
    act(() => { logoutCustomer(); $isAuthLoading.set(true); });
    eligibilityReply = async () => reply({ can_review: true });
    view = renderPage();
    await showReviews();
    expect(await screen.findByRole('button', { name: 'Submit Review' })).toBeInTheDocument();
    view.unmount();
  });

  it('shows a retry instead of a login message when the session request fails', async () => {
    sessionReply = async () => reply({ message: 'Unavailable' }, 500);
    renderPage();
    await showReviews();
    expect(await screen.findByRole('alert')).toHaveTextContent('We could not check your review eligibility');
    expect(screen.queryByRole('link', { name: 'logged in' })).not.toBeInTheDocument();
    sessionReply = async () => reply(customer);
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByRole('button', { name: 'Submit Review' })).toBeInTheDocument();
  });

  it('shows a retry for an eligibility server error, then recovers', async () => {
    eligibilityReply = async () => reply({ message: 'Unavailable' }, 500);
    renderPage();
    await showReviews();
    expect(await screen.findByRole('alert')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'logged in' })).not.toBeInTheDocument();
    eligibilityReply = async () => reply({ can_review: true });
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByRole('button', { name: 'Submit Review' })).toBeInTheDocument();
  });

  it('shows login only for a confirmed guest or expired session', async () => {
    eligibilityReply = async () => reply({ message: 'Unauthenticated.' }, 401);
    renderPage();
    await showReviews();
    expect(await screen.findByRole('link', { name: 'logged in' })).toBeInTheDocument();
    expect($customer.get()).toBeNull();
    expect(screen.queryByRole('button', { name: 'Submit Review' })).not.toBeInTheDocument();
  });

  it.each(['not_paid', 'not_delivered', 'order_cancelled', 'not_purchased', 'already_reviewed', 'unexpected_reason'])('does not expose a form for %s', async reason => {
    eligibilityReply = async () => reply({ can_review: false, reason });
    renderPage();
    await showReviews();
    await waitFor(() => expect(screen.queryByText('Checking eligibility...')).not.toBeInTheDocument());
    expect(screen.queryByRole('button', { name: 'Submit Review' })).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'logged in' })).not.toBeInTheDocument();
    if (reason === 'unexpected_reason') expect(screen.getByRole('alert')).toBeInTheDocument();
  });

  it('closes the form after posting and displays the returned review', async () => {
    renderPage();
    await showReviews();
    await screen.findByRole('button', { name: 'Submit Review' });
    fireEvent.change(screen.getByLabelText('Your Review (Optional)'), { target: { value: 'Well made.' } });
    fireEvent.click(screen.getByRole('button', { name: 'Submit Review' }));
    expect(await screen.findByText('You have already reviewed this product. Thank you for your feedback!')).toBeInTheDocument();
    expect(screen.getByText('Well made.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Submit Review' })).not.toBeInTheDocument();
    expect(fetchMock.mock.calls.filter(([url]) => url.endsWith('/reviews'))).toHaveLength(1);
  });

  it('does not let an old eligibility response reopen the form after logout', async () => {
    let resolveEligibility!: (response: Response) => void;
    eligibilityReply = () => new Promise<Response>(resolve => { resolveEligibility = resolve; });
    renderPage();
    await showReviews();
    await waitFor(() => expect(fetchMock.mock.calls.some(([url]) => url.endsWith('/can-review'))).toBe(true));
    act(() => logoutCustomer());
    await act(async () => resolveEligibility(reply({ can_review: true })));
    expect(screen.getByRole('link', { name: 'logged in' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Submit Review' })).not.toBeInTheDocument();
  });
});

it('keeps the address, share link, structured offer and basket on the selected size', async () => {
  const path = '/shop/' + product.slug;
  const url = window.location.origin + path;
  const large = '350 × 350 × 195 mm';
  const fixture = { ...product, price: '£75.00', variants: [
    { option: 'Size', value: '200 mm', price: 75, stock: 5 },
    { option: 'Size', value: large, price: 105, stock: 3 },
  ] };
  const ld = document.createElement('script');
  ld.type = 'application/ld+json';
  ld.dataset.product = 'true';
  ld.textContent = JSON.stringify({ '@type': 'Product', name: product.name, url });
  document.head.append(ld);
  window.history.replaceState({ index: 3 }, '', path + '?utm_source=email#sizes');
  const push = vi.spyOn(window.history, 'pushState');
  try {
    render(<ProductDetailIsland id={fixture.slug} initialProduct={fixture} returnDays={14} />);
    const select = await screen.findByRole('combobox', { name: 'Size:' });
    expect(push).not.toHaveBeenCalled();
    fireEvent.change(select, { target: { value: large } });
    const selected = new URL(window.location.href);
    expect(selected.searchParams.get('option.Size')).toBe(large);
    expect(selected.searchParams.get('utm_source')).toBe('email');
    expect(selected.hash).toBe('#sizes');
    expect(window.history.state.index).toBe(3);
    const share = new URL(screen.getByRole('link', { name: 'Share on Facebook' }).getAttribute('href')!);
    const offerUrl = new URL(share.searchParams.get('u')!);
    expect(offerUrl.searchParams.get('option.Size')).toBe(large);
    expect(offerUrl.searchParams.has('utm_source')).toBe(false);
    expect(JSON.parse(ld.textContent!)).toMatchObject({ url, offers: { url: offerUrl.href, price: '105.00', hasMerchantReturnPolicy: { merchantReturnDays: 14 } } });
    expect(document.head.querySelector('meta[property="product:price:amount"]')).toHaveAttribute('content', '105.00');
    window.history.replaceState({}, '', path);
    fireEvent.popState(window);
    expect(select).toHaveValue('200 mm');
    expect(JSON.parse(ld.textContent!).offers.price).toBe('75.00');
    expect(JSON.parse(ld.textContent!).offers.hasMerchantReturnPolicy.merchantReturnDays).toBe(14);
    window.history.replaceState({}, '', selected);
    fireEvent.popState(window);
    expect(select).toHaveValue(large);
    expect(push).toHaveBeenCalledTimes(1);
    fireEvent.click(screen.getByRole('button', { name: 'Add to basket' }));
    expect($cart.get()[0]).toMatchObject({ price: '£105.00', selected_variants: { Size: { value: large } } });
  } finally {
    window.history.replaceState(null, '', '/');
    ld.remove();
    document.head.querySelectorAll('meta[property^="product:price:"]').forEach(tag => tag.remove());
  }
});

it('opens the linked table tab and restores its row when navigating back', async () => {
  const path = '/shop/' + product.slug;
  const query = '?option.Finish=Brushed&option.Size=Large';
  const fixture = {
    ...product, variant_mode: 'combination', variant_options: ['Finish', 'Size'],
    frontend_variant_layout: 'selection_table', selection_table_config: { tab_option: 'Finish', default_tab: 'Polished' },
    variants: [
      { attributes: { Finish: 'Polished', Size: 'Small' }, price: 12, stock: 2 },
      { attributes: { Finish: 'Brushed', Size: 'Large' }, price: 24, stock: 3 },
      { attributes: { Finish: 'Brushed', Size: 'Medium' }, price: 18, stock: 4 },
    ],
  };
  window.history.replaceState({}, '', path + query);
  try {
    render(<ProductDetailIsland id={fixture.slug} initialProduct={fixture} initialRelated={[]} selectionQuery={query} />);
    const row = await screen.findByLabelText('Quantity for Brushed / Medium');
    expect(screen.queryByLabelText('Quantity for Polished / Small')).toBeNull();
    fireEvent.click(row.closest('tr')!);
    expect(new URL(window.location.href).searchParams.get('option.Size')).toBe('Medium');
    window.history.replaceState({}, '', path + query);
    fireEvent.popState(window);
    const share = new URL(screen.getByLabelText('Share on Facebook').getAttribute('href')!);
    expect(new URL(share.searchParams.get('u')!).searchParams.get('option.Size')).toBe('Large');
  } finally {
    window.history.replaceState(null, '', '/');
  }
});
