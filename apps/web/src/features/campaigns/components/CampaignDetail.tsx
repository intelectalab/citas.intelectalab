'use client';

import RichTextView from '@/app/components/common/RichTextView';
import Badge from '@/app/components/common/Badge';
import BackLink from '@/app/components/common/BackLink';
import SectionTitle from '@/app/components/common/SectionTitle';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { CustomerLink } from '@/app/components/common/PersonLink';
import { PagedList } from '@/app/components/common/Pager';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { useCallback, useEffect, useState } from 'react';
import { useParams, useRouter } from 'next/navigation';
import { AlertTriangle, Ban, CalendarCheck, CalendarClock, Clock, Copy, Loader2, Mail, MailCheck, Megaphone, MessageCircle, Pencil, Send, Ticket, User, Users } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { apiError } from '@/features/appointments/appointments';
import { money, momentOf } from '@/features/sales/sales';
import CampaignForm from './CampaignForm';
import { CAMPAIGN_BADGES, EMAIL_NOTICE, RECIPIENT_BADGES, type Campaign, type CampaignDetail as Detail, type CampaignOptions, type Recipient } from '../campaigns';
import Can from '@/app/components/common/Can';

const card = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs';
const smallLabel = 'text-[11px] font-bold text-slate-500 uppercase tracking-wider';
const actionButton = 'flex items-center gap-1.5 px-4 py-2.5 text-sm font-bold rounded-xl transition-colors disabled:opacity-50';

type Filter = 'all' | 'sent' | 'pending' | 'failed' | 'skipped';

const FILTERS: { id: Filter; label: string; match: (r: Recipient) => boolean }[] = [
  { id: 'all', label: 'Todos', match: () => true },
  { id: 'sent', label: 'Enviados', match: (r) => ['sent', 'simulated', 'delivered', 'read'].includes(r.state) },
  { id: 'pending', label: 'Por enviar', match: (r) => r.state === 'pending' },
  { id: 'failed', label: 'Con error', match: (r) => r.state === 'failed' },
  { id: 'skipped', label: 'No se enviaron', match: (r) => r.state === 'skipped' },
];

