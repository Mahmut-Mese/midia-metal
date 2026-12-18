import { apiFetch } from './api';

interface Confirmation {
  order_number: string;
  created_at: string;
  payment_method: string;
  payment_status: string;
  total: number;
  items: { name: string; quantity: number }[];
  bank_transfer_details?: {
    provider?: 'manual' | 'stripe';
    test_only?: boolean;
    bank_name?: string | null;
    account_name?: string | null;
    sort_code?: string | null;
    account_number?: string | null;
    iban?: string | null;
    bic_swift?: string | null;
    reference: string;
    amount_remaining: number;
    hosted_instructions_url?: string | null;
  } | null;
}

function transferUrl(value?: string | null) {
  if (!value) return null;
  try {
    const url = new URL(value);
    return url.protocol === 'https:' && !url.username && !url.password && !url.port
      && (url.hostname === 'stripe.com' || url.hostname.endsWith('.stripe.com'))
      ? url.href : null;
  } catch { return null; }
}

function confirmationCredentials(): { order: string; token: string } | null {
  const params = new URLSearchParams(window.location.search);
  const order = params.get('order');
  const token = params.get('token');
  if (order !== null || token !== null) {
    // A partial link must never display the previous order from this tab.
    const credentials = order?.trim() && token?.trim() ? { order, token } : null;
    try {
      if (credentials) sessionStorage.setItem('orderConfirmation', JSON.stringify(credentials));
      else sessionStorage.removeItem('orderConfirmation');
    } catch { /* The current link can still be used without browser storage. */ }
    window.history.replaceState(window.history.state, '', window.location.pathname);
    return credentials;
  }
  try {
    const saved = JSON.parse(sessionStorage.getItem('orderConfirmation') || 'null');
    if (typeof saved?.order === 'string' && saved.order.trim() && typeof saved.token === 'string' && saved.token.trim()) {
      return { order: saved.order, token: saved.token };
    }
  } catch { /* Show recovery instructions if storage is unavailable or invalid. */ }
  return null;
}

export function initialiseOrderConfirmation() {
  const status = document.getElementById('order-payment-status');
  if (!status || status.dataset.initialised) return;
  status.dataset.initialised = 'true';
  const refresh = document.getElementById('refresh-payment-status') as HTMLButtonElement;
  const money = (amount: number) => new Intl.NumberFormat('en-GB', { style: 'currency', currency: 'GBP' }).format(amount);
  const setText = (id: string, value: string) => { const el = document.getElementById(id); if (el) el.textContent = value; };
  const credentials = confirmationCredentials();
  const showConfirmation = (confirmed: boolean) => {
    document.querySelectorAll<HTMLElement>('[data-confirmed-order]').forEach(el => { el.hidden = !confirmed; });
    setText('order-heading', confirmed ? 'Thank You' : 'Order confirmation');
    document.getElementById('order-heading')?.classList.toggle('pt-16', !confirmed);
  };

  const load = async () => {
    if (!credentials) { status.textContent = 'Order details are unavailable. Please use your confirmation email or sign in to your account.'; return; }
    refresh.disabled = true;
    status.textContent = 'Checking your order…';
    try {
      const data = await apiFetch<Confirmation>(`/v1/orders/confirmation?${new URLSearchParams(credentials)}`);
      if (!status.isConnected) return;
      if (data.order_number !== credentials.order) throw new Error('Unexpected order number');
      setText('order-number', data.order_number);
      setText('order-date', new Date(data.created_at).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' }));
      const isBankTransfer = ['bank_transfer', 'direct bank transfer'].includes(data.payment_method.trim().toLowerCase());
      setText('payment-method', isBankTransfer ? 'Bank Transfer' : data.payment_method === 'card' ? 'Credit / Debit Card' : data.payment_method);
      setText('order-total', money(data.total));
      const items = document.getElementById('order-items');
      items?.replaceChildren(...data.items.map(item => { const row = document.createElement('span'); row.textContent = `${item.name} × ${item.quantity}`; return row; }));
      const pending = data.payment_status === 'pending';
      status.textContent = data.payment_status === 'paid' ? 'Payment received' : pending ? 'Awaiting payment' : `Payment status: ${data.payment_status.replaceAll('_', ' ')}`;
      refresh.classList.toggle('hidden', !pending);
      const bank = pending && isBankTransfer ? data.bank_transfer_details : null;
      document.getElementById('bank-transfer-details')?.classList.toggle('hidden', !bank);
      if (bank) {
        // Some older orders have hosted instructions without a provider field.
        const url = !bank.test_only && (bank.provider ?? 'stripe') === 'stripe' ? transferUrl(bank.hosted_instructions_url) : null;
        const hasAccount = bank.account_name?.trim() && bank.sort_code?.trim() && bank.account_number?.trim();
        let message = 'We will contact you to arrange payment by bank transfer.';
        if (bank.test_only) message = 'Test only. Do not send money.';
        else if (hasAccount) {
          message = 'Use the account details and payment reference below to make your bank transfer.';
          if (bank.provider === 'manual') message += ' After payment, please email or call us and quote your order number.';
        } else if (url) message = 'View the transfer instructions below to complete your payment.';
        setText('transfer-message', message);
        document.getElementById('transfer-message')?.classList.toggle('font-bold', Boolean(bank.test_only));
        const fields: [string, string | null | undefined][] = [];
        if (hasAccount) {
          fields.push(['Bank', bank.bank_name], ['Account name', bank.account_name], ['Sort code', bank.sort_code],
            ['Account number', bank.account_number], ['IBAN', bank.iban], ['BIC / SWIFT', bank.bic_swift]);
        }
        fields.push(['Payment reference', bank.reference?.trim() || data.order_number],
          ['Amount remaining', money(bank.amount_remaining / 100)]);
        document.getElementById('transfer-fields')?.replaceChildren(...fields.flatMap(([label, value]) => {
          if (!value?.trim()) return [];
          const term = document.createElement('dt'); term.textContent = label;
          const detail = document.createElement('dd'); detail.textContent = value; detail.className = 'font-semibold break-words';
          return [term, detail];
        }));
        const link = document.getElementById('transfer-link') as HTMLAnchorElement;
        link.classList.toggle('hidden', !url);
        if (url) link.href = url;
        else link.removeAttribute('href');
      }
      showConfirmation(true);
    } catch {
      if (!status.isConnected) return;
      showConfirmation(false);
      document.getElementById('bank-transfer-details')?.classList.add('hidden');
      status.textContent = 'We could not load your order details. Please try again or refer to your confirmation email.';
      refresh.classList.remove('hidden');
    } finally { refresh.disabled = false; }
  };
  refresh.addEventListener('click', load);
  void load();
}
