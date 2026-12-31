import { checkoutShippingService, merchantReturnPolicy } from "./shop-policies";
import { normalizeMediaUrl } from "./media";
import { getGoogleMapsSearchUrl } from "./contact-map";

export const DEFAULT_SITE_NAME = "Midia Metal";

export function organisationId(url: string) {
  return new URL("/#organization", url).href;
}

export function publicByline(name: string | undefined, publisher: string) {
  const value = name?.trim();
  if (!value || /^(admin|midia (?:m )?metal)$/i.test(value) || value.toLowerCase() === publisher.toLowerCase()) {
    return { "@type": "Organization", name: publisher };
  }
  return { "@type": "Person", name: value };
}

const NAMED_ENTITIES: Record<string, string> = {
  amp: "&", lt: "<", gt: ">", quot: '"', apos: "'", nbsp: " ", pound: "£", euro: "€",
  ndash: "–", mdash: "—", hellip: "…", lsquo: "‘", rsquo: "’", ldquo: "“", rdquo: "”",
  times: "×", deg: "°", copy: "©", reg: "®", trade: "™", bull: "•", middot: "·",
};

/** Decode HTML character references so structured data carries plain text. */
export function decodeHtmlEntities(input: string = ""): string {
  return input.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (match, entity: string) => {
    if (entity[0] === "#") {
      const code = entity[1] === "x" || entity[1] === "X" ? parseInt(entity.slice(2), 16) : parseInt(entity.slice(1), 10);
      return Number.isFinite(code) && code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : match;
    }
    return NAMED_ENTITIES[entity.toLowerCase()] ?? match;
  });
}

export function stripHtml(input: string = ""): string {
  return decodeHtmlEntities(
    input
      .replace(/<style[\s\S]*?<\/style>/gi, " ")
      .replace(/<script[\s\S]*?<\/script>/gi, " ")
      .replace(/<[^>]+>/g, " "),
  )
    .replace(/\s+/g, " ")
    .trim();
}

export function truncateText(input: string = "", maxLength: number = 160): string {
  const normalized = input.trim();
  if (normalized.length <= maxLength) {
    return normalized;
  }

  return `${normalized.slice(0, Math.max(0, maxLength - 1)).trim()}…`;
}

export function absoluteUrl(pathOrUrl: string = ""): string {
  if (!pathOrUrl) {
    return typeof window !== "undefined" ? window.location.href : "";
  }

  if (/^https?:\/\//i.test(pathOrUrl)) {
    return pathOrUrl;
  }

  if (typeof window === "undefined") {
    return pathOrUrl;
  }

  return new URL(pathOrUrl.startsWith("/") ? pathOrUrl : `/${pathOrUrl}`, window.location.origin).toString();
}

/** Resolve a site-relative media path against an absolute page URL; schema.org needs absolute URLs. */
export function absoluteFrom(pathOrUrl: string, base: string): string {
  try {
    return new URL(pathOrUrl, base).href;
  } catch {
    return pathOrUrl;
  }
}

export function buildSeoTitle(title: string, siteName: string = DEFAULT_SITE_NAME): string {
  if (!title) {
    return siteName;
  }

  return title.toLowerCase().includes(siteName.toLowerCase()) ? title : `${title} | ${siteName}`;
}

export function productSearchMetadata(product: {
  name?: string;
  search_title?: string | null;
  meta_description?: string | null;
  description?: string | null;
} | null, siteName: string = DEFAULT_SITE_NAME) {
  const name = product?.name?.trim() || "Product";
  return {
    title: product?.search_title?.trim() || name,
    description: product?.meta_description?.trim() || truncateText(
      stripHtml(product?.description || "") || `View details for ${name} from ${siteName}.`, 155,
    ),
  };
}

export function buildBreadcrumbJsonLd(items: Array<{ name: string; url: string }>) {
  return {
    "@context": "https://schema.org",
    "@type": "BreadcrumbList",
    itemListElement: items.map((item, index) => ({
      "@type": "ListItem",
      position: index + 1,
      name: item.name,
      item: item.url,
    })),
  };
}

const UK_POSTCODE = /\b([A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2})\b/i;

/**
 * Turn a one-line UK address ("Unit 8A Cromwell Centre, Hainaut Business Park, ILFORD, IG6 3UG")
 * into a PostalAddress. Returns null when no postcode can be found, so callers can omit it.
 */
