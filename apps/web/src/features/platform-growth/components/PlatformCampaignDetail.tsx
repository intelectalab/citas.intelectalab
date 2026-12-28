'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { Ban, Copy, Pencil, RefreshCw } from 'lucide-react';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import BackLink from '@/app/components/common/BackLink';
import Badge from '@/app/components/common/Badge';
import Button from '@/app/components/common/Button';
import RichTextView from '@/app/components/common/RichTextView';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import { apiError } from '@/features/appointments/appointments';
import { conditionText, type ConditionField } from '@/features/automations/flows';
import { MESSAGE_TONES, type PlatformMessage } from '@/features/platform-inbox/platformInbox';
import { momentOf } from '@/features/sales/sales';
import { unitMoney } from '@/features/wallet/wallet';
import { api } from '@/lib/axios';
import { CAMPAIGNS, CAMPAIGN_TONES, type CampaignRecipient, type CampaignRecipients, type PlatformCampaign, type PlatformCampaignOptions } from '../growth';
import Figures from './Figures';

const FILTERS = [
  { value: 'sent', label: 'Enviados' },
  { value: 'read', label: 'Los leyeron' },
  { value: 'unread', label: 'No los leyeron' },
  { value: 'queued', label: 'Por salir' },
  { value: 'failed', label: 'Con error' },
  { value: 'not_sent', label: 'No se enviaron' },
];

interface DetailProps {
  campaign: PlatformCampaign;
  options: PlatformCampaignOptions;
  onChanged: (campaign: PlatformCampaign) => void;
  onReload: () => void;
}

