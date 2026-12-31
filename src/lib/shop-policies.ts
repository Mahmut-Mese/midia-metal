// UK quotes are calculated for the basket and postcode in ShippingController.
// A collection option is not a zero-cost delivery tariff.
export const deliveryText = "UK delivery options and charges depend on your basket and postcode. Check availability at checkout.";

export function checkoutShippingService() {
  return {
    "@type": "ShippingService",
    name: "UK delivery",
    description: deliveryText,
    fulfillmentType: "https://schema.org/FulfillmentTypeDelivery",
    shippingConditions: {
      "@type": "ShippingConditions",
      shippingDestination: { "@type": "DefinedRegion", addressCountry: "GB" },
    },
  };
}

// Match the published standard policy, including its scope. An edited or
// unavailable policy must not leave an old return window in search results.
export function standardReturnDays(policyText: string): number | undefined {
  const text = policyText.replace(/\s+/g, " ").trim();
  const match = text.match(/\bWe accept returns of standard non-custom products within (\d{1,3}) days of delivery, provided they are unused and in original condition\./i);
  if (!match || !text.includes("For standard returns, customers are responsible for return shipping unless the item was defective or incorrectly sent.")) return undefined;
  const days = Number(match[1]);
  return days > 0 ? days : undefined;
}

export function standardReturnsApply(product: {
  name?: string;
  price_on_request?: boolean;
  specifications?: Record<string, unknown> | null;
}) {
  if (product.price_on_request) return false;
  const facts = product.specifications ?? {};
  const exception = /\b(?:special[- ]order|made[- ]to[- ](?:order|measure)|custom[- ](?:made|fabricated|cut)|bespoke|cut[- ]to[- ]size|non[- ]returnable)\b/i;
  return !exception.test(product.name ?? "") && !Object.entries(facts).some(([key, value]) =>
    /^(?:returns?|return policy|return window|returnable)$/i.test(key.trim()) || exception.test(key + " " + String(value)),
  );
}

export function merchantReturnPolicy(url: string, days?: number) {
  const link = new URL("/returns-policy", url).href;
  return {
    "@type": "MerchantReturnPolicy",
    merchantReturnLink: link,
    ...(days && Number.isInteger(days) && days > 0 ? {
      applicableCountry: "GB",
      returnPolicyCategory: "https://schema.org/MerchantReturnFiniteReturnWindow",
      merchantReturnDays: days,
      returnFees: "https://schema.org/ReturnFeesCustomerResponsibility",
      itemCondition: "https://schema.org/NewCondition",
    } : {}),
  };
}
