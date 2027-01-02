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
const button = (name: string) => screen.getByText(name, { selector: 'button' });
const active = () => screen.getByLabelText('Active', { selector: 'input' });
const amazon = () => screen.getByLabelText('Amazon UK for all sizes');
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

async function open(existing?: object, beforeFirstSize?: () => void) {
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
    beforeFirstSize?.();
    addSize('30');
  }
}

function addSize(length: string) {
  fireEvent.click(button('Add size'));
  const size = within(screen.getByLabelText('Shipping for new size'));
  for (const [label, value] of [
    ['Length (cm)', length], ['Width (cm)', '20'], ['Height (cm)', '10'], ['Website price in pounds for new size', '15.00'],
  ]) fireEvent.change(size.getByLabelText(label), { target: { value } });
  fireEvent.click(button('Save size'));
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
  fireEvent.click(screen.getByText('Marketplace prices and stock'));
  change('Amazon UK price in pounds for Row 1', '19.95');
  fireEvent.click(screen.getByText('Marketplace details and listing matches'));
  change('Brand', 'Filter Co');
  expect(notice()).toHaveTextContent('QA website');
  const body = await submit(label, 'POST');
  expect(body).toMatchObject({
    publication_action: action, active: true,
    channel_changes: [{ variant_index: 0, channel: 'amazon-uk', selected: true, price_override_pence: 1995 }],
    preparation_changes: [{ variant_index: 0, brand: 'Filter Co' }],
  });
  expect(body).not.toHaveProperty('initial_channels');
  expect(JSON.stringify(body)).not.toContain('new:');
  expect(body).not.toHaveProperty('draft_token');
  if (action === 'publish') {
    expect(toast.success).toHaveBeenCalledWith('Published on the QA website', expect.objectContaining({
      description: expect.stringMatching(/Amazon UK skipped FILTER.*Amazon category/),
    }));
  } else {
    expect(toast.success).toHaveBeenCalledWith('Draft saved', expect.anything());
  }
});

it('preserves channel choices made before adding the first size in a new QA draft', async () => {
  await open(undefined, () => {
    fireEvent.click(amazon());
    change('Amazon UK price in pounds', '18.50');
    fireEvent.click(screen.getByLabelText('Google Shopping for all sizes'));
  });
  expect(amazon()).toBeChecked();
  expect(screen.getByLabelText('Google Shopping for all sizes')).toBeChecked();
  expect(screen.getByLabelText('Amazon UK price in pounds for Row 1')).toHaveValue('18.50');
  const body = await submit('Save draft', 'POST');
  expect(body.channel_changes).toHaveLength(2);
  expect(body.channel_changes).toEqual(expect.arrayContaining([
    { variant_index: 0, channel: 'amazon-uk', selected: true, price_override_pence: 1850 },
    { variant_index: 0, channel: 'google-shopping', selected: true },
  ]));
  expect(body).not.toHaveProperty('initial_channels');
});

