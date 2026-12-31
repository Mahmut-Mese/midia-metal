import { useEffect, useRef, useState } from "react";
import { CircleAlert, CircleCheck, FlaskConical, Loader2 } from "lucide-react";
import { z } from "zod";
import { apiFetch } from "@/lib/api";

const date = z.string().refine(text => Number.isFinite(Date.parse(text))).nullable();
const amount = z.number().int().nonnegative().nullable();
const currency = z.string().regex(/^[A-Z]{3}$/).nullable();
const snapshot = z.object({
    configured: z.boolean(), checked_at: date, connection: z.boolean().nullable(),
    listing: z.object({
        sku: z.string(), title: z.string(), asin: z.string().nullable(),
        price_minor: amount, currency, quantity: amount,
    }).nullable(),
    orders: z.array(z.object({
        number: z.string(), status: z.string(), placed_at: date, units: amount, total_minor: amount, currency,
    })),
    errors: z.array(z.enum(["connection", "listing", "orders"])),
});
export type AmazonSandboxResult = z.infer<typeof snapshot>;

function money(minor: number | null, code: string | null) {
    if (minor == null || !code) return "Unavailable";
    const format = new Intl.NumberFormat("en-GB", { style: "currency", currency: code, currencyDisplay: "code" });
    return format.format(minor / 10 ** format.resolvedOptions().maximumFractionDigits);
}

const ukTime = (date: string) => new Date(date).toLocaleString("en-GB", {
    timeZone: "Europe/London", dateStyle: "medium", timeStyle: "short",
}) + " UK";

function Samples({ listing, orders, errors }: AmazonSandboxResult) {
    return <div className="grid divide-y divide-gray-200 border-t border-sky-100 md:grid-cols-2 md:divide-x md:divide-y-0">
        <div className="min-w-0 break-words px-4 py-4 sm:px-6">
            <h3 className="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-600">Sample listing</h3>
            {errors.includes("listing") || !listing ? <p className="text-amber-900">Couldn’t load the sample listing.</p> : <>
                <p className="font-semibold text-[#10275c]">{listing.title}</p>
                <p className="mt-1 text-xs text-gray-600">SKU {listing.sku}{listing.asin && " · ASIN " + listing.asin}</p>
                <dl className="mt-3 flex flex-wrap gap-x-6 gap-y-1 tabular-nums">
                    <div className="flex gap-2"><dt className="text-gray-600">Price</dt><dd className="font-semibold">{money(listing.price_minor, listing.currency)}</dd></div>
                    <div className="flex gap-2"><dt className="text-gray-600">Stock</dt><dd className="font-semibold">{listing.quantity ?? "Unavailable"}</dd></div>
                </dl>
            </>}
        </div>
        <div className="min-w-0 px-4 py-4 sm:px-6">
            <h3 className="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-600">Sample orders</h3>
            {errors.includes("orders") ? <p className="text-amber-900">Couldn’t load the sample orders.</p>
                : !orders.length ? <p className="text-gray-600">Amazon returned no sample orders.</p>
                    : <ul className="max-h-48 divide-y divide-gray-100 overflow-auto">
                        {orders.map(order => <li key={order.number} className="flex flex-wrap justify-between gap-2 py-2 first:pt-0 last:pb-0">
                            <div className="min-w-0 break-words">
                                <p className="font-semibold text-[#10275c]">{order.number}</p>
                                <p className="mt-1 text-xs text-gray-600">{order.status.replace(/_/g, " ")}{order.placed_at && " · " + ukTime(order.placed_at)}</p>
                            </div>
                            <div className="tabular-nums sm:text-right">
                                <p className="font-semibold">{money(order.total_minor, order.currency)}</p>
                                <p className="mt-1 text-xs text-gray-600">{order.units == null ? "Units unavailable" : order.units === 1 ? "1 unit" : order.units + " units"}</p>
                            </div>
                        </li>)}
                    </ul>}
        </div>
    </div>;
}

type Props = { data: AmazonSandboxResult; pending: boolean; onResult: (result: AmazonSandboxResult) => void };

export default function AmazonSandbox({ data, pending, onResult }: Props) {
    const [running, setRunning] = useState(false);
    const [failed, setFailed] = useState(false);
    const request = useRef<AbortController | null>(null);
    useEffect(() => () => request.current?.abort(), []);

    async function run() {
        if (pending || !data.configured || request.current) return;
        const controller = new AbortController();
        request.current = controller;
        setRunning(true);
        try {
            const reply = await apiFetch<{ amazon_sandbox: unknown }>("/admin/sales-channels/amazon-uk/sandbox", {
                method: "POST", body: "{}", signal: controller.signal,
            });
            if (!controller.signal.aborted) {
                onResult(snapshot.parse(reply.amazon_sandbox));
                setFailed(false);
            }
        } catch {
            if (!controller.signal.aborted) setFailed(true);
        } finally {
            request.current = null;
            if (!controller.signal.aborted) setRunning(false);
        }
    }

    const result = snapshot.safeParse(data).data;
    const connected = result?.configured && result.connection === true && !result.errors.includes("connection");
    const error = !result || failed ? "Couldn’t refresh the samples. Try again."
        : !result.configured ? "The QA server needs sandbox credentials."
            : result.connection === false || result.errors.includes("connection") ? "Amazon sandbox connection failed."
                : connected && (result.errors.length || !result.listing) ? "Connected. Some samples are unavailable." : "";
    return <section className="overflow-hidden rounded-lg border border-sky-200 bg-white text-sm shadow-sm" aria-label="Amazon sandbox">
        <div className="flex flex-wrap items-center justify-between gap-3 bg-sky-50 px-4 py-4 sm:px-6">
            <div className="min-w-0 flex-1 basis-72">
                <div className="flex flex-wrap items-center gap-2 text-[#10275c]">
                    <FlaskConical size={18} aria-hidden="true" />
                    <h2 className="text-lg font-semibold">Amazon sandbox</h2>
                    <span className="rounded bg-sky-100 px-2 py-1 text-xs font-medium text-sky-900">Read-only samples</span>
                </div>
                <p className="mt-1 text-gray-700">Check the connection with Amazon’s sample listing and orders. See Products below for your own sandbox submissions.</p>
                <div role="status" className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs empty:hidden">
                    {running ? (connected && !failed ? "Checking again… Showing the previous samples." : "Checking Amazon’s sandbox…")
                        : error ? <span className="inline-flex items-center gap-1 font-medium text-amber-900"><CircleAlert size={15} aria-hidden="true" />{error}</span>
                            : connected && <span className="inline-flex items-center gap-1 font-medium text-green-800"><CircleCheck size={15} aria-hidden="true" />Sandbox connected</span>}
                    {!running && !failed && result?.checked_at && <span className="text-gray-600">Last checked {ukTime(result.checked_at)}</span>}
                </div>
            </div>
            <button type="button" onClick={run} disabled={!result?.configured || pending || running}
                className="inline-flex w-full min-w-40 items-center justify-center gap-2 rounded-md bg-[#10275c] px-4 py-2.5 font-semibold text-white hover:bg-indigo-900 disabled:opacity-50 sm:w-auto">
                {running && <Loader2 size={16} className="animate-spin" aria-hidden="true" />}
                {running ? "Refreshing…" : "Refresh samples"}
            </button>
        </div>
        {connected && !failed && <Samples {...result} />}
    </section>;
}
