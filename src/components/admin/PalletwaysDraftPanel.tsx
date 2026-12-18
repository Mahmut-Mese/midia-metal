import { Button } from "@/components/ui/button";
import { RefreshCcw, Send, Trash2 } from "lucide-react";

export type DraftAction = "confirm" | "delete" | "check";
export interface PalletwaysDraft {
  reference: string;
  pending_action: "confirm" | "delete" | null;
  delete_verification?: "outstanding" | "missing" | "unverified" | null;
  delete_version?: number | null;
  missing?: boolean;
  can_confirm: boolean;
  can_delete: boolean;
  weight_kg: number;
  lifts: number;
  units: Record<string, number>;
}

export function canDeleteDraft(draft: PalletwaysDraft) {
  return draft.can_delete && !draft.missing && (!draft.pending_action || (
    draft.pending_action === "delete" && draft.delete_verification === "outstanding" && draft.delete_version != null
  ));
}

export function deletionNotice(draft?: PalletwaysDraft | null) {
  if (draft?.pending_action !== "delete") return null;
  if (draft.delete_verification === "missing" || draft.missing) {
    return {
      badge: "Manual check required",
      message: "Palletways could not find the draft. Ask the depot to verify deletion.",
    };
  }
  if (draft.delete_verification === "outstanding") {
    return {
      badge: "Still outstanding",
      message: "Palletways still lists this draft as NOT SENT after the deletion request.",
    };
  }
  return {
    badge: "Verification pending",
    message: "Deletion is unverified. Check Outstanding Consignments in Pallet Connect.",
  };
}

interface Props {
  draft: PalletwaysDraft;
  busy: boolean;
  onAction: (action: DraftAction) => Promise<void>;
}

interface PackedPallet {
  reference: string;
  distance_unit: string;
  mass_unit: string;
  length: number;
  width: number;
  height: number;
  weight: number;
}

export function PalletwaysPacking({ parcels }: { parcels?: PackedPallet[] }) {
  if (!parcels?.length || !parcels.every(p => p.distance_unit === "cm" && p.mass_unit === "kg")) return null;
  const wide = parcels.some(p => Math.min(p.length, p.width) > 100);
  return (
    <div className="mx-4 mb-3 space-y-1 text-sm text-slate-700 sm:mx-5">
      <h4 className="font-semibold text-[#10275c]">Quoted pallet dimensions</h4>
      {parcels.map((p, i) => (
        <p key={p.reference} className="tabular-nums">Pallet {i + 1} · {p.length} × {p.width} × {p.height} cm · {p.weight} kg</p>
      ))}
      <p>Check the packed height and weight, including the pallet, before dispatch.</p>
      {wide && <p className="font-medium text-amber-800">Check this wider base with the depot. The UK tariff allows up to 120 × 120 cm.</p>}
    </div>
  );
}

export default function PalletwaysDraftPanel({ draft, busy, onAction }: Props) {
  const units = Object.entries(draft.units).map(([type, count]) => `${count} × ${type}`).join(", ");
  const pending = draft.pending_action;
  const deletion = deletionNotice(draft);
  const deletable = canDeleteDraft(draft);
  const confirm = () => {
    if (window.confirm(`Send draft ${draft.reference} (${units}, ${draft.weight_kg} kg) to the depot now? Charges may apply. Once sent, contact the depot for changes or cancellation.`)) {
      void onAction("confirm");
    }
  };
  const discard = () => {
    if (window.confirm(`Delete outstanding draft ${draft.reference} from Pallet Connect? Discard any printed labels. This leaves the order and payment unchanged.`)) {
      void onAction("delete");
    }
  };

  return (
    <section aria-label="Palletways draft" className="mx-4 mb-4 space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700 sm:mx-5">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h4 className="font-semibold text-[#10275c]">Pallet Connect draft</h4>
        <span className="rounded bg-amber-100 px-2 py-1 text-xs font-semibold text-amber-900">
          {deletion?.badge ?? (pending ? "Verification pending" : draft.missing ? "Draft not found" : "Draft saved – Awaiting confirmation")}
        </span>
      </div>
      <p className="break-all font-mono text-xs">{draft.reference}</p>
      <p className="tabular-nums">{draft.lifts} {draft.lifts === 1 ? "lift" : "lifts"} · {units} · {draft.weight_kg} kg declared</p>
      {deletion ? (
        <p role="alert">
          {deletion.message} {deletable
            ? "We’ll check the status again before deleting it."
            : "Use Check status to verify without resending the request. Do not book again."}
        </p>
      ) : pending ? (
        <p role="alert">Palletways has yet to verify dispatch. Check Outstanding Consignments before taking further action. Do not book again.</p>
      ) : draft.missing ? (
        <p role="alert">Palletways could not find this draft. Confirm its status with the depot before rebooking.</p>
      ) : (
        <p>{draft.can_confirm
          ? "Check the reference, weight and destination in Pallet Connect → Outstanding Cons. before dispatch."
          : "Check this reference in Pallet Connect → Outstanding Cons."}</p>
      )}
      <div className="flex flex-wrap gap-2">
        <Button type="button" variant="outline" size="sm" disabled={busy} onClick={() => void onAction("check")}>
          <RefreshCcw aria-hidden="true" />Check status
        </Button>
        {deletable && (
          <Button type="button" variant="outline" size="sm" className="border-red-200 text-red-700 hover:bg-red-50 hover:text-red-800" disabled={busy} onClick={discard}>
            <Trash2 aria-hidden="true" />Delete draft
          </Button>
        )}
        {!pending && !draft.missing && draft.can_confirm && (
          <Button type="button" size="sm" className="h-auto min-h-9 whitespace-normal bg-[#10275c] hover:bg-[#1b3879]" disabled={busy} onClick={confirm}>
            <Send aria-hidden="true" />Confirm and send to depot
          </Button>
        )}
      </div>
    </section>
  );
}
