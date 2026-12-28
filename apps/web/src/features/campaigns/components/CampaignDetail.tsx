'use client';

import RichTextView from '@/app/components/common/RichTextView';
import Badge from '@/app/components/common/Badge';
import BackLink from '@/app/components/common/BackLink';
import SectionTitle from '@/app/components/common/SectionTitle';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { CustomerLink } from '@/app/components/common/PersonLink';
import { PagedList } from '@/app/components/common/Pager';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { useRef, useState } from 'react';
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import { Ban, CalendarCheck, CalendarClock, Clock, Copy, FlaskConical, Loader2, Mail, MailCheck, Megaphone, MessageCircle, Pencil, Send, Ticket, User, Users, Wallet } from 'lucide-react';
import { api } from '@/lib/axios';
import { useLoad } from '@/hooks/useLoad';
import { useAuth } from '@/hooks/useAuth';
import { apiError } from '@/features/appointments/appointments';
import { money, momentOf } from '@/features/sales/sales';
import { newKey, unitMoney } from '@/features/wallet/wallet';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { DataTable, type Column } from '@/app/components/ui/table/DataTable';
import CostSummary from './CostSummary';
import { campaignTone, EMAIL_NOTICE, RECIPIENT_BADGES, type Campaign, type CampaignDetail as Detail, type PersonResult, type RecipientPage } from '../campaigns';
import Can from '@/app/components/common/Can';

const card = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs';
const smallLabel = 'text-[11px] font-bold text-slate-500 uppercase tracking-wider';
const actionButton = 'flex items-center gap-1.5 px-4 py-2.5 text-sm font-bold rounded-xl transition-colors disabled:opacity-50';

const REACHED = ['sent', 'simulated', 'delivered', 'read'];

const FILTERS: { id: string; label: string; match: (r: PersonResult) => boolean }[] = [
  { id: 'all', label: 'Todos', match: () => true },
  { id: 'read', label: 'Leyeron', match: (r) => r.status === 'read' },
  { id: 'unread', label: 'No leyeron', match: (r) => REACHED.includes(r.status) && r.status !== 'read' },
  { id: 'clicked', label: 'Tocaron el botón', match: (r) => r.clicked_at !== null },
  { id: 'booked', label: 'Reservaron', match: (r) => r.booked },
  { id: 'pending', label: 'Por enviar', match: (r) => r.status === 'pending' },
  { id: 'failed', label: 'Con error', match: (r) => r.status === 'failed' },
  { id: 'skipped', label: 'No se enviaron', match: (r) => r.status === 'skipped' },
];

const PAGE = 500;
const MAX_PAGES = 40;

const loadPeople = async (id: string) => {
  const people: PersonResult[] = [];
  let cursor: string | null = null;
  for (let page = 0; page < MAX_PAGES; page++) {
    const { data }: { data: RecipientPage } = await api.get<RecipientPage>(`/campaigns/${id}/recipients`, { params: { limit: PAGE, ...(cursor ? { cursor } : {}) } });
    people.push(...data.items);
    cursor = data.next_cursor;
    if (!cursor) break;
  }
  return people;
};

