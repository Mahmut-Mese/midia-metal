import { useState } from "react";
import { Button } from "@/components/ui/button";
import type { PalletwaysCancellation } from "@/types/order";

interface Props {
  task: PalletwaysCancellation;
  busy: boolean;
  onRecord: (response: string) => Promise<void>;
}

export default function PalletwaysCancellationPanel({ task, busy, onRecord }: Props) {
  const [response, setResponse] = useState("");
  const [confirmed, setConfirmed] = useState(false);

  if (!task.required) {
    return (
      <div className="mx-4 mb-3 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-950 sm:mx-5">
        <p className="font-semibold">Palletways cancellation recorded</p>
        <p className="mt-1 whitespace-pre-wrap break-words">{task.response}</p>
        {task.recorded_at && <time className="text-xs" dateTime={task.recorded_at}>{new Date(task.recorded_at).toLocaleString("en-GB")}</time>}
      </div>
    );
  }

  return (
    <section aria-label="Palletways cancellation" className="mx-4 mb-3 space-y-3 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950 sm:mx-5">
      <div role="alert">
        <h4 className="font-semibold">Palletways cancellation required</h4>
        <p>Refunding or cancelling an order leaves carrier bookings open. Check each reference before recording the outcome.</p>
      </div>
      <ul className="space-y-1">
        {task.consignments.map(job => (
          <li key={job.reference} className="break-words">
            <strong className="select-all font-mono">{job.reference}</strong>{" · "}
            {job.uncertain ? "Check with the depot whether this was booked. Cancel any active job."
              : job.draft ? "Delete the draft here if available, or in the Palletways portal. If already confirmed, contact the depot."
              : "Contact the Palletways depot to cancel this consignment."}
          </li>
        ))}
      </ul>
      <label className="block font-medium">
        Depot reply or portal deletion details
        <textarea rows={2} maxLength={500} className="mt-1 block w-full rounded border border-amber-300 bg-white px-3 py-2 font-normal"
          value={response} disabled={busy} onChange={event => setResponse(event.target.value)} />
      </label>
      <label className="flex items-start gap-2">
        <input type="checkbox" className="mt-1" checked={confirmed} disabled={busy} onChange={event => setConfirmed(event.target.checked)} />
        I verified that no listed consignment is still active.
      </label>
      <Button type="button" size="sm" disabled={busy || !confirmed || !response.trim()} onClick={() => onRecord(response.trim())}>
        Record cancellation
      </Button>
    </section>
  );
}
