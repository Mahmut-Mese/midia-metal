import type { CheckoutFormData, SelectedShippingOption } from '@/types/cart';

export type CheckoutErrors = Partial<Record<keyof CheckoutFormData, string>>;

// Older browser drafts may still contain the retired business fields.
const retiredFields = new Set(['isBusiness', 'company', 'companyVat']);

export function normalizeCheckoutForm(form: CheckoutFormData): CheckoutFormData {
  const normalized = Object.fromEntries(Object.entries(form)
    .filter(([key]) => !retiredFields.has(key))
    .map(([key, value]) => [key, typeof value === 'string' ? value.trim() : value])) as unknown as CheckoutFormData;
  if (normalized.fulfillmentMethod !== 'delivery' || !normalized.shipping_company_name) delete normalized.shipping_company_name;
  for (const field of ['shipping_postcode', 'postcode'] as const) {
    const compact = String(normalized[field] || '').replace(/\s/g, '').toUpperCase();
    normalized[field] = compact.length > 3 ? `${compact.slice(0, -3)} ${compact.slice(-3)}` : compact;
  }
  return normalized;
}

type CarrierSelection = Pick<SelectedShippingOption, 'carrier_options'> | null;

export function needsPalletwaysContact(form: CheckoutFormData, option: CarrierSelection) {
  return form.fulfillmentMethod === 'delivery' && Boolean(option?.carrier_options?.palletways);
}

export function getCheckoutErrors(form: CheckoutFormData, option: CarrierSelection = form.selectedShippingOption): CheckoutErrors {
  const errors: CheckoutErrors = {};
  const required: Array<[keyof CheckoutFormData, string]> = [
    ['firstName', 'First name'], ['lastName', 'Last name'], ['phone', 'Phone'], ['email', 'Email address'],
    ['shipping_address', 'Street address'], ['shipping_city', 'Town / city'], ['shipping_postcode', 'Postcode'],
  ];
  const palletDelivery = needsPalletwaysContact(form, option);
  if (palletDelivery) required.push(['shipping_county', 'County']);
  if (!form.billingSameAsShipping) required.push(['address', 'Billing street address'], ['city', 'Billing town / city'], ['postcode', 'Billing postcode']);
  for (const [field, label] of required) {
    if (!String(form[field] ?? '').trim()) errors[field] = `${label} is required.`;
  }
  if (!errors.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email?.trim() || '')) errors.email = 'Enter a valid email address.';
  if (palletDelivery && !errors.phone) {
    const phone = form.phone.trim();
    const digits = phone.replace(/\D/g, '');
    if (!/^\+?[0-9 ().-]+$/.test(phone) || digits.length < 7 || digits.length > 15 || !/[1-9]/.test(digits)) {
      errors.phone = 'Enter a valid delivery phone number with 7 to 15 digits.';
    }
  }
  const normalized = normalizeCheckoutForm(form);
  const company = normalized.shipping_company_name;
  if (company && (company.length > 255 || /[\p{Cc}\p{Zl}\p{Zp}]/u.test(company))) {
    errors.shipping_company_name = 'Enter a company name on one line, up to 255 characters.';
  }
  for (const field of (form.billingSameAsShipping ? ['shipping_postcode'] : ['shipping_postcode', 'postcode']) as Array<'shipping_postcode' | 'postcode'>) {
    if (!errors[field] && !/^(GIR 0AA|[A-PR-UWYZ][A-HK-Y]?\d[A-Z\d]? \d[ABD-HJLNP-UW-Z]{2})$/i.test(normalized[field] || '')) {
      errors[field] = 'Enter a valid UK postcode, for example SW1A 1AA.';
    }
  }
  return errors;
}