it('applies eBay to every size and custom combination added after checking the channel', async () => {
  const ebay = () => screen.getByLabelText('eBay UK for all sizes');
  await open(undefined, () => fireEvent.click(ebay()));
  addSize('40');
  fireEvent.click(screen.getByText('Combinations', { selector: 'span' }));
  fireEvent.click(button('Add Combination'));
  change('Attribute name', 'Surface');
  change('Options', 'Matt, Gloss');
  fireEvent.click(button('Save attribute'));
  expect(ebay()).toBeChecked();
  expect(screen.queryByLabelText('Product or size')).toBeNull();
  fireEvent.click(screen.getByText('Marketplace prices and stock'));
  const prices = screen.getAllByLabelText(/^eBay UK price in pounds for Row /);
  expect(prices).toHaveLength(4);
  for (const price of prices) expect(price).toBeVisible();
  expect(screen.queryByLabelText(/^Offer .* on eBay UK$/)).toBeNull();
  const draft = await submit('Save draft', 'POST');
  expect(draft.variants).toHaveLength(4);
  expect(draft.variant_options).toEqual(['Size', 'Surface']);
  expect(draft.channel_changes).toHaveLength(4);
  expect(draft.channel_changes).toEqual(expect.arrayContaining([0, 1, 2, 3].map(variant_index => ({
    variant_index, channel: 'ebay-uk', selected: true, price_override_pence: null,
  }))));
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

it('allows channels on an unenrolled legacy size as soon as the admin corrects duplicates', async () => {
  const row = { option: 'Size', value: 'Small', price: '£15.00', stock: null };
  await open({
    ...product, item_id: undefined, inventory_version: 0, channel_items: [], variant_mode: 'legacy',
    inventory_review: 'Rows 1 and 2 have identical options.', track_stock: false,
    variants: [row, row],
  });
  expect(amazon()).toBeDisabled();
  fireEvent.click(button('Confirm one item and keep one row'));
  expect(amazon()).toBeEnabled();
  fireEvent.click(amazon());
  fireEvent.click(screen.getByText('Marketplace details and listing matches'));
  change('Brand', 'Custom Filters');
  const body = await submit('Save draft', 'PUT');
  expect(body.variants).toHaveLength(1);
  expect(body.channel_changes).toEqual([
    { variant_index: 0, channel: 'amazon-uk', selected: true, price_override_pence: null },
  ]);
  expect(body.preparation_changes).toEqual([{ variant_index: 0, brand: 'Custom Filters' }]);
  expect(body).not.toHaveProperty('inventory_review');
});

it('restores channel choices and marketplace fields by draft row before the first inventory IDs are assigned', async () => {
  const existing = {
    ...product, item_id: undefined, inventory_version: 0, channel_items: [], variant_mode: 'combination',
    inventory_review: 'Rows 1 and 2 have identical options.',
    variants: [{ attributes: {}, price: '£15.00' }, { attributes: {}, price: '£15.00' }],
  };
  const draft = {
    variant_options: ['Size', 'Surface'],
    variants: ['Matt', 'Gloss'].map(Surface => ({ attributes: { Size: 'Small', Surface }, price: '£15.00', stock: 6 })),
  };
  const secondDetails = async () => {
    const group = await screen.findByRole('group', { name: 'Marketplace details for Row 2' });
    const details = within(group);
    fireEvent.click(details.getByText(/Gloss/));
    await details.findByLabelText('Brand');
    return details;
  };
  await open({ ...existing, edit_draft: { token, inventory_version: 0, fields: draft } });
  expect(amazon()).toBeEnabled();
  fireEvent.click(amazon());
  fireEvent.click(screen.getByText('Marketplace prices and stock'));
  change('Amazon UK price in pounds for Row 2', '22.50');
  change('Amazon UK stock for Row 2', '3');
  fireEvent.click(screen.getByText('Marketplace details and listing matches'));
  const second = await secondDetails();
  for (const [label, value] of [['Brand', 'Custom Filters'], ['Manufacturer', 'Filter Works'], ['Amazon UK listing decision', 'new']])
    fireEvent.change(second.getByLabelText(label), { target: { value } });
  const body = await submit('Save draft', 'PUT');
  expect(body).toMatchObject({
    publication_action: 'draft', draft_token: token, inventory_version: 0,
    channel_changes: [
      { variant_index: 0, channel: 'amazon-uk', selected: true, price_override_pence: null },
      { variant_index: 1, channel: 'amazon-uk', selected: true, price_override_pence: 2250 },
    ],
    preparation_changes: [{
      variant_index: 1, brand: 'Custom Filters', manufacturer: 'Filter Works', amazon_match: 'new', amazon_allocated: 3,
    }],
  });
  expect(body).not.toHaveProperty('initial_channels');
  expect(body).not.toHaveProperty('inventory_review');
  expect(JSON.stringify(body)).not.toContain('new:');
  expect(toast.success).toHaveBeenCalledWith('Draft saved', expect.anything());
  cleanup();

  const fields = { ...body };
  delete fields.publication_action;
  delete fields.draft_token;
  const nextToken = '825a7824-137c-45ef-917a-fe045f94ae5c';
  await open({ ...existing, edit_draft: { token: nextToken, inventory_version: 0, fields } });
  expect(amazon()).toBeChecked();
  expect(screen.getByLabelText('Amazon UK price in pounds for Row 1')).toHaveValue('15.00');
  fireEvent.click(screen.getByText('Marketplace details and listing matches'));
  const first = await screen.findByRole('group', { name: 'Marketplace details for Row 1' });
  expect(await within(first).findByLabelText('Brand')).not.toHaveValue('Custom Filters');
  const reopened = await secondDetails();
  expect(screen.getByLabelText('Amazon UK price in pounds for Row 2')).toHaveValue('22.50');
  expect(screen.getByLabelText('Amazon UK stock for Row 2')).toHaveValue(3);
  expect(reopened.getByLabelText('Amazon UK listing decision')).toHaveValue('new');
  expect(reopened.getByLabelText('Brand')).toHaveValue('Custom Filters');
  expect(reopened.getByLabelText('Manufacturer')).toHaveValue('Filter Works');
  const published = await submit('Publish', 'PUT');
  expect(published).toMatchObject({
    publication_action: 'publish', draft_token: nextToken, inventory_version: 0,
    channel_changes: fields.channel_changes, preparation_changes: fields.preparation_changes,
  });
  expect(JSON.stringify(published)).not.toContain('new:');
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
  fireEvent.click(screen.getByLabelText('Clone', { selector: 'button' }));
  const size = () => within(screen.getByLabelText('Shipping for Row 2'));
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
  fireEvent.click(screen.getByText('Marketplace prices and stock'));
  expect(amazon()).toBeChecked();
  expect(amazon()).toBeEnabled();
  expect(screen.getByLabelText('eBay UK for all sizes')).toBeChecked();
  expect(screen.getByLabelText('Amazon UK price in pounds for Row 2')).toHaveValue('700.00');
  expect(screen.getByLabelText('eBay UK price in pounds for Row 2')).toHaveValue('680.00');
  change('Physical stock for Row 2', '4');
  expect(screen.getByLabelText('Amazon UK stock for Row 2')).toHaveValue(4);
  expect(screen.getByLabelText('eBay UK stock for Row 2')).toHaveValue(0);
  expect(screen.getByLabelText('Amazon UK stock for FILTER')).toHaveValue(1);
  const final = await submit('Publish', 'PUT');
  expect(final).toMatchObject({
    publication_action: 'publish', draft_token: token,
    channel_changes: fields.channel_changes, preparation_changes: fields.preparation_changes,
  });
  expect(final.variants[1]).toMatchObject({ value: expect.stringContaining('150'), shipping_length_cm: 15, stock: 4 });
  expect(JSON.stringify(final)).not.toContain('new:');
});
