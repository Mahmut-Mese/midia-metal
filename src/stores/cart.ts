/**
 * Cart Store (Nanostores)
 * Replaces: src/context/CartContext.tsx
 * Works across Astro React islands — no shared React tree needed
 *
 * Mirrors the exact logic from CartContext including:
 * - Stock tracking & clamping
 * - Variant-based unique IDs
 * - Coupon system
 * - VAT-inclusive pricing
 * - localStorage persistence
 */
import { atom, computed } from 'nanostores';
import { apiFetch, ApiError } from '@/lib/api';
import { resolveSelectedVariantRecord } from '@/lib/variants';
import { clampQuantityToStock, getAvailableStock } from '@/lib/stock';
import { formatMoneyValue, resolveQuantityUnitPrice, resolveSelectedVariantUnitPrice, type ProductPricing } from '@/lib/pricing';

// --- Types (re-exported from canonical types) ---
export type { CartItem, AppliedCoupon, AddToCartProduct } from '@/types/cart';
import type { CartItem, AppliedCoupon, AddToCartProduct } from '@/types/cart';

/** Keep the regular price so lowering quantity or entering a tier gap restores it. */
function cartPricing(product: ProductPricing & { price: unknown }, selectedVariants: CartItem['selected_variants'], quantity: number) {
  const basePrice = resolveSelectedVariantUnitPrice(product.price, selectedVariants, { ...product, quantity_price_tiers: null });
  const tiers = product.quantity_price_tiers ?? [];
  return {
    base_unit_price: basePrice,
    quantity_price_tiers: tiers,
    price: formatMoneyValue(resolveQuantityUnitPrice(basePrice, quantity, tiers) ?? product.price),
  };
}

// --- Core state ---
function loadCart(): CartItem[] {
  if (typeof window === 'undefined') return [];
  try {
    const saved = localStorage.getItem('midia_cart');
    return saved ? JSON.parse(saved) : [];
  } catch {
    return [];
  }
}

function loadCoupon(): AppliedCoupon | null {
  if (typeof window === 'undefined') return null;
  try {
    const saved = localStorage.getItem('midia_coupon');
    return saved ? JSON.parse(saved) : null;
  } catch {
    return null;
  }
}

export const $cart = atom<CartItem[]>(loadCart());
export const $coupon = atom<AppliedCoupon | null>(loadCoupon());

export const $cartIssues = computed($cart, items => items.flatMap(item => {
  if (item.availability_error) return [item.availability_error];
  if (item.available_stock != null && item.qty > item.available_stock) {
    return [item.available_stock <= 0 ? `${item.name} is out of stock. Remove it from your basket to continue.` : `Only ${item.available_stock} of ${item.name} are available. Reduce the quantity to continue.`];
  }
  return [];
}));

/** Revalidate saved basket snapshots without dropping items or changing requested quantities. */
export async function refreshCartAvailability() {
  const ids = [...new Set($cart.get().map(item => String(item.product_id)))];
  const products = new Map(await Promise.all(ids.map(async id => {
    try {
      return [id, await apiFetch<Record<string, any>>(`/v1/products/${encodeURIComponent(id)}`)] as const;
    } catch (error) {
      if (error instanceof ApiError && error.status === 404) return [id, null] as const;
      throw error;
    }
  })));
  const refreshed = $cart.get().map(item => {
    if (!products.has(String(item.product_id))) return item;
    const product = products.get(String(item.product_id));
    const selectionMissing = product && Object.keys(item.selected_variants || {}).length > 0 && !resolveSelectedVariantRecord(product, item.selected_variants);
    if (!product || product.price_on_request || selectionMissing) return { ...item, available_stock: 0, availability_error: `${item.name} is no longer available to order. Remove it from your basket and choose an available product.` };
    return {
      ...item,
      ...cartPricing(product as ProductPricing & { price: unknown }, item.selected_variants, item.qty),
      track_stock: product.track_stock,
      stock_quantity: product.stock_quantity,
      available_stock: getAvailableStock({ ...product, selected_variants: item.selected_variants }),
      availability_error: undefined,
    };
  });
  if (JSON.stringify(refreshed) !== JSON.stringify($cart.get())) $cart.set(refreshed);
}

// Persist cart to localStorage
$cart.subscribe((items) => {
  if (typeof window === 'undefined') return;
  localStorage.setItem('midia_cart', JSON.stringify(items));
});

// Persist coupon to localStorage
$coupon.subscribe((c) => {
  if (typeof window === 'undefined') return;
  if (c) {
    localStorage.setItem('midia_coupon', JSON.stringify(c));
  } else {
    localStorage.removeItem('midia_coupon');
  }
});

// --- Derived values ---
export const $subtotal = computed($cart, (cart) =>
  Math.round(cart.reduce((acc, item) => {
    const priceStr = typeof item.price === 'string' ? item.price : item.price.toString();
    const price = parseFloat(priceStr.replace(/[£,]/g, '')) || 0;
    return acc + price * item.qty;
  }, 0) * 100) / 100
);

type CouponValidation = {
  key: string;
  status: 'idle' | 'pending' | 'valid' | 'error' | 'invalid';
  message: string;
};

