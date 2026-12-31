import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { apiFetch } from '@/lib/api';
import AdminProducts from './AdminProducts';

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('@/components/admin/ImageUpload', () => ({ default: () => null }));
vi.mock('@/components/admin/SectionTemplateEditor', () => ({ default: () => null }));

type Mode = 'legacy' | 'combination';
type Unit = 'mm' | 'cm' | 'm';
type Axis = 'Length' | 'Width' | 'Height';

const fetchMock = vi.mocked(apiFetch);
const copy = <T,>(value: T): T => JSON.parse(JSON.stringify(value));
const sizeValue = 'Size : H 500 x W 1000 x D 200mm (20" x 40" x 8")';

function product(mode: Mode = 'legacy', id = 83) {
  return {
    id, product_code: `MEASURE-${id}`, name: `Measurement product ${id}`, price: '£12.50', old_price: '£20.00', active: true,
    track_stock: true, stock_quantity: 7, variant_mode: mode,
    variant_options: mode === 'combination' ? ['Finish'] : null,
    frontend_variant_layout: 'default', specifications: { Material: 'Steel' }, tags: ['metal'],
    shipping_weight_kg: 2.75, shipping_length_cm: 100, shipping_width_cm: 50, shipping_height_cm: 20,
    shipping_class: 'freight', freight_delivery_price: 35, ships_separately: true,
    variant_table_columns: {
      size: [
        { key: 'shipping_length_cm', label: 'Overall length (cm)', visible: true, frontendVisible: true },
        { key: 'custom:part_number', label: 'Part number', visible: true, frontendVisible: true },
      ],
      general: [],
      combination: [
        { key: 'custom:part_number', label: 'Part number', visible: true, frontendVisible: true },
      ],
    },
    variants: [{
      ...(mode === 'combination' ? { attributes: { Finish: 'Brushed' } } : { option: 'Size', value: sizeValue }),
      price: '12.50', stock: 7, shipping_weight_kg: 2.75,
      shipping_length_cm: 100 as number | null, shipping_width_cm: 50 as number | null, shipping_height_cm: 20 as number | null,
      shipping_class: 'freight', ships_separately: true, custom_fields: { part_number: 'KEEP-100' },
    }],
  };
}

const saves = () => fetchMock.mock.calls.filter(([, options]) => options?.method === 'PUT');
const savedProduct = () => JSON.parse(saves().at(-1)![1]!.body as string);
const unitSelect = () => screen.getByRole('combobox', { name: 'Measurement unit' });
const changeUnit = (unit: Unit) => fireEvent.change(unitSelect(), { target: { value: unit } });
const dimensionInputs = (axis: Axis, unit: Unit) => screen.getAllByRole('spinbutton', { name: `${axis} (${unit})` });
const existingDimension = (axis: Axis, unit: Unit) => dimensionInputs(axis, unit)[0];
const draftDimension = (axis: Axis, unit: Unit) => dimensionInputs(axis, unit).at(-1)!;

beforeEach(() => {
  vi.clearAllMocks();
  fetchMock.mockReset();
});
afterEach(cleanup);

async function mountProducts(fixtures = [product()]) {
  let products = copy(fixtures);
  fetchMock.mockImplementation(async (url, options) => {
    if (url.startsWith('/admin/product-code-recommendation?')) return { code: 'SINK-2000-RH' };
    if (url === '/v1/settings') return [];
    if (url === '/admin/product-category-list') return [];
    if (options?.method === 'PUT') {
      const saved = JSON.parse(options.body as string);
      products = products.map(item => item.id === saved.id ? copy(saved) : item);
      return copy(saved);
    }
    if (url === '/admin/products?per_page=500') return { data: copy(products) };
    throw new Error(`Unexpected mocked API request: ${url}`);
  });
  render(<AdminProducts />);
  await editProduct(fixtures[0].name);
}

async function editProduct(name: string) {
  fireEvent.click(await screen.findByRole('button', { name: `Edit ${name}` }));
  await screen.findByRole('combobox', { name: 'Measurement unit' });
}

async function saveProduct() {
  const previousCount = saves().length;
  fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
  await waitFor(() => expect(saves()).toHaveLength(previousCount + 1));
  await waitFor(() => expect(screen.queryByRole('combobox', { name: 'Measurement unit' })).not.toBeInTheDocument());
  return savedProduct();
}

