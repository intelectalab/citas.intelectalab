'use client';

import { useEffect, useRef, useState } from 'react';
import { ArrowLeft, Building, CreditCard, ImagePlus, Loader2, Smartphone, Wallet as WalletIcon } from 'lucide-react';
import DateField from '@/app/components/common/DateField';
import OptionCard from '@/app/components/common/OptionCard';
import { ErrorAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { toISO } from '@/app/components/ui/table/dateFilters';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { CulqiClosed, openCulqi } from '@/features/billing/culqi';
import { money } from '@/features/sales/sales';
import type { SaldoSchemas } from '@/types/panel';
import { cleanDecimal, emailsFor, newKey, topupError, type Wallet, type WalletAccount } from '../wallet';

const MAX_VOUCHER = 5 * 1024 * 1024;

const accountName = (account: WalletAccount) => (account.type === 'bank' ? `Transferencia a ${account.bank}` : account.type === 'yape' ? 'Yape' : 'Plin');

function Row({ label, value }: { label: string; value?: string }) {
  if (!value) return null;
  return (
    <div className="flex items-center justify-between gap-3 py-2 border-b border-slate-100 last:border-0">
      <span className="text-xs text-slate-500">{label}</span>
      <span className="text-sm font-semibold text-slate-800 font-mono select-all text-right break-all">{value}</span>
    </div>
  );
}

export default function TopupDrawer({ open, wallet, options, onClose, onDone }: { open: boolean; wallet: Wallet; options: SaldoSchemas['WalletOptions']; onClose: () => void; onDone: (message: string) => void }) {
  const [amount, setAmount] = useState('');
  const [accounts, setAccounts] = useState<WalletAccount[] | null>(null);
  const [reviewText, setReviewText] = useState('');
  const [chosen, setChosen] = useState<WalletAccount | null>(null);
  const [confirmCard, setConfirmCard] = useState(false);
  const [operation, setOperation] = useState('');
  const [paidOn, setPaidOn] = useState('');
  const [voucher, setVoucher] = useState<{ data: string; name: string; image: boolean } | null>(null);
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const keyRef = useRef('');
  const fileRef = useRef<HTMLInputElement>(null);
  const currency = wallet.currency;

  useEffect(() => {
    if (!open) return;
    setAmount(String(options.quick[Math.floor(options.quick.length / 2)] ?? ''));
    setChosen(null);
    setConfirmCard(false);
    setOperation('');
    setPaidOn(toISO(new Date()));
    setVoucher(null);
    setError('');
    if (!options.transfer) { setAccounts([]); return; }
    setAccounts(null);
    api.get<SaldoSchemas['WalletTransferOptions']>('/wallet/transfer')
      .then((res) => { setAccounts(res.data.accounts); setReviewText(res.data.review_text); })
      .catch((err) => { setAccounts([]); setError(apiError(err, 'No se pudieron cargar las cuentas para pagar.')); });
  }, [open, options]);

  useEffect(() => { keyRef.current = newKey(); }, [open, amount, chosen, operation, paidOn, voucher]);

  if (!open) return null;

  const invalid = topupError(amount, options, currency);
  const ready = amount !== '' && !invalid;
  const emails = ready ? emailsFor(amount, wallet.email_price) : null;
  const none = !options.card && !options.link && accounts !== null && accounts.length === 0;

  const send = async (method: 'link' | 'card' | 'transfer', extra: Record<string, unknown> = {}) => {
    let kept = false;
    try {
      setBusy(method);
      setError('');
      const { data } = await api.post<SaldoSchemas['TopupResult']>('/wallet/topups', { amount: Number(amount), method, ...extra }, { headers: { 'Idempotency-Key': keyRef.current } });
      if (data.culqi) {
        const token = await openCulqi(data.culqi);
        const paid = await api.post<SaldoSchemas['PaymentResult']>(`/wallet/topups/${data.payment_id}/confirm`, { token });
        if (paid.data.checkout_url) { kept = true; window.location.href = paid.data.checkout_url; return; }
        onDone(paid.data.message);
        return;
      }
      if (data.checkout_url) { kept = true; window.location.href = data.checkout_url; return; }
      onDone(data.message ?? 'Listo: sumamos la recarga a tu saldo.');
    } catch (err) {
      if (err instanceof CulqiClosed) return;
      setError(apiError(err, err instanceof Error && !('response' in err) ? err.message : 'No se pudo completar la recarga. Tu saldo sigue igual.'));
      const status = (err as { response?: { status?: number } }).response?.status;
      if (status === 422) keyRef.current = newKey();
    } finally {
      if (!kept) setBusy('');
    }
  };

  const pick = (file: File | undefined) => {
    setError('');
    if (!file) return;
    if (!/^(image\/(png|jpe?g|webp)|application\/pdf)$/.test(file.type)) { setError('Sube una foto (PNG, JPG o WEBP) o un PDF del comprobante.'); return; }
    if (file.size > MAX_VOUCHER) { setError('El comprobante pesa demasiado: usa uno de menos de 5 MB (una captura basta).'); return; }
    const reader = new FileReader();
    reader.onload = () => setVoucher({ data: String(reader.result), name: file.name, image: file.type.startsWith('image/') });
    reader.readAsDataURL(file);
  };

  return (
    <FormDrawer isOpen onClose={onClose} title="Recargar saldo" subtitle="Para tus correos de campaña" icon={<WalletIcon size={18} />}>
      <div className="space-y-4" data-topup>
        {chosen ? (
          <>
            <button type="button" onClick={() => setChosen(null)} className="flex items-center gap-1.5 text-xs font-semibold text-slate-500 hover:text-brand-ink"><ArrowLeft size={14} /> Cambiar monto o medio</button>
            <section className="rounded-2xl border border-slate-200 p-4 space-y-2" data-topup-destination>
              <span className="block text-sm font-bold text-brand-ink">1. Paga {money(amount, currency)} a:</span>
              <div className="flex items-start gap-4">
                {chosen.qr && <img src={chosen.qr} alt={`QR de ${accountName(chosen)}`} className="w-32 h-32 object-contain rounded-lg border border-slate-100 bg-white" />}
                <div className="flex-1 min-w-0">
                  <Row label="Banco" value={chosen.bank} />
                  <Row label="Celular" value={chosen.phone} />
                  <Row label="A nombre de" value={chosen.holder} />
                  <Row label="Cuenta" value={chosen.account_number} />
                  <Row label="CCI (desde otro banco)" value={chosen.cci} />
                </div>
              </div>
            </section>
            <section className="rounded-2xl border border-slate-200 p-4 space-y-3">
              <span className="block text-sm font-bold text-brand-ink">2. Envíanos tu comprobante</span>
              <input ref={fileRef} type="file" accept="image/png,image/jpeg,image/webp,application/pdf" className="hidden" data-topup-file onChange={(e) => { pick(e.target.files?.[0]); e.target.value = ''; }} />
              <button type="button" onClick={() => fileRef.current?.click()} className="w-full flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-slate-300 bg-slate-50 px-4 py-5 text-sm font-semibold text-slate-600 hover:bg-slate-100">
                {voucher?.image ? <img src={voucher.data} alt="Comprobante" className="max-h-40 rounded-lg" /> : <ImagePlus size={22} className="text-slate-500" />}
                {voucher ? `${voucher.name} · cambiar` : 'Subir foto o captura del comprobante'}
              </button>
              <div><label className={labelClass} htmlFor="tp-operation">Número de operación</label><input id="tp-operation" maxLength={60} value={operation} onChange={(e) => setOperation(e.target.value)} placeholder="Aparece en tu comprobante" className={inputClass} /></div>
              <div><span className={labelClass}>Fecha en que pagaste</span><DateField ariaLabel="Fecha en que pagaste" value={paidOn} max={toISO(new Date())} onChange={setPaidOn} /></div>
            </section>
            <ErrorAlert message={error} />
            <button type="button" data-topup-send disabled={busy !== '' || !voucher || !operation.trim() || !paidOn} onClick={() => send('transfer', { method_id: chosen.id, operation_number: operation.trim(), paid_on: paidOn, voucher: voucher?.data })} className="w-full flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">
              {busy !== '' && <Loader2 size={15} className="animate-spin" />} Enviar comprobante
            </button>
            {reviewText && <p className="text-xs text-slate-500 text-center">Lo revisaremos en {reviewText}. El saldo se suma cuando confirmemos tu pago.</p>}
          </>
        ) : (
          <>
            <div className="space-y-2">
              <span className={labelClass}>Cuánto quieres recargar</span>
              <div className="grid grid-cols-2 sm:grid-cols-4 gap-2" role="radiogroup" aria-label="Monto sugerido">
                {options.quick.map((value) => (
                  <OptionCard key={value} type="button" role="radio" aria-checked={Number(amount) === value} selected={Number(amount) === value} data-topup-quick={value} onClick={() => { setAmount(String(value)); setConfirmCard(false); }} className="rounded-xl border px-3 py-2.5 text-sm font-bold text-brand-ink">{money(value, currency)}</OptionCard>
                ))}
              </div>
              <label className={labelClass} htmlFor="tp-amount">Otro monto</label>
              <input id="tp-amount" inputMode="decimal" value={amount} onChange={(e) => { setAmount(cleanDecimal(e.target.value)); setConfirmCard(false); }} className={inputClass} aria-invalid={Boolean(invalid)} aria-describedby="tp-amount-hint" />
              <p id="tp-amount-hint" className={`text-xs ${invalid ? 'text-red-600' : 'text-slate-500'}`}>{invalid || (emails !== null ? `Alcanza para unos ${emails.toLocaleString('es-PE')} correos, además de los que incluye tu plan.` : `Entre ${money(options.min, currency)} y ${money(options.max, currency)}.`)}</p>
            </div>

            <div className="space-y-2">
              <span className={labelClass}>Cómo vas a pagar</span>
              {options.card && !confirmCard && (
                <OptionCard type="button" selected={false} disabled={!ready || busy !== ''} data-topup-method="card" onClick={() => setConfirmCard(true)} className="w-full text-left rounded-xl border px-4 py-3">
                  <span className="flex items-center gap-2 text-sm font-bold text-brand-ink"><CreditCard size={16} /> Tarjeta guardada{options.card.last4 ? ` terminada en ${options.card.last4}` : ''}</span>
                  <span className="block text-xs text-slate-500 mt-0.5">Se cobra al momento.</span>
                </OptionCard>
              )}
              {options.card && confirmCard && (
                <div className="rounded-xl border border-brand-soft/60 bg-brand-soft/15 px-4 py-3 space-y-3" data-topup-card-confirm>
                  <p className="text-sm text-brand-ink">Vamos a cobrar <b>{money(amount, currency)}</b> a tu tarjeta{options.card.last4 ? ` terminada en ${options.card.last4}` : ''}.</p>
                  <div className="flex gap-2">
                    <button type="button" data-topup-card-yes disabled={busy !== '' || !ready} onClick={() => send('card')} className="inline-flex items-center gap-2 px-4 py-2 text-sm font-bold bg-brand text-white rounded-lg hover:bg-brand-hover disabled:opacity-50">{busy === 'card' && <Loader2 size={14} className="animate-spin" />} Cobrar y recargar</button>
                    <button type="button" disabled={busy !== ''} onClick={() => setConfirmCard(false)} className="px-4 py-2 text-sm font-semibold text-slate-600 rounded-lg hover:bg-slate-50">No</button>
                  </div>
                </div>
              )}
              {options.link && (
                <OptionCard type="button" selected={false} disabled={!ready || busy !== ''} data-topup-method="link" onClick={() => send('link')} className="w-full text-left rounded-xl border px-4 py-3">
                  <span className="flex items-center gap-2 text-sm font-bold text-brand-ink">{busy === 'link' ? <Loader2 size={16} className="animate-spin" /> : <CreditCard size={16} />} Pagar en línea</span>
                  <span className="block text-xs text-slate-500 mt-0.5">Con tarjeta u otro medio de la pasarela. El saldo se suma apenas se confirma.</span>
                </OptionCard>
              )}
              {(accounts ?? []).map((account) => (
                <OptionCard key={account.id} type="button" selected={false} disabled={!ready || busy !== ''} data-topup-method={account.id} onClick={() => { setError(''); setChosen(account); }} className="w-full text-left rounded-xl border px-4 py-3">
                  <span className="flex items-center gap-2 text-sm font-bold text-brand-ink">{account.type === 'bank' ? <Building size={16} /> : <Smartphone size={16} />} {accountName(account)}</span>
                  <span className="block text-xs text-slate-500 mt-0.5">Pagas y subes la foto del comprobante.</span>
                </OptionCard>
              ))}
              {accounts === null && <p className="text-xs text-slate-500">Cargando medios de pago...</p>}
              {none && <p className="text-sm text-slate-600">Por ahora no hay un medio de pago disponible. Escríbenos por Soporte.</p>}
            </div>
            <ErrorAlert message={error} />
            <p className="text-xs text-slate-500">Recargar no cambia tu plan ni la fecha de tu próximo cobro.</p>
          </>
        )}
      </div>
    </FormDrawer>
  );
}
