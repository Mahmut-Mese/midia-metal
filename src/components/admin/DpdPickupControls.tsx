import { PackageCheck, XCircle } from "lucide-react";
import { Button, type ButtonProps } from "@/components/ui/button";
import type { DpdPickup } from "@/types/order";

const statuses: Record<DpdPickup["status"], string> = {
  ready: "Ready for booking",
  booking: "Booking in progress",
  booked: "Booked",
  cancelling: "Cancellation in progress",
  cancelled: "Cancelled",
  failed: "Booking failed",
  needs_review: "Needs review",
};

export function dpdPickupStatus(pickup?: DpdPickup | null, labelWarning?: string | null) {
  if (labelWarning && (!pickup || pickup.status === "ready" || pickup.status === "cancelled")) return "Shipping label required";
  return pickup ? statuses[pickup.status] : "Awaiting readiness";
}

export function MarkReadyForPickup(props: ButtonProps) {
  return (
    <Button type="button" {...props}>
      <PackageCheck aria-hidden="true" />
      Mark ready for pickup
    </Button>
  );
}

interface Props {
  pickup?: DpdPickup | null;
  canMarkReady?: boolean;
  labelWarning?: string | null;
  busy: boolean;
  needsRefresh: boolean;
  simulated?: boolean;
  onCancel: () => void;
}

export default function DpdPickupControls({ pickup, canMarkReady, labelWarning, busy, needsRefresh, simulated, onCancel }: Props) {
  if (!pickup && !canMarkReady && !needsRefresh && !labelWarning) return null;
  const status = pickup?.status;
  const queued = status === "ready" || status === "failed";
  const canCancel = queued || status === "booked";

  return (
    <section aria-label="DPD pickup" className="space-y-1.5 border-t border-slate-200 py-4">
      <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <div className="flex flex-wrap items-center gap-2">
          <h4 className="text-sm font-semibold text-[#10275c]">DPD pickup</h4>
          <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700" role="status">
            {needsRefresh ? "Status unavailable" : dpdPickupStatus(pickup, labelWarning)}
          </span>
        </div>
        {canCancel && !needsRefresh && (
          <Button type="button" variant="destructive-outline" className="rounded-lg font-semibold" disabled={busy} onClick={onCancel}>
            <XCircle aria-hidden="true" />
            Cancel pickup
          </Button>
        )}
      </div>
      <ul aria-label="Pickup details" className="flex flex-wrap gap-x-4 gap-y-1 text-xs leading-5 text-slate-600 empty:hidden">
        {pickup?.collection_date && <li>Collection date: {pickup.collection_date}</li>}
        {pickup?.reference && <li className="break-all">Pickup reference: {pickup.reference}</li>}
        {pickup?.parcel_count != null && <li>{pickup.parcel_count} {pickup.parcel_count === 1 ? "parcel" : "parcels"}</li>}
        {pickup?.order_count != null && <li>{pickup.order_count} {pickup.order_count === 1 ? "order" : "orders"}</li>}
      </ul>
      {!simulated && !labelWarning && (canMarkReady || queued) && (
        <p className="text-xs leading-5 text-slate-600">
          Ready orders are submitted to DPD daily at 1:55 pm UK time.
          {queued && <> <span>Cancelling now removes this order from the pickup queue.</span></>}
        </p>
      )}
      {pickup?.error && <p className="break-words text-sm text-amber-800">{pickup.error}</p>}
      {!simulated && status === "needs_review" && <p className="text-sm text-amber-800">Check the pickup in your DPD account before making another request.</p>}
      {needsRefresh && <p role="alert" className="text-sm text-amber-800">Close and reopen this order to check its latest pickup status.</p>}
    </section>
  );
}
