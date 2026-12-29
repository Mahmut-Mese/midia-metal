import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { apiFetch } from '@/lib/api';
import { adminPassword } from '@/lib/adminPassword';
import AdminForgotPasswordPage from './AdminForgotPasswordPage';
import AdminResetPasswordPage from './AdminResetPasswordPage';

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

function Path() {
    const { hash, pathname, search } = useLocation();
    return <output aria-label="Current URL">{pathname + search + hash}</output>;
}

function renderPage(path: string) {
    render(<MemoryRouter initialEntries={[path]}>
        <Path />
        <Routes>
            <Route path="/admin/login" element={<h1>Sign in</h1>} />
            <Route path="/admin/reset-password" element={<AdminResetPasswordPage />} />
            <Route path="/admin/forgot-password" element={<AdminForgotPasswordPage />} />
        </Routes>
    </MemoryRouter>);
}

const fetchMock = vi.mocked(apiFetch);
const reset = () => fireEvent.click(screen.getByRole('button', { name: 'Reset Password' }));
function enterPassword(value: string) {
    for (const name of ['New Password', 'Confirm New Password']) {
        fireEvent.change(screen.getByLabelText(name), { target: { value } });
    }
}

describe('admin reset', () => {
    beforeEach(() => { fetchMock.mockReset(); });
    afterEach(cleanup);

    it('keeps the reset request response generic', async () => {
        fetchMock.mockResolvedValueOnce({ message: 'Private server message.' });
        renderPage('/admin/forgot-password');
        fireEvent.change(screen.getByLabelText('Email Address'), { target: { value: 'admin@example.test' } });
        fireEvent.click(screen.getByRole('button', { name: 'Email Password Reset Link' }));
        await screen.findByText(/If an admin account matches/);
        expect(screen.queryByText(/Private server/)).not.toBeInTheDocument();
    });

    it.each(['#', '?'])('clears the %s reset proof from history and posts it only with a valid password', async prefix => {
        fetchMock.mockResolvedValueOnce({});
        renderPage('/admin/reset-password' + prefix + 'token=reset-proof&email=admin%2Blogin%40example.test');
        expect(screen.getByLabelText('Current URL')).toHaveTextContent(/^\/admin\/reset-password$/);
        expect(screen.getByLabelText('Email Address')).toHaveValue('admin+login@example.test');
        enterPassword('abcabcabcabc');
        reset();
        await screen.findByText('Include a punctuation mark or symbol.');
        expect(fetchMock).not.toHaveBeenCalled();
        enterPassword('New passphrase!');
        reset();
        expect(await screen.findByText('Sign in')).toBeVisible();
        expect(fetchMock).toHaveBeenCalledExactlyOnceWith('/admin/reset-password', expect.objectContaining({
            method: 'POST', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer',
        }));
        expect(JSON.parse(String(fetchMock.mock.calls[0][1]?.body))).toEqual({
            token: 'reset-proof', email: 'admin+login@example.test', password: 'New passphrase!', password_confirmation: 'New passphrase!',
        });
    });

    it('rejects missing proof without making a request', async () => {
        renderPage('/admin/reset-password#email=admin%40example.test');
        expect(await screen.findByText('Sign in')).toBeVisible();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('checks Unicode character and UTF-8 byte limits independently', () => {
        expect(adminPassword.safeParse('🔑'.repeat(11)).success).toBe(false);
        expect(adminPassword.safeParse('🔑'.repeat(18)).success).toBe(true);
        expect(adminPassword.safeParse('🔑'.repeat(18) + '!').success).toBe(false);
        expect(adminPassword.safeParse('many spaces alone').success).toBe(false);
    });
});
