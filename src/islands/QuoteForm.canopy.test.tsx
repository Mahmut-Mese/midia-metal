import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import QuoteForm from './QuoteForm';
import { trackLead } from '@/lib/siteMeasurement';
vi.mock('@/lib/siteMeasurement', () => ({ trackLead: vi.fn() }));
import { apiFetch } from '@/lib/api';

vi.mock('@/lib/api', () => ({ API_URL: '/api', apiFetch: vi.fn(async () => ({})) }));

function openQuote(query = '') {
    history.replaceState(null, '', '/get-a-quote' + query);
    render(<QuoteForm example="An inset sink" exampleHeading="Sink example"
        article={{ href: '/blog/custom-metalwork-quote', label: 'Fabrication guide' }} />);
    return screen.getByRole('combobox');
}

afterEach(() => {
    cleanup();
    history.replaceState(null, '', '/');
    vi.clearAllMocks();
});

it('preselects the canopy service and allows the visitor to change it without losing their brief', () => {
    const select = openQuote('?service=canopy-installation');
    expect(select).toHaveValue('Canopy Installation');
    expect(screen.getByRole('link')).toHaveAttribute('href', '/blog/commercial-kitchen-canopies-ductwork');
    const brief = screen.getByLabelText(/Your Requirements/);
    expect(brief).toHaveAccessibleDescription(/duct route/);
    expect(screen.queryByText('Sink example')).toBeNull();
    fireEvent.change(brief, { target: { value: 'My kitchen' } });
    fireEvent.change(select, { target: { value: 'Wall Cladding' } });
    expect(select).toHaveValue('Wall Cladding');
    expect(brief).toHaveValue('My kitchen');
    expect(screen.getByText('Sink example')).toBeInTheDocument();
});

it.each(['', '?service=other'])('keeps the original blank service on a generic request %s', query => {
    expect(openQuote(query)).toHaveValue('');
    expect(screen.getByRole('link')).toHaveAttribute('href', '/blog/custom-metalwork-quote');
});

it('preserves existing product enquiry details even with a service parameter', () => {
    expect(openQuote('?product=Custom+sink&product_id=12&options=Left&service=canopy-installation')).toHaveValue('');
    const text = (screen.getByLabelText(/Your Requirements/) as HTMLTextAreaElement).value;
    expect(text).toContain('Custom sink (Product reference: 12)');
    expect(text).toContain('Selected options: Left');
});

it('submits the chosen service using the existing form field', async () => {
    openQuote('?service=canopy-installation');
    fireEvent.change(screen.getByLabelText(/Full Name/), { target: { value: 'Demo' } });
    fireEvent.change(screen.getByLabelText(/Email Address/), { target: { value: 'demo@example.test' } });
    fireEvent.change(screen.getByLabelText(/Your Requirements/), { target: { value: 'New canopy' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send Quotation Request' }));
    await screen.findByText('Quotation request received.');
    expect(apiFetch).toHaveBeenCalledOnce();
    expect(vi.mocked(trackLead).mock.calls).toEqual([['quote', true]]);
    const [, options] = vi.mocked(apiFetch).mock.calls[0]!;
    expect((options?.body as FormData).get('service')).toBe('Canopy Installation');
});
