// Optional GA4 bridge. No tag loader, network fallback or event queue. Never pass
// the current URL, arbitrary form fields or transaction data to the provider.
const origin = "https://midiametal.com";
const preference = "midia_analytics_v1";
let storageFailed = false;

function destination(): string | undefined {
  const id = import.meta.env.PUBLIC_GA4_MEASUREMENT_ID;
  if (typeof window !== "undefined" && import.meta.env.PROD &&
      import.meta.env.PUBLIC_SITE_ANALYTICS === "enabled" && window.location.origin === origin &&
      typeof id === "string" && /^G-[A-Z0-9]{6,20}$/.test(id)) return id;
  return undefined;
}

export function analyticsAvailable() {
  return !!destination();
}

export function analyticsAccepted() {
  try {
    return !storageFailed && analyticsAvailable() && localStorage.getItem(preference) === "granted";
  } catch { return false; }
}

export function chooseAnalytics(accepted: boolean) {
  if (!analyticsAvailable()) return;
  try {
    localStorage.setItem(preference, accepted ? "granted" : "declined");
    storageFailed = false;
    if (accepted) pageView();
  } catch { storageFailed = true; }
}

const publicPages = new Map([
  ["/", "home"], ["/about", "about"], ["/faq", "faq"], ["/contact", "contact"],
  ["/get-a-quote", "quote"], ["/shop", "shop"], ["/services", "services"],
  ["/blog", "blog"], ["/portfolio", "portfolio"],
]);

function currentPage() {
  const path = window.location.pathname.replace(/\/$/, "") || "/";
  const href = document.querySelector<HTMLLinkElement>('link[rel="canonical"]')?.href;
  const canonical = href && new URL(href);
  if (!canonical || canonical.origin !== origin || canonical.pathname !== path) return undefined;
  let type = publicPages.get(path);
  if (/^\/shop\/[a-z0-9-]+$/i.test(path)) type = "product";
  if (/^\/shop\/category\/[a-z0-9-]+$/i.test(path)) type = "category";
  if (/^\/services\/[a-z0-9-]+$/i.test(path)) type = "service";
  if (/^\/blog\/[a-z0-9-]+$/i.test(path)) type = "article";
  if (/^\/portfolio\/[a-z0-9-]+$/i.test(path)) type = "project";
  return type ? { page_location: origin + path, page_title: type, page_type: type } : undefined;
}

type Measurement =
  | { name: "page_view" | "phone_click" }
  | { name: "lead_start" | "generate_lead"; form: "quote" | "contact"; canopy?: boolean }
  | { name: "add_to_cart"; id: number; quantity: number }
  | { name: "select_item"; guide: "sheet" | "filter"; id: number };
type Tag = (command: "event", name: Measurement["name"], params: Record<string, unknown>) => void;

function send(event: Measurement): boolean {
  try {
    if (!analyticsAccepted()) return false;
    const page = currentPage();
    const tag = (window as Window & { gtag?: Tag }).gtag;
    if (!page || typeof tag !== "function") return false;
    const params: Record<string, unknown> = { ...page, page_referrer: "", send_to: destination() };
    if ("form" in event) {
      if (event.form !== page.page_type) return false;
      params.lead_type = event.form;
      if (event.form === "quote" && event.canopy) {
        params.service_type = "canopy_installation";
        const query = new URLSearchParams(window.location.search);
        const from = query.get("from");
        if (query.get("service") === "canopy-installation" && (from === "project" || from === "service")) {
          params.quote_entry = from;
        }
      }
    } else if (event.name === "select_item") {
      const slug = event.guide === "sheet" ? "stainless-steel-sheet-430-grade" : "baffle-filters";
      if (page.page_location !== origin + "/shop/category/" + slug ||
          !Number.isSafeInteger(event.id) || event.id < 1) return false;
      params.item_list_id = event.guide + "_guide";
      params.items = [{ item_id: String(event.id) }];
    } else if (event.name === "add_to_cart") {
      if (page.page_type !== "product" || !Number.isSafeInteger(event.id) || event.id < 1 ||
          !Number.isSafeInteger(event.quantity) || event.quantity < 1) return false;
      params.items = [{ item_id: String(event.id), quantity: event.quantity }];
    }
    tag("event", event.name, params);
    return true;
  } catch { return false; } // A blocked or broken tag cannot interrupt a successful action.
}

export function trackLead(form: "quote" | "contact", canopy = false) {
  send({ name: "generate_lead", form, canopy });
}

export function trackBasket(id: number, quantity: number) {
  send({ name: "add_to_cart", id, quantity });
}

// The banner persists across Astro transitions. The main element and form do not.
const viewed = new WeakSet<Element>();
const started = new WeakSet<Element>();
function pageView() {
  if (!analyticsAccepted()) return;
  const main = document.getElementById("main-content");
  if (main && !viewed.has(main) && send({ name: "page_view" })) viewed.add(main);
}

export function attachMeasurement() {
  if (!analyticsAvailable()) return undefined;
  const onClick = (event: MouseEvent) => {
    if (!analyticsAccepted() || !(event.target instanceof Element)) return;
    const link = event.target.closest<HTMLAnchorElement>("a");
    if (link?.protocol === "tel:") send({ name: "phone_click" });
    const guide = link?.dataset.buyingGuide;
    if (guide === "sheet" || guide === "filter") {
      send({ name: "select_item", guide, id: Number(link?.dataset.productId) });
    }
  };
  const onInput = (event: Event) => {
    if (!analyticsAccepted() || !(event.target instanceof Element)) return;
    const form = event.target.closest<HTMLFormElement>("form[data-lead]");
    const type = form?.dataset.lead;
    if (form && (type === "quote" || type === "contact") && !started.has(form) &&
        send({ name: "lead_start", form: type })) started.add(form);
  };
  pageView();
  document.addEventListener("astro:page-load", pageView);
  window.addEventListener("midia:analytics-ready", pageView);
  document.addEventListener("click", onClick);
  document.addEventListener("input", onInput);
  return () => {
    document.removeEventListener("astro:page-load", pageView);
    window.removeEventListener("midia:analytics-ready", pageView);
    document.removeEventListener("click", onClick);
    document.removeEventListener("input", onInput);
  };
}
