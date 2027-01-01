import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { apiFetch } from '@/lib/api';
import AdminProducts from './AdminProducts';

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn() }));
vi.mock('@/components/admin/ImageUpload', () => ({ default: () => null }));
vi.mock('@/components/admin/RichTextEditor', () => ({ default: () => null }));

const fetchMock = vi.mocked(apiFetch);
const writes = () => fetchMock.mock.calls.filter(([, options]) => options?.method && options.method !== 'GET');
const channels = () => within(screen.getByRole('region', { name: 'Sales channels' }));
const amazon = () => channels().getByRole('checkbox', { name: 'Amazon UK for all sizes' });
const change = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

beforeEach(async () => {
  fetchMock.mockReset().mockImplementation(async (url, options) => {
    if (url === '/v1/settings' || url === '/admin/product-category-list') return [];
    if (url.startsWith('/admin/product-code-recommendation?')) return { code: 'FILTER' };
    if (url === '/admin/products' && options?.method === 'POST') {
      const product = JSON.parse(options.body as string);
      const issues = ['Count stock and enable Track Stock.'];
      return {
        ...product, id: 201, inventory_version: 1,
        variants: product.variants.map((row: object) => ({ ...row, item_id: 'saved-item' })),
        channel_items: product.price_on_request ? [] : [{
          item_id: 'saved-item', sku: 'FILTER', size: 'Standard', website_price_pence: 1500,
          drafts: product.initial_channels ?? [], issues,
          readiness: { 'amazon-uk': issues, 'google-ads': issues },
        }],
      };
    }
    return { data: [] };
  });
  render(<AdminProducts />);
  fireEvent.click(await screen.findByRole('button', { name: 'Add Product' }));
});

afterEach(cleanup);

async function saveNewProduct() {
  change('Name', 'Filter');
  change('Product Code (SKU)', 'FILTER');
  fireEvent.click(screen.getByRole('button', { name: 'Save Product' }));
  await waitFor(() => expect(writes()).toHaveLength(1));
  const [url, request] = writes()[0];
  expect(url).toBe('/admin/products');
  expect(request?.method).toBe('POST');
  return JSON.parse(request!.body as string);
}

it('selects channels before adding a size and creates the product and drafts in one request', async () => {
  const choices = channels().getAllByRole('checkbox');
  expect(choices).toHaveLength(4);
  for (const choice of choices) {
    expect(choice).toBeEnabled();
    expect(choice).not.toBeChecked();
  }
  fireEvent.click(amazon());
  change('Amazon UK price in pounds', '19.95');
  fireEvent.click(channels().getByRole('checkbox', { name: /Google Ads/ }));
  expect(channels().getByRole('checkbox', { name: /Google Shopping/ })).not.toBeChecked();
  fireEvent.click(screen.getByRole('button', { name: 'Add size' }));
  change('Length (cm)', '30');
  change('Width (cm)', '20');
  change('Height (cm)', '10');
  change('Website price in pounds for new size', '15.00');
  fireEvent.click(screen.getByRole('button', { name: 'Save size' }));
  expect(amazon()).toBeChecked();
  expect(writes()).toHaveLength(0);

  const body = await saveNewProduct();
  expect(body.initial_channels).toEqual([
    { channel: 'amazon-uk', price_override_pence: 1995 },
    { channel: 'google-ads' },
  ]);
  expect(body.variants).toHaveLength(1);
  expect(body.variants[0]).toMatchObject({ option: 'Size', value: expect.stringContaining('300'), shipping_length_cm: 30 });
  expect(body.variants[0]).not.toHaveProperty('item_id');
  expect(body).not.toHaveProperty('item_id');
  expect(body).not.toHaveProperty('channel_changes');
  expect(body).not.toHaveProperty('preparation_changes');
});

it('drops unsaved selections when the new product becomes an enquiry', async () => {
  fireEvent.click(amazon());
  const enquiry = screen.getByRole('checkbox', { name: 'Contact us for price' });
  fireEvent.click(enquiry);
  expect(amazon()).toBeDisabled();
  fireEvent.click(enquiry);
  expect(amazon()).toBeEnabled();
  expect(amazon()).not.toBeChecked();
  fireEvent.click(enquiry);
  const body = await saveNewProduct();
  expect(body.price_on_request).toBe(true);
  expect(body).not.toHaveProperty('initial_channels');
});

it('starts a fresh product with empty channel selections and prices after cancelling', () => {
  fireEvent.click(amazon());
  change('Amazon UK price in pounds', '19.95');
  fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
  fireEvent.click(screen.getByRole('button', { name: 'Add Product' }));
  expect(amazon()).not.toBeChecked();
  fireEvent.click(amazon());
  expect(screen.getByLabelText('Amazon UK price in pounds')).toHaveValue('');
  expect(writes()).toHaveLength(0);
});
