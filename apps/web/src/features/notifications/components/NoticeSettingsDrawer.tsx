'use client';

import { useEffect, useState } from 'react';
import { SlidersHorizontal } from 'lucide-react';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Switch from '@/app/components/common/Switch';
import Button from '@/app/components/common/Button';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import type { AccesosSchemas } from '@/types/panel';

type NoticeSettings = AccesosSchemas['NoticeSettings'];

export default function NoticeSettingsDrawer({ isOpen, onClose }: { isOpen: boolean; onClose: () => void }) {
  const [settings, setSettings] = useState<NoticeSettings | null>(null);
  const [chosen, setChosen] = useState<Record<string, boolean | null>>({});
  const [mails, setMails] = useState<Record<string, boolean | null>>({});
  const [days, setDays] = useState<string>('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');

  useEffect(() => {
    if (!isOpen) return;
    setError('');
    setDone('');
    api.get<NoticeSettings>('/notifications/settings')
      .then((res) => {
        setSettings(res.data);
        setChosen(Object.fromEntries(res.data.categories.map((c) => [c.key, c.own ? c.on : null])));
        setMails(Object.fromEntries(res.data.categories.map((c) => [c.key, c.email_own ? c.email : null])));
        setDays(res.data.own_absence_days ? String(res.data.absence_days) : '');
      })
      .catch((err) => setError(apiError(err, 'No se pudo cargar qué avisos recibes.')));
  }, [isOpen]);

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setSaving(true);
      setError('');
      const res = await api.put<NoticeSettings & { message: string }>('/notifications/settings', {
        categories: chosen,
        emails: mails,
        absence_days: days === '' ? null : Number(days),
      });
      setSettings(res.data);
      setDone(res.data.message);
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <FormDrawer isOpen={isOpen} onClose={onClose} title="Qué avisos recibo" subtitle="Solo cambia tus avisos, no los de los demás" icon={<SlidersHorizontal size={18} />} allowWhenReadOnly>
      <form onSubmit={save} className="space-y-5" data-notice-settings>
        {error && <ErrorAlert message={error} />}
        {done && <SuccessAlert message={done} />}

        {settings && !settings.ready && <ErrorAlert message="Aún no se puede elegir: falta actualizar la base de datos." />}

        <div className="divide-y divide-slate-100 border border-slate-200 rounded-xl bg-white">
          {(settings?.categories ?? []).map((category) => {
            const value = chosen[category.key];
            const on = value === null || value === undefined ? category.default : value;
            const mailValue = mails[category.key];
            const mail = mailValue === null || mailValue === undefined ? category.email_default : mailValue;
            return (
              <div key={category.key} className="flex items-start justify-between gap-3 px-4 py-3" data-notice-category={category.key}>
                <div className="min-w-0">
                  <span className="block text-sm font-semibold text-slate-800">{category.label}</span>
                  <span className="block text-xs text-slate-500">{category.desc}</span>
                  {value !== null && value !== undefined && value !== category.default && (
                    <button type="button" onClick={() => setChosen((current) => ({ ...current, [category.key]: null }))} className="mt-1 text-[11px] font-semibold text-brand-accent hover:text-brand-ink">
                      Volver a lo que usa la empresa ({category.default ? 'encendido' : 'apagado'})
                    </button>
                  )}
                  {on && (
                    <label className="mt-2 flex items-center gap-2 text-xs text-slate-600" data-notice-email={category.key}>
                      <input
                        type="checkbox"
                        className="rounded border-slate-300 accent-brand cursor-pointer"
                        checked={mail}
                        disabled={!settings?.email_ready || !settings?.email_address}
                        onChange={(e) => setMails((current) => ({ ...current, [category.key]: e.target.checked === category.email_default ? null : e.target.checked }))}
                      />
                      También a mi correo
                    </label>
                  )}
                </div>
                <Switch checked={on} onChange={(next) => setChosen((current) => ({ ...current, [category.key]: next }))} label={category.label} />
              </div>
            );
          })}
        </div>

        <p className="text-xs text-slate-500">Los avisos de tu plan, de soporte y de reclamos llegan siempre.</p>

        {settings && (
          <p className="text-xs text-slate-500" data-notice-email-hint>
            {!settings.email_address
              ? 'Tu cuenta no tiene correo: los avisos solo llegan a la campana.'
              : !settings.email_ready
                ? 'El correo del sistema aún no está listo: por ahora los avisos solo llegan a la campana.'
                : `Lo que marques con «También a mi correo» llega además a ${settings.email_address}, aunque no tengas el sistema abierto.`}
          </p>
        )}

        {settings && (
          <div>
            <label className={labelClass} htmlFor="notice-absence-days">Avisarme las ausencias del equipo con (días de anticipación)</label>
            <input
              id="notice-absence-days"
              type="number"
              min={0}
              max={30}
              className={inputClass}
              value={days}
              placeholder={`Lo que usa la empresa: ${settings.company_absence_days}`}
              onChange={(e) => setDays(e.target.value)}
            />
            <span className="block text-xs text-slate-500 mt-1">Déjalo vacío para usar lo de la empresa. 0 = no avisarme.</span>
          </div>
        )}

        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="secondary" onClick={onClose}>Cerrar</Button>
          <Button variant="primary" type="submit" disabled={saving || !settings?.ready}>{saving ? 'Guardando...' : 'Guardar'}</Button>
        </div>
      </form>
    </FormDrawer>
  );
}
