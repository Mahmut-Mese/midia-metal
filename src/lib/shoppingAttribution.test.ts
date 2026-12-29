import { afterEach, expect, it } from 'vitest';
import { captureShopping, chooseConsent, needsConsent, shoppingAttribution } from './shoppingAttribution';

const free = '/shop/filter?utm_source=google&utm_medium=organic&utm_campaign=free_listings';
const paid = '/shop/filter?utm_source=google&utm_medium=cpc&utm_campaign=shopping&gclid=shop_123';
afterEach(() => {
  window.history.replaceState(null, '', '/');
  localStorage.clear();
  sessionStorage.clear();
});

it('requires explicit measurement consent, and withdrawal removes the click', () => {
  localStorage.setItem('midia_cookie_consent', 'accepted');
  window.history.replaceState(null, '', paid);
  captureShopping();
  expect(needsConsent()).toBe(true);
  expect(sessionStorage.length).toBe(0);
  chooseConsent(true);
  expect(shoppingAttribution()).toEqual({ source: 'google_ads_shopping', consent: true, gclid: 'shop_123' });
  chooseConsent(false);
  expect(shoppingAttribution()).toBeUndefined();
  expect(sessionStorage.length).toBe(0);
});

it('keeps the latest tagged Shopping visit through checkout without counting unrelated ads', () => {
  window.history.replaceState(null, '', free);
  chooseConsent(true);
  window.history.replaceState(null, '', '/payment');
  captureShopping();
  expect(shoppingAttribution()?.source).toBe('google_free');
  window.history.replaceState(null, '', free + '&gclid=paid');
  captureShopping();
  expect(shoppingAttribution()?.source).toBe('google_ads_shopping');
  window.history.replaceState(null, '', '/?gclid=other');
  captureShopping();
  expect(shoppingAttribution()).toBeUndefined();
});
