import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import AdminSettings from './AdminSettings';
import { apiFetch } from '@/lib/api';
import type { SiteSetting } from '@/types/settings';
import { toast } from 'sonner';

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));
vi.mock('@/components/admin/ImageUpload', () => ({ default: () => <button type="button">Upload image</button> }));
vi.mock('@/components/admin/RichTextEditor', () => ({ default: () => <div>Rich text editor</div> }));

const rows: SiteSetting[] = [
  ['site_name', 'Midia M Metal', 'header'], ['site_logo', '', 'header'],
  ['company_email', 'old@example.com', 'general'], ['contact_email', 'info@midia-metal.com', 'footer'],
  ['contact_phone', '07545888522', 'footer'], ['contact_address', 'London factory address', 'footer'],
  ['contact_mobile', '', 'general'],
  ['contact_map_url', 'https://www.google.com/maps/embed?pb=custom', 'contact'],
  ['social_instagram', 'https://www.instagram.com/', 'footer'], ['footer_working_hours', 'Mon–Fri 9–6', 'footer'],
  ['social_facebook', '#', 'footer'],
  ['header_nav_home', 'Home', 'header'], ['footer_nav_home', 'Home', 'footer'],
  ['footer_text', '© {{site_name}}', 'footer'], ['footer_info_cookies', 'Cookie Policy', 'footer'],
  ['contact_page_title', 'Contact', 'contact'], ['services_hero_phone', 'old number', 'services'],
  ['vat_rate', '20', 'shipping-tax'], ['tax_rate', '15', 'shipping-tax'],
  ['vat_enabled', '1', 'shipping-tax'], ['tax_enabled', '1', 'shipping-tax'],
  ['shipping_rate', '6.50', 'shipping-tax'], ['freight_surcharge_highlands', '7.00', 'shipping-freight'],
].map(([key, value, group], id) => ({ id, key, value, group, type: key === 'site_logo' ? 'image' : key.startsWith('social_') ? 'url' : 'text' }));
rows.push(
  { key: 'business_legal_name', value: '', group: 'general', type: 'text' },
  { key: 'business_company_number', value: '', group: 'general', type: 'text' },
);

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(apiFetch).mockImplementation(async (path, options) => {
    if (options?.method === 'PUT') return { updated: Object.keys(JSON.parse(options.body as string).settings) } as never;
    return (path === '/admin/settings' ? rows.map(s => ({ ...s })) : []) as never;
  });
});
afterEach(cleanup);
const open = (name: string) => fireEvent.click(screen.getByRole('button', { name }));

it('opens only the hero slide editor for the content team', async () => {
  render(<AdminSettings slidesOnly />);
  expect(await screen.findByRole('button', { name: 'Add Hero Slide' })).toBeVisible();
  expect(screen.queryByRole('button', { name: 'Bank Transfer' })).toBeNull();
  expect(vi.mocked(apiFetch).mock.calls.map(([path]) => path)).toEqual(['/admin/hero-slides']);
});

describe('Bank Transfer settings', () => {
  const endpoint = '/admin/settings/bank-transfer';

  it('loads the private summary only when opened and keeps it out of the settings form', async () => {
    render(<AdminSettings />);
    await screen.findByRole('button', { name: 'Company & contact details' });
    expect(vi.mocked(apiFetch).mock.calls.some(([path]) => path === endpoint)).toBe(false);
    vi.mocked(apiFetch).mockResolvedValueOnce({
      configured: true, test_only: false, bank_name: 'Example Bank', account_name: 'Example Company', account_last_four: '0123',
    });
    open('Bank Transfer');
    expect(await screen.findByText('Example Bank')).toBeVisible();
    expect(screen.getByText('Example Company')).toBeVisible();
    expect(screen.getByText('0123')).toBeVisible();
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /save/i })).not.toBeInTheDocument();
    const [path, options] = vi.mocked(apiFetch).mock.calls.at(-1)!;
    expect(path).toBe(endpoint);
    expect(options?.method ?? 'GET').toBe('GET');
    expect(options?.cache).toBe('no-store');
    open('general');
    expect(screen.queryByText('Example Bank')).not.toBeInTheDocument();
  });

  it('identifies test-only accounts even when the account is configured', async () => {
    render(<AdminSettings />);
    await screen.findByRole('button', { name: 'Company & contact details' });
    vi.mocked(apiFetch).mockResolvedValueOnce({ configured: true, test_only: true, account_last_four: '0000' });
    open('Bank Transfer');
    expect(await screen.findByText('Test only. Do not send money.')).toBeVisible();
    expect(screen.queryByText(/Customers can pay/)).not.toBeInTheDocument();
  });

  it('distinguishes a failed lookup from missing server configuration', async () => {
    render(<AdminSettings />);
    await screen.findByRole('button', { name: 'Company & contact details' });
    vi.mocked(apiFetch).mockRejectedValueOnce(new Error('Offline')).mockResolvedValueOnce({ configured: false, test_only: false });
    open('Bank Transfer');
    expect(await screen.findByRole('alert')).toHaveTextContent('We could not load');
    open('Try again');
    expect(await screen.findByText('Configure your business bank details in the server environment to accept transfers.')).toBeVisible();
  });
});