export default function CampaignDetail() {
  const { id } = useParams<{ id: string }>();
  const { can } = useAuth();
  const [data, setData] = useState<Detail | null>(null);
  const [options, setOptions] = useState<CampaignOptions | null>(null);
  const [filter, setFilter] = useState<Filter>('all');
  const router = useRouter();
  const [form, setForm] = useState<'edit' | 'duplicate' | null>(null);
  const [confirmCancel, setConfirmCancel] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(() => {
    api.get<Detail>(`/campaigns/${id}`)
      .then((res) => { setData(res.data); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudo cargar la campaña.')));
  }, [id]);

  useEffect(() => { load(); }, [load]);

  const cancel = async () => {
    setConfirmCancel(false);
    try {
      setBusy(true);
      await api.post<Campaign>(`/campaigns/${id}/cancel`);
      setNotice('Campaña cancelada: ya no saldrá.');
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo cancelar la campaña.'));
    } finally {
      setBusy(false);
    }
  };

  const openForm = (mode: 'edit' | 'duplicate') => {
    setNotice('');
    setOptions(null);
    api.get<CampaignOptions>('/campaigns/options').then((res) => setOptions(res.data)).catch(() => setOptions(null));
    setForm(mode);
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
  const shown = data.recipients.filter(FILTERS.find((f) => f.id === filter)!.match);
  const simulated = (r?.simulated ?? 0) > 0;
  const withEmail = (data.channel ?? 'email') !== 'whatsapp';
  const withWhatsApp = (data.channel ?? 'email') !== 'email';
  const byChannel = withEmail && withWhatsApp ? r?.by_channel : undefined;

  const facts: [React.ReactNode, string, React.ReactNode][] = [
    [<Users key="a" size={15} />, 'A quiénes', data.audience],
    [<Send key="ch" size={15} />, 'Por dónde sale', data.channel_label ?? 'Correo'],
    [<Clock key="w" size={15} />, data.status === 'scheduled' ? 'Sale' : data.sent_at ? 'Salió' : 'Creada', momentOf(data.sent_at ?? data.scheduled_at ?? data.created_at)],
    [<Ticket key="c" size={15} />, 'Cupón', data.coupon ? `${data.coupon.code}${data.coupon.description ? ` · ${data.coupon.description}` : ''}` : 'Sin cupón'],
    [<User key="b" size={15} />, 'La creó', data.by ?? '—'],
  ];

  const stats = [
    { id: 'sent', title: simulated ? 'Simulados' : 'Enviados', value: r?.sent ?? 0, note: simulated ? 'no salen: Probar sin enviar' : byChannel ? `${byChannel.email?.sent ?? 0} correos y ${byChannel.whatsapp?.sent ?? 0} WhatsApp` : withWhatsApp ? `WhatsApp que salieron${r?.by_channel?.whatsapp?.read ? ` · ${r.by_channel.whatsapp.read} leídos` : ''}` : 'correos que salieron', icon: <MailCheck size={18} />, color: 'text-emerald-600' },
    { id: 'pending', title: 'Por enviar', value: r?.pending ?? 0, note: 'saliendo ahora', icon: <Send size={18} />, color: 'text-sky-600' },
    { id: 'failed', title: 'Con error', value: r?.failed ?? 0, note: 'reintentar en Mensajes', icon: <AlertTriangle size={18} />, color: 'text-rose-600' },
    { id: 'skipped', title: 'No se enviaron', value: r?.skipped ?? 0, note: 'sin permiso o sin correo', icon: <Ban size={18} />, color: 'text-slate-500' },
    { id: 'booked', title: 'Agendaron después', value: r?.booked.customers ?? 0, note: `${r?.booked.appointments ?? 0} citas en ${data.booked_days} ${data.booked_days === 1 ? 'día' : 'días'}`, icon: <CalendarCheck size={18} />, color: 'text-brand-accent' },
    { id: 'revenue', title: 'Ingresos', value: money(r?.revenue ?? 0), note: `lo que pagaron en ${data.booked_days} ${data.booked_days === 1 ? 'día' : 'días'}`, icon: <Ticket size={18} />, color: 'text-brand-accent' },
  ];

  const funnel = r ? [
    { label: 'Le llegaría', value: (data.stats.eligible ?? r.sent + r.pending + r.failed) },
    { label: simulated ? 'Simulados' : 'Enviados', value: r.sent },
    { label: 'Entregados', value: r.reached ?? r.delivered ?? 0 },
    { label: withEmail ? 'Abrieron' : 'Leyeron', value: r.opened ?? r.read ?? 0 },
    ...(withEmail ? [{ label: 'Tocaron un enlace', value: r.clicked ?? 0 }] : []),
    { label: 'Agendaron', value: r.booked.customers },
    { label: 'Compraron', value: r.buyers ?? 0 },
  ] : [];
  const funnelTop = Math.max(1, ...funnel.map((f) => f.value));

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
              <Badge data-status={data.status} tone={CAMPAIGN_BADGES[data.status]} bold className="inline-block mt-2">{data.status_label}</Badge>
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

          {((data.editable && can('campaigns.edit')) || can('campaigns.create')) && (
            <div className="flex flex-col gap-2 pt-4 border-t border-slate-100" data-actions>
              {data.editable && can('campaigns.edit') && (
                <button type="button" data-action="edit" onClick={() => openForm('edit')} className={`${actionButton} bg-brand text-white hover:bg-brand-hover`}>
                  <Pencil size={16} /> Cambiar campaña
                </button>
              )}
              <Can permission="campaigns.create" what="crear campañas">
                <button type="button" data-action="duplicate" onClick={() => openForm('duplicate')} className={`${actionButton} ${data.editable && can('campaigns.edit') ? 'text-brand-ink border border-slate-200 hover:bg-slate-50' : 'bg-brand text-white hover:bg-brand-hover'}`}>
                  <Copy size={16} /> Duplicar
                </button>
              </Can>
              {data.editable && can('campaigns.edit') && (
                <button type="button" data-action="cancel" disabled={busy} onClick={() => setConfirmCancel(true)} className={`${actionButton} text-rose-700 hover:bg-rose-50`}>
                  <Ban size={16} /> Cancelar envío
                </button>
              )}
              {can('campaigns.create') && <p className="text-xs text-slate-500">Duplicar crea una campaña nueva con el mismo grupo, mensaje y cupón, para enviarla otra vez.</p>}
            </div>
          )}
        </section>

        <div className="xl:col-span-2 space-y-5">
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

          {r && funnel.length > 0 && (
            <section className={`${card} p-6 space-y-3`} data-card="funnel">
              <SectionTitle><Users className="w-4 h-4 text-brand-accent" /> Embudo de resultados</SectionTitle>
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

          <div className="grid grid-cols-1 lg:grid-cols-2 gap-5 items-stretch">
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

            <section className={`${card} overflow-hidden flex flex-col`} data-card="recipients">
              <div className="px-5 pt-5 pb-3 space-y-2">
                <SectionTitle><Users className="w-4 h-4 text-brand-accent" /> Destinatarios</SectionTitle>
                <div className="flex flex-wrap gap-1.5" role="radiogroup" aria-label="Filtrar destinatarios">
                  {FILTERS.map((f) => {
                    const count = data.recipients.filter(f.match).length;
                    return (
                      <button key={f.id} type="button" role="radio" aria-checked={filter === f.id} data-filter={f.id} onClick={() => setFilter(f.id)}
                        className={`px-2.5 py-1 text-xs font-semibold rounded-lg border transition-colors ${filter === f.id ? 'bg-brand text-white border-brand' : 'border-slate-200 text-slate-600 hover:bg-slate-50'}`}>
                        {f.label} {count}
                      </button>
                    );
                  })}
                </div>
              </div>
              <PagedList
                items={shown}
                empty={data.sent_at ? 'Nadie en este grupo.' : 'Aparecen cuando la campaña salga.'}
                renderRow={(rec) => (
                  <li key={rec.id} className="flex items-center gap-3 px-5 py-2.5" data-recipient={rec.state}>
                    <div className="flex-1 min-w-0">
                      <span className="block text-sm font-semibold text-slate-800 truncate"><CustomerLink id={rec.customer.id}>{rec.customer.name}</CustomerLink></span>
                      <span className="block text-xs text-slate-500 truncate">
                        {withEmail && withWhatsApp && <span className="font-semibold">{rec.channel === 'whatsapp' ? 'WhatsApp' : 'Correo'} · </span>}
                        {rec.reason ?? rec.to ?? rec.email ?? (rec.channel === 'whatsapp' ? 'Sin celular' : 'Sin correo')}
                      </span>
                    </div>
                    <Badge tone={RECIPIENT_BADGES[rec.state]} nowrap>{rec.label}</Badge>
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

      <CampaignForm
        isOpen={form !== null}
        onClose={() => setForm(null)}
        options={options}
        editing={form === 'edit' ? data : null}
        duplicateFrom={form === 'duplicate' ? data : null}
        onSaved={(campaign, text) => {
          if (form === 'duplicate') {
            router.push(`/campaigns/${campaign.id}`);
            return;
          }
          setNotice(text);
          load();
        }}
      />

      <AppModal
        isOpen={confirmCancel}
        variant="danger"
        title="¿Cancelar el envío?"
        message="La campaña no saldrá. Si después quieres enviarla, usa Duplicar para crearla de nuevo con lo mismo."
        confirmText="Sí, cancelar"
        cancelText="No"
        onConfirm={cancel}
        onClose={() => setConfirmCancel(false)}
      />
    </div>
  );
}
