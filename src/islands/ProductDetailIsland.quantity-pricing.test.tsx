import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ProductDetailIsland from './ProductDetailIsland';
import { logoutCustomer } from '@/stores/auth';
import { $cart, updateQuantity } from '@/stores/cart';

const tiers = [
  { min_quantity: 1, max_quantity: 49, price: 10 },
  { min_quantity: 50, max_quantity: 50, price: 8 },
  { min_quantity: 51, max_quantity: 99, price: 7 },
  { min_quantity: 100, max_quantity: null, price: 6 },
];
const product = {
  id: 58, slug: 'quantity-price-fixture', name: 'Steel bracket', price: '£12.00',
  description: 'Product description', image: '/bracket.jpg', gallery: [], reviews: [],
  track_stock: false, variants: [], quantity_price_tiers: tiers,
};

beforeEach(() => { logoutCustomer(); $cart.set([]); });
afterEach(() => { cleanup(); logoutCustomer(); $cart.set([]); vi.restoreAllMocks(); vi.unstubAllGlobals(); });

async function renderProduct(fixture: Record<string, unknown> = product) {
  vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
    const url = String(input);
    return { ok: true, status: 200, json: async () => url.endsWith('/related') || url.endsWith('/settings') ? [] : fixture } as Response;
  }));
  render(<ProductDetailIsland id={String(fixture.slug)} initialProduct={fixture} initialRelated={[]} />);
  await act(async () => {});
}

describe('product quantity pricing', () => {
  it('keeps the pricing table hidden while repricing all pieces at each threshold', async () => {
    await renderProduct();
    expect(screen.queryByRole('table', { name: 'Quantity pricing' })).not.toBeInTheDocument();
    for (const [quantity, unitPrice, totalPrice] of [
      [49, '£10.00', '£490.00'],
      [50, '£8.00', '£400.00'],
      [51, '£7.00', '£357.00'],
      [99, '£7.00', '£693.00'],
      [100, '£6.00', '£600.00'],
      [50, '£8.00', '£400.00'],
    ]) {
      fireEvent.change(screen.getByRole('spinbutton', { name: 'Quantity' }), { target: { value: String(quantity) } });
      expect(screen.getByText(`${unitPrice} each`)).toBeInTheDocument();
      expect(screen.getByText(String(totalPrice), { exact: true })).toBeInTheDocument();
      expect(screen.queryByRole('table', { name: 'Quantity pricing' })).not.toBeInTheDocument();
    }
    fireEvent.click(screen.getByRole('button', { name: 'Add to basket' }));
    await act(async () => {});
    expect($cart.get()[0]).toMatchObject({ qty: 50, price: '£8.00' });
  });

  it('retains the regular price when a basket quantity leaves a priced range', async () => {
    await renderProduct({ ...product, quantity_price_tiers: [tiers[1]] });
    fireEvent.change(screen.getByRole('spinbutton', { name: 'Quantity' }), { target: { value: '50' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add to basket' }));
    await act(async () => {});
    expect($cart.get()[0]).toMatchObject({ qty: 50, price: '£8.00' });
    act(() => updateQuantity($cart.get()[0].id, 1));
    expect($cart.get()[0]).toMatchObject({ qty: 1, price: '£12.00' });
  });

  it('hides quantity pricing and purchase controls for products priced on request', async () => {
    await renderProduct({ ...product, price_on_request: true });
    expect(screen.queryByRole('table', { name: 'Quantity pricing' })).not.toBeInTheDocument();
    expect(screen.queryByRole('spinbutton', { name: 'Quantity' })).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Request a quote' })).toBeInTheDocument();
  });

  it('uses the available quantity when typed quantities exceed stock', async () => {
    await renderProduct({ ...product, track_stock: true, stock_quantity: 49 });
    fireEvent.change(screen.getByRole('spinbutton', { name: 'Quantity' }), { target: { value: '100' } });
    expect(screen.getByRole('spinbutton', { name: 'Quantity' })).toHaveValue(49);
    expect(screen.getByText('£10.00 each')).toBeInTheDocument();
    expect(screen.getByText('£490.00')).toBeInTheDocument();
  });

  it('updates a selection-table row price using that row’s quantity', async () => {
    await renderProduct({
      ...product,
      variant_mode: 'combination', variant_options: ['Material', 'Size'], frontend_variant_layout: 'selection_table',
      selection_table_config: { tab_option: 'Material', default_tab: 'Steel' },
      variants: [
        { attributes: { Material: 'Steel', Size: 'Small' }, price: 12, stock: null },
        { attributes: { Material: 'Steel', Size: 'Large' }, price: 15, stock: null },
      ],
    });
    const smallQuantity = screen.getByRole('spinbutton', { name: 'Quantity for Steel / Small' });
    const largeQuantity = screen.getByRole('spinbutton', { name: 'Quantity for Steel / Large' });
    fireEvent.change(smallQuantity, { target: { value: '50' } });
    expect(within(smallQuantity.closest('tr')!).getByText('£8.00')).toBeInTheDocument();
    expect(within(largeQuantity.closest('tr')!).getByText('£10.00')).toBeInTheDocument();
    fireEvent.change(smallQuantity, { target: { value: '100' } });
    expect(within(smallQuantity.closest('tr')!).getByText('£6.00')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Add Steel / Small to basket' }));
    await act(async () => {});
    expect($cart.get()[0]).toMatchObject({ qty: 100, price: '£6.00', selected_variants: { Size: { value: 'Small' } } });
  });
});
