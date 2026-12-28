'use client';

import { useEffect, useState } from 'react';
import { Copy, Mail, MessageCircle, Send } from 'lucide-react';
import { ErrorAlert, LoadError } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { outlineClass, solidClass } from '@/features/dashboard/home/shared';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import type { ConsolaInicioSchemas } from '@/types/panel';

type Draft = ConsolaInicioSchemas['TenantContactDraft'];

function Message({ draft }: { draft: Draft }) {
  const [text, setText] = useState(draft.text);
  const [copied, setCopied] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!copied) return;
    const timer = window.setTimeout(() => setCopied(false), 2500);
    return () => window.clearTimeout(timer);
  }, [copied]);

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(text);
      setCopied(true);
      setError('');
    } catch {
      setError('No se pudo copiar. Selecciona el texto y cópialo a mano.');
    }
  };

  const subject = draft.kind === 'collect' ? `Pago del plan de ${draft.name}` : `¿Cómo va ${draft.name}?`;

  return (
    <div className="space-y-4" data-write-owner={draft.kind}>
      <dl className="text-sm space-y-1">
        <div className="flex gap-2"><dt className="text-slate-500">Dueño</dt><dd className="font-semibold text-slate-800">{draft.owner || 'Sin nombre'}</dd></div>
        {draft.phone && <div className="flex gap-2"><dt className="text-slate-500">Celular</dt><dd className="text-slate-800">{draft.phone}</dd></div>}
        {draft.email && <div className="flex gap-2 min-w-0"><dt className="text-slate-500">Correo</dt><dd className="text-slate-800 break-all">{draft.email}</dd></div>}
        {draft.reason && <div className="flex gap-2"><dt className="text-slate-500">Motivo</dt><dd className="text-slate-800">{draft.reason}</dd></div>}
      </dl>
      <div>
        <label className={labelClass} htmlFor="write-owner-text">Mensaje</label>
        <textarea id="write-owner-text" rows={7} maxLength={1500} value={text} onChange={(e) => setText(e.target.value)} className={inputClass} />
        <p className="text-xs text-slate-500 mt-1">Puedes cambiarlo. No se envía nada hasta que tú lo mandes desde WhatsApp o tu correo.{draft.link ? ' El dueño entra con su cuenta para pagar.' : ''}</p>
      </div>
      <ErrorAlert message={error} />
      <div className="flex flex-wrap gap-2">
        {draft.dial && <a href={`https://wa.me/${draft.dial}?text=${encodeURIComponent(text)}`} target="_blank" rel="noopener noreferrer" data-write-whatsapp className={solidClass}><MessageCircle size={15} /> Abrir en WhatsApp</a>}
        {draft.email && <a href={`mailto:${draft.email}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(text)}`} data-write-mail className={draft.dial ? outlineClass : solidClass}><Mail size={15} /> Abrir en mi correo</a>}
        <button type="button" data-write-copy onClick={copy} className={outlineClass}><Copy size={15} /> {copied ? 'Copiado' : 'Copiar texto'}</button>
      </div>
      {!draft.dial && !draft.email && <p className="text-sm text-amber-800">Este negocio no tiene celular ni correo del dueño. Copia el texto y envíalo por otro medio.</p>}
    </div>
  );
}

function Loader({ id }: { id: string }) {
  const { data, error, reload } = useLoad(() => api.get<Draft>(`/admin/tenants/${id}/contact`).then((res) => res.data), [id], (err) => apiError(err, 'No se pudo preparar el mensaje.'));
  if (error) return <LoadError message={error} onRetry={reload} />;
  return data ? <Message draft={data} /> : <p className="text-sm text-slate-500">Preparando el mensaje...</p>;
}

export default function WriteOwnerDrawer({ tenant, onClose }: { tenant: { id: string; name: string } | null; onClose: () => void }) {
  return (
    <FormDrawer isOpen={tenant !== null} onClose={onClose} title="Escribir al dueño" subtitle={tenant?.name} icon={<Send size={18} />}>
      {tenant && <Loader key={tenant.id} id={tenant.id} />}
    </FormDrawer>
  );
}
