'use client';

import { useEffect, useState } from 'react';
import { ExternalLink, Loader2 } from 'lucide-react';
import type { SitioSchemas } from '@/types/panel';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { primaryButton } from './siteForm';

type Settings = SitioSchemas['DemoBusinessSettings'];
type Limit = 'minutes' | 'max_open' | 'per_hour' | 'max_changes';

const LIMITS: [Limit, string, number, number][] = [
  ['minutes', 'Minutos que dura cada prueba', 5, 60],
  ['max_open', 'Paneles abiertos a la vez', 1, 100],
  ['per_hour', 'Paneles por conexión cada hora', 1, 20],
  ['max_changes', 'Cambios que puede hacer cada visitante', 10, 300],
];

export default function DemoBusinessesDrawer({ onClose, onSaved }: { onClose: () => void; onSaved: (message: string) => void }) {
  const [values, setValues] = useState<Settings | null>(null);
  const [accepted, setAccepted] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    api.get<Settings>('/admin/site/demo-businesses').then((res) => setValues(res.data)).catch((err) => setError(apiError(err, 'No se pudieron cargar los negocios de ejemplo.')));
  }, []);

  const send = async () => {
    if (!values) return;
    try {
      setBusy(true);
      setError('');
      const { page, panel, minutes, max_open, per_hour, max_changes } = values;
      await api.put('/admin/site/demo-businesses', { page, panel, minutes, max_open, per_hour, max_changes, accept_review: accepted });
      onSaved(page ? 'Listo: los negocios de ejemplo se ven en /demostracion en menos de un minuto.' : 'Listo: los negocios de ejemplo ya no se muestran.');
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy(false);
    }
  };

  const needsReview = Boolean(values?.panel && !values.reviewed_at);

  return (
    <FormDrawer isOpen onClose={onClose} title="Negocios de ejemplo" subtitle="Lo que se puede probar en /demostracion" maxWidth="max-w-xl">
      <ErrorAlert message={error} />
      {!values ? !error && <Loader2 className="animate-spin text-slate-500" /> : (
        <form onSubmit={(e) => { e.preventDefault(); void send(); }} className="space-y-6" data-demo-businesses>
          <div className="flex items-start gap-4">
            <p className="flex-1 text-sm text-slate-600"><b className="block text-slate-800">Página de reservas de ejemplo</b>Un negocio inventado por rubro. Sus reservas no se guardan y nunca envía mensajes ni cobra. La primera vez tarda un poco en prepararse.</p>
            <Switch label="Mostrar los negocios de ejemplo" checked={values.page} onChange={(page) => setValues({ ...values, page, panel: page && values.panel })} />
          </div>
          <div className="flex items-start gap-4">
            <p className="flex-1 text-sm text-slate-600"><b className="block text-slate-800">Panel de ejemplo</b>Cada visitante recibe su propia copia, con agenda y clientes inventados. Se borra sola al terminar.{values.open_now > 0 && ` Ahora hay ${values.open_now} ${values.open_now === 1 ? 'abierto' : 'abiertos'}; al apagarlo se cierran.`}</p>
            <Switch label="Permitir abrir el panel de ejemplo" checked={values.panel} disabled={!values.page} onChange={(panel) => setValues({ ...values, panel })} />
          </div>
          {needsReview && (
            <label className="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-demo-review>
              <input type="checkbox" checked={accepted} onChange={(e) => setAccepted(e.target.checked)} className="mt-0.5 h-4 w-4 shrink-0 accent-brand" />
              <span>Leí la revisión de seguridad del panel de ejemplo y apruebo encenderlo. Quedará anotado con mi nombre.</span>
            </label>
          )}
          {values.panel && (
            <fieldset className="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <legend className="mb-3 text-sm font-bold text-slate-800">Límites del panel</legend>
              {LIMITS.map(([key, label, min, max]) => <div key={key}><label className={labelClass} htmlFor={`demo-${key}`}>{label}</label><input id={`demo-${key}`} type="number" required min={min} max={max} value={values[key]} onChange={(e) => setValues({ ...values, [key]: Number(e.target.value) })} className={inputClass} /></div>)}
            </fieldset>
          )}
          {values.businesses.length > 0 && (
            <div className="space-y-2">
              <h3 className="text-sm font-bold text-slate-800">Negocios preparados</h3>
              <ul className="grid grid-cols-1 sm:grid-cols-2 gap-x-4 text-sm">{values.businesses.map((item) => <li key={item.rubro} className="py-1.5">{values.page ? <a href={item.path} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 font-semibold text-brand-ink underline underline-offset-2">{item.name} <ExternalLink size={13} aria-hidden="true" /></a> : <span className="text-slate-600">{item.name}</span>}</li>)}</ul>
            </div>
          )}
          <button type="submit" disabled={busy || (needsReview && !accepted)} className={`${primaryButton} w-full`}>{busy && <Loader2 size={16} className="animate-spin" />} {busy ? 'Guardando…' : 'Guardar'}</button>
        </form>
      )}
    </FormDrawer>
  );
}
