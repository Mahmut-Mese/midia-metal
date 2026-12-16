import { describe, expect, it } from 'vitest';
import { getCheckoutErrors, normalizeCheckoutForm } from './checkout-validation';
import type { CheckoutFormData } from '@/types/cart';

const form = { firstName: 'Jane', lastName: 'Smith', phone: '07700000000', email: 'jane@example.com', shipping_address: '10 High Street', shipping_city: 'London', shipping_postcode: 'SW1A 1AA', billingSameAsShipping: true, fulfillmentMethod: 'click_collect' } as CheckoutFormData;
describe('checkout validation', () => {
  const delivery = { ...form, fulfillmentMethod: 'delivery', shipping_county: 'Greater London' } as CheckoutFormData;
  const mixed = { carrier_options: { dpd: {}, palletways: {} } };
  it('accepts an optional single-line delivery company and omits it for collection', () => {
    const shipping_company_name = '  Smith & Co.  ';
    expect(normalizeCheckoutForm({ ...delivery, shipping_company_name }).shipping_company_name).toBe('Smith & Co.');
    expect(normalizeCheckoutForm({ ...form, shipping_company_name })).not.toHaveProperty('shipping_company_name');
    for (const value of ['Two\nlines', 'a'.repeat(256)]) {
      expect(getCheckoutErrors({ ...delivery, shipping_company_name: value }).shipping_company_name).toBeTruthy();
    }
  });
  it.each(['N/A', '123', '0123456789123456', '000 000 0000', '01234ABC567'])('rejects unusable pallet delivery phone %s', phone => {
    expect(getCheckoutErrors({ ...delivery, phone }, mixed).phone).toMatch(/7 to 15 digits/);
  });
  it.each(['+44 7700 900123', '(020) 7946 0000', '07700-900123'])('accepts common delivery phone formatting %s', phone => {
    expect(getCheckoutErrors({ ...delivery, phone }, mixed)).toEqual({});
  });
  it('requires a county only for a delivery including Palletways', () => {
    const noCounty = { ...delivery, shipping_county: '  ' };
    expect(getCheckoutErrors(noCounty, mixed).shipping_county).toBe('County is required.');
    expect(getCheckoutErrors(noCounty, { carrier_options: { dpd: {} } })).toEqual({});
    expect(getCheckoutErrors(form, mixed)).toEqual({});
  });
  it.each(['firstName', 'lastName', 'phone', 'email', 'shipping_address', 'shipping_city', 'shipping_postcode'] as const)('rejects whitespace in %s', field => {
    expect(getCheckoutErrors({ ...form, [field]: '   ' })[field]).toBeTruthy();
  });
  it('rejects an invalid postcode for collection as well as delivery', () => {
    expect(getCheckoutErrors({ ...form, shipping_postcode: 'NOT-A-POSTCODE' }).shipping_postcode).toBeTruthy();
  });
  it.each(['sw1a1aa', 'M1 1AE', 'B33 8TH', 'CR2 6XH', 'DN55 1PT', 'GIR 0AA'])('accepts and normalizes %s', shipping_postcode => {
    expect(getCheckoutErrors({ ...form, shipping_postcode })).toEqual({});
    expect(normalizeCheckoutForm({ ...form, firstName: ' Jane ', shipping_postcode }).firstName).toBe('Jane');
  });
  it('validates separate billing fields', () => {
    expect(getCheckoutErrors({ ...form, billingSameAsShipping: false, address: ' ', city: ' ', postcode: 'invalid' })).toMatchObject({ address: expect.any(String), city: expect.any(String), postcode: expect.any(String) });
  });
  it('discards retired business fields without blocking an older checkout draft', () => {
    const legacyDraft = { ...form, isBusiness: true, company: '', companyVat: 'GB123456789' };
    const normalized = normalizeCheckoutForm(legacyDraft);
    expect(getCheckoutErrors(normalized)).toEqual({});
    expect(normalized).not.toHaveProperty('isBusiness');
    expect(normalized).not.toHaveProperty('company');
    expect(normalized).not.toHaveProperty('companyVat');
  });
});