export function parseUkPostalAddress(address: string | undefined | null) {
  const parts = (address || "").split(/[,\n]/).map((part) => part.trim()).filter(Boolean);
  const postcodeIndex = parts.findIndex((part) => UK_POSTCODE.test(part));
  if (postcodeIndex < 0) return null;
  const postalCode = parts[postcodeIndex].match(UK_POSTCODE)![1].toUpperCase().replace(/\s*(\d[A-Z]{2})$/, " $1");
  const beforePostcode = parts[postcodeIndex].replace(UK_POSTCODE, "").trim();
  const lines = [...parts.slice(0, postcodeIndex), ...(beforePostcode ? [beforePostcode] : [])];
  const locality = lines.length > 1 ? lines.pop()! : undefined;
  const titleCase = (value: string) => value === value.toUpperCase()
    ? value.toLowerCase().replace(/\b[a-z]/g, (letter) => letter.toUpperCase())
    : value;
  return {
    "@type": "PostalAddress",
    ...(lines.length ? { streetAddress: lines.join(", ") } : {}),
    ...(locality ? { addressLocality: titleCase(locality) } : {}),
    postalCode,
    addressCountry: "GB",
  };
}

const DAY_ORDER = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];

function dayIndex(token: string): number {
  const value = token.trim().toLowerCase();
  return value.length < 3 ? -1 : DAY_ORDER.findIndex((day) => day.toLowerCase().startsWith(value) || (day === "Wednesday" && value === "weds"));
}

function to24h(token: string): string | null {
  const match = token.trim().match(/^(\d{1,2})(?:[:.](\d{2}))?\s*(am|pm)?$/i);
  if (!match) return null;
  let hours = Number(match[1]);
  const minutes = match[2] ? Number(match[2]) : 0;
  const meridiem = match[3]?.toLowerCase();
  if (meridiem && (hours < 1 || hours > 12)) return null;
  if (meridiem === "pm" && hours < 12) hours += 12;
  if (meridiem === "am" && hours === 12) hours = 0;
  if (hours > 24 || minutes > 59 || (hours === 24 && minutes !== 0)) return null;
  return `${String(hours).padStart(2, "0")}:${String(minutes).padStart(2, "0")}`;
}

/**
 * Parse the footer's free-text hours ("Mon-Fri: 9 AM — 6 PM\nSaturday: 9 AM — 4 PM\nSunday: Closed")
 * into OpeningHoursSpecification nodes. Lines that cannot be read are skipped, never guessed.
 */
export function parseOpeningHours(text: string | undefined | null) {
  const specs: Array<Record<string, unknown>> = [];
  for (const line of (text || "").split(/\n|;/)) {
    const match = line.match(/^\s*([A-Za-z]+)(?:\s*(?:[-–—]|\bto\b)\s*([A-Za-z]+))?\s*:\s*(.+)$/i);
    if (!match) continue;
    const start = dayIndex(match[1]);
    const end = match[2] ? dayIndex(match[2]) : start;
    if (start < 0 || end < start) continue;
    if (/closed/i.test(match[3])) continue;
    const times = match[3].split(/\s*[-–—]\s*|\s+to\s+/i);
    if (times.length !== 2) continue;
    const opens = to24h(times[0]);
    const closes = to24h(times[1]);
    if (!opens || !closes) continue;
    specs.push({
      "@type": "OpeningHoursSpecification",
      dayOfWeek: DAY_ORDER.slice(start, end + 1).map((day) => `https://schema.org/${day}`),
      opens,
      closes,
    });
  }
  return specs;
}

