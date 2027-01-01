import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { apiFetch } from '@/lib/api';
import { toast } from 'sonner';
import AdminProducts from './AdminProducts';

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('@/components/admin/ImageUpload', () => ({ default: () => null }));
vi.mock('@/components/admin/RichTextEditor', () => ({ default: () => null }));

const fetchMock = vi.mocked(apiFetch);
const writes = () => fetchMock.mock.calls.filter(([, request]) => request?.method && request.method !== 'GET');
const button = (name: string) => screen.getByRole('button', { name });
const active = () => screen.getByRole('checkbox', { name: 'Active' });
const amazon = () => screen.getByRole('checkbox', { name: 'Amazon UK for all sizes' });
const notice = () => within(screen.getByRole('region', { name: 'Sales channels' })).getByRole('status');
const change = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

const item_id = '119aeebe-f77f-424d-82cf-ef155743ee7a';
const token = '2eb62da6-62d9-4c4f-a900-11831c53eee0';
const product = {
  id: 83, product_code: 'FILTER', name: 'Filter', price: '£15.00', active: true,
  item_id, inventory_version: 4, variants: [], track_stock: true, stock_quantity: 10,
  channel_items: [{
    item_id, sku: 'FILTER', size: '', website_price_pence: 1500, issues: [], drafts: [],
    preparation: { amazon_allocated: 0, ebay_allocated: 0, amazon_match: 'unreviewed' },
    readiness: { 'amazon-uk': ['Choose a marketplace category.'] },
  }],
};

afterEach(cleanup);

async function open(existing?: object) {
  vi.clearAllMocks();
  fetchMock.mockReset().mockImplementation(async (url, request) => {
    if (url === '/v1/settings' || url === '/admin/product-category-list') return [];
    if (url === '/admin/sales-channels/ebay-uk/categories') return { stale: false, categories: [] };
    if (url.startsWith('/admin/product-code-recommendation?')) return { code: 'FILTER' };
    if (url === '/admin/products?per_page=500') return { data: existing ? [existing] : [], publication_enabled: true };
    if (request?.method === 'POST' || request?.method === 'PUT') {
      const fields = JSON.parse(request.body as string);
      if (fields.publication_action === 'draft') return {
        ...product, active: Boolean(existing), edit_draft: { token, inventory_version: 4, fields: existing ? fields : {} },
      };
      return {
        ...product, active: fields.active, publication: {
          website: fields.active, other: [],
          amazon: fields.active ? [{ sku: 'FILTER', status: 'blocked', issues: ['Choose a marketplace category.'] }] : [],
        },
      };
    }
    throw new Error('Unexpected request ' + url);
  });
  render(<QueryClientProvider client={new QueryClient()}><AdminProducts /></QueryClientProvider>);
  fireEvent.click(await screen.findByRole('button', { name: existing ? 'Edit Filter' : 'Add Product' }));
  if (!existing) {
    change('Name', 'Filter');
    change('Product Code (SKU)', 'FILTER');
    fireEvent.click(screen.getByRole('button', { name: 'Add size' }));
    change('Length (cm)', '30');
    change('Width (cm)', '20');
    change('Height (cm)', '10');
    change('Website price in pounds for new size', '15.00');
    fireEvent.click(screen.getByRole('button', { name: 'Save size' }));
  }
}

async function submit(name: string, method: 'POST' | 'PUT') {
  expect(writes()).toHaveLength(0);
  const clicked = button(name);
  // jsdom 20 dispatches a plain Event on a real button click. Supply the browser's missing SubmitEvent property.
  clicked.closest('form')!.addEventListener('submit', event => {
    if (!('submitter' in event)) Object.defineProperty(event, 'submitter', { value: clicked });
  }, { capture: true, once: true });
  fireEvent.click(clicked);
  await waitFor(() => expect(writes()).toHaveLength(1));
  const [url, request] = writes()[0];
  expect(url).toBe(method === 'PUT' ? '/admin/products/83' : '/admin/products');
  expect(request?.method).toBe(method);
  return JSON.parse(request!.body as string);
}

