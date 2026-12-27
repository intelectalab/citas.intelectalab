'use client';

import { useRef, useState } from 'react';
import { ImagePlus, Loader2, Trash2 } from 'lucide-react';
import { ErrorAlert } from '@/app/components/common/Alert';
import OptionCard from '@/app/components/common/OptionCard';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import EmailPreview from '@/features/messages/components/EmailPreview';
import MessageFields from '@/features/messages/components/MessageFields';
import WhatsAppTemplateFields from '@/features/messages/components/WhatsAppTemplateFields';
import { useVocabulary } from '@/hooks/useVocabulary';
import { api } from '@/lib/axios';
import { CHANNEL_LABELS, COUPON_TOKEN, EMAIL_NOTICE, channelsOf, type Audience, type CampaignChannel, type CampaignOptions } from '../campaigns';
import type { WizardDraft } from '../wizard';

interface WizardMessageProps {
  draft: WizardDraft;
  options: CampaignOptions;
  templates: { name: string; language: string; body: string }[];
  audience: Audience | null;
  onChange: (changes: Partial<WizardDraft>) => void;
}

const escape = (text: string) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const asHtml = (body: string) => (/<(p|br|strong|b|em|i|u|h[1-6]|ul|ol|li|a|div)\b/i.test(body) ? body : escape(body).split(/\n{2,}/).map((p) => `<p>${p.replace(/\n/g, '<br>')}</p>`).join(''));

