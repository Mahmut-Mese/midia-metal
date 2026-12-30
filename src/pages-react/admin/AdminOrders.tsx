import AdminDialog, { AdminDialogTitle } from "@/components/admin/AdminDialog";
import MarketplaceShipping, { type DispatchSummary } from "@/components/admin/MarketplaceShipping";
import { useCallback, useEffect, useRef, useState } from "react";
import { apiFetch, getResolvedApiUrl } from "@/lib/api";
import { channels, channelNames, orderParams, safeId, type Channel, type AdminRoute } from "@/lib/adminChannels";
import { toast } from "sonner";
import { Download, Eye, MapPin, RefreshCcw, RotateCcw, Tag, Truck, X, XCircle } from "lucide-react";
import { SortableTableHeader, sortRows, useTableSort } from "@/components/admin/SortableTableHeader";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import CarrierShipments, { carrierDisplayName, shippingStatusLabel } from "@/components/admin/CarrierShipments";
import DpdPickupControls, { dpdPickupStatus, MarkReadyForPickup } from "@/components/admin/DpdPickupControls";
import PalletwaysDraftPanel, { PalletwaysPacking, type DraftAction, type PalletwaysDraft } from "@/components/admin/PalletwaysDraftPanel";
import PalletwaysFuelReview from "@/components/admin/PalletwaysFuelReview";
import TuffnellsBookingPanel, { type TuffnellsBooking } from "@/components/admin/TuffnellsBookingPanel";
import type { CarrierShipment, DpdPickup, PalletwaysCancellation } from "@/types/order";

type MarketplaceCustomer = {
  name?: string | null;
  email?: string | null;
  phone?: string | null;
  shipping_address?: string | null;
  notes?: string | null;
};

type AdminOrder = Record<string, any> & {
  marketplace_customer?: MarketplaceCustomer | null;
  can_load_marketplace_customer?: boolean;
  dispatch?: DispatchSummary;
  dpd_pickup?: DpdPickup | null;
  dpd_pickup_payment_confirmation_required?: boolean;
  can_mark_dpd_ready?: boolean;
  can_confirm_bank_payment?: boolean;
  dpd_ready_warning?: string | null;
  can_retrieve_dpd_test_labels?: boolean;
  palletways_booking_mode?: "disabled" | "draft" | "confirm" | "mock" | null;
  can_book_palletways?: boolean;
  palletways_cancellation?: PalletwaysCancellation | null;
  palletways_draft?: PalletwaysDraft | null;
  palletways_draft_deleted?: boolean;
  tuffnells_booking?: TuffnellsBooking | null;
  can_book_tuffnells?: boolean;
};

type DraftResult = { order: AdminOrder; state: "draft" | "confirmed" | "deleted" | "pending" | "missing" };

// Shopping referrals always belong to Website orders. Keep the combined view
// for saved links, alongside the two individual attribution filters.
type OrderScope = Channel | "google_free" | "";

const orderScope = (params: URLSearchParams): OrderScope => {
  const attribution = params.get("attribution");
  if (attribution === "google_shopping") return "google-shopping";
  if (attribution === "google_free") return "google_free";
  if (attribution === "google_ads_shopping") return "google-ads";
  return channels.find(key => key === params.get("channel")) ?? "";
};

const scopeParams = (view: OrderScope): {channel?: string; attribution?: string} => {
  if (!view) return {};
  if (view === "google_free") return { channel: "website", attribution: "google_free" };
  return orderParams(view);
};

function matchesScope(order: AdminOrder, view: OrderScope) {
  const { channel, attribution } = scopeParams(view);
  if (channel && channel !== (order.order_channel ?? "website")) return false;
  if (attribution === "google_shopping") return ["google_free", "google_ads_shopping"].includes(order.order_attribution);
  return !attribution || attribution === order.order_attribution;
}

function OrderSource({ order }: { order: AdminOrder }) {
  const source = order.order_channel || "website";
  const referral = source === "website" && (
    order.order_attribution === "google_free" ? "Google free listings" :
    order.order_attribution === "google_ads_shopping" ? "Google Ads" : null
  );
  const tone = source === "amazon-uk" ? "bg-amber-100 text-amber-900"
    : source === "ebay-uk" ? "bg-blue-100 text-blue-900" : "bg-slate-100 text-[#10275c]";
  return (
    <div className="mt-1.5 text-xs text-gray-600">
      <div className="flex flex-wrap items-center gap-1.5">
        <span>Sales channel</span>
        <span className={`rounded-md px-2 py-1 font-semibold ${tone}`}>{channelNames[source] ?? "Unknown"}</span>
      </div>
      {referral && <p className="mt-1 font-medium text-indigo-700">via {referral}</p>}
    </div>
  );
}

function useMarketplaceCustomer(order: AdminOrder | null) {
  const id = order?.can_load_marketplace_customer === true && order.fulfilment_owner === "seller"
    && order.status === "processing" && ["amazon-uk", "ebay-uk"].includes(order.order_channel)
    ? order.id : null;
  const [recipient, setRecipient] = useState<{ id: number; customer: MarketplaceCustomer | null } | null>(null);

  // Keep the recipient scoped to this visit. Shipping and pickup updates never trigger another lookup.
  useEffect(() => {
    setRecipient(null);
    if (!id) return undefined;
    const controller = new AbortController();
    const { signal } = controller;
    void apiFetch<{ marketplace_customer: MarketplaceCustomer | null }>(`/admin/orders/${id}/channel-customer`, { signal, cache: "no-store" })
      .then(result => {
        if (!signal.aborted) setRecipient({ id, customer: result.marketplace_customer ?? null });
      })
      .catch(() => {
        if (!signal.aborted) setRecipient({ id, customer: null });
      });
    return () => controller.abort();
  }, [id]);

  const details = id ? (recipient?.id === id ? recipient.customer : undefined) : order?.marketplace_customer ?? null;
  return (field: keyof MarketplaceCustomer) => details === undefined ? "Loading…" : details?.[field]?.trim() || "Unavailable";
}

function ukOrderDate(value?: string | null) {
  if (!value || !Number.isFinite(Date.parse(value))) return "Unavailable";
  return new Date(value).toLocaleString("en-GB", { dateStyle: "medium", timeStyle: "short", timeZone: "Europe/London" }) + " UK";
}

function marketplaceTracking(order: AdminOrder) {
  const acknowledgement = {
    confirmed: "Confirmed by marketplace", action_required: "Action required", pending: "Awaiting confirmation", simulated: "Simulated",
  }[order.tracking_acknowledgement];
  if (acknowledgement) return acknowledgement;
  if (order.fulfilment_owner !== "seller") return "Managed by marketplace";
  switch (order.dispatch?.state) {
    case "ready": return "Awaiting label";
    case "labelled": return "Awaiting collection";
    case "queued": case "sending": return "Awaiting confirmation";
    case "confirmed": return order.dispatch.simulated ? "Simulated" : "Confirmed by marketplace";
    case "review": case "booking_review": return "Action required";
    default: return "Unavailable";
  }
}

function MarketplaceOrderDetails({ order }: { order: AdminOrder }) {
  const seller = order.fulfilment_owner === "seller";
  const fields = [
    ["Marketplace order number", order.external_order_ref || "Unavailable"],
    ["Fulfilment by", seller ? "Midia" : "Marketplace"],
    ["Order date", ukOrderDate(order.placed_at || order.created_at)],
    ["Ship by", ukOrderDate(order.ship_by)],
    ["Tracking status", marketplaceTracking(order)],
  ];
  return <>
    <dl className="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
      {fields.map(([label, value]) => (
        <div key={label}>
          <dt className="font-medium text-gray-500">{label}</dt>
          <dd className="mt-1 text-gray-900">{value}</dd>
        </div>
      ))}
    </dl>
    <div className="space-y-1 text-sm text-gray-600">
      <p>Manage payments, refunds and cancellations in the seller portal.</p>
      {!seller && <p>The marketplace handles delivery. No Midia label is needed.</p>}
      {order.channel_exception && <p className="text-amber-800">{order.channel_exception}</p>}
    </div>
  </>;
}

function tuffnellsNotice(booking?: TuffnellsBooking | null) {
  if (booking?.state === "awaiting_payment") return "Carrier payment pending";
  if (booking?.state === "price_changed") return "Price changed";
  if (booking?.state === "needs_review") return "Booking needs review";
  return null;
}

function requestDraftAction(id: number, draft: PalletwaysDraft, action: DraftAction | "check") {
  return apiFetch<DraftResult>(`/admin/orders/${id}/shipping/palletways/draft`, {
    method: "POST",
    body: JSON.stringify({
      action, reference: draft.reference,
      delete_version: action === "delete" ? draft.delete_version ?? undefined : undefined,
    }),
  });
}

function needsDraftCheck(draft: PalletwaysDraft) {
  return draft.missing || draft.pending_action === "confirm" ||
    (draft.pending_action === "delete" && draft.delete_verification !== "outstanding");
}

const shippingButton = "h-auto min-h-10 min-w-0 whitespace-normal rounded-lg font-semibold";
const primaryShippingButton = `${shippingButton} bg-[#10275c] text-white hover:bg-[#1b3879]`;
const secondaryShippingButton = `${shippingButton} border-slate-300 bg-white text-[#10275c] hover:bg-slate-50 hover:text-[#10275c]`;

const getRequestTypeLabel = (requestType?: string) =>
  requestType === "cancel" ? "Cancel order" : "Cancel & refund";

const getRequestStatusLabel = (requestStatus?: string) => {
  if (requestStatus === "approved") return "Approved";
  if (requestStatus === "rejected") return "Rejected";
  return "Pending Review";
};

const getPaymentStatusBadgeClass = (paymentStatus?: string) => {
  if (paymentStatus === "paid") return "bg-green-100 text-green-800";
  if (paymentStatus === "refunded") return "bg-slate-100 text-slate-700";
  if (paymentStatus === "refund_pending" || paymentStatus === "manual_refund_pending") return "bg-blue-100 text-blue-700";
  if (paymentStatus === "failed" || paymentStatus === "refund_failed") return "bg-red-100 text-red-800";
  return "bg-yellow-100 text-yellow-800";
};

const getPaymentStatusLabel = (paymentStatus?: string) =>
  (paymentStatus || "pending").split("_").map(word => word.charAt(0).toUpperCase() + word.slice(1)).join(" ");