it.each([['Save draft', 'draft'], ['Publish', 'publish']])('sends only the explicit %s action with new channel selections', async (label, action) => {
  await open();
  expect(button('Save draft')).toBeEnabled();
  expect(button('Publish')).toBeEnabled();
  fireEvent.click(amazon());
  change('Amazon UK price in pounds', '19.95');
  expect(notice()).toHaveTextContent('QA website');
  const body = await submit(label, 'POST');
  expect(body).toMatchObject({
    publication_action: action, active: true,
    initial_channels: [{ channel: 'amazon-uk', price_override_pence: 1995 }],
  });
  expect(body).not.toHaveProperty('draft_token');
  if (action === 'publish') {
    expect(toast.success).toHaveBeenCalledWith('Published on the QA website', expect.objectContaining({
      description: expect.stringMatching(/Amazon UK skipped FILTER.*Amazon category/),
    }));
  } else {
    expect(toast.success).toHaveBeenCalledWith('Draft saved', expect.anything());
  }
});

it('allows an inactive product to be drafted without letting Publish submit it', async () => {
  await open();
  fireEvent.click(active());
  expect(button('Publish')).toBeDisabled();
  fireEvent.click(button('Publish'));
  expect(await submit('Save draft', 'POST')).toMatchObject({ publication_action: 'draft', active: false });
});

it('defaults to a draft when the form is submitted without a button', async () => {
  await open(product);
  fireEvent.submit(button('Publish').closest('form')!);
  await waitFor(() => expect(writes()).toHaveLength(1));
  expect(JSON.parse(writes()[0][1]!.body as string).publication_action).toBe('draft');
});

it('requires an explicit deactivation action to take an active product off the website', async () => {
  await open(product);
  fireEvent.click(active());
  expect(button('Save draft')).toBeEnabled();
  expect(screen.queryByRole('button', { name: 'Publish' })).toBeNull();
  expect(await submit('Make inactive', 'PUT')).toMatchObject({
    publication_action: 'deactivate', active: false, inventory_version: 4,
  });
});

it('keeps changes to an active product as a draft even with Amazon selected', async () => {
  await open(product);
  change('Name', 'Revised filter');
  fireEvent.click(amazon());
  const body = await submit('Save draft', 'PUT');
  expect(body).toMatchObject({
    name: 'Revised filter', publication_action: 'draft', active: true, inventory_version: 4,
    channel_changes: [{ item_id, channel: 'amazon-uk', selected: true }],
  });
  expect(body).not.toHaveProperty('initial_channels');
});

it('requires activation before publishing a previously saved inactive draft', async () => {
  await open({ ...product, active: false, edit_draft: { token, inventory_version: 4, fields: [] } });
  expect(button('Publish')).toBeDisabled();
  fireEvent.click(active());
  expect(await submit('Publish', 'PUT')).toMatchObject({
    publication_action: 'publish', active: true, draft_token: token, inventory_version: 4,
  });
});

it('blocks stale edits even when the draft fields include their old inventory version', async () => {
  await open({ ...product, edit_draft: {
    token, inventory_version: 3, fields: { name: 'Old filter', inventory_version: 3 },
  } });
  expect(screen.getByText(/Stock or product details changed/)).toBeVisible();
  expect(button('Discard draft')).toBeEnabled();
  expect(button('Save draft')).toBeDisabled();
  expect(button('Publish')).toBeDisabled();
  fireEvent.submit(button('Publish').closest('form')!);
  expect(writes()).toHaveLength(0);
});

