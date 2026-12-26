import { expect, hydrated, seededAdmin, test } from './support/fixtures';

test('saved product search copy and photo descriptions appear before JavaScript runs', async ({ page, browser, baseURL }) => {
  const login = await page.request.post('/api/admin/login', { data: seededAdmin });
  expect(login.ok()).toBeTruthy();
  const name = 'Browser test stainless steel bowl';
  const response = await page.request.post('/api/admin/products', { data: {
    name, product_code: 'BOWL-SEARCH', image: '/images/products/prep-table.webp', gallery: ['/images/workshop.jpg'],
    active: true, price_on_request: true, price: '', description: '<p>A bowl for a wash-up counter.</p>',
  } });
  expect(response.status()).toBe(201);
  const product = await response.json();
  const title = 'Weld-in bowl for a commercial wash-up counter';
  const description = 'A deep stainless steel bowl with a central waste opening & a square rim.';
  const mainAlt = 'Stainless steel bowl with a square rim.';
  const galleryAlt = 'Underside of the bowl showing the waste opening.';
  const productPath = '/shop/' + product.slug;
  const crawler = await browser.newContext({ baseURL, javaScriptEnabled: false });
  try {
    const raw = await crawler.newPage();
    await raw.goto(productPath);
    await expect(raw).toHaveTitle(new RegExp(name));
    await expect(raw.locator('meta[name="description"]')).toHaveAttribute('content', 'A bowl for a wash-up counter.');

    await page.goto('/admin/products');
    const edit = page.getByRole('button', { name: 'Edit ' + name, exact: true });
    await edit.click();
    await page.getByLabel('Search title', { exact: true }).fill(title);
    await page.getByLabel('Meta description', { exact: true }).fill(description);
    await page.getByLabel('Main image alt text').fill(mainAlt);
    await page.getByLabel('Gallery image 1 alt text').fill(galleryAlt);
    await page.getByRole('button', { name: 'Save Product', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Edit Product' })).toHaveCount(0);
    await page.reload();
    await edit.click();
    await expect(page.getByLabel('Search title', { exact: true })).toHaveValue(title);
    await expect(page.getByLabel('Gallery image 1 alt text')).toHaveValue(galleryAlt);

    const published = await raw.reload();
    expect(published?.headers()['x-robots-tag']).toBe('noindex, nofollow');
    await expect(raw).toHaveTitle(new RegExp(title));
    await expect(raw.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex, nofollow');
    await expect(raw.locator('meta[name="description"]')).toHaveAttribute('content', description);
    await expect(raw.locator('meta[property="og:image:alt"]')).toHaveAttribute('content', mainAlt);
    await expect(raw.locator('h1')).toContainText(name);
    await expect(raw.getByAltText(mainAlt).first()).toBeVisible();
    await expect(raw.getByAltText(galleryAlt)).toBeVisible();

    await page.goto(productPath);
    await hydrated(page);
    await page.getByRole('button', { name: 'View product image 2' }).click();
    await expect(page.getByAltText(galleryAlt)).toHaveCount(2);
    await page.getByRole('button', { name: 'Enlarge product image' }).click();
    await expect(page.getByRole('dialog').getByAltText(galleryAlt)).toBeVisible();
  } finally {
    await crawler.close();
    expect((await page.request.delete('/api/admin/products/' + product.id)).ok()).toBeTruthy();
  }
});