export default function PlatformCampaignDetail({ campaign: c, options, onChanged, onReload }: DetailProps) {
  const router = useRouter();
  const [status, setStatus] = useState('');
  const [list, setList] = useState<{ items: CampaignRecipient[]; next: string | null } | null>(null);
  const [busy, setBusy] = useState(false);
  const [asking, setAsking] = useState<'' | 'cancel' | 'resend'>('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const turn = useRef(0);
  const results = c.results;
  const moving = c.status === 'sending' || c.status === 'scheduled';

  const load = useCallback(async (cursor: string | null = null) => {
    const mine = ++turn.current;
    try {
      const { data } = await api.get<CampaignRecipients>(`/admin/platform-campaigns/${c.id}/recipients`, { params: { ...(status ? { status } : {}), ...(cursor ? { cursor } : {}) } });
      if (mine === turn.current) setList((current) => ({ items: cursor && current ? [...current.items, ...data.items] : data.items, next: data.next_cursor }));
    } catch (err) {
      if (mine === turn.current) setError(apiError(err, 'No se pudo cargar a quiénes les llegó.'));
    }
  }, [c.id, status]);

  useEffect(() => { load(); }, [load]);

  useEffect(() => {
    if (!moving) return;
    const timer = setInterval(() => { if (!document.hidden) onReload(); }, 20000);
    return () => clearInterval(timer);
  }, [moving, onReload]);

  const run = async (path: string, done: (campaign: PlatformCampaign) => void, fallback: string) => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      done((await api.post<PlatformCampaign>(`/admin/platform-campaigns/${c.id}/${path}`)).data);
      setAsking('');
    } catch (err) {
      setError(apiError(err, fallback));
    } finally {
      setBusy(false);
    }
  };

  const fields = options.fields as ConditionField[];

  return (
    <div className="mb-8 space-y-6" data-platform-campaign={c.id}>
      <BackLink href={CAMPAIGNS}>Campañas</BackLink>
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div className="min-w-0 space-y-2">
          <h1 className="break-words text-2xl font-bold text-brand-ink">{c.name}</h1>
          <div className="flex flex-wrap items-center gap-2 text-sm text-slate-600">
            <Badge tone={CAMPAIGN_TONES[c.status]} nowrap>{c.status_label}</Badge>
            <span>{c.channel_label}{c.sent_at ? ` · ${momentOf(c.sent_at)}` : c.scheduled_at ? ` · sale ${momentOf(c.scheduled_at)}` : ''}</span>
          </div>
        </div>
        <div className="flex flex-wrap gap-2">
          {c.editable && <Link href={`${CAMPAIGNS}/${c.id}?editar=1`} data-edit className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50"><Pencil size={16} /> Cambiar</Link>}
          {moving && <Button type="button" variant="secondary" disabled={busy} data-cancel onClick={() => setAsking('cancel')} className="inline-flex items-center gap-2"><Ban size={16} /> Detener</Button>}
          {c.resend?.can && <Button type="button" variant="secondary" disabled={busy} data-resend onClick={() => setAsking('resend')} className="inline-flex items-center gap-2"><RefreshCw size={16} /> Reenviar a quien no leyó</Button>}
          <Button type="button" variant="secondary" disabled={busy} data-duplicate onClick={() => run('duplicate', (copy) => router.push(`${CAMPAIGNS}/${copy.id}`), 'No se pudo duplicar.')} className="inline-flex items-center gap-2"><Copy size={16} /> Duplicar</Button>
        </div>
      </div>

      {asking && (
        <div role="alertdialog" aria-label={asking === 'cancel' ? 'Detener la campaña' : 'Reenviar la campaña'} className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3" data-asking={asking}>
          <p className="text-sm text-amber-900">{asking === 'cancel' ? '¿Detener la campaña? Lo que ya salió no se puede traer de vuelta.' : `¿Reenviarla a ${c.resend?.unread ?? 0} que no la leyeron? Se puede hacer una sola vez y vuelve a tener costo.`}</p>
          <div className="flex gap-2">
            <Button type="button" variant="secondary" onClick={() => setAsking('')}>Volver</Button>
            <Button type="button" variant="primary" autoFocus disabled={busy} data-confirm onClick={() => (asking === 'cancel' ? run('cancel', (saved) => { onChanged(saved); setNotice('Campaña detenida.'); load(); }, 'No se pudo detener.') : run('resend', (copy) => router.push(`${CAMPAIGNS}/${copy.id}`), 'No se pudo reenviar.'))}>{asking === 'cancel' ? 'Sí, detener' : 'Sí, reenviar'}</Button>
          </div>
        </div>
      )}
      {c.blocked && <p className="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-blocked>{c.blocked}</p>}
      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      {results && (
        <Figures label="Resultados" items={[
          { label: 'Enviados', value: results.sent, note: [results.pending ? `${results.pending} por salir` : '', results.failed ? `${results.failed} con error` : '', results.skipped ? `${results.skipped} no se enviaron` : ''].filter(Boolean).join(' · ') || undefined },
          { label: 'Los leyeron', value: results.read, note: results.sent > 0 ? `${Math.round((results.read / results.sent) * 100)} %` : undefined },
          { label: 'Respondieron', value: results.replied },
          { label: 'Ventas', value: results.sales, note: `Costó ${unitMoney(results.cost, 'PEN')}` },
        ]} />
      )}

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <section className="space-y-4 rounded-2xl border border-slate-200 bg-white p-4 lg:col-span-2" data-recipients>
          <div className="flex flex-wrap items-center justify-between gap-3">
            <SectionTitle>A quiénes</SectionTitle>
            <div className="w-48"><Select ariaLabel="Qué pasó" placeholder="Todos" value={status} options={FILTERS} onChange={(e) => setStatus(String(e.target.value))} /></div>
          </div>
          {list && list.items.length > 0 ? (
            <ul className="divide-y divide-slate-100">
              {list.items.map((r) => (
                <li key={r.id} className="flex flex-wrap items-start justify-between gap-2 py-3">
                  <div className="min-w-0"><p className="break-words text-sm font-semibold text-slate-800">{r.name}{r.variant ? <span className="font-normal text-slate-600"> · versión {r.variant.toUpperCase()}</span> : ''}</p><p className="break-words text-xs text-slate-600">{[r.address, r.sent_at ? momentOf(r.sent_at) : ''].filter(Boolean).join(' · ')}</p>{r.reason && <p className="text-xs text-slate-600">{r.reason}</p>}</div>
                  <Badge tone={MESSAGE_TONES[r.status as PlatformMessage['status']] ?? 'bg-slate-100 text-slate-600'} nowrap>{r.status_label}</Badge>
                </li>
              ))}
            </ul>
          ) : <p className="text-sm text-slate-600">{list ? 'No hay nadie aquí.' : 'Cargando...'}</p>}
          {list?.next && <Button type="button" variant="secondary" onClick={() => load(list.next)}>Ver más</Button>}
        </section>

        <aside className="space-y-4">
          <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
            <SectionTitle>A quién le escribiste</SectionTitle>
            <p className="text-sm text-slate-700">{[c.group_label, ...c.conditions.map((one) => conditionText(one, fields))].join(' · ')}</p>
          </section>
          <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
            <SectionTitle>Mensaje</SectionTitle>
            {c.channel === 'email' ? <><p className="break-words text-sm font-bold text-slate-900">{c.subject}</p><RichTextView body={c.body} className="break-words text-sm text-slate-700" /></> : <p className="whitespace-pre-line text-sm text-slate-700">{options.templates.find((t) => t.name === c.whatsapp?.name)?.body || `Plantilla ${c.whatsapp?.name ?? ''}`}</p>}
          </section>
          {c.comparison && (
            <section className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4" data-comparison>
              <SectionTitle>Dos versiones</SectionTitle>
              <ul className="space-y-1.5 text-sm text-slate-700">{c.comparison.map((one) => <li key={one.key} className="flex justify-between gap-3"><span>Versión {one.key.toUpperCase()}{c.ab_winner === one.key ? ' (la mejor)' : ''}</span><span className="font-semibold">{one.read} de {one.sent} leyeron</span></li>)}</ul>
              {!c.ab_winner && c.ab_decide_at && <p className="text-xs text-slate-600">La mejor se elige {momentOf(c.ab_decide_at)}.</p>}
            </section>
          )}
        </aside>
      </div>
    </div>
  );
}