// A saved discount belongs to the basket amount that the API validated. Never
// trust it after a quantity/price change or a new page load.
const $couponValidation = atom<CouponValidation>({ key: '', status: 'idle', message: '' });
const couponKey = (code: string, subtotal: number) => JSON.stringify([code, subtotal]);
export const $couponState = computed([$coupon, $subtotal, $couponValidation], (coupon, subtotal, validation) => {
  if (!coupon) return { status: validation.status === 'invalid' ? 'invalid' : 'idle', blocked: false, discount: 0, message: validation.status === 'invalid' ? validation.message : '' };
  if (validation.key !== couponKey(coupon.code, subtotal) || validation.status === 'idle') {
    return { status: 'pending', blocked: true, discount: 0, message: '' };
  }
  return { status: validation.status, blocked: validation.status !== 'valid', discount: validation.status === 'valid' ? coupon.discount : 0, message: validation.message };
});
export const $discount = computed($couponState, state => state.discount);

let couponRequestId = 0;
let couponRequest: { id: number; key: string; controller: AbortController; promise: Promise<boolean> } | null = null;

function cancelCouponRequest() {
  couponRequestId++;
  couponRequest?.controller.abort();
  couponRequest = null;
}

/** Validate against the current basket. A late response must not restore an old discount. */
export function refreshCoupon(force = false): Promise<boolean> {
  const coupon = $coupon.get();
  if (!coupon) return Promise.resolve(true);
  const subtotal = $subtotal.get();
  const key = couponKey(coupon.code, subtotal);
  if (couponRequest?.key === key) return couponRequest.promise;
  if (!force && $couponState.get().status === 'valid') return Promise.resolve(true);

  cancelCouponRequest();
  const id = couponRequestId;
  const controller = new AbortController();
  $couponValidation.set({ key, status: 'pending', message: '' });
  let timeout: ReturnType<typeof setTimeout>;
  const deadline = new Promise<never>((_resolve, reject) => {
    controller.signal.addEventListener('abort', () => reject(new Error('Coupon check cancelled or timed out')), { once: true });
    timeout = setTimeout(() => { controller.abort(); reject(new Error('Coupon check timed out')); }, 15000);
  });
  const isCurrent = () => id === couponRequestId && $coupon.get()?.code === coupon.code && $subtotal.get() === subtotal;
  const promise = (async () => {
    try {
      const result = await Promise.race([apiFetch<AppliedCoupon>('/v1/coupons/apply', {
        method: 'POST', signal: controller.signal,
        body: JSON.stringify({ code: coupon.code, order_amount: subtotal }),
      }), deadline]);
      if (!isCurrent()) return false;
      if (result.code !== coupon.code || !Number.isFinite(result.discount) || result.discount < 0 || Math.round(result.discount * 100) > Math.round(subtotal * 100)) {
        throw new Error('Invalid coupon response');
      }
      $coupon.set(result);
      $couponValidation.set({ key, status: 'valid', message: '' });
      return true;
    } catch (error) {
      if (!isCurrent()) return false;
      if (error instanceof ApiError && (error.status === 404 || error.status === 422)) {
        $coupon.set(null);
        $couponValidation.set({ key, status: 'invalid', message: `${coupon.code} was removed: ${error.message}. Please review the updated total.` });
      } else {
        $couponValidation.set({ key, status: 'error', message: 'We could not check your coupon. Please try again or remove it before continuing.' });
      }
      return false;
    } finally {
      clearTimeout(timeout);
      if (couponRequest?.id === id) couponRequest = null;
    }
  })();
  couponRequest = { id, key, controller, promise };
  return promise;
}

export const $total = computed(
  [$cart, $subtotal, $discount],
  (cart, subtotal, discount) => {
    if (cart.length === 0) return 0;
    return Math.max(0, subtotal - discount);
  }
);

export const $cartCount = computed($cart, (cart) =>
  cart.reduce((acc, item) => acc + item.qty, 0)
);

// --- Actions ---

/** Toast helper — lazy-loads sonner to avoid SSR issues */
async function showToast(message: string, type: 'success' | 'error' = 'error') {
  const { toast } = await import('sonner');
  if (type === 'error') toast.error(message);
  else toast.success(message);
}

