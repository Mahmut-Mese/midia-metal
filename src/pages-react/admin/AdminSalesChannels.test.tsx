import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter, Outlet, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { apiFetch } from '@/lib/api';
import AdminSalesChannels from './AdminSalesChannels';

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn() }));
const fetchMock = vi.mocked(apiFetch);
const timestamp = '2026-12-10T13:55:00Z';
const data = (view: string, status?: string) => ({
    view, as_of: timestamp, connected: view === 'website' || status === 'verified',
    connection: status ? { status, checked_at: status === 'verified' ? timestamp : null } : undefined,
    product_count: 0, item_count: 0, live_count: 0, page: 1, last_page: 1, total: 0, items: [],
    orders: { total: 0, sales_pence: 0, awaiting_dispatch: 0, unreconciled: 0, recent: [], filters: {} },
});
const open = (view: string, status?: string) => {
    fetchMock.mockResolvedValueOnce(data(view, status));
    render(<MemoryRouter initialEntries={['/admin/sales-channels?view=' + view]}>
        <Routes><Route path="/admin" element={<Outlet context="super_admin" />}>
            <Route path="sales-channels" element={<AdminSalesChannels />} />
        </Route></Routes>
    </MemoryRouter>);
};

describe('sales channel account checks', () => {
    beforeEach(() => { fetchMock.mockReset(); });
    afterEach(cleanup);

    it.each([
        ['website', undefined, '0 on website'],
        ['amazon-uk', undefined, 'Amazon UK is not connected.'],
        ['ebay-uk', 'missing', 'eBay UK needs server credentials.'],
        ['google-shopping', 'disabled', 'Google Merchant Center access is disabled in this environment.'],
    ])('keeps %s read only without a configured check', async (view, status, text) => {
        open(view, status);
        expect(await screen.findByText(text, { exact: false })).toBeVisible();
        expect(screen.queryByRole('button', { name: /check connection|recheck/i })).toBeNull();
        expect(screen.queryByLabelText(/token|password|client secret/i)).toBeNull();
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it.each([
        ['admin', false, false],
        ['admin', true, false],
        ['super_admin', true, true],
    ] as const)('shows financial summaries only to Super Admins (%s, summary supplied %s)', async (role, supplied, visible) => {
        const response = data('google-ads', 'verified');
        fetchMock.mockResolvedValueOnce(supplied ? response : { ...response, orders: null, ads: null });
        render(<MemoryRouter initialEntries={['/admin/sales-channels?view=google-ads']}>
            <Routes><Route path="/admin" element={<Outlet context={role} />}>
                <Route path="sales-channels" element={<AdminSalesChannels />} />
            </Route></Routes>
        </MemoryRouter>);
        expect(await screen.findByText(/0 published by Midia/)).toBeVisible();
        expect(Boolean(screen.queryByRole('link', { name: 'View orders' }))).toBe(visible);
        expect(Boolean(screen.queryByText('Order summary'))).toBe(visible);
        expect(Boolean(screen.queryByText('Ad spend'))).toBe(visible);
    });

    it('only checks on request, blocks duplicate clicks and keeps advertising off after success', async () => {
        open('google-ads', 'unchecked');
        let finish!: (value: unknown) => void;
        fetchMock.mockReturnValueOnce(new Promise(resolve => { finish = resolve; }));
        const check = await screen.findByRole('button', { name: 'Check connection' });
        expect(fetchMock).toHaveBeenCalledTimes(1);
        fireEvent.click(check);
        expect(check).toBeDisabled();
        fireEvent.click(check);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(fetchMock).toHaveBeenLastCalledWith('/admin/sales-channels/google-ads/check-connection',
            expect.objectContaining({ method: 'POST', body: '{}' }));
        await act(async () => { finish(data('google-ads', 'verified')); });
        expect(screen.getByText('Google Ads account access verified.')).toBeVisible();
        expect(screen.getByText(/Last checked .* UK/)).toBeVisible();
        expect(screen.getByRole('button', { name: 'Recheck' })).toBeEnabled();
        expect(screen.getByText(/won’t start a campaign or spend money/)).toBeVisible();
        expect(screen.getByText(/0 published by Midia/)).toBeVisible();
    });

    it('handles expired checks, provider failures and retries without exposing errors', async () => {
        open('amazon-uk', 'stale');
        fetchMock.mockResolvedValueOnce(data('amazon-uk', 'failed'))
            .mockRejectedValueOnce(new Error('Provider returned private details'));
        const retry = await screen.findByRole('button', { name: 'Recheck' });
        fireEvent.click(retry);
        expect(await screen.findByText('Amazon UK connection check failed.')).toBeVisible();
        fireEvent.click(retry);
        expect(await screen.findByText('Amazon UK could not be checked.')).toBeVisible();
        expect(screen.queryByText(/private details/)).toBeNull();
        expect(retry).toBeEnabled();
    });

    it('discards an old result after switching accounts', async () => {
        open('amazon-uk', 'verified');
        let finish!: (value: unknown) => void;
        fetchMock.mockReturnValueOnce(new Promise(resolve => { finish = resolve; }))
            .mockResolvedValueOnce(data('ebay-uk', 'unchecked'));
        fireEvent.click(await screen.findByRole('button', { name: 'Recheck' }));
        const signal = fetchMock.mock.calls[1][1]?.signal;
        fireEvent.click(screen.getByRole('link', { name: 'eBay UK' }));
        const ebay = await screen.findByText('eBay UK is ready for a connection check.');
        expect(signal?.aborted).toBe(true);
        await act(async () => { finish(data('amazon-uk', 'failed')); });
        expect(ebay).toBeVisible();
        expect(screen.getByRole('button', { name: 'Check connection' })).toBeEnabled();
    });
});
