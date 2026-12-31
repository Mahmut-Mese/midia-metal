import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { apiFetch } from '@/lib/api';
import AdminProducts from './AdminProducts';

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn() }));
vi.mock('@/components/admin/ImageUpload', () => ({ default: () => null }));
vi.mock('@/components/admin/RichTextEditor', () => ({ default: () => null }));
const fetchMock = vi.mocked(apiFetch);
afterEach(cleanup);

const variants = [
  { item_id: 'a', sku: 'PANEL-R150', attributes: { Colour: 'Red', Size: '10X20X150' }, price: '£120.00', stock: 0 },
  { item_id: 'b', sku: 'PANEL-B100', attributes: { Colour: 'Blue', Size: '10X20X100' }, price: '£120.00', stock: 4 },
  { item_id: 'c', sku: 'PANEL-R100', attributes: { Colour: 'Red', Size: '10X20X100' }, price: '£100.00', stock: 7 },
];

async function openEditor(tracking: boolean, override = {}) {
  const product = {
    id: 83, product_code: 'PANEL', name: 'Panels', price: '£100.00', active: true,
    variant_mode: 'combination', variant_options: ['Colour', 'Size'], inventory_version: 4,
    track_stock: tracking, variants: tracking ? variants : variants.map(row => ({ ...row, stock: null })), ...override,
  };
  fetchMock.mockReset().mockImplementation(async (url, options) => {
    if (url === '/v1/settings' || url === '/admin/product-category-list') return [];
    if (options?.method === 'PUT') return product;
    return { data: [product] };
  });
  render(<AdminProducts />);
  fireEvent.click(await screen.findByRole('button', { name: 'Edit Panels' }));
}

function openMatrix() {
  const toggle = screen.getByRole('button', { name: 'Price matrix' });
  expect(toggle).toHaveAttribute('aria-expanded', 'false');
  fireEvent.click(toggle);
  expect(toggle).toHaveAttribute('aria-expanded', 'true');
  return toggle;
}

async function save() {
  fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
  const update = () => fetchMock.mock.calls.find(([, options]) => options?.method === 'PUT');
  await waitFor(() => expect(update()).toBeDefined());
  return JSON.parse(update()![1]!.body as string);
}

it('changes only the chosen colour and size, preserving SKUs, stock and missing combinations', async () => {
  await openEditor(true);
  const price = screen.getByLabelText('Website price in pounds for PANEL-B100');
  const shipping = screen.getByRole('group', { name: 'Shipping for PANEL-B100' });
  expect(price).toBeVisible();
  expect(shipping).toBeVisible();
  const toggle = openMatrix();
  expect(screen.getByRole('button', { name: 'Add Blue / 10X20X150' })).toBeEnabled();
  expect(screen.queryByLabelText('Price for Blue / 10X20X150')).toBeNull();
  expect(screen.queryByLabelText('Stock for Blue / 10X20X150')).toBeNull();
  expect(screen.getByLabelText<HTMLInputElement>('Stock for Red / 10X20X150').value).toBe('0');
  fireEvent.change(screen.getByLabelText('Price for Blue / 10X20X100'), { target: { value: '129.95' } });
  expect(price).toHaveValue('129.95');
  expect(shipping).toBeVisible();
  fireEvent.click(toggle);
  expect(toggle).toHaveAttribute('aria-expanded', 'false');
  for (const row of variants) {
    const input = screen.getByLabelText<HTMLInputElement>('Website price in pounds for ' + row.sku);
    expect(input.value).toBe(row.item_id === 'b' ? '129.95' : row.price.slice(1));
  }
  const saved = await save();
  expect(saved.variant_options).toEqual(['Colour', 'Size']);
  expect(saved.variants).toHaveLength(3);
  for (const { item_id, attributes, price, stock } of variants) {
    expect(saved.variants).toContainEqual(expect.objectContaining({
      item_id, attributes, stock, price: item_id === 'b' ? '£129.95' : price,
    }));
  }
});