it('restores unpublished edits and submits their token, price and preparation only on Publish', async () => {
  const fields = {
    name: 'Updated filter',
    channel_changes: [{ item_id, channel: 'amazon-uk', selected: true, price_override_pence: 1775 }],
    preparation_changes: [{ item_id, amazon_allocated: 2 }],
  };
  await open({ ...product, edit_draft: { token, inventory_version: 4, fields } });
  expect(screen.getByLabelText('Name')).toHaveValue('Updated filter');
  expect(amazon()).toBeChecked();
  expect(screen.getByLabelText('Amazon UK price in pounds for FILTER')).toHaveValue('17.75');
  expect(notice()).toHaveTextContent('Category missing');
  const body = await submit('Publish', 'PUT');
  expect(body).toMatchObject({ ...fields, publication_action: 'publish', active: true, draft_token: token, inventory_version: 4 });
  expect(body).not.toHaveProperty('edit_draft');
});

it('reopens a private clone with independent prices and stock limits through publication', async () => {
  const source = { item_id, sku: 'FILTER', option: 'Size', value: '100', price: '£651.00', stock: 1 };
  const existing = {
    ...product, item_id: undefined, variants: [source],
    channel_items: [{
      ...product.channel_items[0], stock_limits: { amazon: null, ebay: 1 }, approved: ['amazon'],
      drafts: [{ channel: 'amazon-uk', price_override_pence: null }, { channel: 'ebay-uk', price_override_pence: 68000 }],
      preparation: { brand: 'Example', amazon_category: '1234', gtin: '4006381333931', mpn: 'OLD',
        amazon_match: 'link', amazon_listing_id: 'existing', amazon_allocated: 1, ebay_allocated: 1 },
    }],
  };
  await open(existing);
  fireEvent.click(button('Clone'));
  const size = () => within(screen.getByRole('group', { name: 'Shipping for Row 2' }));
  for (const dimension of ['Length (cm)', 'Width (cm)', 'Height (cm)'])
    fireEvent.change(size().getByLabelText(dimension), { target: { value: '15' } });
  change('Website price in pounds for Row 2', '700');
  const fields = await submit('Save draft', 'PUT');
  expect(fields.channel_changes).toEqual(expect.arrayContaining([
    { variant_index: 1, channel: 'amazon-uk', price_override_pence: null, selected: true },
    { variant_index: 1, channel: 'ebay-uk', price_override_pence: 68000, selected: true },
  ]));
  expect(fields.preparation_changes).toEqual([
    { variant_index: 1, brand: 'Example', amazon_category: '1234', amazon_allocated: null, ebay_allocated: 0 },
  ]);
  expect(fields.variants[1]).not.toHaveProperty('item_id');
  expect(JSON.stringify(fields)).not.toContain('new:');
  cleanup();

  await open({ ...existing, edit_draft: { token, inventory_version: 4, fields } });
  expect(size().getByLabelText('Length (cm)')).toHaveValue(15);
  const picker = screen.getByLabelText('Product or size') as HTMLSelectElement;
  change('Product or size', picker.options[1].value);
  fireEvent.click(screen.getByText('Marketplace prices and stock'));
  expect(screen.getByLabelText('Offer Row 2 on Amazon UK')).toHaveAttribute('aria-pressed', 'true');
  expect(screen.getByLabelText('Offer Row 2 on Amazon UK')).toBeEnabled();
  expect(screen.getByLabelText('Amazon UK price in pounds for Row 2')).toHaveValue('700.00');
  expect(screen.getByLabelText('eBay UK price in pounds for Row 2')).toHaveValue('680.00');
  change('Physical stock for Row 2', '4');
  expect(screen.getByLabelText('Amazon UK stock for Row 2')).toHaveValue(4);
  expect(screen.getByLabelText('eBay UK stock for Row 2')).toHaveValue(0);
  change('Product or size', item_id);
  expect(screen.getByLabelText('Amazon UK stock for FILTER')).toHaveValue(1);
  const final = await submit('Publish', 'PUT');
  expect(final).toMatchObject({
    publication_action: 'publish', draft_token: token,
    channel_changes: fields.channel_changes, preparation_changes: fields.preparation_changes,
  });
  expect(final.variants[1]).toMatchObject({ value: expect.stringContaining('150'), shipping_length_cm: 15, stock: 4 });
  expect(JSON.stringify(final)).not.toContain('new:');
});