export function addToCart(product: AddToCartProduct, quantity: number = 1) {
  if (product.price_on_request) {
    showToast(`Please contact us for a price for ${product.name}.`);
    return false;
  }
  const cart = $cart.get();

  // Build unique ID from product + variant selection
  const variantKeys = Object.keys(product.selected_variants || {}).sort();
  const variantId =
    variantKeys.length > 0
      ? '-' + variantKeys.map((k) => `${k}-${product.selected_variants[k].value}`).join('-')
      : '';
  const uniqueId = `${product.id}${variantId}`;
  const availableStock = getAvailableStock(product);

  if (availableStock !== null && availableStock <= 0) {
    showToast(`${product.name} is out of stock.`);
    return false;
  }

  const existing = cart.find((item) => item.id === uniqueId);
  if (existing) {
    const requestedQty = existing.qty + quantity;
    const nextQty = clampQuantityToStock(requestedQty, availableStock);

    if (availableStock !== null && nextQty < requestedQty) {
      showToast(`Only ${availableStock} unit(s) of ${product.name} are in stock.`);
    }

    $cart.set(
      cart.map((item) =>
        item.id === uniqueId
          ? {
              ...item,
              ...cartPricing(product, product.selected_variants, nextQty),
              qty: nextQty,
              track_stock: product.track_stock,
              stock_quantity: product.stock_quantity ?? null,
              available_stock: availableStock,
            }
          : item
      )
    );
    return nextQty > existing.qty;
  }

  // New item
  const nextQty = clampQuantityToStock(quantity, availableStock);
  if (availableStock !== null && nextQty < quantity) {
    showToast(`Only ${availableStock} unit(s) of ${product.name} are in stock.`);
  }

  $cart.set([
    ...cart,
    {
      id: uniqueId,
      product_id: product.id,
      name: product.name,
      ...cartPricing(product, product.selected_variants, nextQty),
      image: product.image,
      qty: nextQty,
      selected_variants: product.selected_variants,
      track_stock: product.track_stock,
      stock_quantity: product.stock_quantity ?? null,
      available_stock: availableStock,
    },
  ]);
  return true;
}

export function removeFromCart(id: number | string) {
  const remaining = $cart.get().filter((item) => item.id !== id);
  if (remaining.length === 0) clearCart();
  else $cart.set(remaining);
}

export function updateQuantity(id: number | string, qty: number) {
  const cart = $cart.get();
  let toastMessage: string | null = null;

  $cart.set(
    cart.map((item) => {
      if (item.id !== id) return item;

      const nextQty = clampQuantityToStock(qty, item.available_stock ?? null);
      if (item.available_stock !== null && item.available_stock !== undefined && nextQty < qty) {
        toastMessage = `Only ${item.available_stock} unit(s) of ${item.name} are in stock.`;
      }

      const finalQty = nextQty === 0 ? 1 : nextQty;
      return {
        ...item,
        qty: finalQty,
        price: formatMoneyValue(resolveQuantityUnitPrice(item.base_unit_price ?? item.price, finalQty, item.quantity_price_tiers) ?? item.price),
      };
    })
  );

  if (toastMessage) showToast(toastMessage);
}

export function clearCart() {
  $cart.set([]);
  cancelCouponRequest();
  $coupon.set(null);
  $couponValidation.set({ key: '', status: 'idle', message: '' });
}

export async function applyCoupon(code: string) {
  if (!code.trim()) return;
  cancelCouponRequest();
  $couponValidation.set({ key: '', status: 'idle', message: '' });
  $coupon.set({ code: code.trim().toUpperCase(), type: 'fixed', value: 0, discount: 0, message: '' });
  if (await refreshCoupon(true)) showToast($coupon.get()?.message || 'Coupon applied', 'success');
}

export function removeCoupon() {
  cancelCouponRequest();
  $coupon.set(null);
  $couponValidation.set({ key: '', status: 'idle', message: '' });
  showToast('Coupon removed', 'success');
}

// --- Initialization ---

/** Refresh stock and purchasing availability once per product on app load. */
const hydratedProductIds = new Set<string>();

export async function hydrateCartStock() {
  const cart = $cart.get();
  const itemsMissingStock = cart.filter(
    (item) => !hydratedProductIds.has(String(item.product_id))
  );
  if (itemsMissingStock.length === 0) return;

  const uniqueProductIds = Array.from(new Set(itemsMissingStock.map((item) => item.product_id)));
  uniqueProductIds.forEach((id) => hydratedProductIds.add(String(id)));

  try {
    const results = await Promise.allSettled(
      uniqueProductIds.map((productId) => apiFetch<Record<string, unknown>>(`/v1/products/${productId}`))
    );
    const products = results.flatMap((result, index) => {
      if (result.status === 'fulfilled') return [result.value];
      hydratedProductIds.delete(String(uniqueProductIds[index]));
      return [];
    });
    const byId = new Map(products.map((product) => [String(product.id), product]));
    const quoteOnlyItems = $cart.get().filter((item) => byId.get(String(item.product_id))?.price_on_request);
    if (quoteOnlyItems.length > 0) {
      showToast(`${[...new Set(quoteOnlyItems.map((item) => item.name))].join(', ')} now requires a quote and has been removed from your basket. Please contact us for a price.`);
    }

    $cart.set(
      $cart.get().filter((item) => !byId.get(String(item.product_id))?.price_on_request).map((item) => {
        const product = byId.get(String(item.product_id));
        if (!product) return item;

        return {
          ...item,
          ...cartPricing(product as ProductPricing & { price: unknown }, item.selected_variants, item.qty),
          track_stock: Boolean(product.track_stock),
          stock_quantity: typeof product.stock_quantity === 'number' ? product.stock_quantity : null,
          available_stock: getAvailableStock({
            ...product,
            selected_variants: item.selected_variants,
          }),
        };
      })
    );
  } catch (err) {
    uniqueProductIds.forEach((id) => hydratedProductIds.delete(String(id)));
    console.error('Failed to hydrate cart stock', err);
  }
}
