/**
 * PaymentIsland — React island for the Payment page.
 * Used in src/pages/payment.astro with client:load directive.
 *
 * Original: src/pages-react/PaymentPage.tsx
 * Changes from original:
 *   - Removed Header, Footer, Seo, FloatingSidebar imports/JSX
 *   - Replaced useLocation().state with sessionStorage('checkoutForm')
 *   - Replaced useNavigate() with sessionStorage('lastOrder') + window.location.href
 */
import { lazy, Suspense, useCallback, useState, useEffect, useMemo, useRef } from "react";
import { CreditCard, Building2, Lock, Plus } from "lucide-react";
import { toast } from "sonner";
import { shoppingAttribution } from "@/lib/shoppingAttribution";
import { apiFetch } from "@/lib/api";
import { useStore } from "@nanostores/react";
import { $cart, $subtotal, $coupon, $couponState, clearCart } from "@/stores/cart";
import { $customer, $isAuthLoading, $authError } from "@/stores/auth";
import CustomerSessionError from "@/components/CustomerSessionError";
import { formatMoneyValue, parseMoneyValue } from "@/lib/pricing";
import { getCheckoutErrors, normalizeCheckoutForm } from "@/lib/checkout-validation";
import { useCartAvailability } from '@/hooks/use-cart-availability';
import CartAvailabilityNotice from '@/components/CartAvailabilityNotice';
import { useCartCoupon } from '@/hooks/use-cart-coupon';
import CartCouponNotice from '@/components/CartCouponNotice';
import { CheckoutSteps, EmptyCart } from '@/components/CheckoutSteps';
import { stripVariantLabelPrefix } from '@/lib/variants';
import withErrorBoundary from "@/lib/withErrorBoundary";

const CardPayment = lazy(() => import("@/components/CardPayment"));

interface PaymentSetup {
  client_secret: string;
  payment_intent_id: string;
  payment_token: string;
  amount: number;
  stock_reserved?: boolean;
}
interface CheckoutSession {
  key: string;
  attempt: string;
  setup?: PaymentSetup;
  confirmed?: boolean;
}

// ─── Main PaymentIsland ─────────────────────────────────────────────────────────
function readCheckoutSession(): CheckoutSession | null {
  const session = JSON.parse(sessionStorage.getItem("stripeCheckout") || "null") as CheckoutSession | null;
  if (!session) return null;

  // Preserve existing payment attempts when only the retired company fields differ.
  // The remaining basket, customer, address and total must still match sessionKey.
  const [payload, ...context] = JSON.parse(session.key);
  const currentPayload = Object.fromEntries(Object.entries(payload)
    .filter(([key]) => !['is_business', 'company_name', 'company_vat_number'].includes(key)));
  const key = JSON.stringify([currentPayload, ...context]);
  if (key !== session.key) {
    session.key = key;
    sessionStorage.setItem("stripeCheckout", JSON.stringify(session));
  }
  return session;
}