export default function CampaignDetail() {
  const { id } = useParams<{ id: string }>();
  const { can } = useAuth();
  const [filter, setFilter] = useState('all');
  const [search, setSearch] = useState('');
  const [resending, setResending] = useState(false);
  const resendKey = useRef(newKey());
  const router = useRouter();
  const [confirmCancel, setConfirmCancel] = useState(false);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');

  const { data, error, setError, reload: load } = useLoad<Detail>(() => api.get<Detail>(`/campaigns/${id}`).then((res) => res.data), [id], (err) => apiError(err, 'No se pudo cargar la campaña.'));

  const { data: people, reload: reloadPeople } = useLoad<PersonResult[]>(() => loadPeople(id), [id], () => '');

  const cancel = async () => {
    setConfirmCancel(false);
    try {
      setBusy(true);
      await api.post<Campaign>(`/campaigns/${id}/cancel`);
      setNotice(data?.status === 'sending' ? 'Los mensajes que faltaban ya no saldrán.' : 'Campaña cancelada: ya no saldrá.');
      load();
      reloadPeople();
    } catch (err) {
      setError(apiError(err, 'No se pudo cancelar la campaña.'));
    } finally {
      setBusy(false);
    }
  };

  const duplicate = async () => {
    try {
      setBusy(true);
      const res = await api.post<{ id: string }>(`/campaigns/${id}/duplicate`);
      router.push(`/campaigns/${res.data.id}/edit`);
    } catch (err) {
      setError(apiError(err, 'No se pudo duplicar la campaña.'));
      setBusy(false);
    }
  };

  const resend = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setBusy(true);
      setError('');
      const quote = data?.quotes?.email;
      const res = await api.post<{ id: string }>(`/campaigns/${id}/resend`, quote?.billing === 'wallet' ? { expected_total: quote.total } : {}, { headers: { 'Idempotency-Key': resendKey.current } });
      router.push(`/campaigns/${res.data.id}`);
    } catch (err) {
      setError(apiError(err, 'No se pudo reenviar la campaña.'));
      resendKey.current = newKey();
      load();
    } finally {
      setResending(false);
      setBusy(false);
    }
  };

  const backLink = <BackLink href="/campaigns">Campañas</BackLink>;

  if (!data) {
    return (
      <div className="space-y-5 font-sans">
        {backLink}
        {error ? <ErrorAlert message={error} /> : <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={16} className="animate-spin" /> Cargando campaña...</p>}
      </div>
    );
  }

  const r = data.results;
  const all = people ?? [];
  const term = search.trim().toLowerCase();
  const shown = all.filter(FILTERS.find((f) => f.id === filter)!.match).filter((p) => !term || p.customer.name.toLowerCase().includes(term));
  const ab = data.ab;
  const tested = ab !== null && ab.variants.some((v) => v.sent > 0);
  const waiting = data.status === 'sending' && (ab?.waiting ?? 0) > 0;
  const simulated = (r?.simulated ?? 0) > 0;
  const withEmail = (data.channel ?? 'email') !== 'whatsapp';
  const withWhatsApp = (data.channel ?? 'email') !== 'email';
  const byChannel = withEmail && withWhatsApp ? r?.by_channel : undefined;

  const notYet = Boolean(data.resumes_at) && !r?.sent;

  const facts: [React.ReactNode, string, React.ReactNode][] = [
    [<Users key="a" size={15} />, 'A quiénes', data.audience],
    [<Send key="ch" size={15} />, 'Por dónde sale', data.channel_label ?? 'Correo'],
    [<Clock key="w" size={15} />, data.status === 'scheduled' || notYet ? 'Sale' : data.sent_at ? 'Salió' : 'Creada', momentOf((notYet ? data.resumes_at : data.sent_at) ?? data.scheduled_at ?? data.created_at)],
    [<Ticket key="c" size={15} />, 'Cupón', data.coupon ? `${data.coupon.code}${data.coupon.description ? ` · ${data.coupon.description}` : ''}` : 'Sin cupón'],
    [<User key="b" size={15} />, 'La creó', data.by ?? '—'],
  ];

  const cost = r?.cost;
  const costNote = [cost?.whatsapp ? `${unitMoney(cost.whatsapp, cost.currency)} lo cobra Meta` : '', cost?.email ? `${unitMoney(cost.email, cost.currency)} de tu saldo` : ''].filter(Boolean).join(' · ');
  const days = `${data.booked_days} ${data.booked_days === 1 ? 'día' : 'días'}`;
  const stats = [
    { id: 'sent', title: simulated ? 'Simulados' : 'Enviados', value: r?.sent ?? 0, note: simulated ? 'no salen: Probar sin enviar' : r?.pending ? `${r.pending} por salir` : r?.failed ? `${r.failed} con error` : byChannel ? `${byChannel.whatsapp?.sent ?? 0} WhatsApp y ${byChannel.email?.sent ?? 0} correos` : 'mensajes que salieron', icon: <MailCheck size={18} />, color: 'text-emerald-600' },
    { id: 'revenue', title: 'Ventas', value: money(r?.revenue ?? 0), note: `ventas de quienes recibieron el mensaje, en ${days}`, icon: <Ticket size={18} />, color: 'text-brand-accent' },
    { id: 'cost', title: 'Costó', value: costNote ? unitMoney(Number(cost?.whatsapp ?? 0) + Number(cost?.email ?? 0), cost?.currency) : '—', note: costNote || (cost?.email_included ? 'correos incluidos en tu plan' : 'sin costo registrado'), icon: <Wallet size={18} />, color: 'text-amber-600' },
    { id: 'booked', title: 'Reservaron', value: r?.booked.customers ?? 0, note: r?.breakeven_appointments ? `se pagaba con ${r.breakeven_appointments} ${r.breakeven_appointments === 1 ? 'cita' : 'citas'}` : `${r?.booked.appointments ?? 0} citas en ${days}`, icon: <CalendarCheck size={18} />, color: 'text-brand-accent' },
    { id: 'unsubscribed', title: 'Bajas', value: r?.unsubscribed ?? 0, note: 'pidieron no recibir más promociones', icon: <Ban size={18} />, color: 'text-slate-500' },
  ];

  const funnel = r ? [
    { label: 'Le llegaría', value: (data.stats.eligible ?? r.sent + r.pending + r.failed) },
    { label: simulated ? 'Simulados' : 'Enviados', value: r.sent },
    { label: 'Entregados', value: r.reached ?? r.delivered ?? 0 },
    { label: withEmail ? 'Abrieron' : 'Leyeron', value: r.opened ?? r.read ?? 0 },
    ...(withEmail ? [{ label: 'Tocaron el botón', value: r.clicked ?? 0 }] : []),
    { label: 'Agendaron', value: r.booked.customers },
    { label: 'Compraron', value: r.buyers ?? 0 },
  ] : [];
  const funnelTop = Math.max(1, ...funnel.map((f) => f.value));

  const columns: Column<PersonResult>[] = [
    { header: 'Nombre', cell: (p) => <span key={`n-${p.id}`} className="text-sm font-semibold"><CustomerLink id={p.customer.id}>{p.customer.name}</CustomerLink></span> },
    ...(tested ? [{ header: 'Versión', cell: (p: PersonResult) => <span key={`v-${p.id}`} className="text-sm text-slate-700">{p.variant?.toUpperCase() ?? '—'}</span> }] : []),
    { header: 'Canal', cell: (p) => <span key={`c-${p.id}`} className="text-sm text-slate-700">{p.channel === 'whatsapp' ? 'WhatsApp' : 'Correo'}</span> },
    { header: 'Resultado', cell: (p) => <div key={`s-${p.id}`}><Badge tone={RECIPIENT_BADGES[p.status]} nowrap data-recipient={p.status}>{p.status_label}</Badge>{p.reason && <span className="mt-0.5 block text-xs text-slate-500">{p.reason}</span>}</div> },
    { header: 'Tocó el botón', cell: (p) => <span key={`b-${p.id}`} className="text-xs text-slate-600">{p.clicked_at ? momentOf(p.clicked_at) : '—'}</span> },
    { header: 'Reservó', cell: (p) => <span key={`r-${p.id}`} className="text-sm font-semibold text-slate-700">{p.booked ? 'Sí' : '—'}</span> },
  ];

  return (
    <div className="space-y-5 pb-8 font-sans" data-campaign-detail={data.id}>
      {backLink}

      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      <div className="grid grid-cols-1 xl:grid-cols-3 gap-5 items-start">
        <section className={`${card} p-6 space-y-5`} data-card="campaign">
          <div className="flex items-start gap-3">
            <span className="w-12 h-12 rounded-2xl bg-brand-soft/20 text-brand-ink flex items-center justify-center shrink-0"><Megaphone size={22} /></span>
            <div className="min-w-0">
              <h1 className="text-xl font-black text-brand-ink tracking-tight break-words">{data.name}</h1>
              <Badge data-status={data.status} tone={campaignTone(data)} bold className="inline-block mt-2">{data.status_label}</Badge>
            </div>
          </div>

          <dl className="space-y-3">
            {facts.map(([icon, label, value]) => (
              <div key={label} className="flex items-start gap-3">
                <span className="mt-0.5 text-slate-500 shrink-0">{icon}</span>
                <div className="min-w-0">
                  <dt className={smallLabel}>{label}</dt>
                  <dd className="text-sm font-semibold text-slate-800 break-words">{value}</dd>
                </div>
              </div>
            ))}
          </dl>

          {data.status === 'scheduled' && (
            <p className="text-xs text-slate-500">El grupo se calcula al salir: los números aparecen cuando se envíe.</p>
          )}

          {data.resent_from && <p className="text-xs text-slate-600">Es el reenvío de <Link href={`/campaigns/${data.resent_from}`} className="font-bold text-brand-accent hover:text-brand-ink">otra campaña</Link> a quienes no la leyeron.</p>}

          {data.status === 'sent' && !data.resent_from && (
            <div className="space-y-2 border-t border-slate-100 pt-4" data-resend>
              {data.resent_as ? <Link href={`/campaigns/${data.resent_as}`} className="text-sm font-bold text-brand-accent hover:text-brand-ink">Ver el reenvío</Link> : (
                <Can permission="campaigns.create" what="reenviar campañas">
                  <button type="button" data-action="resend" disabled={busy || !data.resend.can} onClick={() => setResending(true)} className={`${actionButton} w-full border border-slate-200 text-brand-ink hover:bg-slate-50`}>
                    <Send size={16} /> Reenviar a {data.resend.unread === 1 ? 'quien no leyó' : `los ${data.resend.unread} que no leyeron`}
                  </button>
                </Can>
              )}
              {data.resend.reason && <p className="text-xs text-slate-500">{data.resend.reason}</p>}
            </div>
          )}

          {((data.editable && can('campaigns.edit')) || can('campaigns.create')) && (
            <div className="flex flex-col gap-2 pt-4 border-t border-slate-100" data-actions>
              {data.editable && can('campaigns.edit') && (
                <Link data-action="edit" href={`/campaigns/${data.id}/edit`} className={`${actionButton} bg-brand text-white hover:bg-brand-hover`}>
                  <Pencil size={16} /> {data.status === 'draft' ? 'Seguir con el borrador' : 'Cambiar campaña'}
                </Link>
              )}
              <Can permission="campaigns.create" what="crear campañas">
                <button type="button" data-action="duplicate" disabled={busy} onClick={duplicate} className={`${actionButton} ${data.editable && can('campaigns.edit') ? 'text-brand-ink border border-slate-200 hover:bg-slate-50' : 'bg-brand text-white hover:bg-brand-hover'}`}>
                  <Copy size={16} /> Duplicar
                </button>
              </Can>
              {((data.editable && data.status === 'scheduled') || waiting) && can('campaigns.edit') && (
                <button type="button" data-action="cancel" disabled={busy} onClick={() => setConfirmCancel(true)} className={`${actionButton} text-rose-700 hover:bg-rose-50`}>
                  <Ban size={16} /> {waiting ? 'No enviar lo que falta' : 'Cancelar envío'}
                </button>
              )}
              {can('campaigns.create') && <p className="text-xs text-slate-500">Duplicar crea una campaña nueva con el mismo grupo, mensaje y cupón, para enviarla otra vez.</p>}
            </div>
          )}
        </section>

        <div className="xl:col-span-2 space-y-5">
          {data.resumes_at && r && (
            <p className="text-sm border rounded-xl px-4 py-2.5 bg-sky-50 text-sky-800 border-sky-200" data-resumes>
              {r.pending === 1 ? 'Falta 1 mensaje por salir. Saldrá' : `Faltan ${r.pending} mensajes por salir. Empezarán a salir`} el {momentOf(data.resumes_at)}, sin que hagas nada.
            </p>
          )}
          {data.blocked && (
            <p className="text-sm border rounded-xl px-4 py-2.5 bg-rose-50 text-rose-800 border-rose-200" data-blocked>No salió: {data.blocked}</p>
          )}
          {withEmail && data.email.state !== 'ok' && (
            <p className={`text-sm border rounded-xl px-4 py-2.5 ${EMAIL_NOTICE[data.email.state]}`}>{data.email.label}</p>
          )}
          {withWhatsApp && data.whatsapp_state && data.whatsapp_state.state !== 'ok' && (
            <p className={`text-sm border rounded-xl px-4 py-2.5 ${EMAIL_NOTICE[data.whatsapp_state.state === 'simulated' ? 'simulated' : 'none']}`}>{data.whatsapp_state.label}</p>
          )}

          {r && (
            <div className="grid grid-cols-2 md:grid-cols-3 2xl:grid-cols-5 gap-4">
              {stats.map((stat) => (
                <div key={stat.id} data-stat={stat.id} className={`${stat.id === 'booked' ? 'col-span-2 2xl:col-span-1 ' : ''}bg-white px-4 py-3 rounded-2xl border border-slate-100 shadow-[0_4px_20px_-4px_rgba(0,0,0,0.05)]`}>
                  <span className="flex items-start justify-between gap-2">
                    <span className="block min-w-0">
                      <span className="block text-[10px] font-semibold tracking-wider text-slate-500 uppercase">{stat.title}</span>
                      <span className="block mt-0.5 text-2xl font-extrabold tracking-tight text-slate-900">{stat.value}</span>
                      <span className="block text-xs text-slate-500 mt-0.5 leading-snug">{stat.note}</span>
                    </span>
                    <span className={`p-2 rounded-xl bg-slate-50 border border-slate-100 shrink-0 ${stat.color}`}>{stat.icon}</span>
                  </span>
                </div>
              ))}
            </div>
          )}

          {ab && tested && (
            <section className={`${card} p-6 space-y-3`} data-card="ab">
              <SectionTitle><FlaskConical className="w-4 h-4 text-brand-accent" /> Dos versiones</SectionTitle>
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                {ab.variants.map((v) => {
                  const text = v.key === 'b' ? data.variant_b?.subject || data.variant_b?.whatsapp?.template || data.subject || data.whatsapp?.template : data.subject || data.whatsapp?.template;
                  return (
                    <div key={v.key} data-variant={v.key} className={`rounded-2xl border p-4 ${ab.winner === v.key ? 'border-brand bg-brand-soft/15' : 'border-slate-200'}`}>
                      <span className="flex flex-wrap items-center gap-2 text-sm font-bold text-slate-800">Versión {v.key.toUpperCase()} {ab.winner === v.key && <Badge tone="bg-emerald-50 text-emerald-700" bold>Funcionó mejor</Badge>}</span>
                      {text && <span className="mt-1 block text-xs text-slate-600">{text}</span>}
                      <span className="mt-2 block text-2xl font-extrabold text-brand-ink">{v.sent > 0 ? Math.round((v.hits / v.sent) * 100) : 0} %</span>
                      <span className="block text-xs text-slate-600">{v.hits} de {v.sent} {ab.metric === 'clicks' ? 'tocaron el botón' : 'la leyeron'}</span>
                    </div>
                  );
                })}
              </div>
              {ab.waiting > 0 && ab.decide_at && <p className="text-sm text-slate-600">El {momentOf(ab.decide_at)} vemos cuál funcionó mejor y {ab.waiting === 1 ? 'la persona que falta la recibe' : `las otras ${ab.waiting} personas la reciben`}.</p>}
              {ab.waiting === 0 && !ab.winner && ab.decide_at && <p className="text-sm text-slate-600">El {momentOf(ab.decide_at)} vemos cuál funcionó mejor.</p>}
            </section>
          )}

          {r && funnel.length > 0 && (
            <section className={`${card} p-6 space-y-3`} data-card="funnel">
              <SectionTitle><Users className="w-4 h-4 text-brand-accent" /> Recorrido</SectionTitle>
              <ul className="space-y-2">
                {funnel.map((step) => (
                  <li key={step.label} className="grid grid-cols-[6.5rem_minmax(0,1fr)_3rem] sm:grid-cols-[8rem_minmax(0,1fr)_4rem] items-center gap-3 text-sm" data-funnel-step={step.label}>
                    <span className="text-slate-600">{step.label}</span>
                    <span className="h-3 rounded-full bg-slate-100 overflow-hidden" aria-hidden>
                      <span className="block h-full rounded-full bg-[var(--brand-link)]" style={{ width: `${Math.max(2, (step.value / funnelTop) * 100)}%` }} />
                    </span>
                    <span className="font-bold tabular-nums text-slate-800 text-right">{step.value}</span>
                  </li>
                ))}
              </ul>
              <p className="flex items-center justify-between gap-3 pt-3 border-t border-slate-100 text-sm" data-funnel-step="Ingresos">
                <span className="text-slate-600">Ingresos de quienes compraron</span>
                <span className="font-extrabold tabular-nums text-brand-ink">{money(r.revenue ?? 0)}</span>
              </p>
              <p className="text-xs text-slate-500">
                «Entregados» son los que llegaron: en WhatsApp lo confirma WhatsApp; en correo, los que salieron y no rebotaron.
                {withEmail && ' «Abrieron» cuenta los correos abiertos con las imágenes activadas y a quienes tocaron un enlace; algunos programas de correo no avisan, así que puede ser algo más.'}
                {withWhatsApp && ' En WhatsApp, «Leyeron» son los que marcaron como leídos.'}
                {` Agendaron, compraron e ingresos cuentan a quienes recibieron la campaña y reservaron o pagaron en los ${data.booked_days} ${data.booked_days === 1 ? 'día' : 'días'} siguientes.`}
              </p>
            </section>
          )}

          {withWhatsApp && data.whatsapp && (
            <section className={`${card} p-5 space-y-2`} data-card="whatsapp-template">
              <SectionTitle><MessageCircle className="w-4 h-4 text-brand-accent" /> La plantilla de WhatsApp</SectionTitle>
              <p className="text-sm text-slate-700"><span className="font-mono font-bold text-brand-ink">{data.whatsapp.template}</span> · idioma {data.whatsapp.language}</p>
              {data.whatsapp.params.length > 0 ? (
                <ul className="text-xs text-slate-600 space-y-0.5">
                  {data.whatsapp.params.map((param, index) => <li key={index}><span className="font-mono font-bold">{`{{${index + 1}}}`}</span> {param}</li>)}
                </ul>
              ) : <p className="text-xs text-slate-500">Sin datos.</p>}
            </section>
          )}

          {withEmail && (
            <section className={`${card} overflow-hidden`} data-card="message">
              <div className="px-5 pt-5 pb-3"><SectionTitle><Mail className="w-4 h-4 text-brand-accent" /> El correo</SectionTitle></div>
              <div className="mx-5 mb-5 rounded-2xl border border-slate-200 overflow-hidden">
                <div className="px-5 py-3 bg-slate-50/80 border-b border-slate-100 text-sm font-bold text-brand-ink">{data.subject}</div>
                <RichTextView body={data.body} className="px-5 py-4 text-sm text-slate-700" />
              </div>
            </section>
          )}

          {data.sent_at && (
            <DataTable<PersonResult>
              title="Quiénes"
              tabs={FILTERS.map((f) => ({ id: f.id, label: f.label, count: all.filter(f.match).length })).filter((t) => t.id === 'all' || t.count > 0)}
              activeTab={filter}
              onTabChange={setFilter}
              searchTerm={search}
              onSearchChange={setSearch}
              columns={columns}
              data={shown}
              getItemKey={(p) => p.id}
              entityLabel={shown.length === 1 ? 'persona' : 'personas'}
              exportTitle={`Resultados_${data.name}`}
              exportScreen="campaign_recipients"
              exportColumns={[
                { header: 'Nombre', value: (p) => p.customer.name },
                ...(tested ? [{ header: 'Versión', value: (p: PersonResult) => p.variant?.toUpperCase() ?? '' }] : []),
                { header: 'Canal', value: (p) => (p.channel === 'whatsapp' ? 'WhatsApp' : 'Correo') },
                { header: 'Resultado', value: (p) => p.status_label },
                { header: 'Motivo', value: (p) => p.reason ?? '' },
                { header: 'Enviado', type: 'datetime', value: (p) => p.sent_at },
                { header: 'Leído', type: 'datetime', value: (p) => p.opened_at },
                { header: 'Tocó el botón', type: 'datetime', value: (p) => p.clicked_at },
                { header: 'Reservó', value: (p) => (p.booked ? 'Sí' : 'No') },
              ]}
            />
          )}

          <div>
            <section className={`${card} overflow-hidden flex flex-col`} data-card="booked">
              <div className="px-5 pt-5 pb-3">
                <SectionTitle><CalendarCheck className="w-4 h-4 text-brand-accent" /> Agendaron después</SectionTitle>
                <p className="text-xs text-slate-500 mt-1">Citas que agendaron quienes recibieron el correo, en los {data.booked_days} {data.booked_days === 1 ? 'día' : 'días'} siguientes. Puede que algunas las hubieran agendado igual.</p>
              </div>
              <PagedList
                items={data.booked_list}
                empty={data.sent_at ? 'Aún nadie agendó después de esta campaña.' : 'Aparecen cuando la campaña salga.'}
                renderRow={(a) => (
                  <li key={a.id} className="px-5 py-2.5" data-booked={a.code}>
                    <span className="block text-sm font-semibold text-slate-800"><CustomerLink id={a.customer.id}>{a.customer.name}</CustomerLink></span>
                    <span className="block text-xs text-slate-500 truncate">{a.service ?? 'Cita'} · {momentOf(a.starts_at)} · agendada {momentOf(a.created_at)}</span>
                  </li>
                )}
              />
            </section>

          </div>

          {data.status === 'scheduled' && (
            <p className="flex items-center gap-2 text-xs text-slate-500"><CalendarClock size={14} /> Mientras el sistema esté en tu computadora, sale cuando alguien usa el panel después de la hora o con &quot;Revisar ahora&quot; en Mensajes. En el servidor sale a su hora.</p>
          )}
        </div>
      </div>

      <FormDrawer isOpen={resending} onClose={() => setResending(false)} title="Reenviar a quienes no leyeron" subtitle="Se puede hacer una sola vez" icon={<Send size={20} />}>
        <form className="space-y-4" onSubmit={resend}>
          <p className="text-sm text-slate-600">{ab?.winner ? `Sale la versión ${ab.winner.toUpperCase()}, que funcionó mejor. ` : 'Sale el mismo mensaje. '}No les llega a quienes ya tienen una cita, si dejaste activada esa opción, ni a quienes retiraron su permiso.</p>
          <CostSummary quotes={data.quotes} />
          <DrawerFooter look="modern" onCancel={() => setResending(false)} saving={busy} savingLabel="Enviando..." disabled={Boolean(data.quotes?.email && !data.quotes.email.enough)} submitLabel="Reenviar" submitData={{ 'data-confirm-resend': true }} />
        </form>
      </FormDrawer>

      <AppModal
        isOpen={confirmCancel}
        variant="danger"
        title={waiting ? '¿No enviar lo que falta?' : '¿Cancelar el envío?'}
        message={waiting ? 'Quienes todavía no la recibieron ya no la recibirán, y se devuelve el saldo apartado para ellos.' : 'La campaña no saldrá. Si después quieres enviarla, usa Duplicar para crearla de nuevo con lo mismo.'}
        confirmText="Sí, cancelar"
        cancelText="No"
        onConfirm={cancel}
        onClose={() => setConfirmCancel(false)}
      />
    </div>
  );
}
