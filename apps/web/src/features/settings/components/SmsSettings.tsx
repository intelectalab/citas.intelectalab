'use client';

import OptionCard from '@/app/components/common/OptionCard';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass } from '@/app/components/ui/forms/styles';
import { useEffect, useState } from 'react';
import { CheckCircle2, Smartphone } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import IntegrationLogList, { type IntegrationLogEntry } from './IntegrationLogList';

type Field = 'key_id' | 'secret' | 'region' | 'sender';

interface SmsProvider {
  key: string;
  label: string;
  fields: Partial<Record<Field, string>>;
  hint: string;
}

interface SmsPayload {
  ready: boolean;
  simulation: boolean;
  connected: boolean;
  provider: string;
  saved: { key_id: string | null; secret: string | null; region: string | null; sender: string | null; saved_at: string | null } | null;
  providers: SmsProvider[];
  log: IntegrationLogEntry[];
}

const EMPTY: Record<Field, string> = { key_id: '', secret: '', region: '', sender: '' };

export default function SmsSettings({ canSave }: { canSave: boolean }) {
  const [data, setData] = useState<SmsPayload | null>(null);
  const [chosen, setChosen] = useState('none');
  const [form, setForm] = useState(EMPTY);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const apply = (payload: SmsPayload) => {
    setData(payload);
    setChosen(payload.provider);
    setForm(EMPTY);
  };

  useEffect(() => {
    api.get('/integrations/sms').then((res) => apply(res.data)).catch((err) => setError(apiError(err, 'No se pudo cargar el SMS.')));
  }, []);

  if (!data) return error ? <p className="text-sm text-slate-600">{error}</p> : null;

  const provider = data.providers.find((p) => p.key === chosen);
  const sameSaved = data.provider === chosen ? data.saved : null;
  const options = [{ key: 'none', label: 'Sin SMS' }, ...data.providers, ...(data.simulation ? [{ key: 'simulated', label: 'Simulación' }] : [])];

  const run = async (work: () => Promise<{ data: SmsPayload & { ok?: boolean; message?: string } }>, done: (payload: SmsPayload & { ok?: boolean; message?: string }) => void) => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = await work();
      done(res.data);
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar el SMS.'));
    } finally {
      setBusy(false);
    }
  };

  const save = () => chosen === 'none'
    ? run(() => api.delete('/integrations/sms'), (payload) => { apply(payload); setNotice('Listo: no se envían SMS.'); })
    : run(() => api.put('/integrations/sms', { provider: chosen, ...form }), (payload) => { apply(payload); setNotice(chosen === 'simulated' ? 'Listo: los SMS se simulan.' : `${provider?.label} quedó conectado. Los avisos que no lleguen por WhatsApp ni por correo salen por SMS a quien lo aceptó.`); });

  const test = () => run(() => api.post('/integrations/sms/test'), (res) => { if (res.ok) setNotice(res.message ?? ''); else setError(res.message ?? 'No respondió.'); });

  return (
    <div className="space-y-3 pt-4 border-t border-slate-100" data-card="sms">
      <div>
        <span className="flex items-center gap-1.5 text-[11px] font-bold text-slate-600 uppercase tracking-wider"><Smartphone size={13} /> SMS de respaldo</span>
        <p className="text-xs text-slate-500 mt-1">Si un aviso no puede salir por WhatsApp ni por correo (el cliente no tiene correo, o su correo rebotó), se manda por SMS, solo a los clientes que aceptaron recibir SMS. Las campañas no salen por SMS.</p>
      </div>
      {!data.ready ? (
        <p className="text-sm text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2">Falta actualizar la base de datos para usar SMS: ejecuta php artisan migrate.</p>
      ) : (
        <>
          <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-2" role="radiogroup" aria-label="Proveedor de SMS">
            {options.map((option) => (
              <OptionCard key={option.key} type="button" role="radio" aria-checked={chosen === option.key} data-sms-provider={option.key} disabled={!canSave} selected={chosen === option.key}
                onClick={() => { setChosen(option.key); setForm(EMPTY); setNotice(''); setError(''); }} className="text-left rounded-xl border px-3.5 py-3 transition-colors">
                <span className="block text-sm font-bold text-brand-ink">{option.label}</span>
                <span className={`block text-xs mt-0.5 ${data.provider === option.key ? 'text-emerald-700 font-semibold' : 'text-slate-500'}`}>
                  {data.provider === option.key ? (option.key === 'none' ? 'Así está' : 'En uso') : option.key === 'simulated' ? 'Solo para probar' : option.key === 'none' ? 'No se mandan SMS' : 'Lista para conectar'}
                </span>
              </OptionCard>
            ))}
          </div>
          {provider && (
            <div className="rounded-xl border border-slate-200 p-4 space-y-3" data-sms-keys={provider.key}>
              <p className="text-sm text-slate-600">{provider.hint}</p>
              <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                {(Object.keys(provider.fields) as Field[]).map((field) => (
                  <label key={field} className="space-y-1">
                    <span className="block text-xs font-semibold text-slate-600">{provider.fields[field]}</span>
                    <input aria-label={provider.fields[field]} type={field === 'secret' ? 'password' : 'text'} autoComplete="off" maxLength={field === 'secret' ? 255 : 190} disabled={!canSave}
                      placeholder={(sameSaved?.[field] as string | null) ?? (field === 'region' ? 'sa-east-1' : '')} className={`${inputClass} font-mono`}
                      value={form[field]} onChange={(e) => setForm({ ...form, [field]: e.target.value.trim() })} />
                  </label>
                ))}
              </div>
              {sameSaved?.saved_at && <p className="text-xs text-slate-500">Guardadas el {momentOf(sameSaved.saved_at)}. Deja los campos vacíos para no cambiarlas.</p>}
            </div>
          )}
          <div className="flex flex-wrap gap-2">
            {canSave && (
              <button type="button" data-sms-save disabled={busy || (chosen === data.provider && !Object.values(form).some(Boolean))} onClick={save} className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors disabled:opacity-50">
                {busy ? 'Guardando...' : provider ? 'Guardar y conectar' : 'Guardar'}
              </button>
            )}
            {data.provider !== 'none' && (
              <button type="button" data-sms-test disabled={busy} onClick={test} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-semibold border border-slate-200 rounded-xl text-slate-700 hover:bg-slate-50 transition-colors">
                <CheckCircle2 size={15} /> Probar conexión
              </button>
            )}
          </div>
          {notice && <p data-sms-notice className="text-sm text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-lg px-3 py-2">{notice}</p>}
          <ErrorAlert message={error} />
          {data.log.length > 0 && <IntegrationLogList entries={data.log} title="Registro del SMS" />}
        </>
      )}
    </div>
  );
}
