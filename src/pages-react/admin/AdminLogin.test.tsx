import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { apiFetch } from '@/lib/api';
import AdminLogin from './AdminLogin';

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn() }));

const fetchMock = vi.mocked(apiFetch);
const renderLogin = () => render(
    <MemoryRouter initialEntries={['/admin/login']}>
        <Routes>
            <Route path="/admin/login" element={<AdminLogin />} />
            <Route path="/admin" element={<h1>Admin dashboard</h1>} />
        </Routes>
    </MemoryRouter>,
);
const enterCredentials = () => {
    const email = screen.getByLabelText('Email Address');
    const password = screen.getByLabelText('Password', { exact: true });
    fireEvent.focus(email);
    fireEvent.change(email, { target: { value: 'administrator@example.test' } });
    fireEvent.blur(email);
    fireEvent.focus(password);
    fireEvent.change(password, { target: { value: '  audit password  ' } });
    fireEvent.blur(password);
};

describe('admin login starts with empty credentials', () => {
    beforeEach(() => { fetchMock.mockReset(); });
    afterEach(cleanup);

    it('starts empty, avoids automatic fill, and never sends a blank login request', () => {
        renderLogin();
        const email = screen.getByLabelText('Email Address');
        const password = screen.getByLabelText('Password', { exact: true });
        expect(email).toHaveValue('');
        expect(password).toHaveValue('');
        expect(email).toHaveAttribute('placeholder', 'Enter your email address');
        expect(password).toHaveAttribute('placeholder', 'Enter your password');
        expect(email).toHaveAttribute('readonly');
        expect(password).toHaveAttribute('readonly');
        expect(email).toHaveAttribute('autocomplete', 'off');
        expect(password).toHaveAttribute('autocomplete', 'off');
        expect(screen.getByRole('button', { name: 'Sign in' })).toBeDisabled();
        fireEvent.submit(email.closest('form')!);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('unlocks each input on focus and keeps login disabled with missing credentials', () => {
        renderLogin();
        const email = screen.getByLabelText('Email Address');
        const password = screen.getByLabelText('Password', { exact: true });
        fireEvent.focus(email);
        expect(email).not.toHaveAttribute('readonly');
        expect(password).toHaveAttribute('readonly');
        fireEvent.change(email, { target: { value: 'administrator@example.test' } });
        fireEvent.blur(email);
        expect(email).not.toHaveAttribute('readonly');
        expect(screen.getByRole('button', { name: 'Sign in' })).toBeDisabled();
        fireEvent.submit(email.closest('form')!);
        expect(fetchMock).not.toHaveBeenCalled();
        fireEvent.focus(password);
        expect(password).not.toHaveAttribute('readonly');
    });

    it('does not submit credentials filled before the user enters both fields', () => {
        renderLogin();
        const email = screen.getByLabelText('Email Address');
        const password = screen.getByLabelText('Password', { exact: true });
        fireEvent.change(email, { target: { value: 'administrator@example.test' } });
        fireEvent.change(password, { target: { value: 'saved audit password' } });
        fireEvent.submit(email.closest('form')!);
        expect(screen.getByRole('button', { name: 'Sign in' })).toBeDisabled();
        expect(fetchMock).not.toHaveBeenCalled();
        fireEvent.focus(email);
        expect(screen.getByRole('button', { name: 'Sign in' })).toBeDisabled();
        fireEvent.submit(email.closest('form')!);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('checks the original credentials and grants access only after verification', async () => {
        fetchMock.mockResolvedValueOnce(verify).mockResolvedValueOnce(session);
        renderLogin();
        enterCredentials();
        fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));
        const code = await screen.findByLabelText('Authenticator code');
        expect(screen.queryByText('Admin dashboard')).not.toBeInTheDocument();
        expect(screen.queryByLabelText('Password')).not.toBeInTheDocument();
        expect(fetchMock).toHaveBeenCalledExactlyOnceWith('/admin/login', expect.objectContaining({
            method: 'POST', redirect: 'error', cache: 'no-store',
            body: JSON.stringify({ email: 'administrator@example.test', password: '  audit password  ' }),
        }), 202);
        enter(code, '012345');
        confirmCode();
        await screen.findByRole('heading', { name: 'Admin dashboard' });
        expect(fetchMock).toHaveBeenLastCalledWith('/admin/login/verify', expect.objectContaining({
            method: 'POST', body: JSON.stringify({ challenge: verify.challenge, code: '012345' }),
        }), 200);
    });

    it('keeps failed login feedback and entered fields available for correction', async () => {
        fetchMock.mockRejectedValueOnce({ status: 422, message: 'sensitive error' });
        renderLogin();
        enterCredentials();
        fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));
        expect(await screen.findByRole('alert')).toHaveTextContent('Check your email address and password.');
        expect(screen.queryByRole('heading', { name: 'Admin dashboard' })).not.toBeInTheDocument();
        expect(screen.getByLabelText('Email Address')).toHaveValue('administrator@example.test');
        expect(screen.getByRole('button', { name: 'Sign in' })).toBeEnabled();
        fireEvent.focus(screen.getByLabelText('Password', { exact: true }));
        expect(screen.getByLabelText('Password', { exact: true })).not.toHaveAttribute('readonly');
    });
});