it('respects disabled tracking on an existing product and starts each new product with tracking checked', async () => {
  await openEditor(false);
  const tracking = () => screen.getByRole('checkbox', { name: 'Track Stock' });
  expect(tracking()).not.toBeChecked();
  openMatrix();
  expect(screen.queryByLabelText('Stock for Red / 10X20X100')).toBeNull();
  expect((await save()).track_stock).toBe(false);
  fireEvent.click(await screen.findByRole('button', { name: 'Add Product' }));
  expect(tracking()).toBeChecked();
  fireEvent.click(tracking());
  expect(tracking()).not.toBeChecked();
  fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
  fireEvent.click(screen.getByRole('button', { name: 'Add Product' }));
  expect(tracking()).toBeChecked();
});

it('requires the missing pair to have its own price and never substitutes the starting price', async () => {
  await openEditor(true);
  openMatrix();
  fireEvent.click(screen.getByRole('button', { name: 'Add Blue / 10X20X150' }));
  const input = screen.getByLabelText('Price for Blue / 10X20X150');
  expect(input).toHaveValue('');
  expect(screen.getByLabelText('Stock for Blue / 10X20X150')).toHaveValue(0);
  for (const price of ['', '19x', '1.888']) {
    fireEvent.change(input, { target: { value: price } });
    fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Blue / 10X20X150');
    expect(fetchMock.mock.calls.some(([, options]) => options?.method === 'PUT')).toBe(false);
  }
  fireEvent.change(input, { target: { value: '190' } });
  const saved = await save();
  expect(saved.variants[3]).toMatchObject({ attributes: { Colour: 'Blue', Size: '10X20X150' }, price: '£190.00', stock: 0 });
});

it('adds only new values without filling intentional gaps or overwriting original rows', async () => {
  await openEditor(true);
  openMatrix();
  fireEvent.click(screen.getByRole('button', { name: 'Add values' }));
  fireEvent.change(screen.getByLabelText('Colour values'), { target: { value: 'Red, Green, Green' } });
  fireEvent.click(screen.getByRole('button', { name: 'Add 2 combinations' }));
  expect(screen.getByLabelText('Price for Red / 10X20X100')).toHaveValue('100.00');
  expect(screen.getByLabelText('Price for Green / 10X20X100')).toHaveValue('');
  expect(screen.getByLabelText('Price for Green / 10X20X150')).toHaveValue('');
  expect(screen.queryByLabelText('Price for Blue / 10X20X150')).toBeNull();
});

it('keeps the existing sizes and inventory when starting a colour matrix from a simple product', async () => {
  await openEditor(true, {
    variant_mode: 'legacy', variant_options: null,
    variants: [
      { item_id: 'a', sku: 'PANEL-A', option: 'Size', value: '10X20X100', stock: 3, price: '£100.00' },
      { item_id: 'b', sku: 'PANEL-B', option: 'Size', value: '10X20X150', stock: 8, price: '£110.00' },
    ],
  });
  fireEvent.change(screen.getByLabelText('Physical stock for PANEL-A'), { target: { value: '6' } });
  fireEvent.click(screen.getByRole('radio', { name: /Combination matrix/ }));
  fireEvent.change(screen.getByLabelText('Colour for existing sizes'), { target: { value: 'Red' } });
  fireEvent.click(screen.getByRole('button', { name: 'Create colour matrix' }));
  expect(screen.getByLabelText('Stock for Red / 10X20X100')).toHaveValue(6);
  expect(screen.getByLabelText('Price for Red / 10X20X150')).toHaveValue('110.00');
  fireEvent.click(screen.getByRole('button', { name: 'Add values' }));
  fireEvent.change(screen.getByLabelText('Colour values'), { target: { value: 'Blue' } });
  fireEvent.click(screen.getByRole('button', { name: 'Add 2 combinations' }));
  fireEvent.change(screen.getByLabelText('Price for Blue / 10X20X100'), { target: { value: '120' } });
  fireEvent.change(screen.getByLabelText('Price for Blue / 10X20X150'), { target: { value: '190' } });
  const saved = await save();
  expect(saved.variants).toMatchObject([
    { item_id: 'a', attributes: { Colour: 'Red', Size: '10X20X100' }, price: '£100.00', stock: 6 },
    { item_id: 'b', attributes: { Colour: 'Red', Size: '10X20X150' }, price: '£110.00', stock: 8 },
    { attributes: { Colour: 'Blue', Size: '10X20X100' }, price: '£120.00', stock: 0 },
    { attributes: { Colour: 'Blue', Size: '10X20X150' }, price: '£190.00', stock: 0 },
  ]);
  expect(saved.variants[2]).not.toHaveProperty('item_id');
});
