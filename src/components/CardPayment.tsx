import { useEffect, useState } from "react";
import { Lock } from "lucide-react";
import { toast } from "sonner";
// Stripe
import { loadStripe } from "@stripe/stripe-js/pure";
import {
  Elements,
  PaymentElement,
  useStripe,
  useElements,
} from "@stripe/react-stripe-js";

// ─── Inner form (wrapped in <Elements>) ──────────────────────────────────────
interface StripeFormProps {
  totalFormatted: string;
  saveCard: boolean;
  setSaveCard: (val: boolean) => void;
  showSaveCheckbox: boolean;
  onSuccess: (paymentIntentId: string) => Promise<void>;
  onBusy: (busy: boolean) => void;
}

function StripeCardForm({ totalFormatted, saveCard, setSaveCard, showSaveCheckbox, onSuccess, onBusy }: StripeFormProps) {
  const stripe = useStripe();
  const elements = useElements();
  const [paying, setPaying] = useState(false);
  const [elementReady, setElementReady] = useState(false);
  const [elementError, setElementError] = useState<string | null>(null);

  useEffect(() => {
    if (elementReady) return undefined;
    const timeout = window.setTimeout(() => setElementError('Unable to load the secure card form. Please refresh the page.'), 25000);
    return () => window.clearTimeout(timeout);
  }, [elementReady]);

  const handlePay = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!stripe || !elements || !elementReady) return;
    setPaying(true);
    onBusy(true);
    try {
      const { error, paymentIntent } = await stripe.confirmPayment({
        elements,
        confirmParams: {
          return_url: window.location.origin + "/payment",
        },
        redirect: "if_required",
      });
      if (error) {
        toast.error(error.message || "Payment failed. Please try again.");
        setPaying(false);
        return;
      }
      if (paymentIntent && paymentIntent.status === "succeeded") {
        await onSuccess(paymentIntent.id);
      } else {
        toast.error("Payment has not completed. Please check your payment details.");
      }
    } catch (err: any) {
      console.error(err);
      toast.error(err.message || "Unexpected error. Please try again.");
    } finally {
      setPaying(false);
      onBusy(false);
    }
  };

  return (
    <form onSubmit={handlePay} className="space-y-5">
      <PaymentElement
        onReady={() => { setElementReady(true); setElementError(null); }}
        onLoadError={() => setElementError('Unable to load the secure card form. Please refresh the page.')}
        options={{
          layout: "tabs",
          fields: { billingDetails: { email: "auto" } },
          wallets: { link: "never" },
        }}
      />
      {!elementReady && <p role="status" className="text-sm text-[#6e7a92]">{elementError || 'Loading secure card form…'}</p>}
      {showSaveCheckbox && (
        <div className="flex items-center gap-2 mt-2">
          <input
            type="checkbox"
            id="saveCard"
            disabled={paying}
            checked={saveCard}
            onChange={(e) => setSaveCard(e.target.checked)}
            className="w-4 h-4 accent-orange cursor-pointer"
          />
          <label htmlFor="saveCard" className="text-[13px] font-semibold text-primary cursor-pointer">
            Save this card for future purchases
          </label>
        </div>
      )}
      <button
        type="submit"
        disabled={!stripe || !elementReady || paying}
        className="w-full h-14 bg-orange text-white font-semibold text-sm flex items-center justify-center gap-2 hover:bg-orange-hover transition-colors disabled:opacity-50"
      >
        <Lock className="w-4 h-4" />
        {paying ? "Processing Payment…" : `Pay ${totalFormatted} Securely`}
      </button>
      <p className="text-[11px] text-[#7f8aa2] text-center flex items-center justify-center gap-1">
        <Lock className="w-3 h-3" /> Secured by Stripe · Your card details are never stored on our servers
      </p>
    </form>
  );
}

interface CardPaymentProps extends StripeFormProps {
  clientSecret: string;
  selectedCardId: string;
  isSubmitting: boolean;
}

export default function CardPayment({ clientSecret, selectedCardId, isSubmitting, ...form }: CardPaymentProps) {
  const { onSuccess, onBusy, totalFormatted } = form;
  const [stripePromise, setStripePromise] = useState<ReturnType<typeof loadStripe> | null>(null);
  const [stripeUnavailable, setStripeUnavailable] = useState(false);
  useEffect(() => {
    if (!import.meta.env.PUBLIC_STRIPE_KEY) return undefined;
    let active = true;
    setStripeUnavailable(false);
    const stripe = loadStripe(import.meta.env.PUBLIC_STRIPE_KEY).catch(() => {
      if (active) setStripeUnavailable(true);
      return null;
    });
    setStripePromise(stripe);
    return () => { active = false; };
  }, [clientSecret]);

  const stripeOptions = {
    clientSecret,
    appearance: {
      theme: "flat" as const,
      variables: {
        colorPrimary: "#e85c0d",
        colorBackground: "#eaf0f3",
        colorText: "#10275c",
        borderRadius: "0px",
        fontFamily: "Inter, sans-serif",
      },
      rules: {
        ".Input": { border: "1px solid #cad4e4", padding: "12px 16px", fontSize: "14px" },
        ".Input:focus": { borderColor: "#e85c0d", boxShadow: "none" },
        ".Label": { fontSize: "13px", fontWeight: "600", color: "#10275c" },
      },
    },
  };

  if (stripeUnavailable) {
    return <p role="alert" className="text-sm text-red-700">The secure card form could not load. Refresh the page or choose bank transfer.</p>;
  }
  if (selectedCardId === "new") {
    return (
      <Elements key={clientSecret} stripe={stripePromise} options={stripeOptions}>
        <StripeCardForm {...form} />
      </Elements>
    );
  }

  return (
    <button
      onClick={async () => {
        if (!stripePromise) return;
        onBusy(true);
        try {
          const stripe = await stripePromise;
          if (!stripe) throw new Error("Stripe not loaded");
          const { error, paymentIntent } = await stripe.confirmCardPayment(clientSecret, {
            payment_method: selectedCardId
          });
          if (error) {
            toast.error(error.message || "Payment failed");
          } else if (paymentIntent && paymentIntent.status === "succeeded") {
            await onSuccess(paymentIntent.id);
          } else {
            toast.error("Payment was not successful. Please try again.");
          }
        } catch (err: any) {
          toast.error(err.message || "An error occurred");
        } finally {
          onBusy(false);
        }
      }}
      disabled={isSubmitting || !stripePromise}
      className="w-full h-14 bg-orange text-white font-semibold text-sm flex items-center justify-center gap-2 hover:bg-orange-hover transition-colors disabled:opacity-50 mt-4"
    >
      <Lock className="w-4 h-4" />
      {isSubmitting ? "Processing Payment…" : `Pay ${totalFormatted} Securely`}
    </button>
  );
}
