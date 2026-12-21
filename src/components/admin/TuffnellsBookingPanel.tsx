import { useState } from "react";
import { ExternalLink } from "lucide-react";
import { Button } from "@/components/ui/button";

export interface TuffnellsBooking {
  state: "awaiting_payment" | "needs_review" | "price_changed" | "booked" | "voided";
  reference: string;
  checkout_url?: string | null;
  tracking_number?: string | null;
  total_pence?: number | null;
  new_total_pence?: number | null;
  needs_label?: boolean;
}

function price(pence?: number | null) {
  return typeof pence === "number" && Number.isSafeInteger(pence) && pence > 0
    ? `£${(pence / 100).toFixed(2)}` : null;
}

function stripeCheckout(value?: string | null): string | null {
  if (typeof value !== "string" || !value.startsWith("https://checkout.stripe.com/")) return null;
  try {
    const url = new URL(value);
    return url.origin === "https://checkout.stripe.com" && !url.username && !url.password && url.pathname !== "/"
      ? url.href : null;
  } catch {
    return null;
  }
}

interface Props {
  booking: TuffnellsBooking;
  active: boolean;
  busy: boolean;
  onFind: () => void;
  onConfirm: (trackingNumber: string) => void;
}

export default function TuffnellsBookingPanel({ booking, active, busy, onFind, onConfirm }: Props) {
  const [tracking, setTracking] = useState("");
  const number = tracking.trim().toUpperCase();
  const awaitingPayment = booking.state === "awaiting_payment";
  const priceChanged = booking.state === "price_changed";
  const checkout = awaitingPayment && active && stripeCheckout(booking.checkout_url);
  const amount = price(booking.total_pence);
  const revisedAmount = price(booking.new_total_pence);

  return (
    <section aria-label="Tuffnells booking" className="mx-4 mb-4 space-y-3 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm leading-5 text-slate-800 sm:mx-5">
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h4 className="font-semibold text-[#10275c]">
          {priceChanged ? "Tuffnells price changed" : awaitingPayment && active ? "Tuffnells payment required" : "Check the Tuffnells booking"}
        </h4>
        <span className="break-all font-mono text-xs">Ref {booking.reference}</span>
      </div>
      {!active ? (
        <p>Check this order and its payment status before dispatch. If already booked, check the collection with Tuffnells.</p>
      ) : (
        <>
          {priceChanged ? (
            <p>
              Review the new price{revisedAmount && ` of ${revisedAmount}`}{amount && ` (originally ${amount})`}.
              If you accept it, book manually in your Tuffnells account with the same order reference, then link the booking below.
            </p>
          ) : (
            <p>{checkout
              ? "The customer has paid Midia. Pay Tuffnells once with the company card to book collection. If already paid, find the booking below."
              : "Search Tuffnells for this order number. Do not book again while the first request is unresolved."}</p>
          )}
          {!priceChanged && <div className="flex flex-wrap gap-2">
            {checkout && !busy && (
              <Button asChild className="h-auto min-h-10 max-w-full whitespace-normal rounded-lg bg-[#10275c] font-semibold text-white hover:bg-[#1b3879]">
                <a href={checkout} target="_blank" rel="noopener noreferrer">
                  Pay Tuffnells {amount}<ExternalLink aria-hidden="true" />
                </a>
              </Button>
            )}
            <Button type="button" variant="outline" disabled={busy} onClick={onFind} className="rounded-lg bg-white font-semibold">
              Find and link booking
            </Button>
          </div>}
          <div className="border-t border-amber-200 pt-3">
            <label className="block" htmlFor="tuffnells-tracking">Already booked? Enter the Tuffnells tracking number to link the consignment.</label>
            <div className="mt-2 grid min-w-0 gap-2 sm:grid-cols-[minmax(0,1fr)_auto]">
              <input id="tuffnells-tracking" type="text" value={tracking} disabled={busy}
                onChange={event => setTracking(event.target.value)} autoComplete="off" placeholder="TN0123456789"
                className="h-10 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 font-mono text-sm uppercase" />
              <Button type="button" variant="outline" className="rounded-lg bg-white font-semibold"
                disabled={busy || !/^TN[A-Z0-9]{1,48}$/.test(number)} onClick={() => onConfirm(number)}>
                Link booking
              </Button>
            </div>
          </div>
        </>
      )}
    </section>
  );
}
