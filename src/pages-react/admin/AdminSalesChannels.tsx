import { useEffect, useRef, useState } from "react";
import { Link, useLocation, useOutletContext, useSearchParams } from "react-router-dom";
import { ArrowRight, CalendarDays, ChevronLeft, ChevronRight, CircleAlert, CircleCheck, Loader2, Pencil, Search, Store } from "lucide-react";
import AmazonSandbox, { type AmazonSandboxResult } from "@/components/admin/AmazonSandbox";
import ProductImage from "@/components/ProductImage";
import { apiFetch } from "@/lib/api";
import type { AdminJobRole } from "@/lib/adminAccess";
import { channels, channelNames, money, type Channel } from "@/lib/adminChannels";

type ChannelItem = {
    product_id: number; item_id: string | null; sku: string | null; name: string; size: string; image: string;
    status: string; price_pence: number | null; issues: string[]; checked_at: string | null;
    sandbox_status?: "accepted" | "blocked" | "failed" | "draft";
    decision?: { action: "approve" | "withdraw" | "release"; review: string } | null;
    planned?: boolean; approved?: boolean; shared_stock?: boolean;
    stock_units?: number | null;
};
type Summary = {
    total: number; sales_pence: number; awaiting_dispatch: number; unreconciled: number;
    recent: { id: number; number: string; date: string; status: string; total_pence: number }[];
    filters: Record<string, string>;
};
type Connection = {
    status: "missing" | "disabled" | "unchecked" | "verified" | "failed" | "stale";
    checked_at: string | null;
    environment?: "sandbox" | "production" | null;
};
type Result = {
    view: Channel; connected: boolean; as_of: string; product_count: number; item_count: number;
    connection?: Connection;
    amazon_sandbox?: AmazonSandboxResult | null;
    catalogue_counts?: Record<keyof typeof catalogueFilters, number> | null;
    offers_checked_at?: string | null;
    live_count: number; page: number; last_page: number; total: number; items: ChannelItem[]; orders: Summary | null;
    ads?: { spend_pence: number | null; roas: number | null } | null;
};

const mainChannels = channels.filter(channel => channel !== "google-ads");
const catalogueFilters = {
    review: "Needs review",
    repeated: "Repeated rows",
    conflicts: "Conflicting options",
    options: "Other option checks",
    specifications: "Specification review",
    enquiries: "Enquiries",
} as const;
const googleViews = [
    { key: "google-shopping", label: "Free listings" },
    { key: "google-ads", label: "Google Ads" },
] as const;
const isShopping = (view: Channel) => view === "google-shopping" || view === "google-ads";
const isSandbox = (result: Result) => result.view === "ebay-uk" && result.connection?.environment === "sandbox";
const amazonBadges = {
    accepted: { label: "Sandbox · Accepted", colour: "bg-sky-100 text-sky-900" },
    blocked: { label: "Sandbox · Blocked", colour: "bg-amber-50 text-amber-900" },
    failed: { label: "Sandbox · Failed", colour: "bg-red-50 text-red-800" },
    draft: { label: "Sandbox · Not sent", colour: "bg-gray-100 text-gray-700" },
} as const;

function destinationName(result: Result) {
    if (isSandbox(result)) return "eBay UK (Sandbox)";
    if (result.view === "ebay-uk" && result.connection?.environment === "production") return "eBay UK (Production)";
    return channelNames[result.view];
}

const dateLabel = (date: string) => new Date(date + "T12:00:00Z").toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric", timeZone: "Europe/London" });
const timeLabel = (date: string) => new Date(date).toLocaleString("en-GB", { timeZone: "Europe/London", dateStyle: "medium", timeStyle: "short" });
const linkStyle = "inline-flex items-center gap-1.5 text-sm font-semibold text-indigo-700 hover:underline underline-offset-2";
const button = "inline-flex items-center justify-center gap-1.5 rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-800 hover:bg-gray-50 disabled:opacity-40";
const panel = "rounded-lg border border-gray-200 bg-white shadow-sm";
const origin = { origin: "sales-channels" };

const connectionLabel = {
    missing: "needs server credentials",
    disabled: "access is disabled in this environment",
    unchecked: "is ready for a connection check",
    verified: "account access verified",
    failed: "connection check failed",
    stale: "needs a fresh connection check",
} as const;

