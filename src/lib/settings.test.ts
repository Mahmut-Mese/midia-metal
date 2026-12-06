import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { request } = vi.hoisted(() => ({ request: vi.fn() }));
vi.mock('./public-api', () => ({ fetchPublicJson: request }));
vi.mock('./api-base', () => ({ getApiBase: () => 'https://test.example/api' }));

describe('server-rendered shared settings recovery', () => {
  beforeEach(() => { vi.resetModules(); request.mockReset(); });
  afterEach(() => vi.restoreAllMocks());

  it('uses the resilient public GET helper and preserves successful company details during a later outage', async () => {
    request.mockResolvedValueOnce([{ key: 'contact_email', value: 'contact@example.test' }]).mockRejectedValueOnce(new Error('Upstream unavailable'));
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const { fetchSettings } = await import('./settings');
    expect(await fetchSettings()).toEqual({ contact_email: 'contact@example.test' });
    expect(await fetchSettings()).toEqual({ contact_email: 'contact@example.test' });
    expect(request).toHaveBeenCalledWith('https://test.example/api/v1/settings');
  });

  it('renders safely when no settings have ever been available', async () => {
    request.mockRejectedValueOnce(new Error('Upstream unavailable'));
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const { fetchSettings } = await import('./settings');
    expect(await fetchSettings()).toEqual({});
  });

  it('renders managed CMS images on the current site and preserves other setting values', async () => {
    const legacy = 'https://api-test.midiawork.com/storage/uploads/catalogue.jpg';
    const cdn = 'https://example.com/photos/workshop.jpg';
    request.mockResolvedValue({ data: [
      { key: 'home_comfort_image', value: legacy, type: 'image' },
      { key: 'site_logo', value: 'https://midiametal.com/storage/logo.png', type: 'image' },
      { key: 'about_image_1', value: cdn, type: 'image' },
      { key: 'about_image_2', value: null, type: 'image' },
      { key: 'contact_map_url', value: legacy, type: 'url' },
    ] });
    const { fetchSettings } = await import('./settings');
    expect(await fetchSettings()).toEqual({
      home_comfort_image: '/storage/uploads/catalogue.jpg', site_logo: '/storage/logo.png',
      about_image_1: cdn, about_image_2: '', contact_map_url: legacy,
    });
  });
});
