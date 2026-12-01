import { test, expect, API_BASE } from './support/fixtures';

const adminApi = API_BASE.replace(/\/v1$/, '/admin');
const initialVideos = [
  { url: '/storage/fixture.mp4', title: 'Workshop walkthrough' },
  { url: 'https://youtu.be/dQw4w9WgXcQ', title: 'Installation video' },
  { url: 'https://vimeo.com/987654321', title: 'Remove this video' },
];

for (const content of [
  { kind: 'service', admin: 'services', public: 'services', search: 'Search services...', save: 'Save Service' },
  { kind: 'blog', admin: 'blog', public: 'blog', search: 'Search posts...', save: 'Save Post' },
  { kind: 'portfolio', admin: 'portfolio', public: 'portfolio', search: 'Search projects...', save: 'Save Project' },
]) {
  test(`admin edits ${content.kind} videos and public players fit mobile screens`, async ({ page }) => {
    // Exercise our rendering without depending on a provider's network or a real video fixture.
    await page.route(/https:\/\/(?:www\.youtube-nocookie\.com|player\.vimeo\.com)\/.*/, route => route.fulfill({
      contentType: 'text/html',
      body: '<!doctype html><html><body style="margin:0;display:grid;place-items:center;height:100vh;background:#111827;color:white;font:16px sans-serif">Video player preview</body></html>',
    }));
    await page.route('**/storage/fixture.mp4', route => route.fulfill({ contentType: 'video/mp4', body: '' }));
    const login = await page.request.post(`${adminApi}/login`, {
      data: { email: 'admin@midiametal.com', password: 'password' },
    });
    expect(login.ok()).toBeTruthy();

    const title = `Video browser ${content.kind}`;
    const created = await page.request.post(`${adminApi}/${content.admin}`, {
      data: {
        title, image: '/logo.png', active: true, order: -100,
        excerpt: 'A video tour of our installation work.',
        content: '<p>Installation details and workshop videos.</p>',
        description: '<p>Installation details and workshop videos.</p>',
        published_at: '2026-01-01 12:00:00', videos: initialVideos,
      },
    });
    expect(created.status()).toBe(201);
    const record = await created.json();

    await page.goto(`/admin/${content.admin}`);
    await page.getByPlaceholder(content.search).fill(title);
    await page.getByRole('button', { name: `Edit ${title}`, exact: true }).click();
    await expect(page.getByLabel('Video 1 title', { exact: true })).toHaveValue('Workshop walkthrough');
    await expect(page.getByLabel('Video 3 title', { exact: true })).toHaveValue('Remove this video');
    await page.getByRole('button', { name: 'Remove video 3', exact: true }).click();
    await page.getByLabel('Video URL', { exact: true }).fill('https://vimeo.com/123456789?h=abc123');
    await page.getByLabel('Video title (optional)', { exact: true }).fill('Completed installation');
    await page.getByRole('button', { name: 'Add video', exact: true }).click();
    const savedResponse = page.waitForResponse(response =>
      response.url().endsWith(`/api/admin/${content.admin}/${record.id}`) && response.request().method() === 'PUT');
    await page.getByRole('button', { name: content.save, exact: true }).click();
    const saved = await savedResponse;
    expect(saved.ok()).toBeTruthy();
    expect((await saved.json()).videos).toEqual([
      ...initialVideos.slice(0, 2),
      { url: 'https://vimeo.com/123456789?h=abc123', title: 'Completed installation' },
    ]);

    const publicResponse = await page.goto(`/${content.public}/${record.slug}`);
    expect(publicResponse?.status()).toBe(200);
    const videos = page.locator('[data-content-videos]');
    await expect(videos).toBeVisible();
    const nativePlayer = videos.locator('video');
    await expect(nativePlayer).toHaveAttribute('src', '/storage/fixture.mp4');
    await expect(nativePlayer).toHaveAttribute('controls', '');
    await expect(nativePlayer).toHaveAttribute('preload', 'metadata');
    await expect(nativePlayer).not.toHaveAttribute('autoplay');
    await expect(videos.locator('iframe')).toHaveCount(2);
    await expect(videos.locator('iframe[title="Installation video"]')).toHaveAttribute('src', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ');
    await expect(videos.locator('iframe[title="Completed installation"]')).toHaveAttribute('src', 'https://player.vimeo.com/video/123456789?h=abc123');
    await expect(videos).not.toContainText('Remove this video');

    await page.setViewportSize({ width: 390, height: 844 });
    await videos.scrollIntoViewIfNeeded();
    for (const player of await videos.locator('video, iframe').all()) {
      const bounds = await player.boundingBox();
      expect(bounds).not.toBeNull();
      expect(bounds!.x).toBeGreaterThanOrEqual(0);
      expect(bounds!.x + bounds!.width).toBeLessThanOrEqual(390);
      expect(bounds!.width / bounds!.height).toBeCloseTo(16 / 9, 1);
    }
    await videos.screenshot({ path: `output/e2e/content-videos-${content.kind}-mobile.png` });
  });
}
