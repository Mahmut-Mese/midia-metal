import { useCallback, useEffect, useRef, useState } from "react";
import { CheckCircle2, Download, RefreshCcw, Tag, Truck } from "lucide-react";
import { Button } from "@/components/ui/button";
import { apiFetch, getResolvedApiUrl } from "@/lib/api";
import type { DpdPickup, OrderStatus } from "@/types/order";
import DpdPickupControls, { MarkReadyForPickup } from "./DpdPickupControls";

export type DispatchSummary = {
  state: "ready" | "booking" | "booking_review" | "labelled" | "queued" | "sending" | "review" | "confirmed" | "blocked";
  simulated: boolean;
  tracking: string | null;
  message: string | null;
  parcel?: { length: number; width: number; height: number; weight: number };
};

type Response = { id: number; dispatch: DispatchSummary };
type Action = "book" | "refresh" | "check";
const button = "min-h-10 h-auto whitespace-normal rounded-lg font-semibold bg-[#10275c] hover:bg-[#1b3879] text-white";
const titles: Record<DispatchSummary["state"], string> = {
  ready: "Ready to book", booking: "Booking in progress", booking_review: "Check the DPD booking",
  labelled: "Label ready", queued: "Tracking queued", sending: "Sending tracking",
  review: "Check tracking", confirmed: "Tracking confirmed", blocked: "Dispatch unavailable",
};

type Props = {
  id: number;
  dispatch: DispatchSummary;
  orderStatus: OrderStatus;
  pickup?: DpdPickup | null;
  canMarkReady: boolean;
  pickupBusy: boolean;
  needsRefresh: boolean;
  onPickup: (action: "ready" | "cancel") => void;
  onUpdate: (result: Response) => void;
};

