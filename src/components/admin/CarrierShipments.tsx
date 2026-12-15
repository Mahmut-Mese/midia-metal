import { Download, ExternalLink } from "lucide-react";
import type { CarrierShipment } from "@/types/order";
import { getResolvedApiUrl } from "@/lib/api";

const carrierNames: Record<string, string> = { dpd: "DPD", palletways: "Palletways", fedex: "FedEx" };

export function carrierDisplayName(carrier?: string) {
  return carrier && (carrierNames[carrier.toLowerCase()] || carrier);
}

export function shippingStatusLabel(status: string) {
  if (status === "voided") return "Cancelled";
  if (status === "pre_transit") return "Pre-transit";
  return status.replaceAll("_", " ");
}

function shippingLink(value?: string): string | undefined {
  if (!value) return undefined;
  if (value.startsWith("/") && !value.startsWith("//")) return value;
  try {
    const url = new URL(value);
    return ["http:", "https:"].includes(url.protocol) ? value : undefined;
  } catch {
    return undefined;
  }
}

interface Props {
  orderId: number;
  shipments?: CarrierShipment[];
  mode?: "mock" | "live";
  cancellationHandled?: boolean;
  summary?: Pick<CarrierShipment, "carrier" | "service" | "status" | "tracking_number">;
}

export default function CarrierShipments({ orderId, shipments, mode, summary, cancellationHandled }: Props) {
  if (!Array.isArray(shipments) || shipments.length === 0) return null;
  const displayedSummary = shipments.length === 1 ? summary : undefined;

  return (
    <div aria-label="Carrier shipments" className="min-w-0">
      {shipments.length > 1 && <h4 className="mb-1 text-sm font-semibold text-[#10275c]">Parcels ({shipments.length})</h4>}
      {shipments.map((shipment, index) => {
        const carrier = carrierDisplayName(shipment.carrier || shipment.provider);
        const carrierName = carrier || "Carrier pending";
        const showCarrier = !displayedSummary || (carrier && carrier.toLowerCase() !== displayedSummary.carrier?.toLowerCase());
        const showStatus = !displayedSummary || (shipment.status && shipment.status !== displayedSummary.status);
        const packageKey = `${shipment.parcel_reference || index}-${shipment.tracking_number || shipment.shipment_id || "pending"}`;
        const labelUrl = shipment.label_path || shippingLink(shipment.label_url)
          ? `${getResolvedApiUrl()}/admin/orders/${orderId}/shipping/label/download?shipment=${index}`
          : undefined;
        const trackingUrl = shippingLink(shipment.tracking_url);
        return (
          <article key={`${shipment.provider || carrierName}-${packageKey}`}
            aria-label={`Parcel ${index + 1}`}
            className={shipments.length > 1 ? "border-b border-slate-100 py-3 last:border-0 last:pb-0" : ""}>
            <div className="flex flex-wrap items-baseline justify-between gap-x-4">
              <div className="min-w-0 space-y-1 text-sm text-slate-700 empty:hidden">
                {showCarrier && <p className="font-semibold text-[#10275c]">{carrierName}</p>}
                {shipment.service && shipment.service !== displayedSummary?.service && <p>{shipment.service}</p>}
                <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs leading-5 text-slate-600 empty:hidden">
                  {showStatus && <span>Status: {shippingStatusLabel(shipment.status || "pending")}</span>}
                  {shipment.parcel_reference && <span className="break-all">Parcel: {shipment.parcel_reference}</span>}
                  {shipment.consignment_reference && <span className="break-all">Consignment: {shipment.consignment_reference}</span>}
                </div>
                {shipment.tracking_number && shipment.tracking_number !== displayedSummary?.tracking_number && (
                  <p className="break-all text-[#10275c]">Tracking: {shipment.tracking_number}</p>
                )}
                {shipment.requires_confirmation && !cancellationHandled && <p className="mt-2 text-sm text-amber-800">Palletways portal draft. Delete it in the portal to discard it. Confirm it there only when ready for dispatch.</p>}
                {shipment.carrier_status_code && <p className="mt-1 text-xs text-gray-600">Carrier status code: {shipment.carrier_status_code}</p>}
                {(shipment.tracking_detail || shipment.provider_status) && <p className="mt-1 text-sm text-gray-700">Carrier update: {shipment.tracking_detail || shipment.provider_status}</p>}
                {shipment.label_review_required && <p className="mt-2 text-sm text-amber-800">Open and check this PDF before printing. Palletways can return an error message inside a PDF.</p>}
                {mode !== "mock" && shipment.status !== "voided" && (shipment.provider === "dpd" || (shipment.provider === "palletways" && !shipment.requires_confirmation && !cancellationHandled)) && (
                  <p className="mt-2 text-sm text-gray-700">{shipment.provider === "dpd"
                    ? "To cancel, use your DPD account or contact your account representative."
                    : "To cancel, contact your Palletways depot with this consignment number."}</p>
                )}
              </div>
              <div className="flex flex-wrap gap-x-4 gap-y-1 empty:hidden">
                {labelUrl && !displayedSummary && shipment.status !== "voided" && <a href={labelUrl} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 py-1 text-sm font-medium text-[#10275c] underline underline-offset-2"><Download className="size-4" aria-hidden="true" />Download {carrierName} label</a>}
                {trackingUrl && <a href={trackingUrl} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 py-1 text-sm font-medium text-[#10275c] underline underline-offset-2"><ExternalLink className="size-4" aria-hidden="true" />Track {carrierName} shipment</a>}
              </div>
            </div>
          </article>
        );
      })}
    </div>
  );
}
