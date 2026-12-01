import { afterEach, expect, it, vi } from 'vitest';
import { $cart, $subtotal, addToCart, clearCart, hydrateCartStock, refreshCartAvailability, updateQuantity } from './cart';
import { apiFetch } from '@/lib/api';

vi.mock('@/lib/api', async importOriginal => ({ ...await importOriginal<typeof import('@/lib/api')>(), apiFetch: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const product = {
  id: 83, name: 'Steel panel', price: '£12.00', image: '',
  quantity_price_tiers: [
    { min_quantity: 1, max_quantity: 49, price: 10 },
    { min_quantity: 50, max_quantity: 50, price: 8 },
    { min_quantity: 51, max_quantity: 99, price: 7 },
    { min_quantity: 100, max_quantity: null, price: 6 },
  ],
};

afterEach(() => { clearCart(); vi.clearAllMocks(); });

it('reprices every unit as quantity moves up and down through the example boundaries', () => {
  addToCart(product, 49);
  for (const [qty, price, total] of [[49, 10, 490], [50, 8, 400], [51, 7, 357], [99, 7, 693], [100, 6, 600], [1, 10, 10]]) {
    updateQuantity('83', qty);
    expect($cart.get()[0]).toMatchObject({ qty, price: `£${price.toFixed(2)}`, base_unit_price: 12 });
    expect($subtotal.get()).toBe(total);
  }
});

it('uses combined basket-line quantity when adding the same product again', () => {
  addToCart(product, 49);
  addToCart(product, 1);
  expect($cart.get()).toHaveLength(1);
  expect($cart.get()[0]).toMatchObject({ qty: 50, price: '£8.00' });
  expect($subtotal.get()).toBe(400);
});

it('chooses the tier after stock has limited the requested quantity', () => {
  addToCart({ ...product, track_stock: true, stock_quantity: 49 }, 100);
  expect($cart.get()[0]).toMatchObject({ qty: 49, price: '£10.00' });
  updateQuantity('83', 100);
  expect($subtotal.get()).toBe(490);
});

it('keeps variants separate and restores their regular price in gaps', () => {
  const variants = [
    { attributes: { Size: 'Large' }, price: '£15.00' },
    { attributes: { Size: 'Small' }, price: '£11.00' },
  ];
  for (const size of ['Large', 'Small']) {
    addToCart({ ...product, variants, variant_mode: 'combination', variant_options: ['Size'], quantity_price_tiers: [product.quantity_price_tiers[3]], selected_variants: { Size: { option: 'Size', value: size } } }, 50);
  }
  expect($cart.get().map(item => item.price)).toEqual(['£15.00', '£11.00']);
  updateQuantity('83-Size-Large', 100);
  expect($cart.get().map(item => item.price)).toEqual(['£6.00', '£11.00']);
  updateQuantity('83-Size-Large', 99);
  expect($cart.get()[0].price).toBe('£15.00');
});

it('refreshes changed and removed tiers from the API without losing quantity', async () => {
  addToCart(product, 100);
  vi.mocked(apiFetch).mockResolvedValue({ ...product, quantity_price_tiers: [{ min_quantity: 100, max_quantity: null, price: 5 }] });
  await refreshCartAvailability();
  expect($cart.get()[0]).toMatchObject({ qty: 100, price: '£5.00' });
  updateQuantity('83', 99);
  expect($cart.get()[0].price).toBe('£12.00');
  vi.mocked(apiFetch).mockResolvedValue({ ...product, price: '£13.00', quantity_price_tiers: [] });
  await refreshCartAvailability();
  updateQuantity('83', 100);
  expect($cart.get()[0]).toMatchObject({ price: '£13.00', quantity_price_tiers: [] });
});

it('hydrates saved baskets with current tiers before quantity changes', async () => {
  $cart.set([{ id: '84', product_id: 84, name: product.name, image: '', qty: 100, price: '£12.00' }]);
  vi.mocked(apiFetch).mockResolvedValue({ ...product, id: 84 });
  await hydrateCartStock();
  expect($cart.get()[0]).toMatchObject({ price: '£6.00', base_unit_price: 12 });
  updateQuantity('84', 50);
  expect($subtotal.get()).toBe(400);
  expect(JSON.parse(localStorage.getItem('midia_cart')!)[0]).toMatchObject({ price: '£8.00', qty: 50 });
});
