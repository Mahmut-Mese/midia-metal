import { test, expect, hydrated, seedCheckout, mockCheckoutApi } from './support/fixtures';

test('mobile customers can dismiss the menu and recover from empty checkout', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await page.goto('/checkout');
  await hydrated(page);
  await expect(page.getByText('Your cart is empty.')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Contact Details' })).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'Continue shopping' })).toHaveAttribute('href', '/shop');
  const menu = page.getByRole('button', { name: 'Open mobile menu' });
  await menu.click();
  await expect(page.getByRole('button', { name: 'Close mobile menu' })).toHaveAttribute('aria-expanded', 'true');
  await page.keyboard.press('Escape');
  await expect(menu).toBeFocused();
  await expect(menu).toHaveAttribute('aria-expanded', 'false');
});

test('tablet cart shows the product and prevents skipping steps or checking out an empty basket', async ({ page }) => {
  await mockCheckoutApi(page);
  await seedCheckout(page, false);
  await page.setViewportSize({ width: 820, height: 1000 });
  await page.goto('/cart');
  await hydrated(page);
  await expect(page.getByRole('link', { name: 'Proceed to checkout' })).toBeVisible();
  await expect(page.locator('main ol a[href="/checkout"], main a[href="/payment"]')).toHaveCount(0);
  const name = page.getByText('Steel Beam', { exact: true }).filter({ visible: true });
  await expect(name).toBeVisible();
  expect(await name.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
  await page.getByRole('button', { name: 'Remove Steel Beam' }).click();
  await expect(page.getByText('Your cart is empty.')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Proceed to checkout' })).toHaveCount(0);
  await page.reload();
  await expect(page.getByText('Your cart is empty.')).toBeVisible();
});