function ConnectionBanner({ result, pending, onCheck }: { result: Result; pending: boolean; onCheck: (connection: Connection, offersRefreshed?: boolean) => void }) {
    const { view, connection } = result;
    const [checking, setChecking] = useState(false);
    const [error, setError] = useState(false);
    const [offersFailed, setOffersFailed] = useState(false);
    const request = useRef<AbortController | null>(null);
    useEffect(() => () => request.current?.abort(), []);
    const status = connection?.status;
    const canCheck = status === "verified" || status === "unchecked" || status === "failed" || status === "stale";
    const name = view === "google-shopping" ? "Google Merchant Center" : destinationName(result);
    const verified = status === "verified" && !error;
    const Icon = verified ? CircleCheck : CircleAlert;

    async function check() {
        if (!canCheck || pending || request.current) return;
        const controller = new AbortController();
        request.current = controller;
        setChecking(true);
        setError(false);
        setOffersFailed(false);
        try {
            const reply = await apiFetch<Pick<Result, "view" | "connected" | "connection"> & { offers_refreshed?: boolean }>(
                `/admin/sales-channels/${view}/check-connection`,
                { method: "POST", body: "{}", signal: controller.signal },
            );
            if (controller.signal.aborted) return;
            if (reply.view !== view || !reply.connection || !Object.keys(connectionLabel).includes(reply.connection.status)
                || reply.connected !== (reply.connection.status === "verified")) {
                setError(true);
                return;
            }
            setOffersFailed(reply.offers_refreshed === false);
            onCheck(reply.connection, reply.offers_refreshed);
        } catch {
            if (!controller.signal.aborted) setError(true);
        } finally {
            request.current = null;
            if (!controller.signal.aborted) setChecking(false);
        }
    }

    if (!status && result.connected) return null;
    return <div className={"flex flex-wrap items-center gap-3 rounded-md border p-3 text-sm " +
        (verified ? "border-green-200 bg-green-50 text-green-950" : "border-sky-200 bg-sky-50 text-sky-950")}>
        <div className="flex flex-1 basis-64 items-start gap-2" role="status">
            <Icon size={17} className="mt-0.5 shrink-0" />
            <div>
                <p><strong>{name} {error ? "could not be checked" : status ? connectionLabel[status] : "is not connected"}.</strong>{" "}
                    {view === "google-ads" ? "Saving a draft won’t start a campaign or spend money. Approval may include the item in existing campaigns."
                        : view === "google-shopping" ? "Only approved products are eligible for Merchant Center sync."
                            : "Drafts stay in Midia until approved. " + (result.offers_checked_at ? "Offers checked " + timeLabel(result.offers_checked_at) + " UK." : "No recent offer snapshot. Check the seller portal before matching listings.")}</p>
                {offersFailed && <p className="mt-1 text-amber-900" role="alert">Couldn’t refresh offers. Try Recheck again before matching listings.</p>}
                {connection?.checked_at && Number.isFinite(Date.parse(connection.checked_at)) &&
                    <p className="mt-1 text-xs">Last checked {timeLabel(connection.checked_at)} UK</p>}
            </div>
        </div>
        {canCheck && <button type="button" className={button} disabled={pending || checking} onClick={check}>
            {checking && <Loader2 size={15} className="animate-spin" />}
            {checking ? "Checking…" : status === "unchecked" ? "Check connection" : "Recheck"}
        </button>}
    </div>;
}

