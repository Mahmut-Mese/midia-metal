import { useRef, useState } from "react";
import { CheckCircle2, Download, RefreshCcw, Tag, Truck } from "lucide-react";
import { Button } from "@/components/ui/button";
import { apiFetch, getResolvedApiUrl } from "@/lib/api";

export type DispatchSummary = {
  state: "ready" | "booking" | "booking_review" | "labelled" | "queued" | "sending" | "review" | "confirmed" | "blocked";
  simulated: boolean;
  tracking: string | null;
  message: string | null;
  parcel?: { length: number; width: number; height: number; weight: number };
};

type Response = { id: number; dispatch: DispatchSummary };
type Action = "book" | "handover" | "check";
const button = "min-h-10 h-auto whitespace-normal bg-[#10275c] hover:bg-[#1b3879] text-white";
const titles: Record<DispatchSummary["state"], string> = {
  ready: "Ready to book", booking: "Booking in progress", booking_review: "Check the DPD booking",
  labelled: "Label ready", queued: "Tracking queued", sending: "Sending tracking",
  review: "Check tracking", confirmed: "Tracking confirmed", blocked: "Dispatch unavailable",
};

export default function MarketplaceShipping({ id, dispatch, onUpdate }: {
  id: number;
  dispatch: DispatchSummary;
  onUpdate: (result: Response) => void;
}) {
  const [busy, setBusy] = useState(false);
  const [confirmed, setConfirmed] = useState(false);
  const [error, setError] = useState("");
  const inFlight = useRef(false);
  const { state, simulated, parcel, tracking } = dispatch;
  const path = `/admin/orders/${id}`;

  async function run(action?: Action) {
    if (inFlight.current) return;
    inFlight.current = true;
    setBusy(true);
    setError("");
    try {
      const result = action ? await apiFetch<Response>(path + "/channel-dispatch", {
        method: "POST",
        body: JSON.stringify({ action, confirmed, ...(action === "handover" ? { tracking } : {}) }),
      }) : await apiFetch<Response>(path);
      if (result.id !== id || !result.dispatch) throw new Error("Refresh the order to check the latest shipment.");
      onUpdate(result);
      setConfirmed(false);
    } catch (e) {
      setError(e instanceof Error ? e.message : "Refresh the order before continuing.");
      setConfirmed(false);
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  }

  return <section aria-label="Marketplace shipping" className="overflow-hidden rounded-xl border border-slate-200 bg-white text-sm">
    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50 px-4 py-3">
      <h3 className="flex items-center gap-2 text-base font-semibold text-[#10275c]"><Truck size={18} />Shipping</h3>
      <span role="status" className={`rounded-md px-2 py-1 text-xs font-semibold ${state === "confirmed" ? "bg-green-100 text-green-900" :
        ["blocked", "review", "booking_review"].includes(state) ? "bg-amber-100 text-amber-900" : "bg-sky-100 text-sky-900"}`}>
        {simulated && state === "confirmed" ? "Test complete" : titles[state]}
      </span>
    </div>
    <div className="space-y-3 p-4 text-slate-700">
      {simulated && <p className="rounded-md bg-amber-50 px-3 py-2 text-amber-950">
        <strong>Simulation only.</strong> No courier booking, stock change or marketplace update.
      </p>}
      {parcel && <p><strong className="text-[#10275c]">DPD · 1 parcel</strong> &nbsp; {parcel.length} × {parcel.width} × {parcel.height} cm · {parcel.weight} kg</p>}
      {tracking && <p className="break-all">Tracking number <span className="select-all font-mono font-semibold text-[#10275c]">{tracking}</span></p>}
      {state === "blocked" && <p>{dispatch.message}</p>}
      {state === "booking_review" && <p>Check the courier account before shipping. A second booking is blocked.</p>}
      {state === "booking" && <p>The booking has started. Refresh to check the result.</p>}
      {state === "ready" && <p>{simulated ? "Create a sample label to practise dispatch." :
        "A DPD booking may incur a charge. The order will stay in Processing until handover."}</p>}
      {state === "labelled" && <>
        <a className="inline-flex items-center gap-2 font-semibold text-indigo-700 hover:underline" download
          href={getResolvedApiUrl() + path + "/channel-label"}><Download size={16} />Download {simulated ? "test " : ""}label</a>
        <p>{simulated ? "Simulate handover to see how tracking is confirmed." :
          "Confirm only after DPD has collected this parcel. This sends tracking to the marketplace and completes the stock deduction."}</p>
      </>}
      {state === "confirmed" && <p className="flex items-center gap-2 text-green-800"><CheckCircle2 size={16} />
        {simulated ? "Handover and tracking confirmation simulated." : "The marketplace has acknowledged the tracking number."}
      </p>}
      {state === "review" && <p>Handover is recorded. Check the marketplace for tracking before taking further action. This check never books or resends a shipment.</p>}
      {(state === "sending" || state === "queued") && <p>Handover is recorded. Waiting for the marketplace to confirm tracking.</p>}
      {error && <p role="alert" className="text-red-800">{error}</p>}
      {error || state === "booking" || state === "queued" ? <Button variant="outline" disabled={busy} onClick={() => run()}>
        <RefreshCcw size={16} />Refresh order
      </Button> : state === "ready" || state === "labelled" ? <>
        <label className="flex items-start gap-2">
          <input className="mt-0.5 h-4 w-4 shrink-0" type="checkbox" disabled={busy} checked={confirmed} onChange={e => setConfirmed(e.target.checked)} />
          {state === "ready" ? "I have checked the items and parcel details." :
            simulated ? "Simulate collection of this test parcel." : "I confirm DPD has collected this parcel."}
        </label>
        <Button type="button" className={button} disabled={!confirmed || busy} onClick={() => run(state === "ready" ? "book" : "handover")}>
          {busy ? <RefreshCcw size={16} className="animate-spin" /> : state === "ready" ? <Tag size={16} /> : <Truck size={16} />}
          {state === "ready" ? simulated ? "Create test label" : "Book DPD & create label" :
            simulated ? "Simulate handover" : "Confirm handover & send tracking"}
        </Button>
      </> : (state === "review" || state === "sending") && <Button disabled={busy} variant="outline" onClick={() => run("check")}>
        <RefreshCcw size={16} />Check marketplace tracking
      </Button>}
    </div>
  </section>;
}