const verify = { step: 'verify', challenge: 'challenge-1', password_change_required: false };
const activation = { ...verify, step: 'activation' };
const enrol = { ...verify, step: 'enrol', challenge: 'challenge-2', setup_key: 'MFRGGZDFMZTWQ2LK', qr_code: 'data:image/png;base64,AA==' };
const session = { user: { id: 7, name: 'Admin', email: 'admin@example.test', role: 'admin' } };
const enter = (field: HTMLElement, value: string) => fireEvent.change(field, { target: { value } });
const confirmCode = () => fireEvent.click(screen.getByRole('button', { name: 'Verify and sign in' }));
const submitLogin = () => {
    renderLogin();
    enterCredentials();
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));
};

describe('admin second factor', () => {
    beforeEach(() => { fetchMock.mockReset(); });
    afterEach(cleanup);

    it('requires operator activation, rotates the challenge and shows private recovery codes once', async () => {
        fetchMock.mockResolvedValueOnce(activation).mockResolvedValueOnce(enrol)
            .mockResolvedValueOnce({ ...session, recovery_codes: ['recovery-001', 'recovery-002'] });
        submitLogin();
        enter(await screen.findByLabelText('Activation code'), 'operator-code');
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Continue to setup' }));
        expect(await screen.findByRole('img')).toHaveAttribute('src', enrol.qr_code);
        expect(screen.getByText(enrol.setup_key)).toBeInTheDocument();
        expect(fetchMock).toHaveBeenLastCalledWith('/admin/login/activate', expect.objectContaining({
            body: JSON.stringify({ challenge: activation.challenge, activation_code: 'operator-code' }),
        }), 202);
        enter(screen.getByLabelText('Authenticator code'), '123456');
        confirmCode();
        expect(await screen.findByText('recovery-001')).toBeVisible();
        expect(screen.getByText('recovery-002')).toBeVisible();
        expect(fetchMock).toHaveBeenLastCalledWith('/admin/login/verify', expect.objectContaining({
            body: JSON.stringify({ challenge: enrol.challenge, code: '123456' }),
        }), 200);
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        expect(screen.queryByText(enrol.setup_key)).not.toBeInTheDocument();
        const next = screen.getByRole('button', { name: 'Continue to dashboard' });
        expect(next).toBeDisabled();
        expect(JSON.stringify([localStorage, sessionStorage, window.location.href])).not.toMatch(/operator-code|challenge-|MFRGGZDF|recovery-/);
        fireEvent.click(screen.getByRole('checkbox'));
        fireEvent.click(next);
        expect(await screen.findByText('Admin dashboard')).toBeVisible();
        expect(screen.queryByText('recovery-001')).not.toBeInTheDocument();
    });

    it('supports recovery codes and a required password change in the same request', async () => {
        fetchMock.mockResolvedValueOnce({ ...verify, password_change_required: true }).mockResolvedValueOnce(session);
        submitLogin();
        fireEvent.click(await screen.findByRole('button', { name: 'Use a recovery code' }));
        enter(screen.getByLabelText('Recovery code'), 'old-recovery-code');
        const password = screen.getByLabelText('New password');
        const confirmation = screen.getByLabelText('Confirm new password');
        enter(confirmation, 'Future passphrase!');
        for (const [value, reason] of [['short!', 'at least 12'], ['abcdefghijkl', 'punctuation'], ['🔑'.repeat(19), '72 bytes'], ['Different passphrase!', 'do not match']]) {
            enter(password, value);
            confirmCode();
            expect(screen.getByRole('alert')).toHaveTextContent(reason);
            expect(fetchMock).toHaveBeenCalledTimes(1);
        }
        enter(password, 'Future passphrase!');
        confirmCode();
        expect(await screen.findByText('Admin dashboard')).toBeVisible();
        expect(fetchMock).toHaveBeenLastCalledWith('/admin/login/verify', expect.objectContaining({
            body: JSON.stringify({ challenge: verify.challenge, code: 'old-recovery-code', new_password: 'Future passphrase!',
                new_password_confirmation: 'Future passphrase!' }),
        }), 200);
    });

    it('lets users correct a wrong code and restarts with fresh credentials on expiry', async () => {
        fetchMock.mockResolvedValueOnce(verify).mockRejectedValueOnce({ status: 422, message: 'sensitive provider response' })
            .mockRejectedValueOnce({ status: 410 });
        submitLogin();
        const code = await screen.findByLabelText('Authenticator code');
        enter(code, '54321');
        confirmCode();
        expect(screen.getByRole('alert')).toHaveTextContent('six digits');
        expect(fetchMock).toHaveBeenCalledTimes(1);
        enter(code, '654321');
        confirmCode();
        await screen.findByText(/code was not accepted/);
        expect(screen.queryByText(/sensitive/)).not.toBeInTheDocument();
        enter(code, '123456');
        confirmCode();
        await screen.findByText(/expired/);
        expect(screen.getByLabelText('Email Address')).toHaveValue('');
        expect(screen.getByLabelText('Password')).toHaveValue('');
        expect(screen.queryByLabelText('Authenticator code')).not.toBeInTheDocument();
    });

    it('allows cancellation and clears credentials', async () => {
        fetchMock.mockResolvedValueOnce(verify);
        submitLogin();
        fireEvent.click(await screen.findByRole('button', { name: /Cancel/ }));
        expect(screen.getByLabelText('Password')).toHaveValue('');
        expect(screen.queryByLabelText('Authenticator code')).not.toBeInTheDocument();
    });

    it.each([session, enrol, {}, { ...verify, challenge: '' }])('rejects invalid first-step responses %#', async response => {
        fetchMock.mockResolvedValueOnce(response);
        submitLogin();
        expect(await screen.findByRole('alert')).toHaveTextContent('Unable to start verification');
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        expect(screen.queryByText('Admin dashboard')).not.toBeInTheDocument();
    });

    it('rejects a remote authenticator image and keeps the setup key private', async () => {
        fetchMock.mockResolvedValueOnce(activation).mockResolvedValueOnce({ ...enrol, qr_code: 'https://unexpected.test/setup' });
        submitLogin();
        enter(await screen.findByLabelText('Activation code'), 'operator-code');
        fireEvent.click(screen.getByRole('button', { name: 'Continue to setup' }));
        await screen.findByRole('alert');
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        expect(screen.queryByText(enrol.setup_key)).not.toBeInTheDocument();
    });

    it('does not grant access for a successful HTTP response without a user', async () => {
        fetchMock.mockResolvedValueOnce(verify).mockResolvedValueOnce({});
        submitLogin();
        enter(await screen.findByLabelText('Authenticator code'), '123456');
        confirmCode();
        await screen.findByRole('alert');
        expect(screen.queryByText('Admin dashboard')).not.toBeInTheDocument();
    });
});
