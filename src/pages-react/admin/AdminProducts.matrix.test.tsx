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
  fireEvent.change(price, { target: { value: '129.95' } });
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
  expect(screen.queryByLabelText('Physical stock for PANEL-R150')).toBeNull();
  expect((await save()).track_stock).toBe(false);
  fireEvent.click(await screen.findByRole('button', { name: 'Add Product' }));
  expect(tracking()).toBeChecked();
  fireEvent.click(tracking());
  expect(tracking()).not.toBeChecked();
  fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
  fireEvent.click(screen.getByRole('button', { name: 'Add Product' }));
  expect(tracking()).toBeChecked();
});

const click = (name: string) => fireEvent.click(screen.getByRole('button', { name }));
const fill = (name: string, value: string) => fireEvent.change(screen.getByLabelText(name), { target: { value } });
const expand = () => fireEvent.click(screen.getByText('Combinations', { selector: 'span' }));
function add(name: string, text = '') {
  click('Add Combination');
  expect(screen.getByLabelText('Attribute name')).toHaveValue('');
  expect(screen.getByLabelText('Options')).toHaveValue('');
  fill('Attribute name', name);
  fill('Options', text);
  click('Save attribute');
}

it('validates each combination price instead of substituting the starting price', async () => {
  await openEditor(true);
  for (const price of ['', '19x', '1.888']) {
    fill('Website price in pounds for PANEL-B100', price);
    click('Save Product');
    expect(screen.getByRole('alert')).toHaveTextContent('Blue / 10X20X100');
    expect(fetchMock.mock.calls.some(([, options]) => options?.method === 'PUT')).toBe(false);
  }
  fill('Website price in pounds for PANEL-B100', '59.95');
  expect((await save()).variants[1].price).toBe('£59.95');
});

it('renames options by identity and adds only new intersections to a sparse range', async () => {
  await openEditor(true);
  expand();
  click('Edit options');
  fill('Attribute name', 'Surface');
  fill('Option 2', 'Marine');
  fill('Options', 'Sand');
  click('Save changes');
  const saved = await save();
  expect(saved.variant_options).toEqual(['Surface', 'Size']);
  expect(saved.variants).toHaveLength(5);
  expect(saved.variants).toContainEqual(expect.objectContaining({
    item_id: 'b', attributes: { Surface: 'Marine', Size: '10X20X100' }, stock: 4,
  }));
  expect(saved.variants.filter((row: {item_id?: string}) => !row.item_id).map((row: { stock: number }) => row.stock)).toEqual([0, 0]);
});

const simple = {
  variant_mode: 'legacy', variant_options: [],
  variants: [{ item_id: 'a', sku: 'ORIGINAL', option: 'Size', value: 'Panel A', price: '89.00',
    stock: 7, safety_stock: 1, shipping_length_cm: 20, shipping_width_cm: 30, shipping_height_cm: 5, shipping_weight_kg: 2 }],
};

it('can save an attribute without choices, leaving existing sizes and SKUs untouched', async () => {
  await openEditor(true, simple);
  expand();
  add('Pattern');
  const saved = await save();
  expect(saved.variant_mode).toBe('legacy');
  expect(saved.variant_table_columns.pending_attributes).toEqual(['Pattern']);
  expect(saved.variants[0]).toMatchObject({ item_id: 'a', value: 'Panel A', stock: 7, safety_stock: 1 });
});

it('creates multiple custom attributes with independent stock, shipping and dimensions from a pending name', async () => {
  await openEditor(true, { ...simple, variant_table_columns: { pending_attributes: ['Pattern'] } });
  expand();
  click('Edit options');
  fill('Options', 'Solid, Speckled');
  click('Save changes');
  fireEvent.change(screen.getAllByLabelText('Weight (kg)')[1], { target: { value: '3.2' } });
  fireEvent.change(screen.getAllByLabelText('Length (cm)')[1], { target: { value: '25' } });
  add('Grade', 'A, B');
  const saved = await save();
  expect(saved.variant_options).toEqual(['Size', 'Pattern', 'Grade']);
  expect(saved.variants).toHaveLength(4);
  expect(saved.variants[0]).toMatchObject({ item_id: 'a', attributes: { Size: 'Panel A', Pattern: 'Solid', Grade: 'A' },
    stock: 7, safety_stock: 1, shipping_length_cm: 20, shipping_weight_kg: 2 });
  expect(saved.variants[2]).toMatchObject({ attributes: { Pattern: 'Speckled', Grade: 'A' }, shipping_weight_kg: 3.2, shipping_length_cm: 25 });
  for (const row of saved.variants.slice(1)) {
    expect(row.item_id).toBeUndefined();
    expect(row.client_key).toBeUndefined();
    expect(row).toMatchObject({ stock: 0, safety_stock: 0, price: '£89.00' });
  }
});

it('does not save unfinished or duplicate attribute edits and can return to size-only', async () => {
  await openEditor(true, simple);
  expand();
  add('Pattern', 'Stripe, stripe');
  expect(screen.getByRole('alert')).toHaveTextContent('different value');
  click('Save Product');
  expect(fetchMock.mock.calls.some(([, options]) => options?.method === 'PUT')).toBe(false);
  fill('Options', 'Stripe, Dot');
  click('Save attribute');
  click('Edit options');
  click('Remove attribute');
  click('Confirm removal');
  const saved = await save();
  expect(saved.variant_mode).toBe('legacy');
  expect(saved.variants).toHaveLength(1);
  expect(saved.variants[0]).toMatchObject({ item_id: 'a', stock: 7, value: 'Panel A' });
});