describe('inventory in the existing product editor', () => {
  it('offers a new product code without inserting it or replacing a manually typed code', async () => {
    await mountProducts();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    fireEvent.click(screen.getByRole('button', { name: 'Add Product' }));
    const code = screen.getByLabelText('Product Code (SKU)');
    expect(code).toBeRequired();
    expect(code).toHaveValue('');
    expect(screen.queryByText('Inventory & SKUs')).toBeNull();
    expect(screen.queryByText('Stock details')).toBeNull();
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: '2000 mm sink with right-hand drainer' } });
    expect(await screen.findByText('SINK-2000-RH')).toBeInTheDocument();
    expect(code).toHaveValue('');
    fireEvent.click(screen.getByRole('button', { name: 'Use code' }));
    expect(code).toHaveValue('SINK-2000-RH');
    fireEvent.change(code, { target: { value: 'my-code' } });
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'New sink name' } });
    expect(await screen.findByText('SINK-2000-RH')).toBeInTheDocument();
    expect(code).toHaveValue('MY-CODE');
    expect(saves()).toHaveLength(0);
  });

  it('shows the stored code while offering the recommendation separately', async () => {
    await mountProducts();
    expect(await screen.findByText('SINK-2000-RH')).toBeInTheDocument();
    expect(screen.getByLabelText('Product Code (SKU)')).toHaveValue('MEASURE-83');
    fireEvent.click(screen.getByRole('button', { name: 'Use code' }));
    expect((await saveProduct()).product_code).toBe('SINK-2000-RH');
  });

  it.each<Mode>(['legacy', 'combination'])('saves the %s item identity and physical count separately from availability', async mode => {
    const fixture = product(mode);
    Object.assign(fixture, { inventory_version: 5 });
    Object.assign(fixture.variants[0], {
      sku: 'MM-ORIGINAL', item_id: 'item-one', safety_stock: 1, held_stock: 2, allocated_stock: 1, available_stock: 3,
    });
    await mountProducts([fixture]);
    const summary = screen.getByText('Stock details');
    expect(summary.closest('details')).not.toHaveAttribute('open');
    fireEvent.click(summary);
    expect(screen.getByText('Available 3')).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText(/^Safety stock for/), { target: { value: '2' } });
    expect(screen.getByText('Available 2')).toBeInTheDocument();
    expect(screen.queryByLabelText(/^SKU for/)).toBeNull();
    const saved = await saveProduct();
    expect(saved.inventory_version).toBe(5);
    expect(saved.variants[0]).not.toHaveProperty('sku');
    expect(saved.variants[0]).toMatchObject({ item_id: 'item-one', stock: 7, safety_stock: '2' });
    const search = screen.getByPlaceholderText('Search products or SKUs...');
    fireEvent.change(search, { target: { value: 'no-such-sku' } });
    expect(screen.queryByRole('button', { name: 'Edit ' + fixture.name })).toBeNull();
    fireEvent.change(search, { target: { value: 'measure-83' } });
    expect(screen.getByRole('button', { name: 'Edit ' + fixture.name })).toBeInTheDocument();
  });

  it('copies counts and shipping, then requires a unique label for a cloned size without reusing its identity', async () => {
    const fixture = product();
    Object.assign(fixture.variants[0], { sku: 'MM-SIZE', item_id: 'item-one', safety_stock: 1, held_stock: 2 });
    await mountProducts([fixture]);
    fireEvent.click(screen.getByText('Stock details'));
    fireEvent.click(screen.getByRole('button', { name: 'Clone' }));
    expect(screen.queryByLabelText(/^SKU for/)).toBeNull();
    expect(screen.getByText('Reserved 0')).toBeInTheDocument();
    expect(screen.getByText('Available 6')).toBeInTheDocument();
    const label = screen.getByLabelText('Size label for Row 2');
    expect(label).toHaveValue(sizeValue);
    fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
    expect(saves()).toHaveLength(0);
    fireEvent.change(label, { target: { value: 'Large' } });
    const saved = await saveProduct();
    expect(saved.variants[0]).toMatchObject({ item_id: 'item-one', value: sizeValue, stock: 7 });
    const clone = saved.variants[1];
    expect(clone).toMatchObject({
      option: 'Size', value: 'Large', stock: 7, safety_stock: 1,
      shipping_weight_kg: 2.75, shipping_length_cm: 100, ships_separately: true,
    });
    for (const key of ['sku', 'item_id', 'client_key', 'held_stock', 'allocated_stock']) expect(clone).not.toHaveProperty(key);
    expect(clone.custom_fields).not.toHaveProperty('part_number');
  });

  it('keeps longer combination lists compact and edits the selected item only', async () => {
    const fixture = product('combination');
    fixture.variants = [1, 2, 3, 4].map(n => ({
      ...fixture.variants[0], attributes: { Finish: 'Finish ' + n }, item_id: 'item-' + n, sku: 'MM-' + n,
    }));
    await mountProducts([fixture]);
    fireEvent.click(screen.getByText('Stock details'));
    fireEvent.change(screen.getByLabelText('Inventory item'), { target: { value: 'item-3' } });
    expect(screen.queryByLabelText(/^SKU for/)).toBeNull();
    fireEvent.change(screen.getByLabelText('Safety stock for Finish 3'), { target: { value: '4' } });
    expect(screen.getByText('Available 3')).toBeInTheDocument();
    const saved: { variants: Array<{ item_id: string; safety_stock?: number | string }> } = await saveProduct();
    expect(saved.variants.map(row => row.item_id)).toEqual(['item-1', 'item-2', 'item-3', 'item-4']);
    expect(saved.variants.map(row => Number(row.safety_stock || 0))).toEqual([0, 0, 4, 0]);
  });
});