export function buildOrganizationJsonLd({
  name = DEFAULT_SITE_NAME,
  url,
  logo,
  image,
  description,
  email,
  telephone,
  address,
  openingHours,
  legalName,
  alternateName = [],
  companyNumber,
  areaServed,
  mapUrl,
  sameAs = [],
}: {
  name?: string;
  url: string;
  logo?: string;
  image?: string;
  description?: string;
  email?: string;
  telephone?: string;
  address?: string;
  openingHours?: string;
  legalName?: string;
  alternateName?: string[];
  companyNumber?: string;
  areaServed?: string;
  mapUrl?: string;
  sameAs?: string[];
}) {
  const postalAddress = parseUkPostalAddress(address);
  const hours = parseOpeningHours(openingHours);
  const names = [...new Set(alternateName.map((value) => value.trim()).filter((value) => value && value !== name))];
  // Only real profile pages count: an https URL with a path (a bare "https://www.facebook.com/" is a placeholder).
  const profiles = [...new Set(sameAs.map((value) => value.trim()).filter((value) => {
    try {
      const parsed = new URL(value);
      return parsed.protocol === "https:" && parsed.pathname.replace(/\/+$/, "").length > 1;
    } catch {
      return false;
    }
  }))];
  return {
    "@context": "https://schema.org",
    "@type": "LocalBusiness",
    "@id": organisationId(url),
    name,
    ...(legalName?.trim() ? { legalName: legalName.trim() } : {}),
    ...(names.length ? { alternateName: names } : {}),
    url,
    ...(logo ? { logo } : {}),
    ...(image || logo ? { image: image || logo } : {}),
    ...(description ? { description } : {}),
    ...(email ? { email } : {}),
    ...(telephone ? { telephone } : {}),
    ...(postalAddress ? { address: postalAddress } : address ? { address } : {}),
    ...(mapUrl ? { hasMap: mapUrl } : {}),
    ...(hours.length ? { openingHoursSpecification: hours } : {}),
    ...(areaServed?.trim() ? { areaServed: areaServed.trim() } : {}),
    ...(companyNumber?.trim() ? {
      identifier: { "@type": "PropertyValue", propertyID: "Companies House company number", value: companyNumber.trim() },
    } : {}),
    ...(telephone || email ? {
      contactPoint: {
        "@type": "ContactPoint",
        contactType: "sales",
        ...(telephone ? { telephone } : {}),
        ...(email ? { email } : {}),
        areaServed: "GB",
        availableLanguage: "en-GB",
      },
    } : {}),
    ...(profiles.length > 0 ? { sameAs: profiles } : {}),
  };
}

/**
 * Build the business node from saved site settings so the homepage, About and Contact pages agree.
 * Every value comes from settings; an empty setting leaves its field out.
 */
export function buildBusinessJsonLdFromSettings(settings: Record<string, string | undefined>, siteUrl: string) {
  const value = (key: string) => (settings[key] || "").trim();
  const absolute = (path: string) => (path ? new URL(normalizeMediaUrl(path), siteUrl).href : undefined);
  const name = value("site_name") || DEFAULT_SITE_NAME;
  const profiles = value("business_profile_urls").split(/\s+/);
  // Prefer the configured public listing. Never put an iframe URL or API key in hasMap.
  const listing = profiles.find(profile => /^https:\/\/(?:www\.)?google\.(?:com|co\.uk)\/maps\?cid=\d+$/i.test(profile));
  const business = buildOrganizationJsonLd({
    name,
    url: new URL("/", siteUrl).href,
    logo: absolute(value("site_logo") || "/logo.png"),
    email: value("contact_email") || undefined,
    telephone: value("contact_phone") || value("contact_mobile") || undefined,
    address: value("contact_address") || undefined,
    openingHours: value("footer_working_hours") || undefined,
    legalName: value("business_legal_name") || undefined,
    alternateName: value("business_alternate_names").split(/[,\n]/),
    companyNumber: value("business_company_number") || undefined,
    areaServed: value("business_area_served") || undefined,
    mapUrl: listing || getGoogleMapsSearchUrl(value("contact_address")) || undefined,
    sameAs: [
      ...["social_facebook", "social_instagram", "social_twitter", "social_tiktok"].map(value),
      ...profiles,
    ],
  });
  return {
    ...business,
    hasShippingService: checkoutShippingService(),
    ...(value("returns_refunds_content") ? { hasMerchantReturnPolicy: merchantReturnPolicy(siteUrl) } : {}),
  };
}

export function priceToNumber(price: string | number | null | undefined): number | null {
  if (typeof price === "number") {
    return Number.isFinite(price) ? price : null;
  }

  if (typeof price !== "string") {
    return null;
  }

  const numeric = parseFloat(price.replace(/[^\d.-]/g, ""));
  return Number.isFinite(numeric) ? numeric : null;
}

// --- Structured Data Builders for SEO ---