export default function MarketplaceShipping({ id, dispatch, orderStatus, pickup, canMarkReady, pickupBusy, needsRefresh, onPickup, onUpdate }: Props) {
  const [busy, setBusy] = useState(false);
  const [confirmed, setConfirmed] = useState(false);
  const [error, setError] = useState("");
  const inFlight = useRef<AbortController | null>(null);
  const { state, simulated, parcel, tracking } = dispatch;
  const path = `/admin/orders/${id}`;
  const disabled = busy || pickupBusy;
  const labelled = state === "labelled" && orderStatus === "processing";
  const delivered = orderStatus === "delivered";
  const canTrack = labelled || (orderStatus === "shipped" && state !== "blocked");
  const autoRefresh = simulated === true && canTrack && (orderStatus === "shipped" || pickup?.status === "ready" || pickup?.status === "booked");

  const run = useCallback(async (action?: Action) => {
    if (inFlight.current || pickupBusy || (action === "book" && !confirmed)) return;
    const request = new AbortController();
    inFlight.current = request;
    setBusy(true);
    setError("");
    try {
      const result = action ? await apiFetch<Response>(path + "/channel-dispatch", {
        method: "POST",
        body: JSON.stringify(action === "book" ? { action, confirmed } : { action }),
        signal: request.signal,
      }) : await apiFetch<Response>(path, { signal: request.signal });
      if (request.signal.aborted) return;
      if (result.id !== id || !result.dispatch) throw new Error("Refresh the order to check the latest shipment.");
      onUpdate(result);
      setConfirmed(false);
    } catch (e) {
      if (request.signal.aborted) return;
      setError(e instanceof Error ? e.message : "Refresh the order before continuing.");
      setConfirmed(false);
    } finally {
      inFlight.current = null;
      setBusy(false);
    }
  }, [confirmed, id, onUpdate, path, pickupBusy]);

  useEffect(() => () => inFlight.current?.abort(), []);
  useEffect(() => {
    if (!autoRefresh || disabled || needsRefresh || error) return undefined;
    const timer = window.setInterval(() => {
      if (!document.hidden) void run("refresh");
    }, 15_000);
    return () => window.clearInterval(timer);
  }, [autoRefresh, disabled, needsRefresh, error, run]);

  return <section aria-label="Marketplace shipping" className="overflow-hidden rounded-xl border border-slate-200 bg-white text-sm">
    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50 px-4 py-3">
      <h3 className="flex items-center gap-2 text-base font-semibold text-[#10275c]"><Truck size={18} />Shipping</h3>
      <span role="status" className={`rounded-md px-2 py-1 text-xs font-semibold ${state === "confirmed" ? "bg-green-100 text-green-900" :
        ["blocked", "review", "booking_review"].includes(state) ? "bg-amber-100 text-amber-900" : "bg-sky-100 text-sky-900"}`}>
        {state === "confirmed" && delivered ? "Delivered" : simulated && state === "confirmed" ? "Shipped" : titles[state]}
      </span>
    </div>
    <div className="space-y-3 p-4 text-slate-700">
      {simulated && <p className="rounded-md bg-amber-50 px-3 py-2 text-amber-950">
        <strong>Simulation only.</strong> No courier booking, stock change or marketplace update.
        {(labelled || orderStatus === "shipped") && " After you mark it ready, pickup is booked at 30 seconds, the parcel ships at 1 minute and arrives at 2 minutes."}
      </p>}
      {parcel && <p><strong className="text-[#10275c]">DPD · 1 parcel</strong> &nbsp; {parcel.length} × {parcel.width} × {parcel.height} cm · {parcel.weight} kg</p>}
      {tracking && <p className="break-all">Tracking number <span className="select-all font-mono font-semibold text-[#10275c]">{tracking}</span></p>}
      {state === "blocked" && <p>{dispatch.message}</p>}
      {state === "booking_review" && <p>Check the courier account before shipping. A second booking is blocked.</p>}
      {state === "booking" && <p>The booking has started. Refresh to check the result.</p>}
      {state === "ready" && <p>{simulated ? "Create a sample label to practise dispatch." :
        "A DPD booking may incur a charge. The order stays in Processing until DPD scans the parcel in transit."}</p>}
      {labelled && <>
        <a className="inline-flex items-center gap-2 font-semibold text-indigo-700 hover:underline" download
          href={getResolvedApiUrl() + path + "/channel-label"}><Download size={16} />Download {simulated ? "test " : ""}label</a>
        {!simulated && <p>Tracking is sent to the marketplace when DPD scans the parcel in transit.</p>}
        <DpdPickupControls pickup={pickup} canMarkReady={canMarkReady} simulated={simulated}
          busy={disabled || !!error} needsRefresh={needsRefresh} onCancel={() => onPickup("cancel")} />
      </>}
      {state === "confirmed" && !simulated && <p className="flex items-center gap-2 text-green-800"><CheckCircle2 size={16} />
        The marketplace has acknowledged the tracking number.
      </p>}
      {state === "review" && <p>Check the marketplace for tracking before taking further action. This check never books or resends a shipment.</p>}
      {(state === "sending" || state === "queued") && <p>Waiting for the marketplace to confirm tracking.</p>}
      {error && <p role="alert" className="text-red-800">{error}</p>}
      {error || needsRefresh || state === "booking" ? <Button variant="outline" disabled={disabled} onClick={() => run()}>
        <RefreshCcw size={16} />Refresh order
      </Button> : state === "ready" ? <>
        <label className="flex items-start gap-2">
          <input className="mt-0.5 h-4 w-4 shrink-0" type="checkbox" disabled={disabled} checked={confirmed} onChange={e => setConfirmed(e.target.checked)} />
          I have checked the items and parcel details.
        </label>
        <Button type="button" className={button} disabled={!confirmed || disabled} onClick={() => run("book")}>
          {busy ? <RefreshCcw size={16} className="animate-spin" /> : <Tag size={16} />}
          {simulated ? "Create test label" : "Book DPD & create label"}
        </Button>
      </> : <div className="flex flex-wrap gap-2">
        {labelled && canMarkReady && <MarkReadyForPickup className={button} disabled={disabled} onClick={() => onPickup("ready")} />}
        {canTrack && <Button type="button" disabled={disabled} variant="outline" onClick={() => run("refresh")}>
          <RefreshCcw size={16} />Refresh tracking
        </Button>}
        {state === "queued" && <Button variant="outline" disabled={disabled} onClick={() => run()}>
          <RefreshCcw size={16} />Refresh order
        </Button>}
        {(state === "review" || state === "sending") && <Button disabled={disabled} variant="outline" onClick={() => run("check")}>
          <RefreshCcw size={16} />Check marketplace tracking
        </Button>}
      </div>}
    </div>
  </section>;
}