describe('product measurement units', () => {
  it.each<Mode>(['legacy', 'combination'])('saves and reopens sub-millimetre %s dimensions without changing prices or stock', async mode => {
    const fixture = product(mode);
    await mountProducts([fixture]);
    changeUnit('mm');
    for (const axis of ['Length', 'Width', 'Height'] as const) {
      fireEvent.change(existingDimension(axis, 'mm'), { target: { value: '0.1' } });
      expect(existingDimension(axis, 'mm')).toBeValid();
    }
    for (const [unit, value] of [['cm', 0.01], ['m', 0.0001], ['mm', 0.1]] as const) {
      changeUnit(unit);
      for (const axis of ['Length', 'Width', 'Height'] as const) expect(existingDimension(axis, unit)).toHaveValue(value);
    }
    const saved = await saveProduct();
    expect(saved.variants[0]).toMatchObject({ shipping_length_cm: 0.01, shipping_width_cm: 0.01, shipping_height_cm: 0.01, stock: 7, custom_fields: { part_number: 'KEEP-100' } });
    expect(Number(String(saved.variants[0].price).replace('£', ''))).toBe(12.5);
    expect(saved).toMatchObject({ stock_quantity: 7, old_price: '£20.00', freight_delivery_price: 35 });
    if (mode === 'legacy') expect(saved.variants[0].value).toBe('Size : H 0.1 x W 0.1 x D 0.1mm (0.0039" x 0.0039" x 0.0039")');
    await editProduct(fixture.name);
    expect(unitSelect()).toHaveValue('mm');
    for (const axis of ['Length', 'Width', 'Height'] as const) expect(existingDimension(axis, 'mm')).toHaveValue(0.1);
  });

  it.each<Mode>(['legacy', 'combination'])('defaults old %s products to cm and changes only unit metadata when switching existing rows', async mode => {
    const fixture = product(mode);
    await mountProducts([fixture]);
    expect(unitSelect()).toHaveValue('cm');
    expect(within(unitSelect()).getAllByRole('option').map(option => (option as HTMLOptionElement).value)).toEqual(expect.arrayContaining(['mm', 'cm', 'm']));
    const baseline = await saveProduct();
    await editProduct(fixture.name);

    for (const [unit, length, width, height] of [
      ['m', 1, 0.5, 0.2], ['mm', 1000, 500, 200], ['cm', 100, 50, 20], ['m', 1, 0.5, 0.2],
    ] as const) {
      changeUnit(unit);
      expect(existingDimension('Length', unit)).toHaveValue(length);
      expect(existingDimension('Width', unit)).toHaveValue(width);
      expect(existingDimension('Height', unit)).toHaveValue(height);
    }

    const saved = await saveProduct();
    expect(saved).toEqual({
      ...baseline,
      variant_table_columns: { ...baseline.variant_table_columns, dimension_unit: 'm' },
    });
    expect(saved.variants).toEqual(baseline.variants);
    expect(saved.variant_table_columns.size.find((column: { key: string }) => column.key === 'shipping_length_cm').label).toBe('Overall length (cm)');
  });

  it.each<Mode>(['legacy', 'combination'])('adds a new %s row with price, stock and parcel details together, saving canonical centimetres', async mode => {
    const fixture = product(mode);
    await mountProducts([fixture]);
    changeUnit('m');
    for (const [axis, value] of [['Length', '1.25'], ['Width', '0.5'], ['Height', '0.2']] as const) {
      fireEvent.change(draftDimension(axis, 'm'), { target: { value } });
    }
    const table = within(screen.getByRole('table', { name: 'Prices, stock and shipping by size' }));
    const shipping = within(table.getByRole('group', { name: 'Shipping for new size' }));
    const price = table.getByLabelText('Website price in pounds for new size');
    const count = table.getByLabelText('Physical stock for new size');
    const weight = shipping.getByRole('spinbutton', { name: 'Weight (kg)' });
    const parcel = shipping.getByRole('checkbox', { name: 'Own parcel for new size' });
    const draftRow = within(price.closest('tr')!);
    for (const input of [price, count, weight, parcel]) expect(input).toBeVisible();
    if (mode === 'combination') fireEvent.change(draftRow.getByPlaceholderText('Finish'), { target: { value: 'Polished' } });
    fireEvent.change(price, { target: { value: '31.50' } });
    fireEvent.change(count, { target: { value: '3' } });
    fireEvent.change(weight, { target: { value: '4.75' } });
    fireEvent.click(parcel);

    changeUnit('mm');
    expect(draftDimension('Length', 'mm')).toHaveValue(1250);
    expect(draftDimension('Width', 'mm')).toHaveValue(500);
    expect(draftDimension('Height', 'mm')).toHaveValue(200);
    changeUnit('cm');
    expect(draftDimension('Length', 'cm')).toHaveValue(125);
    expect(price).toHaveValue('31.50');
    expect(count).toHaveValue(3);
    expect(weight).toHaveValue(4.75);
    expect(parcel).toBeChecked();
    fireEvent.click(draftRow.getByRole('button', { name: 'Add' }));
    changeUnit('m');
    expect(dimensionInputs('Length', 'm')[1]).toHaveValue(1.25);
    expect(draftDimension('Length', 'm')).toHaveValue(null);

    const saved = await saveProduct();
    expect(saved.variant_table_columns.dimension_unit).toBe('m');
    expect(saved.variants).toHaveLength(2);
    expect(saved.variants[0]).toMatchObject({ shipping_length_cm: 100, shipping_width_cm: 50, shipping_height_cm: 20, stock: 7, custom_fields: { part_number: 'KEEP-100' } });
    if (mode === 'legacy') expect(saved.variants[0].value).toBe(sizeValue);
    expect(saved.variants[1]).toMatchObject({
      shipping_length_cm: 125, shipping_width_cm: 50, shipping_height_cm: 20,
      stock: 3, shipping_weight_kg: 4.75, ships_separately: true,
    });
    expect(Number(String(saved.variants[1].price).replace('£', ''))).toBe(31.5);
    if (mode === 'combination') expect(saved.variants[1].attributes).toEqual({ Finish: 'Polished' });
    else expect(saved.variants[1].value).toBe('Size : H 500 x W 1250 x D 200mm (19.69" x 49.21" x 7.87")');
  });

  it('persists the saved unit on reopen and keeps it isolated from other products and cancelled drafts', async () => {
    const first = product('legacy', 83);
    const second = product('legacy', 84);
    await mountProducts([first, second]);
    changeUnit('mm');
    await saveProduct();
    await editProduct(first.name);
    expect(unitSelect()).toHaveValue('mm');
    expect(existingDimension('Length', 'mm')).toHaveValue(1000);
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));

    await editProduct(second.name);
    expect(unitSelect()).toHaveValue('cm');
    expect(existingDimension('Length', 'cm')).toHaveValue(100);
    changeUnit('m');
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await editProduct(second.name);
    expect(unitSelect()).toHaveValue('cm');
    expect(saves()).toHaveLength(1);
  });

  it.each<Mode>(['legacy', 'combination'])('keeps empty %s dimension overrides null through unit switches and editing', async mode => {
    const fixture = product(mode);
    Object.assign(fixture.variants[0], { shipping_weight_kg: null, shipping_length_cm: null, shipping_width_cm: null, shipping_height_cm: null });
    await mountProducts([fixture]);
    const weight = screen.getAllByRole('spinbutton', { name: 'Weight (kg)' })[0];
    expect(weight).toHaveValue(null);
    expect(weight).toHaveAttribute('placeholder', '2.75');
    changeUnit('m');
    expect(existingDimension('Length', 'm')).toHaveValue(null);
    expect(existingDimension('Length', 'm')).toHaveAttribute('placeholder', '1');
    expect(draftDimension('Length', 'm')).toHaveValue(null);
    expect(draftDimension('Length', 'm')).toHaveAttribute('placeholder', '1');
    fireEvent.change(existingDimension('Length', 'm'), { target: { value: '1' } });
    fireEvent.change(existingDimension('Length', 'm'), { target: { value: '' } });
    changeUnit('mm');
    for (const axis of ['Length', 'Width', 'Height'] as const) expect(existingDimension(axis, 'mm')).toHaveValue(null);
    expect(existingDimension('Length', 'mm')).toHaveAttribute('placeholder', '1000');
    expect(existingDimension('Width', 'mm')).toHaveAttribute('placeholder', '500');
    expect(existingDimension('Height', 'mm')).toHaveAttribute('placeholder', '200');
    const saved = await saveProduct();
    expect(saved.variants[0]).toMatchObject({ shipping_weight_kg: null, shipping_length_cm: null, shipping_width_cm: null, shipping_height_cm: null, stock: 7 });
    expect(saved).toMatchObject({ shipping_weight_kg: 2.75, shipping_length_cm: 100, shipping_class: 'freight', ships_separately: true });
  });
});
