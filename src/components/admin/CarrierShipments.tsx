import { Download, ExternalLink } from "lucide-react";
import type { CarrierShipment } from "@/types/order";
import { getResolvedApiUrl } from "@/lib/api";

const carrierNames: Record<string, string> = { dpd: "DPD", palletways: "Palletways", fedex: "FedEx" };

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

export default function CarrierShipments({ orderId, shipments, mode }: { orderId: number; shipments?: CarrierShipment[]; mode?: "mock" | "live" }) {
  if (!Array.isArray(shipments) || shipments.length === 0) return null;

  return (
    <div className="space-y-3" aria-label="Carrier shipments">
      <h4 className="text-sm font-semibold text-[#10275c]">Shipments</h4>
      {shipments.map((shipment, index) => {
        const carrier = shipment.carrier || shipment.provider || "Carrier pending";
        const packageKey = `${shipment.parcel_reference || index}-${shipment.tracking_number || shipment.shipment_id || "pending"}`;
        const labelUrl = shipment.label_path || shippingLink(shipment.label_url)
          ? `${getResolvedApiUrl()}/admin/orders/${orderId}/shipping/label/download?shipment=${index}`
          : undefined;
        const trackingUrl = shippingLink(shipment.tracking_url);
        return (
          <article key={`${shipment.provider || carrier}-${packageKey}`} className="rounded-lg border border-[#cad4e4] bg-white p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div className="min-w-0">
                <h5 className="text-sm font-semibold text-[#10275c]">{carrierNames[carrier.toLowerCase()] || carrier}</h5>
                {shipment.service && <p className="mt-1 text-sm text-gray-700">{shipment.service}</p>}
                <p className="mt-1 text-xs text-gray-600">Status: {(shipment.status || "pending").replaceAll("_", " ")}</p>
                {shipment.parcel_reference && <p className="mt-1 text-xs text-gray-600">Parcel: {shipment.parcel_reference}</p>}
                {shipment.tracking_number && <p className="mt-1 break-all text-sm text-[#10275c]">Tracking: {shipment.tracking_number}</p>}
                {shipment.consignment_reference && <p className="mt-1 break-all text-xs text-gray-600">Consignment: {shipment.consignment_reference}</p>}
                {shipment.requires_confirmation && <p className="mt-2 text-sm text-amber-800">Draft booking: review and confirm this consignment in the Palletways portal before dispatch. It has not been sent to the depot.</p>}
                {shipment.carrier_status_code && <p className="mt-1 text-xs text-gray-600">Carrier status code: {shipment.carrier_status_code}</p>}
                {(shipment.tracking_detail || shipment.provider_status) && <p className="mt-1 text-sm text-gray-700">Carrier update: {shipment.tracking_detail || shipment.provider_status}</p>}
                {shipment.label_review_required && <p className="mt-2 text-sm text-amber-800">Open and check this PDF before printing. Palletways can return an error message inside a PDF.</p>}
                {mode !== "mock" && shipment.status !== "voided" && (shipment.provider === "dpd" || shipment.provider === "palletways") && (
                  <p className="mt-2 text-sm text-gray-700">{shipment.provider === "dpd"
                    ? "To cancel, use your DPD account or contact your account representative."
                    : "To cancel, contact your Palletways depot with this consignment number."}</p>
                )}
              </div>
              <div className="flex flex-wrap gap-4">
                {labelUrl && <a href={labelUrl} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-sm font-medium text-[#10275c] underline"><Download className="h-4 w-4" />Download {carrierNames[carrier.toLowerCase()] || carrier} label</a>}
                {trackingUrl && <a href={trackingUrl} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-sm font-medium text-[#10275c] underline"><ExternalLink className="h-4 w-4" />Track {carrierNames[carrier.toLowerCase()] || carrier} shipment</a>}
              </div>
            </div>
          </article>
        );
      })}
    </div>
  );
}
