import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { apiFetch } from '@/lib/api';
import { toast } from 'sonner';
import AdminProducts from './AdminProducts';

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('@/components/admin/ImageUpload', () => ({ default: () => null }));
vi.mock('@/components/admin/RichTextEditor', () => ({ default: () => null }));

const fetchMock = vi.mocked(apiFetch);
const tiers = [
    { min_quantity: 1, max_quantity: 49, price: 10 },
    { min_quantity: 50, max_quantity: 50, price: 8 },
    { min_quantity: 51, max_quantity: 99, price: 7 },
    { min_quantity: 100, max_quantity: null, price: 6 },
];
const fixture = {
    id: 59, product_code: 'TEST-59', name: 'Quantity price product', price: '£10.00', active: true,
    variant_mode: 'legacy', quantity_price_tiers: tiers,
    variants: [{ option: 'Size', value: 'Standard', price: '10.00' }],
};
const saves = () => fetchMock.mock.calls.filter(([, options]) => options?.method === 'PUT');
const savedProduct = () => JSON.parse(saves().at(-1)![1]!.body as string);
const change = (row: number, field: string, value: string) => fireEvent.change(screen.getByRole('textbox', { name: `Quantity price ${row} ${field}` }), { target: { value } });

beforeEach(() => { vi.clearAllMocks(); fetchMock.mockReset(); });
afterEach(cleanup);

async function edit(overrides = {}, failFirstSave = false) {
    let attempts = 0;
    fetchMock.mockImplementation(async (url, options) => {
      if (url === '/v1/settings') return [];
        if (url === '/admin/product-category-list') return [];
        if (options?.method === 'PUT') {
            if (failFirstSave && attempts++ === 0) throw new Error('Quantity prices could not be saved');
            return fixture;
        }
        return { data: [{ ...fixture, ...overrides }] };
    });
    render(<AdminProducts />);
    fireEvent.click(await screen.findByRole('button', { name: `Edit ${fixture.name}` }));
}

it('loads, previews and saves inclusive ranges, exact quantities and an open-ended range', async () => {
    await edit();
    for (const label of ['1–49 pieces: £10.00 each', '50 pieces: £8.00 each', '51–99 pieces: £7.00 each', '100+ pieces: £6.00 each']) {
        expect(screen.getByText(label)).toBeInTheDocument();
    }
    expect(screen.getByRole('textbox', { name: 'Quantity price 4 maximum pieces' })).toHaveValue('');
    fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
    await waitFor(() => expect(saves()).toHaveLength(1));
    expect(savedProduct().quantity_price_tiers).toEqual(tiers);
});

it('adds ranges to an existing product and preserves edits after an API failure', async () => {
    await edit({ quantity_price_tiers: null }, true);
    fireEvent.click(screen.getByRole('button', { name: 'Add quantity price' }));
    change(1, 'maximum pieces', '49');
    change(1, 'price per piece', '10.00');
    fireEvent.click(screen.getByRole('button', { name: 'Add quantity price' }));
    expect(screen.getByRole('textbox', { name: 'Quantity price 2 minimum pieces' })).toHaveValue('50');
    change(2, 'price per piece', '8.50');
    fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Quantity prices could not be saved'));
    expect(screen.getByText('50+ pieces: £8.50 each')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
    await waitFor(() => expect(saves()).toHaveLength(2));
    expect(savedProduct().quantity_price_tiers).toEqual([
        { min_quantity: 1, max_quantity: 49, price: 10 },
        { min_quantity: 50, max_quantity: null, price: 8.5 },
    ]);
});

it.each([
    ['minimum pieces', '0', 'whole quantities from 1 to 999'],
    ['minimum pieces', '1.5', 'whole quantities from 1 to 999'],
    ['maximum pieces', '1000', 'whole quantities from 1 to 999'],
    ['maximum pieces', '49', 'equal to or greater than the minimum'],
    ['price per piece', '', 'enter a price'],
    ['price per piece', '-1', 'enter a price'],
    ['price per piece', '1.111', 'two decimal places'],
])('blocks an invalid %s (%s) without losing the draft', async (field, value, message) => {
    await edit();
    change(2, field, value);
    fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
    expect(screen.getByRole('alert')).toHaveTextContent(message);
    expect(saves()).toHaveLength(0);
    expect(screen.getByRole('textbox', { name: `Quantity price 2 ${field}` })).toHaveValue(value);
});

it('rejects inclusive overlap and allows correction, removal and gaps', async () => {
    await edit();
    change(1, 'maximum pieces', '50');
    fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
    expect(screen.getByRole('alert')).toHaveTextContent('overlap');
    expect(saves()).toHaveLength(0);
    change(1, 'maximum pieces', '49');
    fireEvent.click(screen.getByRole('button', { name: 'Remove quantity price 3' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
    await waitFor(() => expect(saves()).toHaveLength(1));
    expect(savedProduct().quantity_price_tiers).toEqual([tiers[0], tiers[1], tiers[3]]);
});

it('clears all ranges and saves an empty list to restore regular pricing', async () => {
    await edit();
    for (let index = 0; index < tiers.length; index++) fireEvent.click(screen.getByRole('button', { name: 'Remove quantity price 1' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
    await waitFor(() => expect(saves()).toHaveLength(1));
    expect(savedProduct().quantity_price_tiers).toEqual([]);
});

it('preserves saved prices for quote-only products and explains their inactive state', async () => {
    await edit({ price_on_request: true });
    expect(screen.getByText(/Quantity prices are saved but inactive/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
    await waitFor(() => expect(saves()).toHaveLength(1));
    expect(savedProduct()).toMatchObject({ price_on_request: true, quantity_price_tiers: tiers });
});

it('discards unsaved ranges and errors when the editor is cancelled', async () => {
    await edit();
    change(1, 'minimum pieces', '0');
    fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
    expect(screen.getByRole('alert')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    fireEvent.click(screen.getByRole('button', { name: `Edit ${fixture.name}` }));
    expect(screen.getByRole('textbox', { name: 'Quantity price 1 minimum pieces' })).toHaveValue('1');
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(saves()).toHaveLength(0);
});
