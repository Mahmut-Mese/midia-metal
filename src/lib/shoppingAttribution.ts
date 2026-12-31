// Version consent separately from the former general cookie notice.
const preference = "midia_cookie_consent";
const click = "midia_shopping_visit";
const consent = "shopping-v1";
const validId = /^[A-Za-z0-9_-]{1,256}$/;

export function shoppingAccepted() {
  try { return localStorage.getItem(preference) === consent; }
  catch { return false; }
}

export function needsConsent() {
  try {
    const current = localStorage.getItem(preference);
    return current !== consent && current !== "declined";
  } catch { return false; }
}

export function chooseConsent(accepted: boolean) {
  try {
    localStorage.setItem(preference, accepted ? consent : "declined");
    if (accepted) captureShopping();
    else sessionStorage.removeItem(click);
  } catch { /* Private browsing may block storage. */ }
}

export function captureShopping() {
  try {
    if (localStorage.getItem(preference) !== consent) {
      sessionStorage.removeItem(click);
      return;
    }
    const query = new URLSearchParams(window.location.search);
    const id = query.get("gclid") || "";
    const medium = query.get("utm_medium");
    const campaign = query.get("utm_campaign");
    const google = query.get("utm_source") === "google";
    const free = google && medium === "organic" && campaign === "free_listings";
    const paid = google && medium === "cpc" && campaign === "shopping";
    if (!free && !paid) {
      if (id || query.has("utm_source")) sessionStorage.removeItem(click);
      return;
    }
    const gclid = validId.test(id) ? id : undefined;
    sessionStorage.setItem(click, JSON.stringify({ source: paid || gclid ? "google_ads_shopping" : "google_free", gclid, time: Date.now() }));
  } catch { /* Measurement is optional. */ }
}

export function shoppingAttribution() {
  try {
    if (localStorage.getItem(preference) !== consent) return undefined;
    const visit = JSON.parse(sessionStorage.getItem(click) || "null");
    if (!visit || !Number.isFinite(visit.time) || Date.now() - visit.time > 86400000 ||
        !["google_free", "google_ads_shopping"].includes(visit.source)) return undefined;
    return { consent: true, source: visit.source, gclid: validId.test(visit.gclid || "") ? visit.gclid : undefined };
  } catch { return undefined; }
}