/**
 * Build Product JSON-LD schema for product detail pages.
 * Required for Google rich product snippets and Merchant Center.
 */
export function buildProductJsonLd({
  name,
  description,
  image,
  sku,
  url,
  price,
  priceCurrency = "GBP",
  availability,
  brand,
  mpn,
  gtin,
  returnDays,
  offerUrl = url,
  sellerName = DEFAULT_SITE_NAME,
  ratingValue,
  reviewCount,
  images = [],
  quantityPrices = [],
  reviews = [],
}: {
  name: string;
  description?: string;
  image?: string;
  /** Every product photo, main image first; absolute URLs. */
  images?: string[];
  /** Unit prices that apply from a minimum order quantity, e.g. bulk tiers. */
  quantityPrices?: Array<{ price: number; minQuantity: number; maxQuantity?: number | null }>;
  /** Reviews visible on the page. */
  reviews?: Array<{ author?: string; rating: number; body?: string; datePublished?: string }>;
  sku?: string;
  url: string;
  price: string | number | null;
  priceCurrency?: string;
  availability?: string;
  brand?: string;
  mpn?: string;
  gtin?: string;
  returnDays?: number;
  offerUrl?: string;
  sellerName?: string;
  ratingValue?: number;
  reviewCount?: number;
}) {
  const numericPrice = price === null ? null : priceToNumber(price);
  const allImages = [...new Set([image, ...images].filter((value): value is string => Boolean(value)))];
  const tiers = numericPrice === null ? [] : quantityPrices
    .filter((tier) => Number.isFinite(tier.price) && tier.price >= 0 && Number.isInteger(tier.minQuantity) && tier.minQuantity >= 1)
    .sort((a, b) => a.minQuantity - b.minQuantity);
  const visibleReviews = reviews.filter((review) => Number.isFinite(review.rating) && review.rating >= 1 && review.rating <= 5);
  const jsonLd: Record<string, any> = {
    "@context": "https://schema.org",
    "@type": "Product",
    "@id": url + "#product",
    url,
    name,
    ...(description ? { description: truncateText(stripHtml(description), 5000) } : {}),
    ...(allImages.length === 1 ? { image: allImages[0] } : allImages.length > 1 ? { image: allImages } : {}),
    ...(sku ? { sku } : {}),
    ...(brand?.trim() ? { brand: { "@type": "Brand", name: brand.trim() } } : {}),
    ...(mpn?.trim() ? { mpn: mpn.trim() } : {}),
    ...(gtin ? { ["gtin" + gtin.length]: gtin } : {}),
    ...(numericPrice !== null && numericPrice > 0 ? { offers: {
      "@type": "Offer",
      url: offerUrl,
      priceCurrency,
      price: numericPrice.toFixed(2),
      ...(availability ? { availability } : {}),
      itemCondition: "https://schema.org/NewCondition",
      ...(tiers.length ? {
        priceSpecification: tiers.map((tier) => ({
          "@type": "UnitPriceSpecification",
          price: tier.price.toFixed(2),
          priceCurrency,
          eligibleQuantity: {
            "@type": "QuantitativeValue",
            minValue: tier.minQuantity,
            ...(tier.maxQuantity ? { maxValue: tier.maxQuantity } : {}),
            unitCode: "C62",
          },
        })),
      } : {}),
      ...(returnDays ? { hasMerchantReturnPolicy: merchantReturnPolicy(url, returnDays) } : {}),
      seller: { "@type": "Organization", "@id": organisationId(url), name: sellerName, hasShippingService: checkoutShippingService() },
    } } : {}),
  };

  if (visibleReviews.length > 0) {
    const namedReviews = visibleReviews.filter((review) => review.author?.trim());
    if (namedReviews.length) {
      jsonLd.review = namedReviews.map((review) => ({
        "@type": "Review",
        reviewRating: { "@type": "Rating", ratingValue: review.rating, bestRating: 5, worstRating: 1 },
        author: { "@type": "Person", name: review.author!.trim() },
        ...(review.body?.trim() ? { reviewBody: truncateText(stripHtml(review.body), 1000) } : {}),
        ...(review.datePublished ? { datePublished: review.datePublished } : {}),
      }));
    }
    const average = visibleReviews.reduce((sum, review) => sum + review.rating, 0) / visibleReviews.length;
    jsonLd.aggregateRating = {
      "@type": "AggregateRating",
      ratingValue: Math.round(average * 10) / 10,
      reviewCount: visibleReviews.length,
      bestRating: 5,
      worstRating: 1,
    };
  } else if (ratingValue && reviewCount && reviewCount > 0) {
    jsonLd.aggregateRating = {
      "@type": "AggregateRating",
      ratingValue,
      reviewCount,
    };
  }

  return jsonLd;
}