export default function WizardMessage({ draft, options, templates, audience, onChange }: WizardMessageProps) {
  const vocab = useVocabulary();
  const input = useRef<HTMLInputElement>(null);
  const [uploading, setUploading] = useState(false);
  const [imageError, setImageError] = useState('');
  const [shown, setShown] = useState<'a' | 'b'>('a');
  const withEmail = channelsOf(draft.channel).includes('email');
  const withWhatsApp = channelsOf(draft.channel).includes('whatsapp');
  const variables = options.variables.filter((v) => v.token !== COUPON_TOKEN || draft.couponId);
  const waVariables = options.wa_variables.filter((v) => v.key !== 'Cupón' || draft.couponId);
  const coupon = options.coupons.find((c) => c.id === draft.couponId);
  const showB = draft.testing && shown === 'b';
  const sample = (text: string) => text.split('[Nombre]').join(audience?.sample?.first_name ?? '[Nombre]').split(COUPON_TOKEN).join(coupon?.code ?? COUPON_TOKEN);
  const body = (showB && draft.bodyB.replace(/<[^>]*>/g, '').trim() ? draft.bodyB : draft.body);
  const preview = `${draft.image ? `<p><img src="${escape(draft.image.url)}" alt=""></p>` : ''}${asHtml(sample(body))}${draft.buttonText.trim() && draft.buttonUrl.trim() ? `<p><a data-button="1" href="${escape(draft.buttonUrl.trim())}">${escape(draft.buttonText.trim())}</a></p>` : ''}`;

  const upload = async (file: File | undefined) => {
    if (!file) return;
    try {
      setUploading(true);
      setImageError('');
      const form = new FormData();
      form.append('file', file);
      onChange({ image: (await api.post<{ path: string; url: string }>('/campaigns/images', form)).data });
    } catch (err) {
      setImageError(apiError(err, 'No se pudo subir la imagen.'));
    } finally {
      setUploading(false);
      if (input.current) input.current.value = '';
    }
  };

  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-5">
      <div className="space-y-6 lg:col-span-3">
        <section className="space-y-3">
          <SectionTitle>Por dónde sale</SectionTitle>
          <div role="radiogroup" aria-label="Por dónde sale" className="grid grid-cols-1 gap-2 sm:grid-cols-3">
            {(['email', 'whatsapp', 'both'] as CampaignChannel[]).map((key) => (
              <OptionCard key={key} type="button" role="radio" aria-checked={draft.channel === key} selected={draft.channel === key} data-channel={key} onClick={() => onChange({ channel: key })} className="rounded-xl border px-3 py-2.5 text-left text-sm font-bold text-slate-700 transition-colors">
                {CHANNEL_LABELS[key]}
              </OptionCard>
            ))}
          </div>
          {draft.channel === 'both' && <p className="text-xs text-slate-500">Cada persona recibe un solo mensaje: por WhatsApp, y por correo solo quien no puede recibirlo por WhatsApp.</p>}
          {withEmail && options.email.state !== 'ok' && <p className={`rounded-lg border px-3 py-2 text-sm ${EMAIL_NOTICE[options.email.state]}`} data-email-state={options.email.state}>{options.email.label}</p>}
          {withWhatsApp && options.whatsapp.state !== 'ok' && <p className={`rounded-lg border px-3 py-2 text-sm ${EMAIL_NOTICE[options.whatsapp.state === 'simulated' ? 'simulated' : 'none']}`} data-whatsapp-state={options.whatsapp.state}>{options.whatsapp.label}</p>}
        </section>

        <div data-coupon-field>
          <span className={labelClass}>Cupón (opcional)</span>
          <Select ariaLabel="Cupón" placeholder="Sin cupón" value={draft.couponId} options={options.coupons.map((c) => ({ value: c.id, label: `${c.code} · ${c.benefit}` }))} onChange={(e) => onChange({ couponId: String(e.target.value) })} />
          {coupon && withEmail && !draft.body.includes(COUPON_TOKEN) && <p className="mt-1 text-xs text-slate-500">Si no pones el dato {COUPON_TOKEN} en el mensaje, al final se agrega: «Usa el cupón {coupon.code} en tu próxima visita».</p>}
        </div>

        {withWhatsApp && (
          <WhatsAppTemplateFields idPrefix="campaign" template={draft.template} onTemplate={(template) => onChange({ template })} language={draft.language} onLanguage={(language) => onChange({ language })} params={draft.params} onParams={(params) => onChange({ params })}
            variables={waVariables} maxParams={options.wa_max_params} approved={templates} hint="La imagen y el botón de WhatsApp son los que tiene la plantilla aprobada por Meta." />
        )}

        {withEmail && (
          <>
            <section className="space-y-2" data-campaign-image>
              <span className={labelClass}>Imagen del correo (opcional)</span>
              <input ref={input} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" aria-label="Imagen del correo" tabIndex={-1} onChange={(e) => upload(e.target.files?.[0])} />
              <div className="flex flex-wrap items-center gap-2">
                <button type="button" disabled={uploading} onClick={() => input.current?.click()} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-600 transition-colors hover:bg-slate-50">
                  {uploading ? <Loader2 size={16} className="animate-spin" /> : <ImagePlus size={16} />} {draft.image ? 'Cambiar la imagen' : 'Subir una imagen'}
                </button>
                {draft.image && <button type="button" onClick={() => onChange({ image: null })} className="inline-flex items-center gap-1.5 px-2 py-2 text-sm font-semibold text-rose-700 hover:underline"><Trash2 size={15} /> Quitar</button>}
              </div>
              <p className="text-xs text-slate-500">PNG, JPG o WEBP de hasta 3 MB.</p>
              <ErrorAlert message={imageError} />
            </section>

            <MessageFields idPrefix="campaign" required={false} subject={draft.subject} onSubject={(subject) => onChange({ subject })} body={draft.body} onBody={(next) => onChange({ body: next })} variables={variables} subjectPlaceholder="Ej. [Nombre], te esperamos" minHeight={180}
              hint={`Cada dato se cambia por el de cada ${vocab.client.toLowerCase()}. Al final se agrega solo un enlace para dejar de recibir promociones.`} />

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2" data-campaign-button>
              <div>
                <label className={labelClass} htmlFor="campaign-button-text">Botón (opcional)</label>
                <input id="campaign-button-text" maxLength={25} placeholder="Ej. Reservar" className={inputClass} value={draft.buttonText} onChange={(e) => onChange({ buttonText: e.target.value, ...(draft.buttonUrl === '' && options.button_url ? { buttonUrl: options.button_url } : {}) })} />
              </div>
              <div>
                <label className={labelClass} htmlFor="campaign-button-url">Qué página abre</label>
                <input id="campaign-button-url" inputMode="url" maxLength={500} placeholder="https://" className={inputClass} value={draft.buttonUrl} onChange={(e) => onChange({ buttonUrl: e.target.value })} />
              </div>
            </div>
          </>
        )}

        <section className="space-y-4 rounded-2xl border border-slate-200 p-4" data-ab-test>
          <div className="flex items-start justify-between gap-3">
            <div>
              <SectionTitle>Probar dos versiones</SectionTitle>
              <p className="mt-1 text-xs text-slate-600">
                {(audience?.eligible ?? 0) >= options.ab_full
                  ? 'Un 20 % recibe la versión A y otro 20 % la B. A las 4 horas, el resto recibe la que funcionó mejor.'
                  : `La mitad recibe la versión A y la otra mitad la B. Desde ${options.ab_full} personas se prueba primero con una parte.`}
              </p>
            </div>
            <Switch checked={draft.testing} onChange={(testing) => { onChange({ testing }); setShown(testing ? 'b' : 'a'); }} label="Probar dos versiones" />
          </div>
          {draft.testing && (
            <div className="space-y-4">
              <p className="text-xs text-slate-500">Escribe solo lo que cambia en la versión B. Lo que dejes vacío sale igual que en la A.</p>
              {withEmail && <MessageFields idPrefix="campaign-b" required={false} subject={draft.subjectB} onSubject={(subjectB) => onChange({ subjectB })} body={draft.bodyB} onBody={(bodyB) => onChange({ bodyB })} variables={variables} minHeight={120} />}
              {withWhatsApp && (
                <WhatsAppTemplateFields idPrefix="campaign-b" template={draft.templateB} onTemplate={(templateB) => onChange({ templateB })} language={draft.languageB} onLanguage={(languageB) => onChange({ languageB })} params={draft.paramsB} onParams={(paramsB) => onChange({ paramsB })}
                  variables={waVariables} maxParams={options.wa_max_params} approved={templates} hint="La otra plantilla que quieres probar." />
              )}
            </div>
          )}
        </section>
      </div>

      <aside className="space-y-3 lg:col-span-2" data-campaign-preview>
        {draft.testing && (
          <div role="radiogroup" aria-label="Versión que ves" className="flex gap-2">
            {(['a', 'b'] as const).map((key) => <OptionCard key={key} type="button" role="radio" aria-checked={shown === key} selected={shown === key} onClick={() => setShown(key)} className="rounded-lg border px-3 py-1.5 text-xs font-bold text-slate-700">Versión {key.toUpperCase()}</OptionCard>)}
          </div>
        )}
        {withWhatsApp && (
          <div className="space-y-2 rounded-2xl border border-slate-200 p-4">
            <span className="block text-xs font-bold text-slate-500">Así llega por WhatsApp</span>
            <p className="whitespace-pre-line rounded-2xl bg-slate-100 px-4 py-3 text-sm text-slate-700" data-whatsapp-preview>
              {templates.find((t) => t.name === (showB && draft.templateB ? draft.templateB : draft.template))?.body || 'Elige una plantilla de la lista para ver su texto.'}
            </p>
          </div>
        )}
        {withEmail && <EmailPreview subject={sample((showB && draft.subjectB) || draft.subject)} body={preview} title={audience?.sample ? `Así le llega a ${audience.sample.name}` : 'Así le llega (con datos de ejemplo)'} />}
      </aside>
    </div>
  );
}