function PaymentIsland() {
  const availability = useCartAvailability();
  const couponState = useCartCoupon();
  // Read checkout form from sessionStorage (replaces React Router location.state)
  const [checkoutForm, setCheckoutForm] = useState<any>(null);

  const isAuthLoading = useStore($isAuthLoading);
  const authError = useStore($authError);
  const authReady = !isAuthLoading && !authError;

  useEffect(() => {
    const stored = sessionStorage.getItem("checkoutForm");
    if (stored) {
      try {
        const parsed = normalizeCheckoutForm(JSON.parse(stored));
        const previous = readCheckoutSession();
        const [previousPayload] = previous?.attempt || previous?.setup ? JSON.parse(previous.key) : [];
        const hasCardAttempt = !!previous?.setup && previousPayload?.payment_method === "card";
        // A payment already started before the carrier rules changed must
        // remain recoverable. The server checks all new payment attempts.
        if (Object.keys(getCheckoutErrors(parsed, hasCardAttempt ? null : parsed.selectedShippingOption)).length) throw new Error('Invalid checkout details');
        sessionStorage.setItem("checkoutForm", JSON.stringify(parsed));
        setCheckoutForm(parsed);
        if (previousPayload?.payment_method === "card") setSaveCard(Boolean(previousPayload.save_card));
        if (hasCardAttempt) {
          // Wait for the basket and coupon before letting a returning customer
          // switch away from a card payment that might already have succeeded.
          setRecoveringCard(true);
        }
      } catch {
        // Invalid data, redirect back to checkout
        window.location.href = "/checkout";
      }
    } else {
      // No checkout data, redirect back
      window.location.href = "/checkout";
    }
  }, []);

  const cart = useStore($cart);
  const subtotalRaw = useStore($subtotal);
  const coupon = useStore($coupon);
  const customer = useStore($customer);

  const [method, setMethod] = useState<"card" | "bank" | null>(null);
  const [recoveringCard, setRecoveringCard] = useState(false);
  const [clientSecret, setClientSecret] = useState<string | null>(null);
  const [loadingIntent, setLoadingIntent] = useState(false);
  const [paymentError, setPaymentError] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [saveCard, setSaveCard] = useState(false);
  const [savedCards, setSavedCards] = useState<any[]>([]);
  const [selectedCardId, setSelectedCardId] = useState<string>("new");

  const paymentSession = useRef<CheckoutSession | null>(null);
  const [verifiedHoldKey, setVerifiedHoldKey] = useState<string | null>(null);
  const [confirmedPayment, setConfirmedPayment] = useState<string | null>(null);

  const fulfilmentMethod = checkoutForm?.fulfillmentMethod === "click_collect" ? "click_collect" : "delivery";
  const selectedShippingOption = checkoutForm?.selectedShippingOption ?? null;
  const shippingOptionToken = checkoutForm?.shippingOptionToken ?? "";
  const shippingForOrder = fulfilmentMethod === "click_collect" ? 0 : Number(selectedShippingOption?.rate ?? 0);
  const discountAmount = couponState.discount;
  const totalForOrder = cart.length > 0 ? Math.max(0, subtotalRaw + shippingForOrder - discountAmount) : 0;
  const totalFormatted = `£${totalForOrder.toLocaleString("en-GB", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

  const formatEtaDate = (value?: string | null) => {
    if (!value) return null;
    const date = new Date(`${value}T00:00:00`);
    if (Number.isNaN(date.getTime())) return value;
    return date.toLocaleDateString("en-GB", { weekday: "short", day: "numeric", month: "short" });
  };

  useEffect(() => {
    setSavedCards([]);
    setSelectedCardId("new");
    if (method !== "card" || !authReady || !customer || confirmedPayment) return undefined;
    let cancelled = false;
    apiFetch("/v1/customer/payment-methods")
      .then(data => {
        if (cancelled || !Array.isArray(data)) return;
        setSavedCards(data);
        if (data.length) setSelectedCardId(data[0].stripe_payment_method_id);
      })
      .catch(() => { });
    return () => { cancelled = true; };
  }, [method, customer, authReady, confirmedPayment]);

  const orderPayload = useMemo(() => {
    if (!checkoutForm) return null;
    const shippingAddress = `${checkoutForm.shipping_address}, ${checkoutForm.shipping_city}, ${checkoutForm.shipping_county ? checkoutForm.shipping_county + ', ' : ''}${checkoutForm.shipping_postcode}, ${checkoutForm.shipping_country}`;
    const billingAddress = checkoutForm.billingSameAsShipping
      ? `${checkoutForm.shipping_address}, ${checkoutForm.shipping_city}, ${checkoutForm.shipping_postcode}, ${checkoutForm.shipping_country}`
      : `${checkoutForm.address}, ${checkoutForm.city}, ${checkoutForm.postcode}, ${checkoutForm.country}`;
    return {
      customer_name: `${checkoutForm.firstName} ${checkoutForm.lastName}`,
      customer_email: checkoutForm.email,
      customer_phone: checkoutForm.phone,
      shipping_company_name: checkoutForm.shipping_company_name,
      shipping_address: shippingAddress,
      shipping_address_line1: checkoutForm.shipping_address,
      shipping_city: checkoutForm.shipping_city,
      shipping_postcode: checkoutForm.shipping_postcode,
      shipping_county: checkoutForm.shipping_county || null,
      shipping_country: checkoutForm.shipping_country,
      billing_address: billingAddress,
      billing_address_line1: checkoutForm.billingSameAsShipping ? checkoutForm.shipping_address : checkoutForm.address,
      billing_city: checkoutForm.billingSameAsShipping ? checkoutForm.shipping_city : checkoutForm.city,
      billing_postcode: checkoutForm.billingSameAsShipping ? checkoutForm.shipping_postcode : checkoutForm.postcode,
      billing_county: checkoutForm.billingSameAsShipping ? (checkoutForm.shipping_county || null) : (checkoutForm.county || null),
      billing_country: checkoutForm.billingSameAsShipping ? checkoutForm.shipping_country : checkoutForm.country,
      notes: checkoutForm.notes,
      coupon_code: coupon?.code ?? null,
      fulfilment_method: fulfilmentMethod,
      shipping_option_token: shippingOptionToken || null,
      // Before selection, build the old card key only to recognise an existing payment.
      ...(method === "bank" ? {} : { save_card: !!customer && saveCard }),
      items: cart.map(item => ({ product_id: Number(item.product_id), quantity: item.qty, selected_variants: item.selected_variants ?? null })),
      payment_method: method === "bank" ? "bank_transfer" : "card",
    };
  }, [checkoutForm, coupon?.code, fulfilmentMethod, shippingOptionToken, cart, method, customer, saveCard]);
  const sessionKey = JSON.stringify([orderPayload, customer?.id ?? null, totalForOrder]);
  // Public availability excludes our own units. Only a matching server-verified
  // reservation may cover that shortfall. Missing products and errors still block.
  const stockOnly = !availability.checking && !availability.error && !cart.some(item => item.availability_error);
  const usingHold = method === "card" && verifiedHoldKey === sessionKey && stockOnly;

  const assertCurrentTotal = useCallback(() => {
    if (!orderPayload) throw new Error("Missing checkout details.");
    const currentItems = $cart.get().map(item => ({ product_id: Number(item.product_id), quantity: item.qty, selected_variants: item.selected_variants ?? null }));
    if (!Number.isFinite(totalForOrder) || $couponState.get().blocked || JSON.stringify(currentItems) !== JSON.stringify(orderPayload.items) || $subtotal.get() !== subtotalRaw || $coupon.get()?.code !== coupon?.code || $couponState.get().discount !== discountAmount) {
      throw new Error('Your basket or coupon has changed. Please review the updated total before paying.');
    }
  }, [orderPayload, totalForOrder, subtotalRaw, coupon?.code, discountAmount]);

  const getCardSetup = useCallback(async (): Promise<PaymentSetup> => {
    assertCurrentTotal();
    let session = paymentSession.current;
    if (!session || session.key !== sessionKey) {
      try { session = readCheckoutSession(); } catch { session = null; }
      if (!session || session.key !== sessionKey) session = { key: sessionKey, attempt: crypto.randomUUID() };
      paymentSession.current = session;
    }
    // Keep the attempt ID even if the API response is lost; Stripe reuses the same intent.
    sessionStorage.setItem("stripeCheckout", JSON.stringify(session));
    if (!session.setup) {
      session.setup = await apiFetch<PaymentSetup>("/v1/payment/intent", {
        method: "POST", body: JSON.stringify({ ...orderPayload, payment_attempt_id: session.attempt }),
      });
      if (paymentSession.current === session) sessionStorage.setItem("stripeCheckout", JSON.stringify(session));
    }
    assertCurrentTotal();
    if (!Number.isFinite(session.setup.amount) || Math.round(session.setup.amount * 100) !== Math.round(totalForOrder * 100)) {
      throw new Error('Your order total has changed. Please return to your basket and review it before paying.');
    }
    return session.setup;
  }, [assertCurrentTotal, orderPayload, sessionKey, totalForOrder]);

  const cardStatus = useCallback((setup: PaymentSetup, release = false) =>
    apiFetch<{ status: string; stock_reserved?: boolean }>("/v1/payment/status", {
      method: "POST", body: JSON.stringify({
        ...orderPayload, stripe_payment_intent_id: setup.payment_intent_id, payment_token: setup.payment_token,
        ...(release ? { release_reservation: true } : {}),
      }),
    }), [orderPayload]);

  const changePayment = async (next: () => void) => {
    setPaymentError('');
    const session = paymentSession.current;
    if (method === "card" && session?.key === sessionKey && session.setup?.stock_reserved) {
      setLoadingIntent(true);
      try {
        const result = await cardStatus(session.setup, true);
        if (result.status === "succeeded") {
          session.confirmed = true;
          sessionStorage.setItem("stripeCheckout", JSON.stringify(session));
          setConfirmedPayment(session.setup.payment_intent_id);
          return;
        }
        if (result.status !== "canceled" || result.stock_reserved) {
          setPaymentError("Your card payment is still pending. Check its status before changing payment.");
          return;
        }
        paymentSession.current = null;
        sessionStorage.removeItem("stripeCheckout");
        setVerifiedHoldKey(null);
        void availability.refresh();
      } catch {
        setPaymentError("We could not verify your card payment. Please try again before switching.");
        return;
      } finally {
        setLoadingIntent(false);
      }
    }
    setClientSecret(null);
    next();
  };

  useEffect(() => {
    if (!authReady || !orderPayload || method === "bank") return undefined;
    let checkHold = false;
    try {
      const saved = readCheckoutSession();
      // A lost setup response may also have reserved the last unit. Let the
      // customer retry that exact attempt. The server checks its stock again.
      checkHold = saved?.key === sessionKey && stockOnly && (!!saved.setup?.stock_reserved ||
        (method === "card" && !!saved.attempt && !saved.setup));
      if (saved?.key === sessionKey && saved.setup && saved.confirmed) {
        paymentSession.current = saved;
        setMethod("card");
        setRecoveringCard(false);
        setConfirmedPayment(saved.setup.payment_intent_id);
        return undefined;
      }
      if (!method && saved?.key === sessionKey && saved.setup && (!availability.blocked || checkHold) && !couponState.blocked) {
        // Check a matching card attempt first in case a redirect already completed the charge.
        paymentSession.current = saved;
        setMethod("card");
        return undefined;
      }
    } catch { /* An incomplete stored session is replaced on the next attempt. */ }
    if ((availability.blocked && !checkHold) || couponState.blocked) { setClientSecret(null); return undefined; }
    setConfirmedPayment(null);
    if (method !== "card" || totalForOrder <= 0 || (fulfilmentMethod === "delivery" && !shippingOptionToken)) {
      setRecoveringCard(false);
      setClientSecret(null); return undefined;
    }
    let cancelled = false;
    setLoadingIntent(true);
    setPaymentError('');
    setClientSecret(null);
    getCardSetup().then(async (setup) => {
      if (cancelled) return;
      const result = await cardStatus(setup);
      if (cancelled) return;
      if (result.status === "canceled") {
        paymentSession.current = null;
        sessionStorage.removeItem("stripeCheckout");
        setVerifiedHoldKey(null);
        throw new Error("Your payment session expired. Please return to checkout and review stock.");
      }
      if (setup.stock_reserved && !result.stock_reserved && result.status !== "succeeded") {
        throw new Error("We could not confirm your reserved items. Please return to checkout.");
      }
      setVerifiedHoldKey(result.stock_reserved ? sessionKey : null);
      setClientSecret(setup.client_secret);
      if (result.status === "succeeded") {
        const session = paymentSession.current;
        if (session?.key === sessionKey) {
          session.confirmed = true;
          sessionStorage.setItem("stripeCheckout", JSON.stringify(session));
        }
        setConfirmedPayment(setup.payment_intent_id);
      }
      if (new URLSearchParams(window.location.search).has("payment_intent_client_secret")) {
        window.history.replaceState(null, "", window.location.pathname);
      }
    }).catch((error: unknown) => {
      if (!cancelled) {
        setClientSecret(null);
        setPaymentError(error instanceof Error ? error.message : 'Unable to initialise payment. Please try again.');
        toast.error(error instanceof Error ? error.message : "Unable to initialise payment.");
      }
    }).finally(() => {
      if (!cancelled) {
        setLoadingIntent(false);
        setRecoveringCard(false);
      }
    });
    return () => { cancelled = true; };
  }, [method, sessionKey, authReady, availability.blocked, couponState.blocked, orderPayload, totalForOrder, fulfilmentMethod, shippingOptionToken, getCardSetup, stockOnly, cardStatus]);

  const submitOrder = async (payload: Record<string, unknown>) => {
    const order = await apiFetch<{ confirmation: { order: string; token: string } }>("/v1/orders", {
      method: "POST", body: JSON.stringify({ ...payload, shopping: shoppingAttribution() }),
    });
    sessionStorage.setItem("orderConfirmation", JSON.stringify(order.confirmation));
    if (method === "card") sessionStorage.removeItem("stripeCheckout");
    sessionStorage.removeItem("bankCheckout");
    sessionStorage.removeItem("checkoutForm");
    sessionStorage.removeItem("lastOrder");
    clearCart();
    const target = new URL("/thank-you", window.location.origin);
    target.searchParams.set("order", order.confirmation.order);
    target.searchParams.set("token", order.confirmation.token);
    window.location.href = target.toString();
  };

  const createCardOrder = async (paymentIntentId: string) => {
    const session = paymentSession.current;
    if (!orderPayload || !session?.setup || session.key !== sessionKey || session.setup.payment_intent_id !== paymentIntentId) {
      throw new Error("Your payment session has changed. Please reload this page.");
    }
    session.confirmed = true;
    sessionStorage.setItem("stripeCheckout", JSON.stringify(session));
    setConfirmedPayment(paymentIntentId);
    setIsSubmitting(true);
    try {
      await submitOrder({ ...orderPayload, stripe_payment_intent_id: paymentIntentId, payment_token: session.setup.payment_token });
    } finally { setIsSubmitting(false); }
  };

  const handleBankSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (method !== "bank" || !orderPayload || isSubmitting || !authReady || availability.blocked || $couponState.get().blocked) return;
    setIsSubmitting(true);
    setPaymentError('');
    try {
      if (Object.keys(getCheckoutErrors(checkoutForm)).length || (fulfilmentMethod === "delivery" && !shippingOptionToken)) {
        throw new Error("Please return to checkout and check your delivery details.");
      }
      assertCurrentTotal();
      // Persist before submitting so a lost response or reload retries the same order.
      const saved = JSON.parse(sessionStorage.getItem("bankCheckout") || "null");
      const attempt = saved?.key === sessionKey && saved.attempt ? saved.attempt : crypto.randomUUID();
      sessionStorage.setItem("bankCheckout", JSON.stringify({ key: sessionKey, attempt }));
      await submitOrder({ ...orderPayload, payment_attempt_id: attempt, expected_total: Number(totalForOrder.toFixed(2)) });
    } catch (error: unknown) {
      const message = error instanceof Error ? error.message : "Unable to place your order. Please try again.";
      setPaymentError(message);
      toast.error(message);
    } finally { setIsSubmitting(false); }
  };

  if (checkoutForm && !cart.length && !confirmedPayment) return <EmptyCart />;
  if (authError) return <section className="container mx-auto px-4 py-20"><CustomerSessionError /></section>;

  // Show loading while reading checkout data from sessionStorage
  if (!checkoutForm || isAuthLoading) {
    return (
      <section className="container mx-auto px-4 lg:px-8 py-20 text-center">
        <p className="text-[#6e7a92]">Loading payment details...</p>
      </section>
    );
  }

  return (
    <>
      <section className="container mx-auto px-4 lg:px-8 pt-16 md:pt-24 pb-4 md:pb-6">
        <CheckoutSteps currentStep={3} />
      </section>

      <section className="container mx-auto px-4 lg:px-8 pb-20 md:pb-28">
        <div className="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_430px] gap-10 md:gap-12 items-start">
          {/* LEFT: Payment method selector + card form */}
          <div>
            <h2 className="font-sans text-[32px] md:text-[42px] leading-none font-semibold text-primary mb-7">Payment Method</h2>

            {/* Method selector */}
            <div className="space-y-4 mb-8">
              {[
                { id: "card" as const, icon: CreditCard, label: "Credit / Debit Card", desc: "Pay securely with Visa, Mastercard, Amex and more." },
                { id: "bank" as const, icon: Building2, label: "Bank Transfer", desc: "Pay directly into our business account using your order number as the reference." },
              ].map((m) => (
                <label
                  key={m.id}
                  className={`flex items-start gap-4 p-5 border cursor-pointer transition-colors ${method === m.id ? "border-orange bg-[#fff3e9]" : "border-[#cad4e4] bg-[#f0f3f7] hover:border-orange/60"}`}
                >
                  <input type="radio" name="payment" disabled={isSubmitting || recoveringCard || loadingIntent || !!confirmedPayment} checked={method === m.id} onChange={() => void changePayment(() => setMethod(m.id))} className="accent-orange mt-1" />
                  <m.icon className="w-5 h-5 text-primary mt-0.5 flex-shrink-0" />
                  <div>
                    <p className="text-[16px] font-semibold text-primary leading-none">{m.label}</p>
                    <p className="text-[13px] text-[#7f8aa2] mt-2">{m.desc}</p>
                  </div>
                </label>
              ))}
            </div>

            {confirmedPayment && (
              <div className="mb-6 border border-[#cad4e4] bg-white p-6" role="status">
                <p className="text-sm text-primary mb-4">Your payment session is ready. Complete your order confirmation below.</p>
                <button type="button" disabled={isSubmitting} onClick={() => createCardOrder(confirmedPayment).catch((error) => toast.error(error.message))} className="bg-orange px-6 py-3 text-white disabled:opacity-50">
                  {isSubmitting ? "Confirming order…" : "Complete order confirmation"}
                </button>
              </div>
            )}
            {/* Card: Stripe Elements */}
            {!confirmedPayment && !usingHold && <CartAvailabilityNotice state={availability} />}
            {!confirmedPayment && <CartCouponNotice state={couponState} />}
            {paymentError && <p role="alert" className="mb-4 text-sm text-red-700">{paymentError}</p>}
            {method === "card" && !confirmedPayment && (!availability.blocked || usingHold) && !couponState.blocked && (
              <div className="border border-[#cad4e4] bg-[#f0f3f7] p-6 md:p-8">
                <h3 className="font-sans text-[24px] md:text-[30px] leading-none font-semibold text-primary mb-6 flex items-center gap-3">
                  <Lock className="w-5 h-5 text-orange" /> Card Details
                </h3>

                {savedCards.length > 0 && (
                  <div className="mb-6 space-y-3">
                    {savedCards.map(card => (
                      <label key={card.id} className={`flex items-center gap-3 p-4 border cursor-pointer transition-colors bg-white ${selectedCardId === card.stripe_payment_method_id ? "border-orange ring-1 ring-orange/50" : "border-[#cad4e4] hover:border-orange/60"}`}>
                        <input type="radio" name="savedCard" disabled={isSubmitting} checked={selectedCardId === card.stripe_payment_method_id} onChange={() => setSelectedCardId(card.stripe_payment_method_id)} className="accent-orange" />
                        <div className="flex-1">
                          <p className="font-semibold text-primary text-sm">•••• •••• •••• {card.last4}</p>
                          <p className="text-[#6e7a92] text-xs">Expires {card.exp_month}/{card.exp_year}</p>
                        </div>
                        <div className="w-10 h-6 bg-[#f4f7f9] border border-[#cad4e4] rounded flex items-center justify-center font-bold text-primary text-[10px] uppercase">
                          {card.brand}
                        </div>
                      </label>
                    ))}
                    <label className={`flex items-center gap-3 p-4 border cursor-pointer transition-colors bg-white ${selectedCardId === "new" ? "border-orange ring-1 ring-orange/50" : "border-[#cad4e4] hover:border-orange/60"}`}>
                      <input type="radio" name="savedCard" disabled={isSubmitting} checked={selectedCardId === "new"} onChange={() => setSelectedCardId("new")} className="accent-orange" />
                      <div className="w-10 h-6 flex items-center justify-center">
                        <Plus className="w-5 h-5 text-primary" />
                      </div>
                      <span className="font-semibold text-primary text-sm">Add a new card</span>
                    </label>
                  </div>
                )}

                {loadingIntent ? (
                  <p className="text-center py-8 text-[#6e7a92]">Initialising secure payment…</p>
                ) : clientSecret ? (
                  <Suspense fallback={<p role="status">Loading secure card form…</p>}>
                    <CardPayment
                      clientSecret={clientSecret}
                      selectedCardId={selectedCardId}
                      isSubmitting={isSubmitting}
                      totalFormatted={totalFormatted}
                      saveCard={saveCard}
                      setSaveCard={value => void changePayment(() => setSaveCard(value))}
                      showSaveCheckbox={!!customer}
                      onSuccess={createCardOrder}
                      onBusy={setIsSubmitting}
                    />
                  </Suspense>
                ) : fulfilmentMethod === "delivery" && !shippingOptionToken ? (
                  <p className="text-[#6e7a92] text-sm">Please return to checkout and select a delivery option.</p>
                ) : (
                  <p className="text-[#6e7a92] text-sm">Unable to load payment form. Please refresh the page.</p>
                )}
              </div>
            )}

            {method === "bank" && !confirmedPayment && !availability.blocked && !couponState.blocked && (
              <form onSubmit={handleBankSubmit}>
                <div className="border border-[#cad4e4] bg-[#f0f3f7] p-6 mb-6">
                  <h3 className="font-semibold text-primary mb-3">How to pay</h3>
                  <p className="text-sm text-[#6e7a92]">Once you place your order, we’ll show you our bank details and your payment reference. We’ll also email them to you.</p>
                </div>
                <button type="submit" disabled={isSubmitting || !authReady || cart.length === 0 || (fulfilmentMethod === "delivery" && !shippingOptionToken)} className="w-full h-14 bg-orange text-white font-semibold text-sm flex items-center justify-center gap-2 hover:bg-orange-hover transition-colors disabled:opacity-50">
                  {isSubmitting ? "Placing order…" : "Place order"}
                </button>
              </form>
            )}
          </div>

          {/* RIGHT: Order summary */}
          <div>
            <h3 className="font-sans font-semibold text-[28px] md:text-[40px] leading-none text-primary mb-6">Order totals</h3>
            <div className="border border-[#cad4e4] overflow-hidden">
              <div className="grid grid-cols-[42%_58%] border-b border-[#cad4e4]">
                <span className="font-semibold text-sm md:text-lg text-primary bg-[#f4f5f7] p-4 md:p-6">Product</span>
                <span className="font-semibold text-sm md:text-lg text-primary bg-[#f4f5f7] p-4 md:p-6">Subtotal</span>
              </div>
              {cart.map((item, idx) => (
                <div key={idx} className="grid grid-cols-[42%_58%] border-b border-[#cad4e4]">
                  <div className="text-sm md:text-base text-primary p-4 md:p-6">
                    {item.name} x {item.qty}
                    {item.selected_variants && Object.entries(item.selected_variants).map(([opt, v]: [string, any]) => (
                      <div key={opt} className="text-[10px] text-orange font-bold uppercase tracking-tight mt-1">
                        {opt}: {stripVariantLabelPrefix(v.value, opt)}
                      </div>
                    ))}
                  </div>
                  <span className="text-sm md:text-base text-primary p-4 md:p-6">{formatMoneyValue((parseMoneyValue(item.price) ?? 0) * item.qty)}</span>
                </div>
              ))}
              <div className="grid grid-cols-[42%_58%] border-b border-[#cad4e4]">
                <span className="font-semibold text-sm md:text-lg text-primary bg-[#f4f5f7] p-4 md:p-6">Subtotal</span>
                <span className="text-sm md:text-base text-primary p-4 md:p-6">£{subtotalRaw.toLocaleString("en-GB", { minimumFractionDigits: 2 })}</span>
              </div>
              <div className="grid grid-cols-[42%_58%] border-b border-[#cad4e4]">
                <span className="font-semibold text-sm md:text-lg text-primary bg-[#f4f5f7] p-4 md:p-6">Shipping</span>
                <div className="text-sm md:text-base text-primary p-4 md:p-6">
                  {fulfilmentMethod === "click_collect" ? (
                    <span>Click & Collect: £0.00</span>
                  ) : (
                    <>
                      <p>{selectedShippingOption?.service || "Delivery"}: £{shippingForOrder.toFixed(2)}</p>
                      {selectedShippingOption?.estimated_delivery_date && (
                        <p className="mt-1 text-[#6e7a92]">
                          ETA: {formatEtaDate(selectedShippingOption.estimated_delivery_date)}
                          {selectedShippingOption?.parcel_summary?.parcel_count > 1
                            ? ` · ${selectedShippingOption.parcel_summary.parcel_count} parcels`
                            : ""}
                        </p>
                      )}
                    </>
                  )}
                </div>
              </div>
              {coupon && (
                <div className="grid grid-cols-[42%_58%] border-b border-[#cad4e4]">
                  <span className="font-semibold text-sm md:text-lg text-green-700 bg-[#f4f5f7] p-4 md:p-6">Discount ({coupon.code})</span>
                  <span className="text-sm md:text-base text-green-700 p-4 md:p-6">{couponState.blocked ? 'Awaiting coupon check' : `−£${discountAmount.toFixed(2)}`}</span>
                </div>
              )}
              <div className="grid grid-cols-[42%_58%]">
                <span className="font-semibold text-sm md:text-lg text-primary bg-[#f4f5f7] p-4 md:p-6">Total</span>
                <span className="font-semibold text-base md:text-2xl text-primary p-4 md:p-6">{couponState.blocked ? 'Awaiting coupon check' : totalFormatted}</span>
              </div>
            </div>

            <p className="mt-3 text-[12px] text-[#6e7a92]">Product prices include VAT. No VAT is added to delivery.</p>

            <p className="text-[12px] text-[#7f8aa2] mt-6">
              Your personal data will be used to process your order in accordance with our privacy policy.
            </p>
          </div>
        </div>
      </section>
    </>
  );
}

export default withErrorBoundary(PaymentIsland, "Payment");
