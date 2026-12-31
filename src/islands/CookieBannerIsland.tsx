import { useState, useEffect } from "react";

import { captureShopping, chooseConsent, needsConsent, shoppingAccepted } from "@/lib/shoppingAttribution";
import { analyticsAccepted, analyticsAvailable, attachMeasurement, chooseAnalytics } from "@/lib/siteMeasurement";

export default function CookieBannerIsland() {
  const [visible, setVisible] = useState(false);
  const [shopping, setShopping] = useState(false);
  const [analytics, setAnalytics] = useState(false);

  useEffect(() => {
    const detach = attachMeasurement();
    const open = () => {
      clearTimeout(timer);
      setShopping(shoppingAccepted());
      setAnalytics(analyticsAccepted());
      setVisible(true);
    };
    captureShopping();
    const timer = needsConsent() ? setTimeout(open, 1500) : undefined;
    document.addEventListener("astro:page-load", captureShopping);
    window.addEventListener("cookie-settings", open);
    return () => {
      clearTimeout(timer);
      detach?.();
      document.removeEventListener("astro:page-load", captureShopping);
      window.removeEventListener("cookie-settings", open);
    };
  }, []);

  const available = analyticsAvailable();
  const save = (allowShopping: boolean, allowAnalytics: boolean) => {
    chooseConsent(allowShopping);
    chooseAnalytics(allowAnalytics);
    setVisible(false);
  };
  const accept = () => save(true, true);
  const decline = () => save(false, false);

  if (!visible) return null;

  return (
    <div role="region" aria-label="Cookie preferences" data-cookie-banner className="fixed bottom-0 left-0 right-0 z-[200] p-2 md:p-6 animate-in slide-in-from-bottom duration-500">
      <div className="max-w-4xl mx-auto bg-[#10275c] text-white rounded-lg shadow-2xl p-3 md:p-6 max-h-[40svh] overflow-y-auto md:max-h-none flex flex-col md:flex-row items-start md:items-center gap-2 md:gap-4">
        <div className="flex items-start gap-3 shrink-0 md:flex-1 min-w-0">
          <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" className="hidden md:block w-6 h-6 flex-shrink-0 mt-0.5 text-orange"><path d="M12 2a2 2 0 0 0 2 2 2 2 0 0 1 2 2 2 2 0 0 0 4 0c1.1 0 2 .9 2 2a10 10 0 1 1-10-10Z" /><path d="M10 9h.01" /><path d="M15 15h.01" /><path d="M16 9h.01" /><path d="M7 14h.01" /></svg>
          <div>
            <p className="text-sm font-semibold mb-1">We use cookies</p>
            <p className="text-xs text-[#c1d4ed] leading-5">
              We use essential storage for your basket. With your permission we also
              remember Google Shopping visits in this tab and share the ad click ID,
              order reference, time and purchase value with Google Ads to measure sales.
              You can change your choice in Cookie settings. See our{" "}
              <a
                href="/privacy-policy"
                className="underline text-white hover:text-[#c1d4ed]"
              >
                Privacy Policy
              </a>
              .
            </p>
            {available && (
              <div className="text-xs mt-2 space-y-2">
                <label className="flex items-start gap-2">
                  <input type="checkbox" checked={shopping} onChange={e => setShopping(e.target.checked)} />
                  Google Shopping sales attribution
                </label>
                <label className="flex items-start gap-2">
                  <input type="checkbox" checked={analytics} onChange={e => setAnalytics(e.target.checked)} />
                  Allow Google Analytics to measure public page visits, phone link clicks,
                  quote and contact form activity, product selections and basket additions.
                </label>
              </div>
            )}
          </div>
        </div>
        <div className={available ? "flex flex-wrap items-center gap-3 md:max-w-xs" : "flex items-center gap-3 flex-shrink-0"}>
          {available && (
            <button onClick={() => save(shopping, analytics)} className="text-xs border border-white rounded px-3 py-2">
              Save preferences
            </button>
          )}
          <button
            onClick={decline}
            className="text-xs text-[#c1d4ed] hover:text-white transition-colors px-3 py-2"
          >
            Decline
          </button>
          <button
            onClick={accept}
            className="text-xs font-semibold bg-orange text-white px-5 py-2.5 rounded hover:bg-orange-hover transition-colors"
          >
            Accept All
          </button>
          <button
            onClick={decline}
            className="text-[#c1d4ed] hover:text-white p-1"
            aria-label="Close"
          >
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className="w-4 h-4"><path d="M18 6 6 18" /><path d="m6 6 12 12" /></svg>
          </button>
        </div>
      </div>
    </div>
  );
}
