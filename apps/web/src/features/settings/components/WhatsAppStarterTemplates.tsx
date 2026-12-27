'use client';

import Badge from '@/app/components/common/Badge';
import { ErrorAlert } from '@/app/components/common/Alert';
import { PagedList } from '@/app/components/common/Pager';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useEffect, useRef, useState } from 'react';
import { FileText } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import type { CanalesSchemas } from '@/types/panel';
import { TEMPLATE_TONES } from './WhatsAppTemplatesCatalog';

type Starter = CanalesSchemas['WhatsAppStarterTemplate'];

export const previewOf = (body: string, tokens: Starter['tokens']) => tokens.reduce((text, item) => text.replaceAll(item.token, item.example), body);

export function StarterTemplateForm({ item, onCancel, onSent }: { item: Starter; onCancel: () => void; onSent: (result: CanalesSchemas['WhatsAppStarterResult']) => void }) {
  const [name, setName] = useState(item.name);
  const [body, setBody] = useState(item.body);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const field = useRef<HTMLTextAreaElement>(null);

  const insert = (token: string) => {
    const input = field.current;
    const start = input?.selectionStart ?? body.length;
    const end = input?.selectionEnd ?? body.length;
    setBody(body.slice(0, start) + token + body.slice(end));
    requestAnimationFrame(() => { input?.focus(); input?.setSelectionRange(start + token.length, start + token.length); });
  };

  const send = async () => {
    try {
      setBusy(true);
      setError('');
      onSent((await api.post<CanalesSchemas['WhatsAppStarterResult']>('/messaging/whatsapp/templates/starters', { key: item.key, name, body })).data);
    } catch (err) {
      setError(apiError(err, 'No se pudo enviar la plantilla.'));
      setBusy(false);
    }
  };

  return (
    <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); send(); }}>
      <label className="block space-y-1">
        <span className={labelClass}>Texto</span>
        <textarea ref={field} aria-label="Texto de la plantilla" rows={6} maxLength={900} className={inputClass} value={body} onChange={(e) => setBody(e.target.value)} />
      </label>
      <div className="space-y-1.5">
        <span className={labelClass}>Datos que se llenan solos</span>
        <div className="flex flex-wrap gap-1.5">
          {item.tokens.map((entry) => (
            <button key={entry.token} type="button" title={entry.label} data-insert-token={entry.token} onClick={() => insert(entry.token)} className="px-2.5 py-1 text-xs font-semibold border border-slate-200 rounded-full text-slate-700 hover:bg-slate-50">{entry.token}</button>
          ))}
        </div>
      </div>
      <div className="space-y-1.5">
        <span className={labelClass}>Así se verá</span>
        <p className="rounded-xl bg-slate-50 border border-slate-200 px-4 py-3 text-sm text-slate-800 whitespace-pre-line break-words" data-starter-preview>{previewOf(body, item.tokens)}</p>
      </div>
      <label className="block space-y-1">
        <span className={labelClass}>Nombre en Meta</span>
        <input aria-label="Nombre de la plantilla en Meta" maxLength={120} className={`${inputClass} font-mono`} value={name} onChange={(e) => setName(e.target.value.toLowerCase().replace(/\s+/g, '_').replace(/[^a-z0-9_]/g, ''))} />
        <span className="block text-xs text-slate-500">Tus clientes no lo ven.</span>
      </label>
      {item.category === 'MARKETING' && <p className="text-xs text-slate-500">Es una promoción: solo le llega a quien aceptó recibirlas. Deja la forma de darse de baja.</p>}
      <ErrorAlert message={error} />
      <div className="flex justify-end gap-2 pt-2">
        <button type="button" onClick={onCancel} className="px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-100 rounded-xl">Cancelar</button>
        <button type="submit" data-send-starter disabled={busy || !name || body.trim().length < 10} className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm disabled:opacity-50">{busy ? 'Enviando...' : 'Enviar a Meta'}</button>
      </div>
    </form>
  );
}

export default function WhatsAppStarterTemplates({ canSave, version, onSent }: { canSave: boolean; version: string; onSent: (message: string) => void }) {
  const [items, setItems] = useState<Starter[]>([]);
  const [open, setOpen] = useState<Starter | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    api.get<CanalesSchemas['WhatsAppStarterTemplates']>('/messaging/whatsapp/templates/starters')
      .then((res) => setItems(res.data.items))
      .catch((err) => setError(apiError(err, 'No se pudieron cargar las plantillas listas.')));
  }, [version]);

  return (
    <div className="space-y-2" data-wa-starters>
      <span className={labelClass}>Plantillas listas para tu negocio</span>
      <p className="text-xs text-slate-500">Revisa cada texto, cámbialo si quieres y envíalo a Meta. Ninguna se envía sola.</p>
      <div className="rounded-xl border border-slate-200 overflow-hidden">
        <PagedList items={items} empty="Sin plantillas listas." renderRow={(item) => {
          const sent = item.template && item.template.status !== 'REJECTED';
          return (
            <li key={item.key} className="flex flex-col sm:flex-row sm:items-center gap-3 px-4 py-3" data-wa-starter={item.key}>
              <span className="flex-1 min-w-0">
                <span className="flex flex-wrap items-center gap-2 text-sm font-bold text-slate-800">{item.label}
                  <span className="text-xs font-medium text-slate-500">{item.category_label}</span>
                  {item.template && <Badge tone={TEMPLATE_TONES[item.template.status]} nowrap data-starter-status={item.template.status}>{item.template.status_label}</Badge>}
                </span>
                <span className="block text-xs text-slate-500 mt-0.5">{item.when}</span>
                {item.template?.reason_label && <span className="block text-xs text-rose-700 mt-0.5">Motivo de Meta: {item.template.reason_label}</span>}
              </span>
              {canSave && !sent && (
                <button type="button" data-review-starter onClick={() => { setOpen(item); setError(''); }} className="px-3 py-2 text-sm font-semibold border border-slate-200 rounded-lg text-slate-700 hover:bg-slate-50 transition-colors">
                  {item.template ? 'Corregir y enviar' : 'Revisar y enviar'}
                </button>
              )}
            </li>
          );
        }} />
      </div>
      {!open && <ErrorAlert message={error} />}

      <FormDrawer isOpen={open !== null} onClose={() => setOpen(null)} title={open?.label ?? ''} subtitle="Revísala antes de enviarla a Meta" icon={<FileText size={18} />}>
        {open && <StarterTemplateForm key={open.key} item={open} onCancel={() => setOpen(null)} onSent={(result) => { setItems(result.items); setOpen(null); onSent(result.message); }} />}
      </FormDrawer>
    </div>
  );
}
