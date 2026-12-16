import { useState } from "react";
import { formatMoneyValue } from "@/lib/pricing";

interface FuelBreakdown {
  fuel_policy?: string;
  fuel_basis?: string;
  fuel_basis_amount?: number;
  fuel_percent?: number;
  fuel?: number;
}

const isAmount = (value: unknown): value is number =>
  typeof value === "number" && Number.isFinite(value) && value >= 0;

function invoiceComparison(input: string, quoted: number) {
  const amount = input.trim();
  if (!amount) return "";
  if (!/^\d{1,9}(?:\.\d{1,2})?$/.test(amount)) return "Enter a positive amount or zero, with up to two decimal places.";
  const difference = Math.round(Number(amount) * 100) - Math.round(quoted * 100);
  if (difference === 0) return "The invoice matches the quoted fuel charge.";
  return `The invoice is ${formatMoneyValue(Math.abs(difference) / 100)} ${difference > 0 ? "above" : "below"} the quoted fuel charge.`;
}

/** Use the saved Palletways quote even if the depot subsequently changes its fuel terms. */
export default function PalletwaysFuelReview({ breakdown }: { breakdown?: FuelBreakdown | null }) {
  const [invoice, setInvoice] = useState("");
  if (!breakdown) return null;

  const { fuel, fuel_percent: percent, fuel_basis: basis, fuel_basis_amount: basisAmount, fuel_policy: policy } = breakdown;
  const estimated = policy === "merchant_estimate";
  const included = policy === "included_in_tariff";
  if (!isAmount(fuel) || !isAmount(percent) || percent > 100 || !isAmount(basisAmount)) return null;
  if (included) {
    if (basis !== "included" || percent !== 0 || fuel !== 0 || basisAmount !== 0) return null;
  } else if (estimated) {
    if (basis !== "base_carriage") return null;
  } else if (policy === "confirmed_carrier_percentage") {
    if (basis !== "base_carriage" && basis !== "carriage_and_tail_lift") return null;
  } else {
    return null;
  }

  return (
    <section aria-label="Palletways fuel" className="border-b border-slate-200 px-4 py-3 text-sm text-slate-700 sm:px-5">
      <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
        <h4 className="font-semibold text-[#10275c]">Palletways fuel</h4>
        <span className={estimated ? "font-medium text-amber-800" : "text-slate-600"}>
          {estimated ? "Merchant estimate" : included ? "Included in tariff" : "Depot-confirmed rate"}
        </span>
        <strong className="ml-auto tabular-nums text-[#10275c]">{formatMoneyValue(fuel)}</strong>
      </div>
      {!included && (
        <p className="mt-1">
          {percent}% of {formatMoneyValue(basisAmount)} for {basis === "base_carriage" ? "carriage only" : "carriage and tail-lift"}
        </p>
      )}
      <details className="mt-2">
        <summary className="cursor-pointer font-medium text-[#10275c]">Compare with depot invoice</summary>
        <p className="mt-2">Match the consignment reference and check the fuel terms. This comparison is temporary and leaves the order unchanged.</p>
        <label className="mt-2 flex flex-wrap items-center gap-2">
          Invoiced fuel before VAT (£)
          <input type="text" inputMode="decimal" autoComplete="off" value={invoice}
            onChange={event => setInvoice(event.target.value)}
            className="h-10 w-28 rounded border border-slate-300 bg-white px-2 tabular-nums" />
        </label>
        <p role="status" className="mt-2 font-medium empty:hidden">{invoiceComparison(invoice, fuel)}</p>
      </details>
    </section>
  );
}