const isBankTransferPayment = (paymentMethod?: string) =>
  ["bank_transfer", "direct bank transfer"].includes(String(paymentMethod || "").trim().toLowerCase());

const getFulfilmentMethod = (order?: AdminOrder | null): "delivery" | "click_collect" =>
  (order?.shipping_metadata?.fulfilment_method ?? order?.shipping_metadata?.fulfillment_method) === "click_collect"
    ? "click_collect"
    : "delivery";

const hasDpdTestShipment = (order?: AdminOrder | null) =>
  order?.can_retrieve_dpd_test_labels === true ||
  order?.shipping_metadata?.shipments?.some((shipment: CarrierShipment) => shipment.dpd_test_label) === true;

const hasTrackableShipment = (order: AdminOrder) => {
  if (getFulfilmentMethod(order) !== "delivery" || order.palletways_cancellation || order.can_retrieve_dpd_test_labels) return false;
  const shipments: CarrierShipment[] = order.shipping_metadata?.shipments ?? [];
  return shipments.length
    ? shipments.some(shipment => !shipment.dpd_test_label && shipment.status !== "voided" && (shipment.tracking_number || shipment.shipment_id))
    : order.shipping_status !== "voided" && Boolean(order.shipping_shipment_id || order.tracking_number);
};

const collectionStatuses = ["pending", "processing", "ready_for_collection", "collected", "cancelled"];

const getOrderStatusBadgeClass = (status?: string) => {
  if (status === "delivered" || status === "collected") return "bg-green-100 text-green-800";
  if (status === "shipped" || status === "ready_for_collection") return "bg-blue-100 text-blue-800";
  if (status === "cancelled") return "bg-red-100 text-red-800";
  return "bg-yellow-100 text-yellow-800";
};

const getOrderStatusLabel = (status?: string) => ({
  pending: "Pending",
  processing: "Processing",
  shipped: "Shipped",
  delivered: "Delivered",
  ready_for_collection: "Ready for Collection",
  collected: "Collected",
  cancelled: "Cancelled",
}[status || ""] || status || "Pending");