describe('General settings management', () => {
  it('saves an optional business field independently before it has a database ID', async () => {
    render(<AdminSettings />);
    fireEvent.click(await screen.findByRole('button', { name: 'Business identity for search and AI answers' }));
    fireEvent.change(screen.getByLabelText('Companies House company number'), { target: { value: '01234567' } });
    expect(screen.getByLabelText(/Legal company name/)).toHaveValue('');
    open('Save General Settings');
    await waitFor(() => expect(toast.success).toHaveBeenCalled());
    const put = vi.mocked(apiFetch).mock.calls.find(([, options]) => options?.method === 'PUT');
    expect(JSON.parse(put![1]!.body as string)).toEqual({ settings: { business_company_number: '01234567' } });
  });

  it('edits landline and mobile independently and saves both in General', async () => {
    render(<AdminSettings />);
    await screen.findByRole('button', { name: 'Company & contact details' });
    open('Company & contact details');
    const landline = screen.getByLabelText('Landline phone number');
    const mobile = screen.getByLabelText('Mobile phone number');
    expect(landline).toHaveValue('07545888522');
    expect(mobile).toHaveValue('');
    expect(landline).toHaveAttribute('type', 'tel');
    expect(mobile).toHaveAttribute('type', 'tel');
    // Unconfigured links in a collapsed section must not block saving contact details.
    expect(screen.getByLabelText('Facebook profile URL')).toHaveValue('');
    expect(screen.getByLabelText('Facebook profile URL')).toBeValid();
    fireEvent.change(landline, { target: { value: '020 7946 0012' } });
    fireEvent.change(mobile, { target: { value: '07700 900123' } });
    open('Save General Settings');
    await waitFor(() => expect(toast.success).toHaveBeenCalled());
    const put = vi.mocked(apiFetch).mock.calls.find(([, options]) => options?.method === 'PUT');
    expect(JSON.parse(put![1]!.body as string)).toEqual({ settings: { contact_phone: '020 7946 0012', contact_mobile: '07700 900123' } });

    fireEvent.change(mobile, { target: { value: '' } });
    open('Save General Settings');
    await waitFor(() => expect(toast.success).toHaveBeenCalledTimes(2));
    const lastPut = vi.mocked(apiFetch).mock.calls.filter(([, options]) => options?.method === 'PUT').at(-1);
    expect(JSON.parse(lastPut![1]!.body as string)).toEqual({ settings: { contact_mobile: '' } });
    expect(landline).toHaveValue('020 7946 0012');
  });

  it('replaces the old tabs with collapsed groups, preserving edits when switching groups', async () => {
    render(<AdminSettings />);
    await screen.findByRole('button', { name: 'Company & contact details' });
    expect(screen.queryByRole('button', { name: /^header$|^footer$/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'shipping tax' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'shipping freight' })).not.toBeInTheDocument();
    expect(screen.queryByLabelText(/^(vat|tax) (rate|enabled)$/i)).not.toBeInTheDocument();
    expect(screen.getAllByRole('button', { expanded: false })).toHaveLength(8);
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    open('Company & contact details');
    expect(screen.getByLabelText('Contact email')).toHaveValue('info@midia-metal.com');
    expect(screen.getByLabelText('Location map URL')).toBeVisible();
    expect(screen.queryByDisplayValue('old@example.com')).not.toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Contact email'), { target: { value: 'changed@example.com' } });
    open('Social media');
    expect(screen.getByRole('button', { name: 'Company & contact details' })).toHaveAttribute('aria-expanded', 'false');
    expect(screen.getByLabelText('Contact email')).not.toBeVisible();
    expect(screen.getByLabelText('Instagram profile URL')).toHaveValue('https://www.instagram.com/');
    open('Company & contact details');
    expect(screen.getByLabelText('Contact email')).toHaveValue('changed@example.com');
    open('Company & contact details');
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
  });

  it('saves only changes in the selected tab, including fields in collapsed groups', async () => {
    render(<AdminSettings />);
    await screen.findByRole('button', { name: 'Company & contact details' });
    open('Company & contact details');
    fireEvent.change(screen.getByLabelText('Contact email'), { target: { value: 'new@example.com' } });
    open('Navigation labels');
    fireEvent.change(screen.getByLabelText('Main menu — Home'), { target: { value: 'Welcome' } });
    open('contact');
    fireEvent.change(screen.getByLabelText('page title'), { target: { value: 'Unsaved page title' } });
    open('general');
    open('Save General Settings');
    await waitFor(() => expect(toast.success).toHaveBeenCalled());
    const puts = vi.mocked(apiFetch).mock.calls.filter(([, options]) => options?.method === 'PUT');
    expect(puts).toHaveLength(1);
    expect(JSON.parse(puts[0][1]!.body as string)).toEqual({ settings: { contact_email: 'new@example.com', header_nav_home: 'Welcome' } });
    open('Save General Settings');
    expect(toast.info).toHaveBeenCalledWith('No changes to save');
    open('contact');
    expect(screen.getByLabelText('page title')).toHaveValue('Unsaved page title');
  });

  it('keeps edits available for retry when a save fails', async () => {
    render(<AdminSettings />);
    await screen.findByRole('button', { name: 'Company & contact details' });
    open('Company & contact details');
    fireEvent.change(screen.getByLabelText('Contact email'), { target: { value: 'retry@example.com' } });
    vi.mocked(apiFetch).mockRejectedValueOnce(new Error('Connection failed'));
    open('Save General Settings');
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Connection failed'));
    expect(screen.getByLabelText('Contact email')).toHaveValue('retry@example.com');
    open('Save General Settings');
    await waitFor(() => expect(toast.success).toHaveBeenCalled());
  });
});
