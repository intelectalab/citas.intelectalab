'use client';

import { useEffect, useMemo, useState } from 'react';
import { CalendarClock, Check, Copy, Gift, Loader2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { previewStyle, resolveColors } from '@/lib/brand';
import { portalError } from '@/features/portal/portal';
import { money, momentOf } from '@/features/sales/sales';
import type { PortalSchemas } from '@/types/panel';

type PublicGiftCard = PortalSchemas['PublicGiftCard'];

const day = (iso: string) => new Date(iso).toLocaleDateString('es-PE', { day: 'numeric', month: 'long', year: 'numeric' });

const CLOSED: Record<string, { title: string; text: string }> = {
  used: { title: 'Ya usaste todo el saldo', text: 'Esperamos que la hayas disfrutado.' },
  expired: { title: 'Esta gift card venció', text: 'Si crees que es un error, comunícate con el negocio.' },
  blocked: { title: 'Esta gift card está en revisión', text: 'Por ahora no se puede usar. Comunícate con el negocio para saber más.' },
  cancelled: { title: 'Esta gift card fue anulada', text: 'Comunícate con quien te la regaló o con el negocio.' },
};

export default function GiftCardPage({ token }: { token: string }) {
  const [data, setData] = useState<PublicGiftCard | null>(null);
  const [error, setError] = useState('');
  const [copied, setCopied] = useState(false);

  useEffect(() => {
    api.get<PublicGiftCard>(`/public/gift-cards/${encodeURIComponent(token)}`)
      .then((res) => { setData(res.data); document.title = `Gift card de ${res.data.company.name}`; })
      .catch((err) => setError(portalError(err, 'No se pudo abrir la gift card.')));
  }, [token]);

  const style = useMemo(() => (data ? previewStyle(resolveColors(data.company.colors), false) : undefined), [data]);

  const copy = async () => {
    if (!data?.code) return;
    try {
      await navigator.clipboard.writeText(data.code);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2500);
    } catch {
      setError('No se pudo copiar. Mantén presionado el código para copiarlo.');
    }
  };

  if (!data) {
    return (
      <main className="min-h-screen bg-app flex items-center justify-center px-4">
        {error ? <p role="alert" className="max-w-md text-center text-sm text-slate-600 bg-white border border-slate-200 rounded-2xl px-6 py-5">{error}</p> : <Loader2 size={22} className="animate-spin text-slate-500" aria-label="Cargando" />}
      </main>
    );
  }

  const closed = CLOSED[data.state];

  return (
    <main className="theme-scope min-h-screen bg-app text-slate-800 px-4 py-8" style={style} data-gift-card-page={data.state}>
      <div className="max-w-lg mx-auto space-y-4">
        <div className="bg-white rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden text-center">
          <div className="bg-brand text-white px-6 py-8 space-y-3">
            {data.company.logo
              ? <img src={data.company.logo} alt="" className="w-16 h-16 mx-auto rounded-2xl object-contain bg-white" />
              : <span className="w-16 h-16 mx-auto rounded-2xl bg-white text-brand-ink flex items-center justify-center"><Gift size={28} aria-hidden="true" /></span>}
            <h1 className="text-xl font-black break-words">{data.sender ? `${data.sender} te regaló una gift card` : 'Te regalaron una gift card'}</h1>
            <p className="text-4xl font-black tabular-nums">{money(data.amount, data.currency)}</p>
            <p className="text-sm">Para usar en {data.company.name}</p>
          </div>
          <div className="p-6 space-y-5">
            {data.message && <blockquote className="text-base text-slate-700 whitespace-pre-line break-words">“{data.message}”</blockquote>}
            {closed ? (
              <div className="space-y-1"><h2 className="text-lg font-black text-brand-ink">{closed.title}</h2><p className="text-sm text-slate-600">{closed.text}</p></div>
            ) : (
              <>
                <div className="rounded-2xl border border-dashed border-slate-300 px-4 py-4 space-y-2">
                  <span className="block text-xs font-semibold text-slate-600">Tu código</span>
                  <span className="block text-xl font-black font-mono tracking-wide text-brand-ink break-all" data-gift-code>{data.code}</span>
                  <button type="button" onClick={copy} className="inline-flex items-center gap-1.5 text-sm font-bold text-brand-accent hover:text-brand-ink">{copied ? <Check size={15} /> : <Copy size={15} />} <span role="status">{copied ? 'Copiado' : 'Copiar código'}</span></button>
                </div>
                {data.usable_from && <p className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3" data-gift-waiting>Podrás usarla desde el {momentOf(data.usable_from)}.</p>}
                <div className="text-sm text-slate-600 space-y-1">
                  {data.balance !== null && data.balance < data.amount && <p>Te quedan <b>{money(data.balance, data.currency)}</b>.</p>}
                  <p>Da este código al pagar en el local. Puedes usarla en varias visitas hasta terminar el saldo.</p>
                  <p>{data.expires_at ? `Vence el ${day(data.expires_at)}.` : 'No vence.'} No se cambia por dinero.</p>
                </div>
              </>
            )}
            {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
            {data.can_book && !closed && <a href={`/reservar/${data.company.slug}`} className="w-full inline-flex items-center justify-center gap-2 px-5 py-3 text-sm font-bold bg-cta text-cta-on rounded-2xl hover:bg-cta-hover"><CalendarClock size={16} aria-hidden="true" /> Reservar una cita</a>}
          </div>
        </div>
        {!closed && <p className="text-center text-xs text-slate-600">Guarda este enlace y no lo compartas: quien lo abra puede ver tu código.</p>}
      </div>
    </main>
  );
}