export default function AdminOrders({ route, canManagePayments = false }: { route?: AdminRoute; canManagePayments?: boolean } = {}) {
  const linkedId = route?.params.get("order");
  const [localView, setLocalView] = useState<OrderScope>("");
  const channel = route ? orderScope(route.params) : localView;
  const from = route?.params.get("from");
  const through = route?.params.get("through");
  const [orders, setOrders] = useState<AdminOrder[]>([]);
  const [loading, setLoading] = useState(true);
  const [viewingOrder, setViewingOrder] = useState<AdminOrder | null>(null);
  const [savingCollectionStatus, setSavingCollectionStatus] = useState(false);
  const [searchTerm, setSearchTerm] = useState("");
  const [statusFilter, setStatusFilter] = useState(route?.params.get("status") || "all");
  const [page, setPage] = useState(() => safeId(route?.params.get("page")) ? Number(route.params.get("page")) : 1);
  const [pagination, setPagination] = useState({ last_page: 1, total: 0 });
  const [loadError, setLoadError] = useState(false);
  const requestSequence = useRef(0);
  const modalVisit = useRef(0);
  const carrierRequests = useRef(new Map<number, Promise<AdminOrder>>());
  const [trackingSync, setTrackingSync] = useState<"updating" | "checkingDraft" | "failed" | null>(null);
  const [showReadyWarning, setShowReadyWarning] = useState(false);
  const { sort, toggleSort } = useTableSort("created_at", "desc");
  const [shippingBusy, setShippingBusy] = useState<"label" | "retrieve" | "void" | "pickup" | "draft" | "tuffnells" | null>(null);
  const [pickupNeedsRefresh, setPickupNeedsRefresh] = useState<number | null>(null);
  const [refunding, setRefunding] = useState(false);
  const [bankRefundRequest, setBankRefundRequest] = useState<any>(null);
  const [bankRefundAcknowledged, setBankRefundAcknowledged] = useState(false);
  const [reviewingRequest, setReviewingRequest] = useState(false);

  const changeScope = (next: OrderScope, clearDates = false) => {
    setPage(1);
    setLocalView(next);
    if (!route) return;
    const params = new URLSearchParams(scopeParams(next));
    if (statusFilter !== "all") params.set("status", statusFilter);
    if (!clearDates && from && through) {
      params.set("from", from);
      params.set("through", through);
    }
    route.navigate({ search: params.toString() }, { replace: true });
  };

  const loadOrders = useCallback(async () => {
    const request = ++requestSequence.current;
    // Keep the triggering row mounted during modal refreshes so focus can return to it.
    setLoadError(false);
    const params = new URLSearchParams({ page: String(page), ...scopeParams(channel) });
    if (from) params.set("from", from);
    if (through) params.set("through", through);
    if (searchTerm.trim()) params.set("search", searchTerm.trim());
    if (statusFilter !== "all") params.set("status", statusFilter);
    try {
      const res = await apiFetch<{ data: any[]; last_page: number; total: number }>(`/admin/orders?${params}`);
      if (request !== requestSequence.current) return;
      setOrders(res.data);
      setPagination({ last_page: res.last_page, total: res.total });
      if (page > res.last_page) setPage(Math.max(1, res.last_page));
    } catch {
      if (request === requestSequence.current) setLoadError(true);
    } finally {
      if (request === requestSequence.current) setLoading(false);
    }
  }, [page, searchTerm, statusFilter, channel, from, through]);

  useEffect(() => {
    setLoading(true);
    const timer = setTimeout(() => { void loadOrders(); }, 250);
    return () => { clearTimeout(timer); requestSequence.current += 1; };
  }, [loadOrders]);

  const refreshCarrierTracking = (orderId: number) => {
    const pending = carrierRequests.current.get(orderId);
    if (pending) return pending;
    const request = apiFetch<AdminOrder>(`/admin/orders/${orderId}/shipping/track`, { method: "POST" })
      .finally(() => carrierRequests.current.delete(orderId));
    carrierRequests.current.set(orderId, request);
    return request;
  };

  const syncOrderModal = async (orderId: number, open: boolean, readOnlyVisit = false) => {
    const visit = ++modalVisit.current;
    const listRequest = requestSequence.current;
    setTrackingSync(null);
    setPickupNeedsRefresh(null);
    setShowReadyWarning(false);
    if (!open) setViewingOrder(null);
    try {
      const order = await apiFetch<AdminOrder>(`/admin/orders/${orderId}`);
      if (open && modalVisit.current !== visit) return;
      if (order?.id !== orderId) throw new Error("Unavailable order");
      if (open && readOnlyVisit && !matchesScope(order, channel)) throw new Error("Order does not match this channel");
      const draft = order.palletways_draft;
      const canRefresh = !readOnlyVisit && (!order.order_channel || order.order_channel === "website");
      const checkDraft = canRefresh && draft && needsDraftCheck(draft);
      const track = canRefresh && !checkDraft && hasTrackableShipment(order);
      if (open) {
        setViewingOrder(order);
        setTrackingSync(checkDraft ? "checkingDraft" : track ? "updating" : null);
      }
      let latest = order;
      if (track || (open && checkDraft)) {
        try {
          // A draft lookup replaces tracking on open, including for refunded orders.
          latest = checkDraft
            ? (await requestDraftAction(orderId, draft, "check")).order
            : { ...order, ...await refreshCarrierTracking(orderId) };
          if (open && modalVisit.current === visit) {
            setViewingOrder(current => current === order ? latest : current);
            setTrackingSync(null);
          }
        } catch {
          if (modalVisit.current === visit) {
            if (checkDraft) setTrackingSync(null); // Keep the unresolved badge and blocked actions.
            else if (open) setTrackingSync("failed");
            else toast.warning("Carrier tracking is unavailable. Showing the last saved status.");
          }
        }
      }
      // Keep marketplace detail fields out of list state after the dialog closes.
      if (open && modalVisit.current === visit && listRequest === requestSequence.current && (!order.order_channel || order.order_channel === "website")) {
        setOrders(rows => rows.map(row => row.id === orderId ? { ...row, ...latest } : row));
      }
    } catch {
      if (open && modalVisit.current === visit) {
        toast.error("Failed to load order details");
        if (linkedId) route?.close();
      }
    } finally {
      if (!open && listRequest === requestSequence.current) await loadOrders();
    }
  };

  const openOrder = (id: number) => {
    if (!route) return void syncOrderModal(id, true, Boolean(channel));
    const params = new URLSearchParams(route.params);
    params.set("order", String(id));
    if (page > 1) params.set("page", String(page)); else params.delete("page");
    if (statusFilter !== "all") params.set("status", statusFilter); else params.delete("status");
    route.navigate({ search: params.toString() }, { state: { origin: "order-list" } });
  };

  const closeOrder = () => {
    if (!viewingOrder) return;
    if (channel || from || route?.fromSales || (viewingOrder.order_channel && viewingOrder.order_channel !== "website")) {
      modalVisit.current++;
      setViewingOrder(null);
    } else {
      void syncOrderModal(viewingOrder.id, false);
    }
    if (linkedId != null) route?.close();
  };
  const linkedOrder = useRef(syncOrderModal);
  linkedOrder.current = syncOrderModal;
  useEffect(() => {
    if (linkedId == null) return undefined;
    if (!safeId(linkedId)) {
      toast.error("Invalid order link");
      route?.close();
      return undefined;
    }
    void linkedOrder.current(Number(linkedId), true, Boolean(channel || from || route?.fromSales));
    const cancelVisit = () => {
      modalVisit.current++;
      setViewingOrder(null);
    };
    return cancelVisit;
  }, [linkedId, channel, from, route]);

  const applyOrderResponse = async (updated: AdminOrder) => {
    let order = updated;
    let needsRefresh = false;
    if (!("dpd_pickup" in updated) || typeof updated.can_mark_dpd_ready !== "boolean") {
      try {
        order = await apiFetch<AdminOrder>(`/admin/orders/${updated.id}`);
      } catch {
        needsRefresh = true;
      }
    }
    setPickupNeedsRefresh(current => needsRefresh ? updated.id : current === updated.id ? null : current);
    setViewingOrder(current => current?.id === order.id ? { ...current, ...order } : current);
  };

  const handleDispatchUpdate = useCallback((updated: AdminOrder) => {
    setPickupNeedsRefresh(previous => previous === updated.id ? null : previous);
    setViewingOrder(current => current?.id === updated.id ? { ...current, ...updated } : current);
    void loadOrders();
  }, [loadOrders]);

  const handlePickup = async (action: "ready" | "cancel") => {
    if (!viewingOrder || shippingBusy) return;
    if (action === "ready" && needsSuperAdmin) return;
    if (action === "ready" && (!viewingOrder.can_mark_dpd_ready || viewingOrder.dpd_ready_warning)) {
      setShowReadyWarning(true);
      return;
    }
    const { id, dpd_pickup: pickup } = viewingOrder;
    if (action === "cancel" && pickup?.status === "booked") {
      const scope = pickup.order_count === 1 ? "this order" : pickup.order_count ? `all ${pickup.order_count} orders` : "all orders in this pickup";
      const reference = pickup.reference ? ` ${pickup.reference}` : "";
      const requeue = pickup.order_count === 1 ? "" : " Other eligible orders will return to the pickup queue.";
      const description = viewingOrder.dispatch?.simulated ? "test pickup" : "DPD pickup";
      if (!window.confirm(`Cancel ${description}${reference} for ${scope}?${requeue}`)) return;
    }

    const refreshDetails = async () => {
      const updated = await apiFetch<AdminOrder>(`/admin/orders/${id}`);
      setViewingOrder(current => current?.id === id ? updated : current);
      setPickupNeedsRefresh(previous => previous === id ? null : previous);
    };
    setShippingBusy("pickup");
    try {
      const options: RequestInit = { method: "POST" };
      if (action === "cancel") {
        options.body = JSON.stringify({ expected_status: pickup?.status, reference: pickup?.reference ?? null });
      } else if (pickupPaymentConfirmationRequired) {
        options.body = JSON.stringify({ payment_received: true });
      }
      const { order } = await apiFetch<{ order: AdminOrder }>(`/admin/orders/${id}/shipping/pickup/${action}`, options);
      await applyOrderResponse(order);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Could not update DPD pickup status.");
      setPickupNeedsRefresh(id);
      try { await refreshDetails(); } catch { /* Reopening the modal retries the read. */ }
    } finally {
      await loadOrders();
      setShippingBusy(null);
    }
  };

  const updateCollectionStatus = async (status: string) => {
    if (!viewingOrder || savingCollectionStatus || getFulfilmentMethod(viewingOrder) !== "click_collect") return;
    setSavingCollectionStatus(true);
    try {
      const updated = await apiFetch<AdminOrder>(`/admin/orders/${viewingOrder.id}`, {
        method: "PUT",
        body: JSON.stringify({ status }),
      });
      await applyOrderResponse(updated);
      await loadOrders();
      toast.success("Order status updated");
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Failed to update order status");
    } finally {
      setSavingCollectionStatus(false);
    }
  };

  const handleCreateShippingLabel = async (draftOnly = false) => {
    if (!viewingOrder || shippingDisabled || !needsShippingLabel || bookingWarning || (draftOnly && !palletwaysOnly)) return;
    if (newPalletwaysBooking && !simulatedShipping) {
      const message = draftOnly
        ? "Save a Palletways portal draft? It will stay in the portal until you delete or confirm it."
        : palletwaysMode === "confirm"
          ? "Send this consignment to the Palletways depot now? Charges may apply. You must contact the depot to cancel."
          : "Create a Palletways portal draft and book the other carriers? Other carriers may charge for their bookings.";
      if (!window.confirm(message + (newTuffnellsBooking ? " This also requests a Tuffnells collection." : ""))) return;
    } else if (newTuffnellsBooking && !simulatedShipping && !canRetrieveDpdTestLabels) {
      if (!window.confirm("Request a Tuffnells booking including collection? On invoice terms, this books collection straight away. Card accounts require a separate payment to Tuffnells.")) return;
    }

    const visit = modalVisit.current;
    setShowReadyWarning(false);
    setShippingBusy("label");
    try {
      const updated = await apiFetch<AdminOrder>(`/admin/orders/${viewingOrder.id}/shipping/label`, {
        method: "POST",
        body: canRetrieveDpdTestLabels ? JSON.stringify({ dpd_test_labels_only: true })
          : draftOnly ? JSON.stringify({ palletways_draft: true }) : undefined,
      });
      await applyOrderResponse(updated);
      if (updated.tuffnells_booking?.state === "awaiting_payment") {
        toast.warning("Pay Tuffnells to confirm collection and release the labels.");
      } else if (updated.tuffnells_booking?.state === "price_changed") {
        toast.warning("Review the new Tuffnells price before booking.");
      } else if (updated.tuffnells_booking?.state === "needs_review") {
        toast.warning("Check the existing booking with Tuffnells.");
      } else if (canRetrieveDpdTestLabels) {
        toast.success("DPD test labels retrieved");
      } else if (updated.dpd_ready_warning) {
        toast.warning(updated.dpd_ready_warning);
      } else {
        toast.success(updated.shipping_metadata?.palletways_booking?.state === "draft"
          ? "Palletways draft saved. Review it before sending to the depot." : "Shipping label created");
      }
      if (hasTrackableShipment(updated)) {
        try {
          await applyOrderResponse(await refreshCarrierTracking(updated.id));
        } catch {
          if (modalVisit.current === visit) setTrackingSync("failed");
        }
      }
      await loadOrders();
    } catch (error: any) {
      toast.error(error?.message || (canRetrieveDpdTestLabels ? "Failed to retrieve DPD test labels" : "Failed to create shipping label"));
      // The carrier may have saved the shipment before the label request failed.
      const dpdBooking = canRetrieveDpdTestLabels || deliveryOption?.carrier_options?.dpd || viewingOrder.dpd_ready_warning
        || viewingOrder.shipping_provider === "dpd" || shippingSummary.carrier === "DPD";
      if ((hasTuffnells || newPalletwaysBooking || dpdBooking) && modalVisit.current === visit) {
        await syncOrderModal(viewingOrder.id, true);
      }
    } finally {
      setShippingBusy(null);
    }
  };

  const handleTuffnellsBooking = async (trackingNumber?: string) => {
    if (!viewingOrder || !pendingTuffnells || !activePaidOrder || shippingDisabled) return;
    const { id } = viewingOrder;
    const visit = modalVisit.current;
    setShippingBusy("tuffnells");
    try {
      const updated = await apiFetch<AdminOrder>(`/admin/orders/${id}/shipping/tuffnells/confirm`, {
        method: "POST",
        body: JSON.stringify(trackingNumber ? { tracking_number: trackingNumber } : { find_by_reference: true }),
      });
      if (modalVisit.current === visit) {
        await applyOrderResponse(updated);
        if (updated.tuffnells_booking?.state === "booked") toast.success("Tuffnells booking confirmed");
        else toast.info("Tuffnells booking status refreshed");
      }
      await loadOrders();
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Could not check the Tuffnells booking.");
      if (modalVisit.current === visit) await syncOrderModal(id, true);
    } finally {
      setShippingBusy(null);
    }
  };

  const handleVoidShipment = async () => {
    if (!viewingOrder || shippingDisabled || !canCancelShipments) return;
    if (!window.confirm(simulatedShipping ? "Cancel the shipment for this order, including all its parcels?"
      : "Cancel the Tuffnells booking and collection for this order? This covers all parcels in the consignment. Other carriers and the customer's payment stay unchanged.")) return;

    setShippingBusy("void");
    try {
      const updated = await apiFetch<AdminOrder>(`/admin/orders/${viewingOrder.id}/shipping/void`, {
        method: "POST",
        body: JSON.stringify(simulatedShipping ? {} : { carrier: "tuffnells" }),
      });
      await applyOrderResponse(updated);
      await loadOrders();
      toast.success(simulatedShipping ? "Shipment cancelled" : "Tuffnells cancellation confirmed");
    } catch (error: any) {
      toast.error(error?.message || "Failed to cancel shipment");
    } finally {
      setShippingBusy(null);
    }
  };

  const handleRetrievePalletwaysLabels = async () => {
    if (!viewingOrder || shippingDisabled) return;
    if (replacePalletwaysLabels && !window.confirm("Download fresh PDFs for the saved Palletways consignments? This replaces the stored labels without booking again.")) return;
    setShippingBusy("retrieve");
    try {
      const updated = await apiFetch<AdminOrder>(`/admin/orders/${viewingOrder.id}/shipping/palletways/labels`, {
        method: "POST",
        body: replacePalletwaysLabels ? JSON.stringify({ force_refresh: true }) : undefined,
      });
      await applyOrderResponse(updated);
      await loadOrders();
      toast.success("Palletways labels retrieved. Open and check each PDF before printing.");
    } catch (error: any) {
      toast.error(error?.message || "Failed to retrieve Palletways labels");
    } finally {
      setShippingBusy(null);
    }
  };

  const managePalletwaysDraft = async (action: DraftAction) => {
    if (!viewingOrder?.palletways_draft || shippingDisabled) return;
    const { id, palletways_draft: draft } = viewingOrder;
    const visit = modalVisit.current;
    setShippingBusy("draft");
    try {
      let result = await requestDraftAction(id, draft, action);
      const pending = result.order.palletways_draft;
      if (result.state === "pending" && pending && pending.reference === draft.reference && needsDraftCheck(pending)) {
        // A single status lookup can settle an ambiguous response without a second submission.
        result = await requestDraftAction(id, pending, "check").catch(() => result);
      }
      if (modalVisit.current === visit) await applyOrderResponse(result.order);
      if (result.state === "confirmed") toast.success("Palletways has sent this consignment to the depot.");
      else if (result.state === "deleted") toast.success("Palletways draft deleted. Discard any printed labels.");
      await loadOrders();
    } catch (error: any) {
      toast.error(error?.message || "Check the draft in Pallet Connect before taking further action.");
      if (modalVisit.current === visit) await syncOrderModal(id, true);
    } finally {
      setShippingBusy(null);
    }
  };

  const handleRefund = async (amount?: number) => {
    if (!viewingOrder || shippingDisabled) return;
    if (!confirm(`Are you sure you want to process a ${amount ? `partial refund of £${amount}` : "full refund"} for this order via Stripe?`)) return;

    setRefunding(true);
    try {
      const res = await apiFetch<{ order: AdminOrder; message: string }>(`/admin/orders/${viewingOrder.id}/refund`, {
        method: "POST",
        body: amount ? JSON.stringify({ amount }) : undefined,
      });
      await applyOrderResponse(res.order);
      await loadOrders();
      const message = res.order.palletways_cancellation?.required ? null : res.message;
      toast.success(message || "Refund processed successfully");
    } catch (error: unknown) {
      toast.error(error instanceof Error ? error.message : "Failed to process refund");
    } finally {
      setRefunding(false);
    }
  };

  const confirmBankPayment = async () => {
    if (!viewingOrder?.can_confirm_bank_payment || shippingDisabled) return;
    const visit = modalVisit.current;
    const total = Number(viewingOrder.total);
    const prompt = viewingOrder.bank_transfer_details?.test_only
      ? "This is a test order. Simulate receipt of"
      : "Check your business bank account first. Have you received";
    if (!confirm(`${prompt} £${total.toFixed(2)} for ${viewingOrder.order_number}? This will mark the order as paid.`)) return;
    setRefunding(true);
    try {
      const updated = await apiFetch<AdminOrder>(`/admin/orders/${viewingOrder.id}/confirm-bank-payment`, {
        method: "POST", body: JSON.stringify({ payment_received: true, amount_pence: Math.round(total * 100) }),
      });
      if (modalVisit.current === visit) await applyOrderResponse(updated);
      await loadOrders();
      toast.success("Bank payment recorded");
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Failed to record bank payment");
    } finally {
      setRefunding(false);
    }
  };

  const confirmBankRefund = async () => {
    if (!viewingOrder || shippingDisabled) return;
    setRefunding(true);
    try {
      const updated = await apiFetch<AdminOrder>(`/admin/orders/${viewingOrder.id}/confirm-bank-refund`, { method: "POST" });
      await applyOrderResponse(updated);
      await loadOrders();
      toast.success("Bank refund recorded");
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Failed to record bank refund");
    } finally {
      setRefunding(false);
    }
  };

  const handleReviewRequest = async (requestId: number, requestStatus: "approved" | "rejected", acknowledgeBankRefund = false) => {
    if (!viewingOrder || shippingDisabled) return;

    const request = viewingOrder.customer_requests?.find((item: any) => item.id === requestId);
    const requiresManualRefundAcknowledgement = requestStatus === "approved"
      && request?.request_type === "cancel_refund"
      && viewingOrder.payment_status === "paid"
      && isBankTransferPayment(viewingOrder.payment_method)
      && !viewingOrder.stripe_payment_intent_id;

    if (requiresManualRefundAcknowledgement && !acknowledgeBankRefund) {
      setBankRefundRequest(request);
      setBankRefundAcknowledged(false);
      return;
    }

    try {
      setReviewingRequest(true);
      await apiFetch(`/admin/messages/${requestId}/request-status`, {
        method: "PUT",
        body: JSON.stringify({ request_status: requestStatus }),
      });

      const updatedOrder = await apiFetch<AdminOrder>(`/admin/orders/${viewingOrder.id}`);
      setViewingOrder(current => current?.id === updatedOrder.id ? updatedOrder : current);
      await loadOrders();
      toast.success(requestStatus === "approved" ? "Cancellation request approved" : "Cancellation request rejected");
      if (requiresManualRefundAcknowledgement) {
        setBankRefundRequest(null);
        setBankRefundAcknowledged(false);
      }
    } catch (error: any) {
      toast.error(error?.message || "Failed to review request");
    } finally {
      setReviewingRequest(false);
    }
  };

  const filteredOrders = sortRows(orders.map(order => order.placed_at ? { ...order, created_at: order.placed_at } : order), sort.key, sort.direction);
  const marketplace = Boolean(viewingOrder?.order_channel && viewingOrder.order_channel !== "website");
  const customerDetail = useMarketplaceCustomer(viewingOrder);
  const isClickCollectOrder = !marketplace && getFulfilmentMethod(viewingOrder) === "click_collect";
  const shippingMetadata = viewingOrder?.shipping_metadata;
  const tuffnells = viewingOrder?.tuffnells_booking;
  const storedShipments: CarrierShipment[] = shippingMetadata?.shipments ?? [];
  // A saved path can outlive its PDF. Allow label retrieval instead of a broken download.
  const shipments = tuffnells?.needs_label ? storedShipments.map(shipment => shipment.provider === "tuffnells"
    ? { ...shipment, label_path: undefined, label_url: undefined } : shipment) : storedShipments;
  const singleShipment = shipments.length === 1 ? shipments[0] : undefined;
  const canRetrieveDpdTestLabels = viewingOrder?.can_retrieve_dpd_test_labels === true;
  const dpdTestShipment = hasDpdTestShipment(viewingOrder);
  const shipmentId = viewingOrder?.shipping_shipment_id || singleShipment?.shipment_id
    || (dpdTestShipment && shippingMetadata?.dpd_booking?.shipment_id);
  const shippingSummary = {
    carrier: carrierDisplayName(viewingOrder?.shipping_carrier || singleShipment?.carrier || singleShipment?.provider),
    service: viewingOrder?.shipping_service || singleShipment?.service,
    status: viewingOrder?.shipping_status || singleShipment?.status || (singleShipment ? "pending" : undefined),
    tracking_number: viewingOrder?.tracking_number || singleShipment?.tracking_number,
  };
  const trackingDetail = shippingMetadata?.tracking_detail;
  const hasSeparateTracking = shipments.length > 1 || Boolean(singleShipment?.tracking_number && singleShipment.tracking_number !== shippingSummary.tracking_number);
  const labelledShipments = shipments.filter(shipment => shipment.status !== "voided" && (shipment.label_path || shipment.label_url));
  // The shared DPD test document is offered once here. Keep every parcel in the count below.
  const primaryLabelShipment = labelledShipments.find(shipment => shipment.dpd_test_label) ?? labelledShipments[0];
  const hasLegacyLabel = !tuffnells?.needs_label && Boolean(viewingOrder?.shipping_label_url || shippingMetadata?.label_path)
    && viewingOrder?.shipping_status !== "voided" && !shipments.some(shipment => shipment.status === "voided");
  const labelledParcelCount = labelledShipments.length || (hasLegacyLabel ? 1 : 0);
  const deliveryOption = shippingMetadata?.selected_delivery_option;
  const expectedParcelCount = Math.max(
    1, shipments.length,
    (deliveryOption?.parcels ?? shippingMetadata?.parcels)?.length ?? 0,
    (deliveryOption?.parcel_summary ?? shippingMetadata?.parcel_summary)?.parcel_count ?? 0,
  );
  const palletwaysMode = viewingOrder?.palletways_booking_mode;
  const simulatedShipping = (shippingMetadata?.mode ?? deliveryOption?.mode) === "mock" || palletwaysMode === "mock";
  const tuffnellsParcels = shipments.filter(shipment => shipment.provider === "tuffnells");
  const hasTuffnells = Boolean(deliveryOption?.carrier_options?.tuffnells || tuffnells || tuffnellsParcels.length);
  const activePaidOrder = viewingOrder && ["pending", "processing"].includes(viewingOrder.status) && (
    viewingOrder.payment_status === "paid" || (viewingOrder.payment_status === "partially_refunded"
      && Number(viewingOrder.refunded_amount) > 0 && Number(viewingOrder.refunded_amount) < Number(viewingOrder.total))
  );
  const pendingTuffnells = !simulatedShipping && Boolean(tuffnellsNotice(tuffnells));
  const newTuffnellsBooking = hasTuffnells && !tuffnells && !tuffnellsParcels.length;
  const hasTuffnellsLabels = labelledShipments.some(shipment => shipment.provider === "tuffnells");
  // One Tuffnells PDF covers the entire consignment, even when only the first parcel stores its path.
  const coveredTuffnellsParcels = hasTuffnellsLabels || tuffnells?.state === "voided" || (tuffnells?.state === "booked" && tuffnells.needs_label === false)
    ? tuffnellsParcels.filter(shipment => !labelledShipments.includes(shipment)).length : 0;
  const recoverTuffnellsLabels = tuffnells?.state === "booked" && (tuffnells.needs_label ?? !hasTuffnellsLabels);
  const palletwaysRecords = shipments.filter(shipment => shipment.provider === "palletways" && shipment.shipment_id && shipment.status !== "voided");
  const hasPalletways = Boolean(deliveryOption?.carrier_options?.palletways || palletwaysMode);
  const palletwaysOnly = hasPalletways && Object.keys(deliveryOption?.carrier_options ?? {}).length === 1;
  const newPalletwaysBooking = hasPalletways && !palletwaysRecords.length;
  const draftDeleted = viewingOrder?.palletways_draft_deleted && !viewingOrder.palletways_draft && !palletwaysRecords.length;
  const canRetrievePalletwaysLabels = !simulatedShipping && palletwaysRecords.length > 0;
  const replacePalletwaysLabels = canRetrievePalletwaysLabels && palletwaysRecords.every(row => row.label_path);
  const needsShippingLabel = (!pendingTuffnells || canRetrieveDpdTestLabels) && !(draftDeleted && !viewingOrder?.can_book_palletways)
    && !viewingOrder?.palletways_draft?.pending_action && !viewingOrder?.palletways_draft?.missing
    && !(palletwaysOnly && viewingOrder?.palletways_cancellation)
    && (canRetrieveDpdTestLabels || recoverTuffnellsLabels || labelledParcelCount + coveredTuffnellsParcels < expectedParcelCount || (!dpdTestShipment && viewingOrder?.dpd_ready_warning))
    && !(palletwaysOnly && canRetrievePalletwaysLabels);
  const bookingWarning = !needsShippingLabel || canRetrieveDpdTestLabels ? null
    : newTuffnellsBooking && !simulatedShipping && !viewingOrder?.can_book_tuffnells
      ? activePaidOrder ? "Tuffnells booking is disabled for this account." : "Tuffnells bookings require a paid, active delivery order."
    : !hasPalletways ? null
    : !viewingOrder?.can_book_palletways ? "New Palletways bookings require payment and an active delivery order."
    : !newPalletwaysBooking ? null
    : shippingMetadata?.booking_attempts?.palletways === "pending" ? "Check the previous booking with the depot before retrying."
    : !palletwaysMode || palletwaysMode === "disabled" ? "Palletways booking is disabled for this account."
    : null;
  const needsSuperAdmin = !canManagePayments && viewingOrder?.dpd_pickup_payment_confirmation_required === true;
  const canMarkPickupReady = !needsSuperAdmin && !canRetrieveDpdTestLabels && Boolean(viewingOrder?.can_mark_dpd_ready && !viewingOrder.dpd_ready_warning);
  const showReadyAction = viewingOrder && !needsSuperAdmin && pickupNeedsRefresh !== viewingOrder.id
    && (canMarkPickupReady || (!dpdTestShipment && viewingOrder.dpd_ready_warning));
  const pickupPaymentConfirmationRequired = !marketplace && showReadyAction && canMarkPickupReady && viewingOrder?.dpd_pickup_payment_confirmation_required === true;
  const readyWithPendingTransfer = viewingOrder?.dpd_pickup?.status === "ready" && pickupNeedsRefresh !== viewingOrder.id
    && viewingOrder.payment_status === "pending" && isBankTransferPayment(viewingOrder.payment_method);
  const readyDescription = [
    dpdTestShipment && "dpd-test-label-status",
    pickupPaymentConfirmationRequired && "dpd-pickup-payment",
    showReadyWarning && viewingOrder?.dpd_ready_warning && "order-ready-warning",
  ].filter(Boolean).join(" ");
  const shippingDisabled = shippingBusy !== null || trackingSync === "updating" || trackingSync === "checkingDraft" || refunding || reviewingRequest;
  const canCancelShipments = simulatedShipping
    ? shipments.some(shipment => shipment.status !== "voided")
    : !pendingTuffnells && tuffnells?.state !== "voided" && tuffnellsParcels.some(shipment =>
      (shipment.shipment_id || shipment.tracking_number) && ["pre_transit", "booked"].includes(shipment.status ?? ""));

  const handleDownloadShippingLabel = () => {
    if (!viewingOrder) return;
    const endpoint = `${getResolvedApiUrl()}/admin/orders/${viewingOrder.id}/shipping/label/download`;
    const link = document.createElement("a");
    link.href = primaryLabelShipment ? `${endpoint}?shipment=${shipments.indexOf(primaryLabelShipment)}` : endpoint;
    link.download = "";
    document.body.appendChild(link);
    link.click();
    link.remove();
  };

  return (
    <div className="space-y-6">
      <div className="flex justify-between items-center">
        <h1 className="text-3xl font-bold font-sans text-[#10275c]">Orders</h1>
      </div>

      {from && through && <div className="flex flex-wrap items-center gap-3 text-sm text-gray-700">
        <span>{from} – {through} · UK dates</span>
        <button type="button" className="font-medium text-indigo-700 hover:underline" onClick={() => changeScope(channel, true)}>Clear dates</button>
      </div>}
      <div className="grid gap-4 text-sm text-gray-700 sm:grid-cols-2 md:grid-cols-[minmax(0,1fr)_13rem_13rem]">
        <div className="min-w-0 sm:col-span-2 md:col-span-1">
          <label htmlFor="order-search" className="mb-1.5 block font-medium">Search orders</label>
          <input
            id="order-search"
            type="text"
            placeholder="Order ID, reference, name or email"
            value={searchTerm}
            onChange={(e) => { setSearchTerm(e.target.value); setPage(1); }}
            className="h-10 w-full rounded-md border border-gray-300 px-3 focus:outline-none focus:ring-2 focus:ring-primary"
          />
        </div>
        <div className="min-w-0">
          <label htmlFor="order-channel" className="mb-1.5 block font-medium">Sales channel</label>
          <select id="order-channel" value={channel} onChange={e => changeScope(e.target.value as OrderScope)}
            className="h-10 w-full rounded-md border border-gray-300 bg-white px-3 focus:outline-none focus:ring-2 focus:ring-primary">
            <option value="">All channels</option>
            {channels.filter(key => !key.startsWith("google-")).map(key => <option key={key} value={key}>{channelNames[key]}</option>)}
            <optgroup label="Website referrals">
              <option value="google-shopping">Google Shopping</option>
              <option value="google_free">Google free listings</option>
              <option value="google-ads">Google Ads</option>
            </optgroup>
          </select>
        </div>
        <div className="min-w-0">
          <label htmlFor="order-status" className="mb-1.5 block font-medium">Order status</label>
          <select
            id="order-status"
            value={statusFilter}
            onChange={(e) => { setStatusFilter(e.target.value); setPage(1); }}
            className="h-10 w-full rounded-md border border-gray-300 bg-white px-3 focus:outline-none focus:ring-2 focus:ring-primary"
          >
            <option value="all">All Statuses</option>
            <option value="pending">Pending</option>
            <option value="processing">Processing</option>
            <option value="shipped">Shipped</option>
            <option value="delivered">Delivered</option>
            <option value="ready_for_collection">Ready for Collection</option>
            <option value="collected">Collected</option>
            <option value="cancelled">Cancelled</option>
          </select>
        </div>
      </div>

      <div className="rounded-lg bg-white shadow overflow-x-auto text-sm md:text-base">
        <table className="min-w-full divide-y divide-gray-200">
          <thead className="bg-gray-50">
            <tr>
              <SortableTableHeader label="Order ID" sortKey="order_number" sort={sort} onSort={toggleSort} />
              <SortableTableHeader label="Customer" sortKey="customer_name" sort={sort} onSort={toggleSort} />
              <SortableTableHeader label="Date" sortKey="created_at" sort={sort} onSort={toggleSort} />
              <SortableTableHeader label="Total" sortKey="total" sort={sort} onSort={toggleSort} />
              <SortableTableHeader label="Status" sortKey="status" sort={sort} onSort={toggleSort} />
              <SortableTableHeader label="Payment" sortKey="payment_status" sort={sort} onSort={toggleSort} />
              <th className="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
            </tr>
          </thead>
          <tbody className="bg-white divide-y divide-gray-200">
            {loading || loadError ? (
              <tr>
                <td colSpan={7} className="px-6 py-10 text-center text-sm text-gray-500">
                  {loading ? <span role="status">Loading orders...</span> : <span role="alert">Failed to load orders. <button onClick={() => { setLoading(true); void loadOrders(); }} className="underline">Try again</button></span>}
                </td>
              </tr>
            ) : filteredOrders.length === 0 ? (
              <tr>
                <td colSpan={7} className="px-6 py-10 text-center text-sm text-gray-500">No orders found.</td>
              </tr>
            ) : (
              filteredOrders.map((order) => (
                <tr key={order.id} className="cursor-pointer hover:bg-gray-50" onClick={() => openOrder(order.id)}>
                  <td className="px-6 py-4 whitespace-nowrap">
                    <button type="button" className="block text-sm font-medium text-gray-900 hover:underline">{order.order_number}</button>
                    <OrderSource order={order} />
                    {order.external_order_ref && <p className="mt-1 text-xs text-gray-600">{order.external_order_ref}</p>}
                    <div className="mt-1">
                      {getFulfilmentMethod(order) === "click_collect" ? (
                        <span className="inline-flex items-center rounded-full bg-indigo-100 px-2.5 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-indigo-700">
                          Click & Collect
                        </span>
                      ) : (
                        <span className="inline-flex items-center rounded-full bg-sky-100 px-2.5 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-sky-800">
                          {order.order_channel && order.order_channel !== "website"
                            ? order.fulfilment_owner === "seller" ? "Midia dispatch" : "Marketplace delivery"
                            : "Delivery"}
                        </span>
                      )}
                    </div>
                    {canManagePayments && order.customer_requests_count > 0 && (
                      <div className="mt-1 flex items-center gap-2">
                        <span className="inline-flex items-center rounded-full bg-orange-100 px-2.5 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-orange">
                          {order.customer_requests_count} request{order.customer_requests_count > 1 ? "s" : ""}
                        </span>
                        {order.unread_customer_requests_count > 0 && (
                          <span className="inline-flex items-center rounded-full bg-red-100 px-2.5 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-red-700">
                            {order.unread_customer_requests_count} unread
                          </span>
                        )}
                      </div>
                    )}
                  </td>
                  <td className="px-6 py-4 whitespace-nowrap">
                    <div className="text-sm font-medium text-gray-900">{order.customer_name || "—"}</div>
                    <div className="text-sm text-gray-500">{order.customer_email}</div>
                  </td>
                  <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                    {new Date(order.created_at).toLocaleDateString()}
                  </td>
                  <td className="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">£{order.total}</td>
                  <td className="px-6 py-4 whitespace-nowrap">
                    <span className={`px-2 inline-flex text-xs leading-5 font-semibold rounded-full ${getOrderStatusBadgeClass(order.status)}`}>
                      {getOrderStatusLabel(order.status)}
                    </span>
                    {order.tracking_acknowledgement === "action_required" && <p className="mt-1 text-xs font-semibold text-amber-800">Check tracking</p>}
                    {!order.can_retrieve_dpd_test_labels && (order.dpd_pickup || order.can_mark_dpd_ready || order.dpd_ready_warning) && (
                      <p className="mt-1 text-xs text-gray-700">DPD pickup · {dpdPickupStatus(order.dpd_pickup, order.dpd_ready_warning)}</p>
                    )}
                    {tuffnellsNotice(order.tuffnells_booking) && (
                      <p className="mt-1 text-xs font-medium text-amber-800">
                        Tuffnells · {tuffnellsNotice(order.tuffnells_booking)}
                      </p>
                    )}
                  </td>
                  <td className="px-6 py-4 whitespace-nowrap">
                    <span className={`px-2 inline-flex text-xs leading-5 font-semibold rounded-full ${getPaymentStatusBadgeClass(order.payment_status)}`}>
                      {getPaymentStatusLabel(order.payment_status)}
                    </span>
                  </td>
                  <td className="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                    <button aria-label={`View order ${order.order_number}`} className="text-indigo-600 hover:text-indigo-900 mr-4">
                      <Eye className="h-4 w-4" />
                    </button>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>

      <nav aria-label="Order pagination" className="flex flex-wrap items-center justify-between gap-3 text-sm">
        <span aria-live="polite">Page {page} of {pagination.last_page} · {pagination.total} orders</span>
        <div className="flex gap-2">
          <button disabled={loading || page <= 1} onClick={() => setPage(value => value - 1)} className="rounded border px-3 py-2 disabled:opacity-50">Previous</button>
          <button disabled={loading || page >= pagination.last_page} onClick={() => setPage(value => value + 1)} className="rounded border px-3 py-2 disabled:opacity-50">Next</button>
        </div>
      </nav>

      {viewingOrder && (
        <AdminDialog onClose={closeOrder}>
          <div className="bg-white rounded-lg shadow-xl w-full max-w-4xl max-h-[90dvh] overflow-y-auto flex flex-col">
            <div className="flex items-center justify-between gap-3 px-4 py-4 sm:px-6 border-b border-gray-100 sticky top-0 bg-white z-10 flex-shrink-0">
              <div className="min-w-0 [overflow-wrap:anywhere]">
                <AdminDialogTitle className="text-xl font-bold font-sans text-[#10275c]">Order #{viewingOrder.order_number}</AdminDialogTitle>
                <OrderSource order={viewingOrder} />
              </div>
              <button type="button" aria-label="Close order" onClick={closeOrder} className="text-gray-400 hover:text-gray-500">
                <X className="h-6 w-6" />
              </button>
            </div>

            <div className="p-4 sm:p-6 space-y-8 [overflow-wrap:anywhere]">
              <div className="grid grid-cols-1 md:grid-cols-2 gap-8">
                <section aria-labelledby="order-customer-heading">
                  <h3 id="order-customer-heading" className="text-lg font-medium leading-6 text-gray-900 mb-4">Customer Details</h3>
                  <dl className="grid grid-cols-1 gap-x-4 gap-y-4 sm:grid-cols-2">
                    <div className="sm:col-span-1">
                      <dt className="text-sm font-medium text-gray-500">Name</dt>
                      <dd className="mt-1 text-sm text-gray-900">{marketplace ? customerDetail("name") : viewingOrder.customer_name}</dd>
                    </div>
                    <div className="sm:col-span-1">
                      <dt className="text-sm font-medium text-gray-500">Email</dt>
                      <dd className="mt-1 text-sm text-gray-900">{marketplace ? customerDetail("email") : viewingOrder.customer_email}</dd>
                    </div>
                    {marketplace && (
                      <div className="sm:col-span-2">
                        <dt className="text-sm font-medium text-gray-500">Phone</dt>
                        <dd className="mt-1 text-sm text-gray-900">{customerDetail("phone")}</dd>
                      </div>
                    )}
                    <div className="sm:col-span-2">
                      <dt className="text-sm font-medium text-gray-500">
                        {isClickCollectOrder ? "Customer Address (Billing/Contact)" : "Shipping Address"}
                      </dt>
                      <dd className="mt-1 break-words text-sm text-gray-900">
                        {!marketplace && !isClickCollectOrder && viewingOrder.company_name && <span className="block">{viewingOrder.company_name}</span>}
                        {marketplace ? <span className="whitespace-pre-line">{customerDetail("shipping_address")}</span> : viewingOrder.shipping_address}
                      </dd>
                    </div>
                    <div className="sm:col-span-2">
                      <dt className="text-sm font-medium text-gray-500">Delivery Option</dt>
                      <dd className="mt-1">
                        {isClickCollectOrder ? (
                          <span className="inline-flex items-center gap-1 rounded-full bg-indigo-100 px-3 py-1 text-xs font-semibold uppercase tracking-wider text-indigo-700">
                            <MapPin className="w-3.5 h-3.5" />
                            Click & Collect
                          </span>
                        ) : (
                          <span className="inline-flex items-center gap-1 rounded-full bg-sky-100 px-3 py-1 text-xs font-semibold uppercase tracking-wider text-sky-800">
                            <Truck className="w-3.5 h-3.5" />
                            Delivery
                          </span>
                        )}
                      </dd>
                      {!marketplace && viewingOrder.shipping_metadata?.selected_delivery_option && (
                        <div className="mt-2 text-sm text-[#10275c] space-y-1">
                          <p>
                            Service: <strong>{viewingOrder.shipping_metadata.selected_delivery_option.service || "-"}</strong>
                          </p>
                          {viewingOrder.shipping_metadata.selected_delivery_option.parcel_summary?.parcel_count > 1 && (
                            <p>
                              Parcels: <strong>{viewingOrder.shipping_metadata.selected_delivery_option.parcel_summary.parcel_count}</strong>
                              {typeof viewingOrder.shipping_metadata.selected_delivery_option.parcel_summary.total_weight_kg === "number"
                                ? ` (${Number(viewingOrder.shipping_metadata.selected_delivery_option.parcel_summary.total_weight_kg).toFixed(2)}kg total)`
                                : ""}
                            </p>
                          )}
                          <p>
                            ETA: <strong>{viewingOrder.shipping_metadata.selected_delivery_option.estimated_delivery_date || "-"}</strong>
                            {viewingOrder.shipping_metadata.selected_delivery_option.estimated_delivery_window_start
                              && viewingOrder.shipping_metadata.selected_delivery_option.estimated_delivery_window_end
                              ? ` (${viewingOrder.shipping_metadata.selected_delivery_option.estimated_delivery_window_start} - ${viewingOrder.shipping_metadata.selected_delivery_option.estimated_delivery_window_end})`
                              : ""}
                          </p>
                        </div>
                      )}
                    </div>
                    {!marketplace && canManagePayments && viewingOrder.billing_address && (
                      <div className="sm:col-span-2">
                        <dt className="text-sm font-medium text-gray-500">Billing Address</dt>
                        <dd className="mt-1 text-sm text-gray-900">{viewingOrder.billing_address}</dd>
                      </div>
                    )}
                    {(marketplace || viewingOrder.notes) && (
                      <div className="sm:col-span-2">
                        <dt className="text-sm font-medium text-gray-500">Notes</dt>
                        <dd className="mt-1 text-sm text-gray-900">{marketplace ? customerDetail("notes") : viewingOrder.notes}</dd>
                      </div>
                    )}
                  </dl>
                </section>

                <section aria-labelledby="order-payment-heading" className="space-y-4">
                  <h3 id="order-payment-heading" className="text-lg font-medium leading-6 text-gray-900">Order &amp; payment</h3>
                  <dl className="flex flex-wrap items-start gap-x-8 gap-y-4">
                    <div>
                      <dt className="text-sm font-medium text-gray-600">
                        {isClickCollectOrder ? <label htmlFor="collection-order-status">Order Status</label> : "Order Status"}
                      </dt>
                      <dd className="mt-1">
                        {isClickCollectOrder ? (
                          <select id="collection-order-status" value={viewingOrder.status} disabled={savingCollectionStatus}
                            onChange={event => updateCollectionStatus(event.target.value)}
                            className="block max-w-full rounded-md border border-gray-300 bg-white py-2 pl-3 pr-8 text-sm focus:border-indigo-500 focus:ring-indigo-500 disabled:opacity-60">
                            {viewingOrder.status && !collectionStatuses.includes(viewingOrder.status) && (
                              <option value={viewingOrder.status} disabled>{getOrderStatusLabel(viewingOrder.status)} (current)</option>
                            )}
                            {collectionStatuses.map(status => <option key={status} value={status}>{getOrderStatusLabel(status)}</option>)}
                          </select>
                        ) : (
                          <span className={`inline-flex rounded-full px-2.5 py-1 text-sm font-semibold ${getOrderStatusBadgeClass(viewingOrder.status)}`}>
                            {getOrderStatusLabel(viewingOrder.status)}
                          </span>
                        )}
                      </dd>
                    </div>
                    <div>
                      <dt className="text-sm font-medium text-gray-600">Payment Status</dt>
                      <dd className="mt-1">
                        <span className={`inline-flex rounded-full px-2.5 py-1 text-sm font-semibold ${getPaymentStatusBadgeClass(viewingOrder.payment_status)}`}>
                          {getPaymentStatusLabel(viewingOrder.payment_status)}
                        </span>
                      </dd>
                    </div>
                  </dl>
                  {marketplace ? <MarketplaceOrderDetails order={viewingOrder} /> : canManagePayments && <>
                  {viewingOrder.can_confirm_bank_payment && (
                    <Button type="button" variant="outline" onClick={confirmBankPayment} disabled={shippingDisabled}>
                      Confirm bank payment received
                    </Button>
                  )}
                  {viewingOrder.payment_status === "manual_refund_pending" && isBankTransferPayment(viewingOrder.payment_method) && !viewingOrder.stripe_payment_intent_id && (
                    <Button type="button" variant="outline" onClick={confirmBankRefund} disabled={shippingDisabled}>Confirm bank refund sent</Button>
                  )}
                  {viewingOrder.stripe_payment_intent_id && (viewingOrder.payment_status === "paid" || viewingOrder.payment_status === "partially_refunded") && (
                    <div className="pt-2 border-t border-gray-100 flex flex-col gap-2">
                      <p className="text-xs font-semibold text-gray-500 uppercase tracking-wider">Stripe Actions</p>
                      <button type="button" onClick={() => handleRefund()} disabled={shippingDisabled}
                        className="inline-flex items-center justify-center gap-2 rounded-md bg-red-50 px-3 py-2 text-sm font-semibold text-red-700 hover:bg-red-100 disabled:opacity-50">
                        {refunding ? <RefreshCcw className="w-4 h-4 animate-spin" /> : <RotateCcw className="w-4 h-4" />}
                        Full Refund via Stripe
                      </button>
                      <button type="button" disabled={shippingDisabled}
                        onClick={() => {
                          const amt = prompt("Enter partial refund amount (£):");
                          if (amt) handleRefund(parseFloat(amt));
                        }}
                        className="inline-flex items-center justify-center gap-2 rounded-md border border-gray-200 bg-white px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50">
                        Partial Refund...
                      </button>
                    </div>
                  )}
                  {viewingOrder.stripe_receipt_url && (
                    <a href={viewingOrder.stripe_receipt_url} target="_blank" rel="noopener noreferrer"
                      className="inline-flex items-center gap-2 text-sm text-indigo-600 hover:text-indigo-800 font-medium">
                      <Eye className="w-4 h-4" />View Stripe Receipt
                    </a>
                  )}
                  </>}
                </section>
              </div>

              {marketplace ? (
                viewingOrder.fulfilment_owner === "seller" && viewingOrder.dispatch &&
                <MarketplaceShipping key={viewingOrder.id} id={viewingOrder.id} dispatch={viewingOrder.dispatch}
                  orderStatus={viewingOrder.status} pickup={viewingOrder.dpd_pickup} canMarkReady={canMarkPickupReady}
                  pickupBusy={shippingDisabled} needsRefresh={pickupNeedsRefresh === viewingOrder.id}
                  onPickup={handlePickup} onUpdate={handleDispatchUpdate} />
              ) : <>
              {canManagePayments && viewingOrder.bank_transfer_details && (
                <section className="rounded-xl border border-[#fed7aa] bg-[#fff7ed] p-6">
                  <h3 className="text-lg font-semibold text-[#10275c] mb-3">Bank transfer details</h3>
                  {viewingOrder.bank_transfer_details.test_only && (
                    <p className="mb-3 text-sm font-medium text-amber-900">Test only. Do not send money to this account.</p>
                  )}
                  <dl className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm">
                    {viewingOrder.bank_transfer_details.bank_name && <div><dt className="text-gray-500">Bank</dt><dd className="font-medium text-gray-900">{viewingOrder.bank_transfer_details.bank_name}</dd></div>}
                    {viewingOrder.bank_transfer_details.reference && <div><dt className="text-gray-500">Payment reference</dt><dd className="font-medium text-gray-900">{viewingOrder.bank_transfer_details.reference}</dd></div>}
                    {viewingOrder.bank_transfer_details.account_name && <div><dt className="text-gray-500">Account Name</dt><dd className="font-medium text-gray-900">{viewingOrder.bank_transfer_details.account_name}</dd></div>}
                    {viewingOrder.bank_transfer_details.sort_code && <div><dt className="text-gray-500">Sort Code</dt><dd className="font-medium text-gray-900">{viewingOrder.bank_transfer_details.sort_code}</dd></div>}
                    {viewingOrder.bank_transfer_details.account_number && <div><dt className="text-gray-500">Account Number</dt><dd className="font-medium text-gray-900">{viewingOrder.bank_transfer_details.account_number}</dd></div>}
                    {viewingOrder.bank_transfer_details.iban && <div><dt className="text-gray-500">IBAN</dt><dd className="font-medium text-gray-900">{viewingOrder.bank_transfer_details.iban}</dd></div>}
                    {viewingOrder.bank_transfer_details.bic_swift && <div><dt className="text-gray-500">BIC / SWIFT</dt><dd className="font-medium text-gray-900">{viewingOrder.bank_transfer_details.bic_swift}</dd></div>}
                  </dl>
                </section>
              )}

              {canManagePayments && viewingOrder.customer_requests?.length > 0 && (
                <section className="rounded-xl border border-[#fed7aa] bg-[#fff7ed] p-6 space-y-5">
                  <div className="flex items-start gap-3">
                    <div className="rounded-full bg-white p-2 text-[#eb5c10]">
                      <RotateCcw className="w-5 h-5" />
                    </div>
                    <div>
                      <h3 className="text-lg font-semibold text-[#10275c]">Cancellation & Refund Requests</h3>
                      <p className="mt-1 text-sm text-[#6e7a92]">
                        Customer requests for this order appear here so admins can review them alongside status and payment updates.
                      </p>
                    </div>
                  </div>

                  <div className="space-y-4">
                    {viewingOrder.customer_requests.map((request: any) => (
                      <article key={request.id} className="rounded-lg border border-[#fdba74] bg-white p-5 space-y-4">
                        <div className="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
                          <div className="flex flex-wrap items-center gap-2">
                            <span className="inline-flex items-center rounded-full bg-orange-100 px-3 py-1 text-[11px] font-semibold uppercase tracking-wider text-orange">
                              {getRequestTypeLabel(request.request_type)}
                            </span>
                            <span className={`inline-flex items-center rounded-full px-3 py-1 text-[11px] font-semibold uppercase tracking-wider ${request.request_status === "approved" ? "bg-green-100 text-green-700" : request.request_status === "rejected" ? "bg-slate-200 text-slate-700" : "bg-yellow-100 text-yellow-700"}`}>
                              {getRequestStatusLabel(request.request_status)}
                            </span>
                            <span className={`inline-flex items-center rounded-full px-3 py-1 text-[11px] font-semibold uppercase tracking-wider ${request.read ? "bg-slate-100 text-slate-600" : "bg-red-100 text-red-700"}`}>
                              {request.read ? "Read" : "Unread"}
                            </span>
                          </div>
                          <p className="text-xs text-[#6e7a92]">{new Date(request.created_at).toLocaleString()}</p>
                        </div>

                        <div>
                          <p className="text-xs font-semibold uppercase tracking-wider text-[#6e7a92]">Reason</p>
                          <p className="mt-1 text-sm font-semibold text-[#10275c]">{request.reason || "No reason provided"}</p>
                        </div>

                        <div>
                          <p className="text-xs font-semibold uppercase tracking-wider text-[#6e7a92]">Details</p>
                          <div className="mt-2 rounded-lg bg-[#fffaf5] p-4 text-sm leading-relaxed text-[#4b5563] whitespace-pre-wrap">
                            {request.details || request.message}
                          </div>
                        </div>

                        {request.request_status === "pending" && (
                          <div className="flex flex-wrap gap-3 pt-2">
                            <button
                              type="button"
                              disabled={shippingDisabled}
                              onClick={() => handleReviewRequest(request.id, "approved")}
                              className="inline-flex items-center rounded-md bg-orange px-4 py-2 text-sm font-semibold text-white hover:bg-orange-hover"
                            >
                              Accept Cancellation
                            </button>
                            <button
                              type="button"
                              disabled={shippingDisabled}
                              onClick={() => handleReviewRequest(request.id, "rejected")}
                              className="inline-flex items-center rounded-md border border-[#cad4e4] bg-white px-4 py-2 text-sm font-semibold text-[#10275c] hover:bg-[#f4f7f9]"
                            >
                              Reject Request
                            </button>
                          </div>
                        )}
                      </article>
                    ))}
                  </div>
                </section>
              )}

              {isClickCollectOrder ? (
                <section className="rounded-xl border border-[#cad4e4] bg-[#f8fafc] p-6 space-y-4">
                  <h3 className="text-lg font-semibold text-[#10275c] flex items-center gap-2">
                    <MapPin className="w-5 h-5 text-[#eb5c10]" />
                    Collection Order
                  </h3>
                  <p className="text-sm text-gray-700">
                    This order is marked as <strong>Click &amp; Collect</strong>. Shipping labels and tracking are not applicable.
                  </p>
                  <p className="text-sm text-gray-700">
                    Shipping charge: <strong>£0.00</strong>
                  </p>
                </section>
              ) : (
                <section aria-labelledby="order-shipping-title" className="min-w-0 rounded-xl border border-slate-200 bg-white shadow-sm">
                  <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-3 px-4 py-4 sm:px-5">
                    <div className="flex min-w-0 items-center gap-3">
                      <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-orange-light text-[#af4912]">
                        <Truck className="size-5" aria-hidden="true" />
                      </span>
                      <div className="flex min-w-0 flex-wrap items-center gap-2">
                        <h3 id="order-shipping-title" className="text-lg font-semibold leading-6 text-[#10275c]">Shipping</h3>
                        {simulatedShipping && (
                          <span title="Simulated shipping · No carrier booking" className="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-inset ring-amber-200">
                            Test mode<span className="sr-only"> — no carrier booking</span>
                          </span>
                        )}
                      </div>
                    </div>
                    <div role="group" aria-label="Shipping actions" className="grid w-full max-w-full gap-2 empty:hidden min-[520px]:auto-cols-fr min-[520px]:grid-flow-col sm:flex sm:w-auto sm:flex-none sm:flex-wrap">
                      {needsShippingLabel && newPalletwaysBooking && palletwaysOnly && !bookingWarning && !simulatedShipping && (
                        <Button type="button" variant="outline" className={secondaryShippingButton}
                          onClick={() => handleCreateShippingLabel(true)} disabled={shippingDisabled}>
                          Create Palletways draft
                        </Button>
                      )}
                      {needsShippingLabel && !bookingWarning && !(newPalletwaysBooking && palletwaysOnly && palletwaysMode === "draft") && (
                        <Button
                          type="button"
                          variant={canMarkPickupReady ? "outline" : "default"}
                          onClick={() => handleCreateShippingLabel()}
                          aria-describedby={canRetrieveDpdTestLabels ? "dpd-test-label-status" : undefined}
                          disabled={shippingDisabled}
                          className={canMarkPickupReady ? secondaryShippingButton : primaryShippingButton}
                        >
                          <Tag aria-hidden="true" />
                          {canRetrieveDpdTestLabels ? "Retrieve DPD test labels"
                            : newPalletwaysBooking && palletwaysMode === "confirm" ? "Book and send to depot"
                            : newTuffnellsBooking && !simulatedShipping ? "Book delivery"
                            : recoverTuffnellsLabels ? "Retrieve Tuffnells labels" : "Create shipping label"}
                        </Button>
                      )}
                      {showReadyAction && (
                        <MarkReadyForPickup
                          onClick={() => handlePickup("ready")}
                          variant={canMarkPickupReady ? "default" : "outline"}
                          disabled={shippingBusy !== null || (canMarkPickupReady && trackingSync === "updating")}
                          aria-describedby={readyDescription || undefined}
                          className={canMarkPickupReady ? primaryShippingButton : secondaryShippingButton}
                        />
                      )}
                    </div>
                  </div>
                  {dpdTestShipment && (
                    <p id="dpd-test-label-status" role="status" className="mx-4 mb-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 sm:mx-5">
                      <strong>Test only.</strong>{" "}
                      {canRetrieveDpdTestLabels ? "DPD saved this test shipment. Retrieve its labels without booking another shipment." : (
                        <>
                          One document contains the labels for all DPD parcels. Do not use these labels for dispatch.{" "}
                          {viewingOrder.payment_status === "pending" && !canMarkPickupReady && !viewingOrder.dpd_pickup
                            ? "Payment is pending. Pickup is unavailable for this order."
                            : "Marking ready queues a test pickup only."}
                        </>
                      )}
                    </p>
                  )}
                  {needsSuperAdmin && (
                    <p role="status" className="mx-4 mb-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 sm:mx-5">
                      A Super Admin must confirm payment before you can mark this order ready for pickup.
                    </p>
                  )}
                  {pickupPaymentConfirmationRequired && (
                    <p id="dpd-pickup-payment" role="status" className="mx-4 mb-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 sm:mx-5">
                      <strong>Bank transfer pending.</strong> Mark ready only after receiving payment by bank transfer, cash or card. This authorises DPD pickup and leaves the payment status unchanged.
                    </p>
                  )}
                  {readyWithPendingTransfer && (
                    <p role="status" className="mx-4 mb-3 text-sm text-slate-700 sm:mx-5">
                      DPD pickup is authorised. Payment status is still pending.
                    </p>
                  )}
                  {bookingWarning && <p role="status" className="mx-4 mb-3 text-sm text-amber-800 sm:mx-5">{bookingWarning}</p>}
                  {pendingTuffnells && tuffnells && (
                    <TuffnellsBookingPanel key={`tuffnells-${viewingOrder.id}`} booking={tuffnells} active={activePaidOrder} busy={shippingDisabled}
                      onFind={() => handleTuffnellsBooking()} onConfirm={handleTuffnellsBooking} />
                  )}
                  {hasTuffnellsLabels && (
                    <p className="mx-4 mb-3 text-sm text-slate-700 sm:mx-5">
                      <strong>Tuffnells labels.</strong> Print each long parcel’s label twice and attach one copy at each end.
                    </p>
                  )}
                  {draftDeleted && (
                    <p role="status" className="mx-4 mb-3 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-950 sm:mx-5">
                      <strong>Draft deleted</strong> · Palletways confirmed deletion. Discard any printed labels.
                    </p>
                  )}
                  {((newPalletwaysBooking && needsShippingLabel) || viewingOrder.palletways_draft) && (
                    <PalletwaysPacking parcels={deliveryOption?.carrier_options?.palletways?.parcels} />
                  )}
                  {viewingOrder.palletways_draft && (
                    <PalletwaysDraftPanel draft={viewingOrder.palletways_draft} busy={shippingDisabled} onAction={managePalletwaysDraft} />
                  )}
                  {!dpdTestShipment && showReadyWarning && viewingOrder.dpd_ready_warning && (
                    <p id="order-ready-warning" role="alert" className="mx-4 mb-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 sm:mx-5">
                      {viewingOrder.dpd_ready_warning}
                    </p>
                  )}

                  <div role="group" aria-label="Shipment tools" className="mx-4 flex flex-wrap items-center gap-2 border-t border-slate-100 py-3 empty:hidden sm:mx-5">
                    {labelledParcelCount > 0 && (
                      <Button type="button" onClick={handleDownloadShippingLabel} aria-describedby={primaryLabelShipment?.dpd_test_label ? "dpd-test-label-status" : undefined}
                        className={`${shippingButton} bg-neutral-700 text-white hover:bg-neutral-800`}>
                        <Download aria-hidden="true" />
                        {primaryLabelShipment?.dpd_test_label ? "Download DPD test labels" : "Download shipping label"}
                      </Button>
                    )}
                    {canRetrievePalletwaysLabels && (
                      <Button type="button" variant="outline" onClick={handleRetrievePalletwaysLabels} disabled={shippingDisabled}
                        className={secondaryShippingButton}>
                        <Download aria-hidden="true" />{replacePalletwaysLabels ? "Refresh Palletways labels" : "Retrieve Palletways labels"}
                      </Button>
                    )}
                    {canCancelShipments && (
                      <Button type="button" variant="destructive-outline" onClick={handleVoidShipment} disabled={shippingDisabled}
                        className="h-auto min-h-10 max-w-full whitespace-normal rounded-lg font-semibold md:ml-auto">
                        <XCircle className={shippingBusy === "void" ? "animate-spin" : undefined} aria-hidden="true" />
                        {simulatedShipping ? "Cancel shipment" : "Cancel Tuffnells booking"}
                      </Button>
                    )}
                  </div>

                  <dl className="grid gap-2 border-y border-slate-200 bg-slate-50 px-4 py-3.5 sm:grid-cols-[0.85fr_1.25fr_1fr_1.65fr] sm:gap-0 sm:divide-x sm:divide-slate-200 sm:px-5 [&>div]:min-w-0 [&_dt]:text-xs [&_dt]:font-medium [&_dt]:text-slate-600">
                    <div className="grid grid-cols-[6.25rem_minmax(0,1fr)] gap-2 sm:block sm:pr-4">
                      <dt>Carrier</dt>
                      <dd className="break-words text-sm font-semibold text-[#10275c] sm:mt-1">{shippingSummary.carrier || "—"}</dd>
                    </div>
                    <div className="grid grid-cols-[6.25rem_minmax(0,1fr)] gap-2 sm:block sm:px-4">
                      <dt>Service</dt>
                      <dd className="break-words text-sm font-semibold text-[#10275c] sm:mt-1">{shippingSummary.service || "—"}</dd>
                    </div>
                    <div className="grid grid-cols-[6.25rem_minmax(0,1fr)] gap-2 sm:block sm:px-4">
                      <dt>Shipping status</dt>
                      <dd className="break-words text-sm font-semibold text-[#10275c] first-letter:uppercase sm:mt-1">
                        {shippingStatusLabel(shippingSummary.status || "—")}
                      </dd>
                    </div>
                    <div className="grid grid-cols-[6.25rem_minmax(0,1fr)] gap-2 sm:block sm:pl-4">
                      <dt>Shipment ID</dt>
                      <dd className="select-all break-all font-mono text-xs leading-5 text-slate-700 sm:mt-1">{shipmentId || "—"}</dd>
                    </div>
                  </dl>

                  <PalletwaysFuelReview key={viewingOrder.id} breakdown={deliveryOption?.carrier_options?.palletways?.price_breakdown} />
                  <div className="px-4 sm:px-5">
                    <div className="space-y-2 py-4 empty:hidden">
                      {shippingSummary.tracking_number && (
                        <dl className="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                          <dt className="text-sm font-semibold text-[#10275c]">{hasSeparateTracking ? "Primary tracking number" : "Tracking number"}</dt>
                          <dd className="min-w-0 select-all break-all font-mono text-sm text-[#10275c]">{shippingSummary.tracking_number}</dd>
                        </dl>
                      )}
                      {trackingSync === "updating" && <p role="status" className="text-xs text-slate-600">Updating carrier tracking…</p>}
                      {trackingSync === "failed" && <p role="status" className="text-xs text-amber-800">Carrier tracking is unavailable. Showing the last saved status.</p>}
                      <CarrierShipments orderId={viewingOrder.id} shipments={shipments} mode={viewingOrder.shipping_metadata?.mode}
                        cancellationHandled={Boolean(viewingOrder.palletways_cancellation || viewingOrder.palletways_draft)} summary={shippingSummary} />
                      {trackingDetail && trackingDetail !== (singleShipment?.tracking_detail || singleShipment?.provider_status) && (
                        <p className="text-sm text-slate-700">Latest carrier detail: {trackingDetail}</p>
                      )}
                    </div>
                    {!canRetrieveDpdTestLabels && (
                      <DpdPickupControls pickup={viewingOrder.dpd_pickup} canMarkReady={canMarkPickupReady} labelWarning={viewingOrder.dpd_ready_warning}
                        busy={shippingDisabled} needsRefresh={pickupNeedsRefresh === viewingOrder.id} onCancel={() => handlePickup("cancel")} />
                    )}
                  </div>
                </section>
              )}

              </>}
              <div>
                <h3 className="text-lg font-medium leading-6 text-gray-900 mb-4">Order Items</h3>
                <div className="rounded-lg bg-gray-50 p-6 border">
                  {viewingOrder.items?.map((item: any, idx: number) => (
                    <div key={idx} className="flex justify-between items-center py-4 border-b last:border-0">
                      <div>
                        <p className="text-sm font-medium text-gray-900">{item.quantity}x {item.product_name}</p>
                        {item.sku && <p className="mt-1 text-xs text-gray-600">SKU {item.sku}</p>}
                        {item.variant_details && (
                          <div className="mt-1 space-y-1">
                            {Object.entries(item.variant_details).map(([opt, value]: [string, any]) => (
                              <p key={opt} className="text-xs text-[#eb5c10] font-bold uppercase tracking-wider">
                                {opt}: {value?.value ?? value}
                              </p>
                            ))}
                          </div>
                        )}
                      </div>
                      <p className="text-sm text-gray-900">{item.product_price}</p>
                    </div>
                  ))}
                  <div className="mt-4 flex justify-between items-center pt-4 border-t font-semibold">
                    <p className="text-gray-900">Total</p>
                    <p className="text-gray-900">£{viewingOrder.total}</p>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </AdminDialog>
      )}
      <Dialog
        open={Boolean(bankRefundRequest)}
        onOpenChange={(open) => {
          if (open) return;
          if (bankRefundAcknowledged && !reviewingRequest) {
            setBankRefundRequest(null);
            setBankRefundAcknowledged(false);
          }
        }}
      >
        <DialogContent
          hideCloseButton
          overlayClassName="z-[110]"
          className="z-[120] max-w-md p-5"
          onEscapeKeyDown={(event) => {
            if (!bankRefundAcknowledged || reviewingRequest) event.preventDefault();
          }}
          onPointerDownOutside={(event) => {
            if (!bankRefundAcknowledged || reviewingRequest) event.preventDefault();
          }}
        >
          <DialogHeader>
            <DialogTitle>Manual Bank Transfer Refund</DialogTitle>
            <DialogDescription>
              Order {viewingOrder?.order_number} was paid by bank transfer. Return the money through your bank, then select “Confirm bank refund sent” on this order.
            </DialogDescription>
          </DialogHeader>
          <label className="flex items-start gap-3 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-gray-800">
            <input
              type="checkbox"
              checked={bankRefundAcknowledged}
              onChange={(event) => setBankRefundAcknowledged(event.target.checked)}
              disabled={reviewingRequest}
              className="mt-0.5 h-4 w-4 accent-orange"
            />
            <span>I understand that I must send the refund through my bank and confirm it on this order.</span>
          </label>
          <DialogFooter>
            <button
              type="button"
              onClick={() => {
                setBankRefundRequest(null);
                setBankRefundAcknowledged(false);
              }}
              disabled={!bankRefundAcknowledged || reviewingRequest}
              className="rounded-md border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 disabled:cursor-not-allowed disabled:opacity-50"
            >
              Cancel
            </button>
            <button
              type="button"
              onClick={() => bankRefundRequest && handleReviewRequest(bankRefundRequest.id, "approved", true)}
              disabled={!bankRefundAcknowledged || reviewingRequest}
              className="rounded-md bg-orange px-4 py-2 text-sm font-semibold text-white hover:bg-orange-hover disabled:cursor-not-allowed disabled:opacity-50"
            >
              {reviewingRequest ? "Approving..." : "Acknowledge & Approve"}
            </button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
