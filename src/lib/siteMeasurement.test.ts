import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { analyticsAccepted, analyticsAvailable, attachMeasurement, chooseAnalytics, trackBasket, trackLead } from "./siteMeasurement";
import { chooseConsent } from "./shoppingAttribution";

const tag = vi.fn();
const destination = "G-" + "X".repeat(10);
const origin = "https://midiametal.com";
let detach: (() => void) | undefined;
function visit(path: string, host = origin) {
  vi.stubGlobal("location", new URL(path + "?email=private&gclid=private#private", host));
  document.head.innerHTML = '<title>private</title><link rel="canonical" />';
  document.querySelector("link")!.href = host + path;
  document.body.innerHTML = '<main id="main-content"><a href="tel:12345"><span>Call us</span></a></main>';
  document.querySelector("a")!.onclick = event => event.preventDefault();
  document.dispatchEvent(new Event("astro:page-load"));
}
beforeEach(() => {
  tag.mockReset();
  vi.stubEnv("PROD", true);
  vi.stubEnv("PUBLIC_SITE_ANALYTICS", "enabled");
  vi.stubEnv("PUBLIC_GA4_MEASUREMENT_ID", destination);
  vi.stubGlobal("gtag", tag);
  visit("/contact");
});
afterEach(() => {
  detach?.();
  detach = undefined;
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  localStorage.clear();
  sessionStorage.clear();
  document.head.innerHTML = "";
  document.body.innerHTML = "";
});

it("stays off on QA, dev, wrong destinations and absent site opt-in even with saved permission", () => {
  localStorage.setItem("midia_analytics_v1", "granted");
  for (const host of ["https://test.midiametal.com", "http://localhost:4321", "http://midiametal.com"]) {
    visit("/contact", host);
    expect(analyticsAvailable()).toBe(false);
    expect(attachMeasurement()).toBeUndefined();
    trackLead("contact");
  }
  visit("/contact");
  vi.stubEnv("PROD", false);
  trackLead("contact");
  vi.stubEnv("PROD", true);
  vi.stubEnv("PUBLIC_SITE_ANALYTICS", undefined);
  trackLead("contact");
  vi.stubEnv("PUBLIC_SITE_ANALYTICS", "enabled");
  vi.stubEnv("PUBLIC_GA4_MEASUREMENT_ID", "invalid");
  trackLead("contact");
  expect(tag).not.toHaveBeenCalled();
});

it("requires separate consent and deduplicates hydration and navigation without sending raw URLs or phone numbers", () => {
  chooseConsent(true);
  detach = attachMeasurement();
  trackLead("contact");
  expect(tag).not.toHaveBeenCalled();
  chooseAnalytics(true);
  document.dispatchEvent(new Event("astro:page-load"));
  window.dispatchEvent(new Event("midia:analytics-ready"));
  document.querySelector("span")!.click();
  trackLead("contact");
  visit("/get-a-quote");
  const form = document.createElement("form");
  form.dataset.lead = "quote";
  form.innerHTML = '<input value="private" />';
  document.body.append(form);
  for (let i = 0; i < 3; i++) form.querySelector("input")!.dispatchEvent(new Event("input", { bubbles: true }));
  trackLead("quote");
  expect(tag.mock.calls.map(call => call[1])).toEqual([
    "page_view", "phone_click", "generate_lead", "page_view", "lead_start", "generate_lead",
  ]);
  expect(tag).toHaveBeenLastCalledWith("event", "generate_lead", {
    send_to: destination, page_location: origin + "/get-a-quote", page_referrer: "",
    page_type: "quote", page_title: "quote", lead_type: "quote",
  });
  expect(JSON.stringify(tag.mock.calls)).not.toMatch(/private|12345|gclid/);
  tag.mockClear();
  chooseAnalytics(false);
  visit("/contact");
  trackLead("contact");
  document.querySelector("span")!.click();
  expect(tag).not.toHaveBeenCalled();
});

it("requires a matching public canonical and current consent on every event", () => {
  chooseAnalytics(true);
  detach = attachMeasurement();
  tag.mockClear();
  for (const path of ["/cart", "/checkout", "/payment", "/thank-you", "/account", "/admin",
    "/login", "/reset-password", "/unexpected", "/shop/abc%40example.com"]) {
    visit(path);
    document.querySelector("span")!.click();
    trackLead("quote");
    trackBasket(7, 1);
  }
  document.querySelector("link")!.remove();
  vi.stubGlobal("location", new URL(origin + "/contact"));
  trackLead("contact");
  document.head.innerHTML = '<link rel="canonical" href="https://midiametal.com/about">';
  trackLead("contact");
  localStorage.clear(); // e.g. revocation in a different tab
  visit("/contact");
  trackLead("contact");
  expect(tag).not.toHaveBeenCalled();
});

it("uses approved guide names and numeric product facts, without option query strings", () => {
  visit("/shop/category/baffle-filters");
  chooseAnalytics(true);
  detach = attachMeasurement();
  const link = document.createElement("a");
  link.href = "/shop/baffle-filter?option.Size=private";
  document.body.append(link);
  link.dataset.productId = "58";
  link.dataset.buyingGuide = "filter";
  link.onclick = event => event.preventDefault();
  link.click();
  link.dataset.buyingGuide = "sheet";
  link.click();
  visit("/shop/baffle-filter");
  trackBasket(NaN, 4);
  trackBasket(58, -1);
  trackBasket(58, 2);
  expect(tag.mock.calls.map(call => call[1])).toEqual(["page_view", "select_item", "page_view", "add_to_cart"]);
  expect(tag.mock.calls[1][2]).toMatchObject({ item_list_id: "filter_guide", items: [{ item_id: "58" }] });
  expect(tag.mock.calls[3][2]).toMatchObject({ items: [{ item_id: "58", quantity: 2 }] });
  expect(JSON.stringify(tag.mock.calls)).not.toContain("private");
});

it("drops early actions and tolerates absent, late or blocked tags and denied storage", () => {
  vi.stubGlobal("gtag", undefined);
  chooseAnalytics(true);
  detach = attachMeasurement();
  trackLead("contact");
  vi.stubGlobal("gtag", tag);
  window.dispatchEvent(new Event("midia:analytics-ready"));
  expect(tag.mock.calls.map(call => call[1])).toEqual(["page_view"]);
  tag.mockImplementation(() => { throw Error("blocked"); });
  expect(() => trackLead("contact")).not.toThrow();
  vi.spyOn(Storage.prototype, "getItem").mockImplementation(() => { throw Error("blocked"); });
  expect(analyticsAccepted()).toBe(false);
  trackLead("contact");
  expect(tag).toHaveBeenCalledTimes(2);
});

it("limits canopy enquiry attribution to the two public entry routes", () => {
  visit("/get-a-quote");
  chooseAnalytics(true);
  for (const from of ["project", "service", "private"]) {
    vi.stubGlobal("location", new URL(origin + "/get-a-quote?service=canopy-installation&from=" + from));
    trackLead("quote", true);
    expect(tag.mock.calls.at(-1)?.[2]?.quote_entry).toBe(from === "private" ? undefined : from);
    trackLead("quote");
    expect(tag.mock.calls.at(-1)?.[2]).not.toHaveProperty("quote_entry");
  }
  expect(JSON.stringify(tag.mock.calls)).not.toContain("private");
});
