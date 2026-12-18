import { Button } from "@/components/ui/button";
import { Send, Trash2 } from "lucide-react";

export type DraftAction = "confirm" | "delete";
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

function canDeleteDraft(draft: PalletwaysDraft) {
  return draft.can_delete && !draft.missing && (!draft.pending_action || (
    draft.pending_action === "delete" && draft.delete_verification === "outstanding" && draft.delete_version != null
  ));
}

function draftStatus(draft: PalletwaysDraft) {
  if (draft.missing || draft.delete_verification === "missing") return "Draft not found";
  if (draft.pending_action === "confirm") return "Dispatch unverified";
  if (draft.pending_action === "delete") {
    return draft.delete_verification === "outstanding" ? "Draft saved" : "Deletion unverified";
  }
  return "Draft saved – Awaiting confirmation";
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
  const deletable = canDeleteDraft(draft);
  const confirmable = !draft.pending_action && !draft.missing && draft.can_confirm;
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
        <span role="status" className="rounded bg-amber-100 px-2 py-1 text-xs font-semibold text-amber-900">
          {draftStatus(draft)}
        </span>
      </div>
      <p className="break-all font-mono text-xs">{draft.reference}</p>
      <p className="tabular-nums">{draft.lifts} {draft.lifts === 1 ? "lift" : "lifts"} · {units} · {draft.weight_kg} kg declared</p>
      <div className="flex flex-wrap gap-2 empty:hidden">
        {deletable && (
          <Button type="button" variant="outline" size="sm" className="border-red-200 text-red-700 hover:bg-red-50 hover:text-red-800" disabled={busy} onClick={discard}>
            <Trash2 aria-hidden="true" />Delete draft
          </Button>
        )}
        {confirmable && (
          <Button type="button" size="sm" className="h-auto min-h-9 whitespace-normal bg-[#10275c] hover:bg-[#1b3879]" disabled={busy} onClick={confirm}>
            <Send aria-hidden="true" />Confirm and send to depot
          </Button>
        )}
      </div>
    </section>
  );
}
