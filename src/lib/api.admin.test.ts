import { afterEach, describe, expect, it, vi } from 'vitest';
import { apiFetch } from './api';

describe('strict admin authentication responses', () => {
    afterEach(() => { vi.unstubAllGlobals(); });

    it('blocks non-local HTTP before sending credentials', async () => {
        vi.stubGlobal('window', { location: { origin: 'http://store.example.test' } });
        const fetch = vi.fn();
        vi.stubGlobal('fetch', fetch);
        await expect(apiFetch('/admin/login', { method: 'POST' })).rejects.toMatchObject({ status: 403 });
        expect(fetch).not.toHaveBeenCalled();
    });

    it.each([
        ['/admin/login', 202, 200],
        ['/admin/login/send-activation', 200, 202],
        ['/admin/login/accept-invite', 202, 200],
        ['/admin/login/activate', 202, 200],
        ['/admin/login/verify', 200, 202],
    ] as const)('rejects unexpected success status for %s', async (endpoint, expected, returned) => {
        const fetch = vi.fn().mockResolvedValueOnce(new Response(null, { status: 204 }))
            .mockResolvedValueOnce(new Response('{"user":{"id":1}}', { status: returned }));
        vi.stubGlobal('fetch', fetch);
        await expect(apiFetch(endpoint, { method: 'POST' }, expected)).rejects.toMatchObject({ status: returned });
    });

    it('identifies a validation field for password-specific feedback', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(new Response(null, { status: 204 }))
            .mockResolvedValueOnce(new Response('{"errors":{"new_password":["Choose another password."]}}', { status: 422 })));
        await expect(apiFetch('/admin/login/verify', { method: 'POST' }, 200)).rejects.toMatchObject({ status: 422, field: 'new_password' });
    });
});