function SummaryPanel({ result, update }: {result: Result; update: (patch: Record<string, string>) => void}) {
    const { orders, view } = result;
    const [params] = useSearchParams();
    const [editing, setEditing] = useState(false);
    const role = useOutletContext<AdminJobRole>();
    if (role !== "super_admin" || !orders) return null;
    const { from, through } = orders.filters;
    const url = "/admin/orders?" + new URLSearchParams(orders.filters);
    const shopping = isShopping(view);
    const stats = [
        [shopping ? "Website orders" : "Orders", orders.total],
        ["Sales", money(orders.sales_pence)],
        ["Awaiting dispatch", orders.awaiting_dispatch],
    ];
    return <section aria-label={channelNames[view] + " order summary"} className={panel}>
        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-4 py-3 sm:px-6">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                <h2 className="text-lg font-semibold text-[#10275c]">Order summary</h2>
                <button type="button" onClick={() => setEditing(!editing)} aria-expanded={editing}
                    className="inline-flex items-center gap-1.5 text-xs font-medium text-gray-600 hover:text-indigo-700">
                    <CalendarDays size={15} />{!params.has("from") && "Last 7 days · "}{dateLabel(from)} – {dateLabel(through)}
                </button>
            </div>
            <Link id="view-orders" to={url} state={origin} className={linkStyle}>View orders <ArrowRight size={16} /></Link>
        </div>
        {editing && <form className="flex flex-wrap items-end gap-3 border-b border-gray-100 bg-gray-50 px-4 py-3 text-sm sm:px-6"
            onSubmit={event => {
                event.preventDefault();
                const dates = new FormData(event.currentTarget);
                update({ from: String(dates.get("from")), through: String(dates.get("through")) });
                setEditing(false);
            }}>
            <label>From<input type="date" name="from" required defaultValue={from} className="mt-1 block rounded border p-2" /></label>
            <label>Through<input type="date" name="through" required defaultValue={through} className="mt-1 block rounded border p-2" /></label>
            <button className={button}>Apply dates</button>
            <button className={button} type="button" onClick={() => { update({ from: "", through: "" }); setEditing(false); }}>Last 7 days</button>
        </form>}
        <dl className="grid grid-cols-3 divide-x divide-gray-200 py-5">
            {stats.map(([title, value]) => <div key={title} className="px-3 sm:px-6">
                <dt className="text-xs text-gray-600 sm:text-sm">{title}</dt>
                <dd className="mt-1 break-words text-lg font-semibold tabular-nums text-[#10275c] sm:text-2xl">{value}</dd>
            </div>)}
        </dl>
        {orders.unreconciled > 0 && <p className="px-4 pb-3 text-xs text-amber-800 sm:px-6">Sales exclude {orders.unreconciled} orders awaiting refund reconciliation.</p>}
        {view === "google-ads" && <dl className="mx-4 mb-4 flex flex-wrap gap-x-10 gap-y-2 rounded-md bg-gray-50 px-4 py-3 text-sm sm:mx-6">
            <div className="flex flex-wrap items-center gap-x-2">
                <dt className="text-gray-600">Ad spend</dt>
                <dd className="font-semibold tabular-nums text-[#10275c]">{result.ads?.spend_pence == null ? "Unavailable" : money(result.ads.spend_pence)}</dd>
            </div>
            <div className="flex flex-wrap items-center gap-x-2">
                <dt className="text-gray-600">Return on ad spend</dt>
                <dd className="font-semibold tabular-nums text-[#10275c]">{result.ads?.roas == null ? "Unavailable" : result.ads.roas.toFixed(2) + "×"}</dd>
            </div>
        </dl>}
        {shopping && <p className="px-4 pb-3 text-xs text-gray-600 sm:px-6">Website orders attributed to {view === "google-ads" ? "paid Shopping ads" : "free Google listings"} appear here when customers consent to measurement. Website sales already include these orders.</p>}
        {orders.recent.length > 0 && <div className="border-t border-gray-100">
            <h3 className="px-4 pt-3 text-xs font-semibold uppercase tracking-wide text-gray-500 sm:px-6">Recent orders</h3>
            {orders.recent.map(order => <Link key={order.id} id={"order-" + order.id} state={origin} to={url + "&order=" + order.id}
                className="grid grid-cols-2 items-center gap-1 px-4 py-3 text-sm hover:bg-gray-50 sm:grid-cols-5 sm:gap-3 sm:px-6">
                <span className="break-words font-semibold text-[#10275c]">{order.number}</span>
                <span className="text-right text-gray-600 sm:text-left">{dateLabel(order.date)}</span>
                <span className="capitalize text-gray-600">{order.status.replace(/_/g, " ")}</span>
                <span className="text-right tabular-nums">{money(order.total_pence)}</span>
                <span className={linkStyle + " hidden justify-self-end sm:inline-flex"}>View <ChevronRight size={15} /></span>
            </Link>)}
        </div>}
    </section>;
}

type ListingProps = { item: ChannelItem; result: Result; refresh: () => void };

function ListingDecision({ item, result, refresh }: ListingProps) {
    const { view } = result;
    const [confirming, setConfirming] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [message, setMessage] = useState("");
    const decision = item.decision;
    if (!decision || !item.sku || (view === "amazon-uk" && result.amazon_sandbox)) return null;
    if (view === "ebay-uk" && !isSandbox(result) && result.connection?.environment !== "production") return null;
    const title = { approve: "Approve sync", withdraw: "Withdraw listing", release: item.shared_stock ? "Confirm closure" : "Release stock" }[decision.action];
    const warning = item.shared_stock ? {
        approve: `Sync this offer and its price with ${destinationName(result)}. Stock is shared with the website. Simultaneous orders can oversell while updates are in transit.`,
        withdraw: "End this offer. Stock stays shared with your other channels.",
        release: "Confirm the offer has ended and all outstanding seller orders have been accounted for.",
    }[decision.action] : decision.action === "release"
        ? "Confirm all outstanding seller orders have been accounted for before returning units to the website."
        : decision.action === "withdraw"
            ? isShopping(view) ? "Remove this destination from the next feed." : "End this seller offer. Stock stays reserved until closure is confirmed."
            : isShopping(view) ? view === "google-ads" ? "Existing campaigns may spend money on this product." : "Include this product in the free listings feed."
                : isSandbox(result) ? "Reserve the selected units here. The next sync will send the offer, price and stock to the eBay Sandbox."
                    : "Reserve the selected units and publish or manage this offer. Changes to its price and stock will sync automatically.";

    async function submit() {
        if (submitting) return;
        setSubmitting(true);
        try {
            await apiFetch("/admin/sales-channels/" + view + "/listing", {
                method: "POST", body: JSON.stringify({ ...decision, sku: item.sku, confirmed: true }),
            });
            refresh();
        } catch (error) {
            setMessage(error instanceof Error ? error.message : "Check the current listing before trying again.");
            setSubmitting(false);
        }
    }

    return <div className="col-span-full mt-2 text-xs">
        {message ? <p role="alert" className="text-red-700">{message} <button className={button} onClick={refresh}>Reload</button></p>
            : !confirming ? <button type="button" className={button} onClick={() => setConfirming(true)}>{title}</button>
                : <div className="space-y-2 rounded-md bg-amber-50 p-3 leading-5">
                    <strong>{destinationName(result)} · {item.sku} · {item.price_pence == null ? "Check price" : money(item.price_pence)} · {item.stock_units ?? "Unknown"} units</strong>
                    <p>{warning}</p>
                    <div className="flex flex-wrap gap-2">
                        <button type="button" className={button} disabled={submitting} onClick={submit}>{submitting ? "Saving…" : "Confirm " + title.toLowerCase()}</button>
                        <button type="button" className={button} disabled={submitting} onClick={() => setConfirming(false)}>Cancel</button>
                    </div>
                </div>}
    </div>;
}

function ListingRow({ item, result, refresh }: ListingProps) {
    const { view } = result;
    const params = new URLSearchParams({ edit: String(item.product_id) });
    if (item.item_id) params.set("item", item.item_id);
    const target = { to: "/admin/products?" + params, state: origin };
    const id = "product-" + (item.item_id ?? item.product_id);
    const sandbox = view === "amazon-uk" && item.sandbox_status ? amazonBadges[item.sandbox_status] : undefined;
    const label = sandbox?.label ?? (isSandbox(result) && item.status === "Live" ? "Active in sandbox" : item.status);
    const badge = sandbox?.colour ?? (item.status === "On website" || item.status === "Live" ? "bg-green-50 text-green-800" :
        item.status === "Draft" ? "bg-indigo-50 text-indigo-800" :
            item.status === "Enquiry" ? "bg-gray-100 text-gray-700" : "bg-amber-50 text-amber-900");
    return <li className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 px-4 py-4 hover:bg-gray-50 sm:px-6 md:grid-cols-[minmax(0,1fr)_6rem_minmax(9rem,25%)_4rem] md:gap-x-5">
        <div className="col-span-2 flex min-w-0 items-center gap-3 md:col-span-1">
            <Link {...target} id={id+"-image"} aria-label={"Open image for " + (item.sku || item.name)} className="shrink-0">
                <ProductImage src={item.image} alt="" className="h-14 w-14 overflow-hidden rounded-md border border-gray-200" background="#fff" />
            </Link>
            <div className="min-w-0 break-words">
                <Link {...target} id={id} className="text-sm font-semibold leading-5 text-[#10275c] hover:underline">{item.name}</Link>
                {item.size && <p className="mt-0.5 text-xs text-gray-600">{item.size}</p>}
                {item.sku && <Link {...target} id={id+"-sku"} className="mt-1 block w-fit font-mono text-xs text-indigo-700 hover:underline">{item.sku}</Link>}
            </div>
        </div>
        <div className="text-sm font-medium tabular-nums text-gray-900 md:text-right">
            {item.price_pence == null ? (item.status === "Enquiry" ? "On request" : "—") : money(item.price_pence)}
        </div>
        <div className="col-span-2 col-start-1 row-start-3 min-w-0 text-xs text-gray-600 md:col-span-1 md:col-start-auto md:row-start-auto">
            <span className={"inline-block rounded-full px-2.5 py-1 font-medium " + badge}>{label}</span>
            {item.stock_units != null && <span className="ml-2 tabular-nums">{item.stock_units} {view === "website" ?
                "available" : isShopping(view) || item.shared_stock ? "shared with website" : item.planned ? "planned" : "allocated"}</span>}
            {item.issues.length > 0 && <p className="mt-1.5 leading-5 text-amber-900">{item.issues[0]}</p>}
            {item.issues.length > 1 && <details className="mt-1 leading-5 text-amber-900">
                <summary className="cursor-pointer font-medium text-indigo-700 hover:underline">
                    {item.issues.length - 1} more {item.issues.length === 2 ? "check" : "checks"}
                </summary>
                {item.issues.slice(1).map(issue => <p key={issue}>{issue}</p>)}
            </details>}
            {!sandbox && item.status === "Draft" && item.issues.length === 0 &&
                <p className="mt-1 font-medium text-green-800">Local checks passed</p>}
            {item.status === "Draft" && item.checked_at && <p className="mt-1">Checked locally {timeLabel(item.checked_at)}</p>}
        </div>
        <Link {...target} id={id+"-edit"} aria-label={"Edit " + (item.sku || item.name)} className={linkStyle + " col-start-2 row-start-2 justify-self-end md:col-start-auto md:row-start-auto"}>
            <Pencil size={14} /> Edit
        </Link>
        {!sandbox && item.decision && <ListingDecision key={item.decision.review} item={item} result={result} refresh={refresh} />}
    </li>;
}

export default function AdminSalesChannels() {
    const role = useOutletContext<AdminJobRole>();
    const [params, setParams] = useSearchParams();
    const { key } = useLocation();
    const view = channels.find(channel => channel === params.get("view")) ?? "website";
    const [data, setData] = useState<Result>();
    const [error, setError] = useState("");
    const [retry, setRetry] = useState(0);
    const [pending, setPending] = useState(true);
    const root = useRef<HTMLDivElement>(null);
    const focusKey = "sales-position-" + key;
    const query = new URLSearchParams();
    for (const name of ["from", "through", "page", "search"]) if (params.get(name)) query.set(name, params.get(name)!);
    if (view === "website" && params.get("catalogue")) query.set("catalogue", params.get("catalogue")!);
    const apiQuery = new URLSearchParams(query);
    if (view === "google-shopping") apiQuery.set("attribution", "google_free");
    const path = "/admin/sales-channels/" + view + "?" + apiQuery;
    const viewLink = (nextView: Channel) => {
        const next = new URLSearchParams({ view: nextView });
        for (const key of ["from", "through"]) if (query.has(key)) next.set(key, query.get(key)!);
        if (isShopping(view) && isShopping(nextView) && query.has("search")) next.set("search", query.get("search")!);
        return "?" + next;
    };
    const parent = isShopping(view) ? "google-shopping" : view;

    function update(patch: Record<string, string>) {
        const next = new URLSearchParams(query);
        next.set("view", view);
        for (const [name, value] of Object.entries(patch)) {
            if (value) next.set(name, value);
            else next.delete(name);
        }
        setParams(next);
    }
    useEffect(() => {
        const controller = new AbortController();
        setError("");
        setPending(true);
        apiFetch<Result>(path, { signal: controller.signal })
            .then(result => { if (!controller.signal.aborted) setData(result); })
            .catch(error => { if (!controller.signal.aborted) setError(error.message || "Unable to load sales channels."); })
            .finally(() => { if (!controller.signal.aborted) setPending(false); });
        return () => controller.abort();
    }, [path, retry]);

    useEffect(() => {
        if (pending || !data || data.view !== view) return;
        const saved = sessionStorage.getItem(focusKey);
        if (!saved) return;
        sessionStorage.removeItem(focusKey);
        const [id, offset] = saved.split(":");
        const main = root.current?.closest("main");
        if (main) main.scrollTop = Number(offset) || 0;
        const row = document.getElementById(id);
        if (row && root.current?.contains(row)) row.focus({ preventScroll: true });
    }, [data, pending, focusKey, view]);

    const result = data?.view === view ? data : undefined;
    const samples = view === "amazon-uk" && role === "super_admin" ? result?.amazon_sandbox : null;
    const amazonSandbox = view === "amazon-uk" && (result?.connection?.environment === "sandbox" || Boolean(samples));
    return <div ref={root} className="mx-auto w-full max-w-7xl space-y-5" onClickCapture={event => {
        const link = (event.target as HTMLElement).closest("a");
        if (link?.id) sessionStorage.setItem(focusKey, link.id + ":" + (link.closest("main")?.scrollTop ?? 0));
    }}>
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h1 className="text-3xl font-bold text-[#10275c]">Sales Channels</h1>
            {result && <p className="text-xs text-gray-500">Local data · {timeLabel(result.as_of)} UK</p>}
        </div>
        <nav aria-label="Sales channels" className="grid grid-cols-2 overflow-hidden rounded-lg border border-gray-200 bg-white sm:grid-cols-4">
            {mainChannels.map(channel => <Link key={channel} to={viewLink(channel)}
                aria-current={parent === channel ? "page" : undefined}
                className={"border-b-[3px] px-2 py-3.5 text-center text-sm font-semibold " + (parent === channel ?
                    "border-[#22a3e6] bg-sky-50 text-[#10275c]" : "border-transparent text-gray-600 hover:bg-gray-50")}>
                {channelNames[channel]}
            </Link>)}
        </nav>
        {isShopping(view) && <nav aria-label="Google Shopping options" className="flex w-full rounded-lg border border-gray-200 bg-white p-1 sm:w-fit">
            {googleViews.map(({ key, label }) => <Link key={key} to={viewLink(key)} aria-current={view === key ? "page" : undefined}
                className={"flex-1 whitespace-nowrap rounded-md px-4 py-2 text-center text-sm font-semibold sm:flex-none " +
                    (view === key ? "bg-[#10275c] text-white" : "text-gray-600 hover:bg-gray-50")}>{label}</Link>)}
        </nav>}
        {error ? <div role="alert" className={panel + " space-y-3 p-6"}>
            <p>{error}</p><button className={button} onClick={() => setRetry(retry + 1)}>Try again</button>{" "}
            <button className={button} onClick={() => setParams({view})}>Reset filters</button>
        </div> : !result ? <div className="flex justify-center py-16" role="status"><Loader2 className="mr-2 animate-spin" />Loading channel…</div> :
            <div aria-busy={pending} className="space-y-5">
                {samples
                    ? <AmazonSandbox key={key} data={samples} pending={pending}
                        onResult={amazon_sandbox => setData(current => current === result ? { ...current, amazon_sandbox } : current)} />
                    : view !== "website" && !amazonSandbox && <ConnectionBanner key={key} result={result} pending={pending}
                        onCheck={(connection, offersRefreshed) => {
                            if (view === "ebay-uk" && (offersRefreshed || connection.environment !== result.connection?.environment)) {
                                // Reload matches and discard confirmations made against the previous snapshot or environment.
                                setData(undefined);
                                setRetry(value => value + 1);
                                return;
                            }
                            setData(current => current === result
                                ? { ...current, connected: connection.status === "verified", connection } : current);
                        }} />}
                <SummaryPanel key={view} result={result} update={update} />
                <section className={panel} aria-label="Channel products">
                    <div className="flex flex-wrap items-center justify-between gap-3 p-4 sm:px-6">
                        <div><h2 className="text-lg font-semibold text-[#10275c]">Products</h2>
                            <p className="mt-0.5 text-xs text-gray-600">{result.product_count} {result.product_count === 1 ? "product" : "products"} · {result.item_count} {result.item_count === 1 ? "item" : "items"} · {result.live_count} {view === "website" ? "on website" : isSandbox(result) ? "in the eBay Sandbox" : "published by Midia"}</p>
                        </div>
                        {view === "website" && result.catalogue_counts && <label className="flex w-full flex-wrap items-center gap-2 text-sm font-medium text-gray-700 sm:ml-auto sm:w-auto">
                            Catalogue review
                            <select className="min-w-0 max-w-full flex-1 rounded-md border border-gray-300 bg-white p-2 font-normal"
                                value={query.get("catalogue") || ""} disabled={pending}
                                onChange={event => update({ catalogue: event.target.value, page: "" })}>
                                <option value="">All products · {result.catalogue_counts.review} need review</option>
                                {Object.entries(catalogueFilters).map(([key, label]) =>
                                    <option key={key} value={key}>{label} ({result.catalogue_counts![key as keyof typeof catalogueFilters]})</option>)}
                            </select>
                        </label>}
                        <form key={params.get("search") ?? ""} role="search" className="flex w-full gap-2 sm:w-auto"
                            onSubmit={event => {
                                event.preventDefault();
                                update({ search: String(new FormData(event.currentTarget).get("search") ?? "").trim(), page: "" });
                            }}>
                            <div className="flex min-w-0 flex-1 rounded-md border border-gray-300 focus-within:ring-2 focus-within:ring-indigo-500">
                                <input type="search" name="search" aria-label="Search channel products" placeholder="Search name or SKU" maxLength={100} defaultValue={params.get("search") || ""}
                                    className="min-w-0 flex-1 rounded-l-md px-3 py-2 text-sm outline-none sm:w-56" />
                                <button aria-label="Search products" className="px-3 text-gray-600 hover:text-indigo-700"><Search size={17} /></button>
                            </div>
                            {params.has("search") && <button type="button" className={button} onClick={() => update({search:"", page:""})}>Clear</button>}
                        </form>
                    </div>
                    {amazonSandbox && <p className="border-t border-sky-100 bg-sky-50 px-4 py-3 text-sm text-sky-950 sm:px-6">
                        In the product editor, <strong>Publish</strong> sends eligible sizes of active products to the Amazon sandbox. Amazon returns a fixed response and creates no public listing.
                    </p>}
                    {result.items.length > 0 ? <>
                        <div className="hidden grid-cols-[minmax(0,1fr)_6rem_minmax(9rem,25%)_4rem] gap-x-5 border-y bg-gray-50 px-6 py-2.5 text-xs font-semibold uppercase tracking-wide text-gray-500 md:grid">
                            <span>Product and size</span><span className="text-right">Price</span><span>Status</span><span className="text-right">Action</span>
                        </div>
                        <ul className="divide-y divide-gray-100">{result.items.map(item => <ListingRow key={item.item_id || item.product_id} item={item} result={result} refresh={() => setRetry(value => value + 1)} />)}</ul>
                    </> : <div className="space-y-2 border-t border-gray-100 p-8 text-center">
                        <Store className="mx-auto text-gray-400" size={25} />
                        {params.has("search") || view === "website" || result.page > 1 ? <p>No matching items.</p> : <>
                            <h3 className="font-semibold text-[#10275c]">No {view === "google-shopping" ? "free listing" : channelNames[view]} {amazonSandbox ? "items" : "drafts"} yet</h3>
                            <p className="text-sm text-gray-600">Under Sales channels in the product editor, select a size, choose {view === "google-shopping" ? "Google Shopping – Free listings" : channelNames[view]} and {amazonSandbox ? "click Publish" : "save"}.</p>
                            <Link to="/admin/products" className={linkStyle}>Open products <ArrowRight size={16} /></Link>
                        </>}
                    </div>}
                    {(result.last_page > 1 || result.page > 1) && <div className="flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3 sm:px-6">
                        <p className="text-sm text-gray-600">Page {result.page} of {result.last_page} · {result.total} items</p>
                        <div className="flex gap-2">
                            <button className={button} disabled={pending || result.page <= 1} onClick={() => update({ page: String(Math.min(result.last_page, result.page - 1)) })}><ChevronLeft size={15} />Previous</button>
                            <button className={button} disabled={pending || result.page >= result.last_page} onClick={() => update({ page: String(result.page + 1) })}>Next<ChevronRight size={15} /></button>
                        </div>
                    </div>}
                </section>
            </div>}
    </div>;
}
