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
        expect(screen.getByText(/Contact a Super Admin to verify your identity/)).toBeVisible();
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

describe('admin activation email and staff invitations', () => {
    const token = 'a1'.repeat(16);
    const approved = { ...activation, activation_allowed: true, activation_sent: true };
    const openLink = (fragment: string) => window.history.replaceState(null, '', '/admin/login#' + fragment);

    beforeEach(() => { fetchMock.mockReset(); });
    afterEach(() => {
        cleanup();
        window.history.replaceState(null, '', '/');
    });

    it('clears the email link, requires credentials, then exchanges the code once for a new challenge', async () => {
        openLink('activation=' + token);
        fetchMock.mockRejectedValueOnce({ status: 422 }).mockResolvedValueOnce(approved).mockResolvedValueOnce(enrol);
        renderLogin();
        expect(window.location.hash).toBe('');
        expect(screen.getByText(/existing password/)).toBeVisible();
        expect(fetchMock).not.toHaveBeenCalled();
        enterCredentials();
        fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));
        await screen.findByRole('alert');
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0][1]?.body).not.toContain(token);
        fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));
        await screen.findByLabelText('Authenticator code');
        expect(fetchMock).toHaveBeenCalledTimes(3);
        expect(fetchMock).toHaveBeenLastCalledWith('/admin/login/activate', expect.objectContaining({
            body: JSON.stringify({ challenge: approved.challenge, activation_code: token }),
        }), 202);
        expect(screen.queryByLabelText('Activation code')).not.toBeInTheDocument();
        expect(JSON.stringify([localStorage, sessionStorage, window.location.href, window.history.state])).not.toContain(token);
    });

    it('lets approved users request a new email without losing their existing challenge', async () => {
        fetchMock.mockResolvedValueOnce(approved).mockRejectedValueOnce({ status: 429 })
            .mockResolvedValueOnce({ message: 'OK' }).mockResolvedValueOnce(enrol);
        submitLogin();
        const resend = await screen.findByRole('button', { name: 'Resend activation email' });
        expect(screen.getByRole('status')).toHaveTextContent('Check your inbox');
        fireEvent.click(resend);
        expect(await screen.findByRole('alert')).toHaveTextContent('Wait a moment');
        fireEvent.click(resend);
        await screen.findByText('New email sent.');
        expect(fetchMock).toHaveBeenLastCalledWith('/admin/login/send-activation', expect.objectContaining({
            method: 'POST', cache: 'no-store', redirect: 'error', body: JSON.stringify({ challenge: approved.challenge }),
        }), 200);
        enter(screen.getByLabelText('Activation code'), token);
        fireEvent.click(screen.getByRole('button', { name: 'Continue to setup' }));
        await screen.findByLabelText('Authenticator code');
    });

    it('falls back to manual entry on an expired activation link without repeating the link request', async () => {
        openLink('activation=' + token);
        fetchMock.mockResolvedValueOnce(approved).mockRejectedValueOnce({ status: 422 })
            .mockRejectedValueOnce({ status: 503, message: 'private mail exception' });
        submitLogin();
        expect(await screen.findByRole('alert')).toHaveTextContent('invalid or expired');
        fireEvent.click(screen.getByRole('button', { name: 'Resend activation email' }));
        await screen.findByText(/couldn’t send/);
        expect(screen.queryByText(/private mail exception/)).not.toBeInTheDocument();
        expect(fetchMock).toHaveBeenCalledTimes(3);
        expect(fetchMock.mock.calls[2][1]?.body).not.toContain(token);
        expect(screen.getByLabelText('Activation code')).toBeVisible();
    });

    it('shows approval instructions with no code or send action for unassigned staff', async () => {
        openLink('activation=' + token);
        fetchMock.mockResolvedValueOnce({ ...activation, activation_allowed: false });
        submitLogin();
        await screen.findByRole('heading', { name: 'Approval required' });
        expect(screen.getByText(/Ask a Super Admin to assign you a role/)).toBeVisible();
        expect(screen.queryByLabelText('Activation code')).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /send activation/i })).not.toBeInTheDocument();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        fireEvent.click(screen.getByRole('button', { name: 'Back to sign in' }));
        expect(screen.getByLabelText('Email Address')).toHaveValue('');
    });

    it('requires a deliberate invitation acceptance before setting a first password and MFA', async () => {
        openLink('invite=' + token);
        fetchMock.mockResolvedValueOnce({ ...enrol, password_change_required: true })
            .mockResolvedValueOnce({ ...session, recovery_codes: ['safe-backup-code'] });
        renderLogin();
        expect(window.location.hash).toBe('');
        expect(fetchMock).not.toHaveBeenCalled();
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Accept invitation' }));
        enter(await screen.findByLabelText('Authenticator code'), '012345');
        expect(fetchMock).toHaveBeenCalledExactlyOnceWith('/admin/login/accept-invite', expect.objectContaining({
            body: JSON.stringify({ activation_code: token }),
        }), 202);
        enter(screen.getByLabelText('New password'), 'New passphrase!');
        enter(screen.getByLabelText('Confirm new password'), 'New passphrase!');
        confirmCode();
        await screen.findByText('safe-backup-code');
        expect(fetchMock).toHaveBeenLastCalledWith('/admin/login/verify', expect.objectContaining({
            body: JSON.stringify({ challenge: enrol.challenge, code: '012345', new_password: 'New passphrase!',
                new_password_confirmation: 'New passphrase!' }),
        }), 200);
    });

    it('clears an expired invitation and directs the user to a Super Admin', async () => {
        openLink('invite=' + token);
        fetchMock.mockRejectedValueOnce({ status: 410 });
        renderLogin();
        fireEvent.click(screen.getByRole('button', { name: 'Accept invitation' }));
        expect(await screen.findByRole('alert')).toHaveTextContent('Ask a Super Admin');
        expect(screen.getByLabelText('Email Address')).toBeVisible();
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
    });

    it('handles links pasted into the same tab and explains how to restart an expired first setup', async () => {
        fetchMock.mockResolvedValueOnce(approved).mockResolvedValueOnce({ ...enrol, password_change_required: true })
            .mockRejectedValueOnce({ status: 410 });
        submitLogin();
        await screen.findByLabelText('Activation code');
        openLink('invite=' + token);
        fireEvent(window, new HashChangeEvent('hashchange'));
        expect(window.location.hash).toBe('');
        fireEvent.click(await screen.findByRole('button', { name: 'Accept invitation' }));
        enter(await screen.findByLabelText('Authenticator code'), '012345');
        enter(screen.getByLabelText('New password'), 'New passphrase!');
        enter(screen.getByLabelText('Confirm new password'), 'New passphrase!');
        confirmCode();
        expect(await screen.findByRole('alert')).toHaveTextContent('Ask a Super Admin for a new invitation.');
        expect(screen.queryByRole('img')).not.toBeInTheDocument();
        expect(screen.queryByText(enrol.setup_key)).not.toBeInTheDocument();
    });

    it('rejects malformed invitation fragments without sending them to the API', async () => {
        openLink('invite=bad-link');
        renderLogin();
        expect(window.location.hash).toBe('');
        expect(screen.getByRole('alert')).toHaveTextContent('incomplete');
        expect(fetchMock).not.toHaveBeenCalled();
    });
});