/**
 * Build BlogPosting JSON-LD schema for blog detail pages.
 * Enables rich results with date, author, and image in search.
 */
export function buildBlogPostingJsonLd({
  headline,
  description,
  image,
  datePublished,
  dateModified,
  authorName,
  url,
  publisherName = DEFAULT_SITE_NAME,
  publisherLogo,
}: {
  headline: string;
  description?: string;
  image?: string;
  datePublished?: string;
  dateModified?: string;
  authorName?: string;
  url: string;
  publisherName?: string;
  publisherLogo?: string;
}) {
  const author = publicByline(authorName, publisherName);
  return {
    "@context": "https://schema.org",
    "@type": "BlogPosting",
    "@id": `${url}#article`,
    mainEntityOfPage: { "@type": "WebPage", "@id": url },
    headline,
    ...(description ? { description: truncateText(stripHtml(description), 300) } : {}),
    ...(image ? { image: absoluteFrom(image, url) } : {}),
    ...(datePublished ? { datePublished } : {}),
    ...(dateModified ? { dateModified } : { ...(datePublished ? { dateModified: datePublished } : {}) }),
    author: author["@type"] === "Organization" ? { ...author, "@id": organisationId(url) } : author,
    url,
    publisher: {
      "@type": "Organization",
      "@id": organisationId(url),
      name: publisherName,
      ...(publisherLogo ? { logo: { "@type": "ImageObject", url: publisherLogo } } : {}),
    },
  };
}

/**
 * Build ItemList JSON-LD schema for list/collection pages.
 * Helps Google understand page structure for blog lists, product lists, portfolio lists.
 */
export function buildItemListJsonLd({
  name,
  description,
  url,
  items,
}: {
  name?: string;
  description?: string;
  url?: string;
  items: Array<{ url: string; name?: string }>;
}) {
  return {
    "@context": "https://schema.org",
    "@type": "CollectionPage",
    ...(name ? { name } : {}),
    ...(description ? { description } : {}),
    ...(url ? { url } : {}),
    mainEntity: {
      "@type": "ItemList",
      numberOfItems: items.length,
      itemListElement: items.map((item, index) => ({
        "@type": "ListItem",
        position: index + 1,
        url: item.url,
        ...(item.name ? { name: item.name } : {}),
      })),
    },
  };
}

/**
 * Build FAQPage JSON-LD schema for FAQ pages.
 * Google retired FAQ rich results in 2026; the markup still helps other search and AI systems read
 * the answers. Keep the machine-readable questions aligned with the visible answers.
 */
export function buildFaqPageJsonLd(faqs: Array<{ question: string; answer: string }>) {
  return {
    "@context": "https://schema.org",
    "@type": "FAQPage",
    mainEntity: faqs.map((faq) => ({
      "@type": "Question",
      name: faq.question,
      acceptedAnswer: {
        "@type": "Answer",
        text: stripHtml(faq.answer),
      },
    })),
  };
}

/**
 * Build Service JSON-LD schema for service detail pages.
 */
export function buildServiceJsonLd({
  name,
  description,
  image,
  url,
  providerName = DEFAULT_SITE_NAME,
  areaServed,
}: {
  name: string;
  description?: string;
  image?: string;
  url: string;
  providerName?: string;
  areaServed?: string;
}) {
  return {
    "@context": "https://schema.org",
    "@type": "Service",
    "@id": `${url}#service`,
    name,
    serviceType: name,
    ...(description ? { description: truncateText(stripHtml(description), 300) } : {}),
    ...(image ? { image: absoluteFrom(image, url) } : {}),
    ...(areaServed?.trim() ? { areaServed: areaServed.trim() } : {}),
    url,
    provider: { "@type": "Organization", "@id": organisationId(url), name: providerName },
  };
}
