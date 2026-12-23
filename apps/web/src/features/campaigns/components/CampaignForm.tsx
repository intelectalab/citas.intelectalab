'use client';

import Button from '@/app/components/common/Button';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { useVocabulary } from '@/hooks/useVocabulary';
import DateField from '@/app/components/common/DateField';
import TimeField from '@/app/components/common/TimeField';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { useEffect, useState } from 'react';
import { CalendarClock, Loader2, Mail, Megaphone, MessageCircle, Plus, Send, Users, X } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError, todayISO } from '@/features/appointments/appointments';
import MessageFields from '@/features/messages/components/MessageFields';
import EmailPreview from '@/features/messages/components/EmailPreview';
import { CHANNEL_LABELS, COUPON_TOKEN, EMAIL_NOTICE, EMAIL_REASON_LABELS, WA_REASON_LABELS, channelsOf, copyName, type Audience, type Campaign, type CampaignChannel, type CampaignOptions, type QuotaState } from '../campaigns';

interface CampaignFormProps {
  isOpen: boolean;
  onClose: () => void;
  options: CampaignOptions | null;
  editing?: Campaign | null;
  duplicateFrom?: Campaign | null;
  onSaved: (campaign: Campaign, notice: string) => void;
}

const pad = (n: number) => String(n).padStart(2, '0');

const localParts = (iso: string) => {
  const date = new Date(iso);
  return { date: `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`, time: `${pad(date.getHours())}:${pad(date.getMinutes())}` };
};

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

const reasonsText = (counts: Record<string, number> | undefined, labels: Record<string, string>) =>
  Object.entries(labels).filter(([key]) => (counts?.[key] ?? 0) > 0).map(([key, label]) => `${counts![key]} ${label}`).join(', ');

const quotaText = (quota: QuotaState | undefined) => {
  if (!quota) return '';
  if (quota.limit === null) return `Tu plan no tiene tope de ${quota.label}.`;
  const used = quota.used + quota.pending;
  return quota.enough
    ? `Usas ${used} de ${quota.limit} ${quota.label} este mes; con esta campaña quedarían ${Math.max(0, (quota.remaining ?? 0) - quota.needed)}.`
    : `No alcanza: necesita ${quota.needed} ${quota.label} y a tu plan le quedan ${quota.remaining} este mes (usas ${used} de ${quota.limit}).`;
};

