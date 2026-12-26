import { useLocation, useNavigate } from "react-router-dom";

export const channelNames = {
    website: "Website",
    "amazon-uk": "Amazon UK",
    "ebay-uk": "eBay UK",
    "google-shopping": "Google Shopping",
    "google-ads": "Google Ads",
} as const;
export type Channel = keyof typeof channelNames;
export type Destination = Exclude<Channel, "website">;
export const channels = Object.keys(channelNames) as Channel[];
export const destinations = channels.filter((name): name is Destination => name !== "website");
export const money = (pence: number) => (pence / 100).toLocaleString("en-GB", { style: "currency", currency: "GBP" });
export const safeId = (id: string | null) => /^[1-9]\d*$/.test(id ?? "") && Number.isSafeInteger(Number(id));
export function orderParams(view: Channel): Record<string, string> {
    if (view === "google-shopping") return { channel: "website", attribution: "google_shopping" };
    if (view === "google-ads") return { channel: "website", attribution: "google_ads_shopping" };
    return { channel: view };
}

export function useAdminRoute() {
    const location = useLocation();
    const navigate = useNavigate();
    const params = new URLSearchParams(location.search);
    const fromSales = location.state?.origin === "sales-channels";
    return {
        params, navigate, fromSales,
        close() {
            // Origin is a fixed marker, never a URL supplied in the query string.
            if (fromSales || location.state?.origin === "order-list") {
                navigate(-1);
                return;
            }
            const next = new URLSearchParams(params);
            for (const key of ["edit", "item", "order"]) next.delete(key);
            navigate({ pathname: location.pathname, search: next.toString() }, { replace: true });
        },
    };
}
export type AdminRoute = ReturnType<typeof useAdminRoute>;