export default function CampaignForm({ isOpen, onClose, options, editing = null, duplicateFrom = null, onSaved }: CampaignFormProps) {
  const vocab = useVocabulary();
  const client = vocab.client.toLowerCase();
  const clients = vocab.clients.toLowerCase();
  const [name, setName] = useState('');
  const [group, setGroup] = useState('all');
  const [serviceId, setServiceId] = useState('');
  const [branchId, setBranchId] = useState('');
  const [tagId, setTagId] = useState('');
  const [onlyBranch, setOnlyBranch] = useState(true);
  const [couponNotice, setCouponNotice] = useState('');
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const [couponId, setCouponId] = useState('');
  const [when, setWhen] = useState<'now' | 'later'>('now');
  const [date, setDate] = useState('');
  const [time, setTime] = useState('09:00');
  const [audience, setAudience] = useState<Audience | null>(null);
  const [counting, setCounting] = useState(false);
  const [confirmBig, setConfirmBig] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [channel, setChannel] = useState<CampaignChannel>('email');
  const [waTemplate, setWaTemplate] = useState('');
  const [waLanguage, setWaLanguage] = useState('es');
  const [waParams, setWaParams] = useState<string[]>([]);

  useEffect(() => {
    if (!isOpen) return;
    setError('');
    setCouponNotice('');
    const from = duplicateFrom ?? editing;
    setChannel(from?.channel ?? 'email');
    setWaTemplate(from?.whatsapp?.template ?? '');
    setWaLanguage(from?.whatsapp?.language ?? 'es');
    setWaParams(from?.whatsapp?.params ?? ['Nombre']);
    if (duplicateFrom) {
      setName(copyName(duplicateFrom.name));
      setGroup(duplicateFrom.segment.group);
      setServiceId(duplicateFrom.segment.service_id ?? '');
      setBranchId(duplicateFrom.segment.branch_id ?? '');
      setTagId(duplicateFrom.segment.tag_id ?? '');
      setOnlyBranch(Boolean(duplicateFrom.segment.only_branch));
      setSubject(duplicateFrom.subject);
      setBody(duplicateFrom.body);
      setCouponId(duplicateFrom.coupon?.id ?? '');
      setWhen('now');
      setDate(todayISO());
      setTime('09:00');
    } else if (editing) {
      setName(editing.name);
      setGroup(editing.segment.group);
      setServiceId(editing.segment.service_id ?? '');
      setBranchId(editing.segment.branch_id ?? '');
      setTagId(editing.segment.tag_id ?? '');
      setOnlyBranch(Boolean(editing.segment.only_branch));
      setSubject(editing.subject);
      setBody(editing.body);
      setCouponId(editing.coupon?.id ?? '');
      setWhen('later');
      const parts = localParts(editing.scheduled_at ?? new Date().toISOString());
      setDate(parts.date);
      setTime(parts.time);
    } else {
      setName('');
      setGroup('all');
      setServiceId('');
      setBranchId('');
      setTagId('');
      setSubject('');
      setBody('Hola [Nombre]:\n\n\n\n[Empresa]');
      setCouponId('');
      setWhen('now');
      setDate(todayISO());
      setTime('09:00');
    }
  }, [isOpen, editing, duplicateFrom]);

  const source = duplicateFrom ?? editing;

  useEffect(() => {
    if (!isOpen || !options || !source?.coupon) return;
    if (couponId === source.coupon.id && !options.coupons.some((c) => c.id === couponId)) {
      setCouponId('');
      setCouponNotice(`El cupón ${source.coupon.code} ya no está vigente: elige otro o déjalo sin cupón.`);
    }
  }, [isOpen, options, source, couponId]);

  const chosen = options?.groups.find((g) => g.key === group) ?? null;
  const segmentReady = chosen && (chosen.needs !== 'service' || serviceId) && (chosen.needs !== 'branch' || branchId) && (chosen.needs !== 'tag' || tagId);
  const waAvailable = (options?.channels?.length ?? 0) > 1 && options?.whatsapp?.state !== 'not_ready';
  const withEmail = channelsOf(channel).includes('email');
  const withWhatsApp = channelsOf(channel).includes('whatsapp');
  const waTemplateValid = /^[a-z0-9_]+$/.test(waTemplate.trim());
  const shortage = audience?.quota ? Object.values(audience.quota).find((q) => q && !q.enough) : undefined;

  useEffect(() => {
    if (!isOpen || !segmentReady) {
      setAudience(null);
      return;
    }
    setCounting(true);
    const timer = window.setTimeout(() => {
      api.post<Audience>('/campaigns/audience', { group, service_id: serviceId || null, branch_id: branchId || null, tag_id: tagId || null, only_branch: onlyBranch, channel })
        .then((res) => setAudience(res.data))
        .catch(() => setAudience(null))
        .finally(() => setCounting(false));
    }, 250);
    return () => window.clearTimeout(timer);
  }, [isOpen, group, serviceId, branchId, tagId, segmentReady, onlyBranch, channel]);

  const send = async (draft = false) => {
    setConfirmBig(false);
    try {
      setSaving(true);
      setError('');
      const payload = {
        name: name.trim(),
        group,
        service_id: chosen?.needs === 'service' ? serviceId : null,
        branch_id: chosen?.needs === 'branch' ? branchId : null,
        tag_id: chosen?.needs === 'tag' ? tagId : null,
        only_branch: onlyBranch,
        channel,
        subject: withEmail ? subject.trim() : null,
        body: withEmail ? body.trim() : null,
        wa_template: withWhatsApp ? waTemplate.trim() : null,
        wa_language: withWhatsApp ? waLanguage.trim() || 'es' : null,
        wa_params: withWhatsApp ? waParams : null,
        coupon_id: couponId || null,
        send: draft ? 'draft' : when === 'now' ? 'now' : 'scheduled',
        scheduled_at: when === 'later' && date && time ? `${date}T${time}` : null,
      };
      const res = editing ? await api.put<Campaign>(`/campaigns/${editing.id}`, payload) : await api.post<Campaign>('/campaigns', payload);
      const campaign: Campaign = res.data;
      const counts = campaign.stats as { channels?: Record<string, { eligible?: number }> };
      const emails = counts.channels?.email?.eligible ?? (withEmail ? campaign.stats.eligible ?? 0 : 0);
      const whatsapps = counts.channels?.whatsapp?.eligible ?? 0;
      const parts = [withEmail ? plural(emails, 'correo', 'correos') : '', withWhatsApp ? plural(whatsapps, 'WhatsApp', 'WhatsApp') : ''].filter(Boolean).join(' y ');
      const simulated = (withEmail && options?.email.state === 'simulated') || (withWhatsApp && options?.whatsapp?.state === 'simulated');
      const notice = campaign.status === 'draft'
        ? 'Borrador guardado. Está en la lista de campañas para terminarlo y enviarlo cuando quieras.'
        : campaign.status === 'scheduled'
        ? `Campaña programada para el ${new Date(campaign.scheduled_at!).toLocaleString('es-PE', { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit', hour12: false })}. Puedes cambiarla o cancelarla mientras no salga.`
        : campaign.status === 'blocked'
          ? `La campaña no salió: ${campaign.blocked ?? 'se pasa del tope de tu plan.'}`
          : simulated
            ? `Campaña lista: se armaron ${parts}, pero lo que está en "Probar sin enviar" no sale.`
            : `Campaña enviada: ${parts} saliendo. Los resultados se actualizan en su página.`;
      onSaved(campaign, notice);
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar la campaña.'));
    } finally {
      setSaving(false);
    }
  };

  const submit = (e: React.FormEvent) => {
    e.preventDefault();
    if (withEmail && audience && options && (audience.channels?.email?.eligible ?? audience.eligible) > options.volume_warning) {
      setConfirmBig(true);
      return;
    }
    send();
  };

  const fillSample = (text: string) => text
    .split('[Nombre]').join(audience?.sample?.first_name ?? '[Nombre]')
    .split(COUPON_TOKEN).join(options?.coupons.find((c) => c.id === couponId)?.code ?? COUPON_TOKEN);

  const formId = 'campaign-form';
  const coupon = options?.coupons.find((c) => c.id === couponId) ?? null;
  const orphanCoupon = !couponId && ((withEmail && (body.includes(COUPON_TOKEN) || subject.includes(COUPON_TOKEN))) || (withWhatsApp && waParams.includes('Cupón')));
  const variables = (options?.variables ?? []).filter((v) => v.token !== COUPON_TOKEN || couponId);
  const emailOk = !withEmail || (subject.trim() && body.trim() && options?.email.state !== 'none');
  const waOk = !withWhatsApp || (waTemplateValid && options?.whatsapp?.state !== 'none' && options?.whatsapp?.state !== 'not_ready');
  const laterMonth = when === 'later' && date.slice(0, 7) !== todayISO().slice(0, 7);
  const ready = name.trim() && segmentReady && emailOk && waOk && !orphanCoupon && (!shortage || laterMonth) && (when === 'now' || (date && time));
  const waVariables = (options?.wa_variables ?? []).filter((v) => v.key !== 'Cupón' || couponId || waParams.includes('Cupón'));
  const maxParams = options?.wa_max_params ?? 10;

  return (
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title={editing ? `Cambiar campaña: ${editing.name}` : 'Nueva campaña'}
      subtitle={editing ? 'Programada: puedes cambiarla mientras no salga' : duplicateFrom ? `Copia de "${duplicateFrom.name}": revisa y cambia lo que quieras` : 'Un correo o un WhatsApp para un grupo de ' + clients + ', ahora o programado'}
      icon={<Megaphone size={20} />}
    >
      <div className="flex flex-col h-full justify-between">
        <form id={formId} onSubmit={submit} className="space-y-5 overflow-y-auto flex-1 pr-1 pb-4" data-campaign-form>
          {options && withEmail && options.email.state !== 'ok' && (
            <p className={`text-sm border rounded-lg px-3 py-2 ${EMAIL_NOTICE[options.email.state]}`} data-email-state={options.email.state}>{options.email.label}</p>
          )}
          {options?.whatsapp && withWhatsApp && options.whatsapp.state !== 'ok' && (
            <p className={`text-sm border rounded-lg px-3 py-2 ${EMAIL_NOTICE[options.whatsapp.state === 'simulated' ? 'simulated' : 'none']}`} data-whatsapp-state={options.whatsapp.state}>{options.whatsapp.label}</p>
          )}

          <div>
            <label className={labelClass} htmlFor="campaign-name">Nombre de la campaña *</label>
            <input id="campaign-name" required maxLength={150} placeholder="Ej. Chequeo preventivo de octubre" className={inputClass} value={name} onChange={(e) => setName(e.target.value)} />
            <p className="mt-1 text-xs text-slate-500">Solo lo ve tu equipo; {vocab.pick('client', 'el', 'la')} {client} ve el asunto.</p>
          </div>

          {waAvailable && (
            <div data-channel-field>
              <span className={labelClass}>¿Por dónde sale? *</span>
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-2" role="radiogroup" aria-label="Por dónde sale">
                {(['email', 'whatsapp', 'both'] as CampaignChannel[]).map((key) => (
                  <button key={key} type="button" role="radio" aria-checked={channel === key} data-channel={key} onClick={() => setChannel(key)}
                    className={`flex items-center gap-2 rounded-xl border px-3 py-2.5 text-sm font-bold transition-colors ${channel === key ? 'border-brand bg-brand-soft/15 text-brand-ink ring-2 ring-brand/10' : 'border-slate-200 text-slate-600 hover:bg-slate-50'}`}>
                    {key === 'email' ? <Mail size={15} /> : <MessageCircle size={15} />} {CHANNEL_LABELS[key]}
                  </button>
                ))}
              </div>
              {withWhatsApp && <p className="mt-1 text-xs text-slate-500">Por WhatsApp solo llega a quien tiene celular y aceptó recibir mensajes por WhatsApp, y nunca a quien pidió no recibir promociones.</p>}
            </div>
          )}

          <div className="space-y-3 rounded-2xl border border-slate-200 p-4" data-audience-box>
            <div>
              <span className={labelClass}>¿A quiénes? *</span>
              <Select ariaLabel="Grupo de clientes" options={(options?.groups ?? []).map((g) => ({ value: g.key, label: g.label }))} value={group} onChange={(e) => { if (e.target.value === '') return; setGroup(String(e.target.value)); }} />
              {chosen && <p className="mt-1 text-xs text-slate-500">{chosen.hint}</p>}
            </div>

            {chosen?.needs === 'service' && (
              <div>
                <span className={labelClass}>Servicio *</span>
                <Select ariaLabel="Servicio" placeholder="Elige el servicio" options={(options?.services ?? []).map((s) => ({ value: s.id, label: s.name }))} value={serviceId} onChange={(e) => setServiceId(String(e.target.value))} />
              </div>
            )}
            {chosen?.needs === 'branch' && (
              <div>
                <span className={labelClass}>Sede *</span>
                <Select ariaLabel="Sede" placeholder="Elige la sede" options={(options?.branches ?? []).map((b) => ({ value: b.id, label: b.name }))} value={branchId} onChange={(e) => setBranchId(String(e.target.value))} />
              </div>
            )}
            {chosen?.needs === 'tag' && (
              <div data-field="segment-tag">
                <span className={labelClass}>Etiqueta *</span>
                <Select ariaLabel="Etiqueta" placeholder="Elige la etiqueta" options={(options?.tags ?? []).map((t) => ({ value: t.id, label: `${t.name} (${t.customers})` }))} value={tagId} onChange={(e) => setTagId(String(e.target.value))} />
                {(options?.tags ?? []).length === 0 && <p className="mt-1 text-xs text-slate-500">Aún no tienes etiquetas. Créalas desde {vocab.clients} → Etiquetas.</p>}
              </div>
            )}

            {options?.branch_scope && (
              <div className="rounded-xl border border-slate-200 px-3 py-2.5" data-branch-scope>
                {options.branch_scope.can_choose ? (
                  <div className="flex items-center justify-between gap-3">
                    <span>
                      <span className="block text-sm font-semibold text-slate-800">Solo {vocab.clients.toLowerCase()} de mi sede ({options.branch_scope.branch_name})</span>
                      <span className="block text-xs text-slate-500">Quienes tuvieron una cita ahí en los últimos 12 meses. Apágalo para enviar a toda la empresa.</span>
                    </span>
                    <Switch checked={onlyBranch} onChange={setOnlyBranch} label={`Solo ${clients} de mi sede`} />
                  </div>
                ) : (
                  <p className="text-xs text-slate-600">
                    Llega solo a {vocab.clients.toLowerCase()} de tu sede ({options.branch_scope.branch_name}): quienes tuvieron una cita ahí en los últimos 12 meses.
                  </p>
                )}
              </div>
            )}

            <div className="flex items-start gap-3 rounded-xl bg-brand-soft/15 px-3 py-2.5" data-audience-count>
              <span className="p-1.5 rounded-lg bg-white text-brand-accent shrink-0">{counting ? <Loader2 size={16} className="animate-spin" /> : <Users size={16} />}</span>
              <span className="text-sm text-brand-ink">
                {!segmentReady && (chosen?.needs === 'service' ? 'Elige el servicio para ver a cuántos les llega.' : chosen?.needs === 'branch' ? 'Elige la sede para ver a cuántos les llega.' : chosen?.needs === 'tag' ? 'Elige la etiqueta para ver a cuántos les llega.' : 'Elige el grupo para ver a cuántos les llega.')}
                {segmentReady && audience && !audience.channels && (
                  <>
                    <span className="block font-bold" data-eligible={audience.eligible}>Le llegará a {plural(audience.eligible, client, clients)}</span>
                    <span className="block text-xs text-slate-600">
                      {audience.total === 0 ? `Este grupo no tiene ${clients} por ahora.` : `De ${plural(audience.total, client, clients)} del grupo${audience.no_consent ? `, ${audience.no_consent} no aceptaron recibir promociones` : ''}${audience.no_email ? `, ${audience.no_email} no tienen correo` : ''}. Solo se envía a quien aceptó promociones por correo.`}
                    </span>
                  </>
                )}
                {segmentReady && audience?.channels && (
                  <>
                    <span className="block font-bold" data-eligible={audience.eligible}>Le llegará a {plural(audience.eligible, client, clients)} de {audience.total}</span>
                    {audience.total === 0 && <span className="block text-xs text-slate-600">Este grupo no tiene {clients} por ahora.</span>}
                    {audience.total > 0 && (['email', 'whatsapp'] as const).filter((key) => audience.channels?.[key]).map((key) => {
                      const counts = audience.channels![key]!;
                      const reasons = reasonsText(counts, key === 'email' ? EMAIL_REASON_LABELS : WA_REASON_LABELS);
                      const quota = audience.quota?.[key];
                      return (
                        <span key={key} className="block text-xs text-slate-600 mt-1" data-audience-channel={key} data-channel-eligible={counts.eligible}>
                          <span className="font-semibold text-brand-ink">{key === 'email' ? 'Por correo' : 'Por WhatsApp'}: {plural(counts.eligible ?? 0, client, clients)}.</span>
                          {reasons && <> No se les envía: {reasons}.</>}
                          {quota && <span className={`block ${quota.enough ? 'text-slate-500' : 'text-rose-700 font-semibold'}`} data-quota={key}>{quotaText(quota)}</span>}
                        </span>
                      );
                    })}
                  </>
                )}
              </span>
            </div>
          </div>

          <div data-coupon-field>
            <span className={labelClass}>Cupón (opcional)</span>
            <Select ariaLabel="Cupón" placeholder="Sin cupón" clearable options={(options?.coupons ?? []).map((c) => ({ value: c.id, label: `${c.code} · ${c.benefit}` }))} value={couponId} onChange={(e) => { setCouponId(String(e.target.value)); setCouponNotice(''); }} />
            {couponNotice && <p className="mt-1 text-xs text-amber-700" data-coupon-notice>{couponNotice}</p>}
            {coupon && !body.includes(COUPON_TOKEN) && (
              <p className="mt-1 text-xs text-slate-500">Puedes poner el dato {COUPON_TOKEN} en el mensaje. Si no lo pones, al final se agrega: &quot;Usa el cupón {coupon.code} en tu próxima visita&quot;.</p>
            )}
            {(options?.coupons.length ?? 0) === 0 && <p className="mt-1 text-xs text-slate-500">No tienes cupones vigentes. Puedes crearlos en Ventas → Cupones.</p>}
          </div>

          {withWhatsApp && (
            <div className="space-y-3 rounded-2xl border border-slate-200 p-4" data-whatsapp-template>
              <div>
                <span className="block text-sm font-bold text-slate-800">Plantilla de WhatsApp</span>
                <p className="text-xs text-slate-500">WhatsApp solo deja enviar promociones con una plantilla de tipo marketing aprobada por Meta. Escríbela igual que en Meta.</p>
              </div>
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div className="sm:col-span-2">
                  <label className={labelClass} htmlFor="campaign-wa-template">Nombre de la plantilla *</label>
                  <input id="campaign-wa-template" maxLength={512} placeholder="Ej. promo_noviembre" className={inputClass} value={waTemplate} onChange={(e) => setWaTemplate(e.target.value)} />
                </div>
                <div>
                  <label className={labelClass} htmlFor="campaign-wa-language">Idioma</label>
                  <input id="campaign-wa-language" maxLength={15} placeholder="es" className={inputClass} value={waLanguage} onChange={(e) => setWaLanguage(e.target.value)} />
                </div>
              </div>
              {waTemplate.trim() !== '' && !waTemplateValid && (
                <p className="text-xs text-amber-800" data-template-invalid>El nombre va como en Meta: minúsculas, números y guion bajo (ej. promo_noviembre).</p>
              )}
              <div className="space-y-2">
                <span className={labelClass}>Datos de la plantilla, en orden</span>
                {waParams.length === 0 && <p className="text-xs text-slate-500">La plantilla no lleva datos. Si tu plantilla tiene {'{{1}}'}, {'{{2}}'}…, agrégalos aquí en el mismo orden.</p>}
                {waParams.map((param, index) => (
                  <div key={index} className="flex items-center gap-2" data-wa-param={index + 1}>
                    <span className="w-12 shrink-0 text-xs font-mono font-bold text-slate-500">{`{{${index + 1}}}`}</span>
                    <div className="flex-1 min-w-0">
                      <Select ariaLabel={`Dato ${index + 1} de la plantilla`} options={waVariables.map((v) => ({ value: v.key, label: v.label }))} value={param}
                        onChange={(e) => { const value = String(e.target.value); if (!value) return; setWaParams(waParams.map((p, i) => (i === index ? value : p))); }} />
                    </div>
                    <button type="button" title="Quitar este dato" aria-label={`Quitar el dato ${index + 1}`} onClick={() => setWaParams(waParams.filter((_, i) => i !== index))} className="p-2 text-slate-500 hover:text-rose-600 hover:bg-slate-100 rounded-lg transition-colors">
                      <X size={15} />
                    </button>
                  </div>
                ))}
                {waParams.length < maxParams && (
                  <button type="button" data-action="add-wa-param" onClick={() => setWaParams([...waParams, 'Nombre'])} className="flex items-center gap-1.5 text-xs font-semibold text-brand-ink hover:underline">
                    <Plus size={14} /> Agregar dato {`{{${waParams.length + 1}}}`}
                  </button>
                )}
                {!waParams.includes('Baja') && <p className="text-xs text-slate-500">Si tu plantilla tiene un espacio para el enlace de baja, elige el dato «Enlace para dejar de recibir promociones».</p>}
              </div>
            </div>
          )}

          {withEmail && (
            <MessageFields idPrefix="campaign" subject={subject} onSubject={setSubject} body={body} onBody={setBody} variables={variables} subjectPlaceholder="Ej. [Nombre], es momento de tu chequeo" minHeight={180}
              hint={`Cada dato se cambia por el de cada ${client}. Al final de cada correo se agrega solo un enlace para dejar de recibir promociones.`} />
          )}

          {withEmail && body.trim() && (
            <EmailPreview
              subject={fillSample(subject)}
              body={fillSample(body)}
              title={audience?.sample ? `Así le llega a ${audience.sample.name}, del grupo elegido` : 'Así le llega (con datos de ejemplo)'}
            />
          )}

          {shortage && !laterMonth && (
            <p className="text-xs text-rose-800 bg-rose-50 border border-rose-200 rounded-lg px-3 py-2" data-quota-shortage>
              {quotaText(shortage)} La campaña no sale: elige un grupo más chico, espera al próximo mes o cambia de plan.
            </p>
          )}

          {orphanCoupon && (
            <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" data-orphan-coupon>
              El mensaje usa el dato {COUPON_TOKEN}, pero no elegiste un cupón. Elige uno arriba o quita ese dato del mensaje.
            </p>
          )}

          <div>
            <span className={labelClass}>¿Cuándo sale?</span>
            <div className="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Cuándo sale">
              <button type="button" role="radio" aria-checked={when === 'now'} data-when="now" onClick={() => setWhen('now')}
                className={`flex items-center gap-2 rounded-xl border px-4 py-2.5 text-sm font-bold transition-colors ${when === 'now' ? 'border-brand bg-brand-soft/15 text-brand-ink ring-2 ring-brand/10' : 'border-slate-200 text-slate-600 hover:bg-slate-50'}`}>
                <Send size={15} /> Ahora
              </button>
              <button type="button" role="radio" aria-checked={when === 'later'} data-when="later" onClick={() => setWhen('later')}
                className={`flex items-center gap-2 rounded-xl border px-4 py-2.5 text-sm font-bold transition-colors ${when === 'later' ? 'border-brand bg-brand-soft/15 text-brand-ink ring-2 ring-brand/10' : 'border-slate-200 text-slate-600 hover:bg-slate-50'}`}>
                <CalendarClock size={15} /> Programar
              </button>
            </div>
          </div>

          {when === 'later' && (
            <div className="grid grid-cols-2 gap-3" data-schedule-fields>
              <div>
                <span className={labelClass}>Día *</span>
                <DateField ariaLabel="Día del envío" value={date} min={todayISO()} onChange={setDate} />
              </div>
              <div>
                <span className={labelClass}>Hora *</span>
                <TimeField ariaLabel="Hora del envío" value={time} onChange={setTime} />
              </div>
              <p className="col-span-2 text-xs text-slate-500">El grupo se calcula al momento de enviarla: si alguien entra o sale del grupo antes, se toma en cuenta.</p>
            </div>
          )}

          <ErrorAlert message={error} />
        </form>

        <DrawerFooter look="modern" onCancel={onClose} form={formId} saving={saving} disabled={!ready} submitData={{ 'data-submit': true }} submitLabel={editing ? (when === 'now' ? 'Enviar ahora' : 'Guardar cambios') : when === 'later' ? 'Programar campaña' : 'Enviar ahora'}>
          {(!editing || editing.status === 'draft') && (
            <Button type="button" data-save-draft variant="secondary" disabled={saving || !name.trim() || !segmentReady} onClick={() => send(true)}>Guardar borrador</Button>
          )}
        </DrawerFooter>
      </div>

      <AppModal
        isOpen={confirmBig}
        title={`Vas a enviar ${audience?.channels?.email?.eligible ?? audience?.eligible ?? 0} correos`}
        message={`Es un envío grande. Algunos servicios de correo limitan cuántos mensajes salen por día (Gmail, unos 500): si tu correo llega a ese límite, el resto quedará con error y podrás reintentarlo después. ¿Quieres continuar?`}
        confirmText="Sí, enviar"
        cancelText="Revisar"
        onConfirm={() => send()}
        onClose={() => setConfirmBig(false)}
      />
    </FormDrawer>
  );
}
