'use client';

import { useEffect, useState } from 'react';
import { Download, Smartphone } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import Button from '@/app/components/common/Button';
import SectionTitle from '@/app/components/common/SectionTitle';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { apiError } from '@/features/appointments/appointments';
import type { PushState } from '@/features/microsite/types';
import { readPref, savePref } from './agendaCopy';
import { currentSubscription, isApple, isInstalled, pushSupported, turnOffPush, turnOnPush } from './push';
import { AGENDA_PREF_EVENT } from './useAgendaCopy';

type InstallEvent = Event & { prompt: () => Promise<unknown> };

export default function DeviceNotices() {
  const { user, can, hasModule } = useAuth();
  const [state, setState] = useState<PushState | null>(null);
  const [device, setDevice] = useState<{ supported: boolean; installed: boolean; apple: boolean; endpoint: string | null } | null>(null);
  const [offline, setOffline] = useState(false);
  const [install, setInstall] = useState<InstallEvent | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const id = user?.id ?? '';

  useEffect(() => {
    let alive = true;
    Promise.all([api.get<PushState>('/push'), currentSubscription()]).then(([res, subscription]) => {
      if (!alive) return;
      setState(res.data);
      setOffline(readPref(id) ?? res.data.offline.default);
      setDevice({ supported: pushSupported(), installed: isInstalled(), apple: isApple(), endpoint: subscription?.endpoint ?? null });
    }).catch(() => undefined);
    const ready = (event: Event) => { event.preventDefault(); setInstall(event as InstallEvent); };
    window.addEventListener('beforeinstallprompt', ready);
    return () => { alive = false; window.removeEventListener('beforeinstallprompt', ready); };
  }, [id]);

  if (!state || !device || state.support) return null;

  const run = async (call: () => Promise<string>) => {
    setBusy(true);
    setError('');
    setNotice('');
    try {
      setNotice(await call());
      const [res, subscription] = await Promise.all([api.get<PushState>('/push'), currentSubscription()]);
      setState(res.data);
      setDevice((current) => current && { ...current, endpoint: subscription?.endpoint ?? null });
    } catch (err) {
      setError(err instanceof Error && !('response' in err) ? err.message : apiError(err, 'No se pudo cambiar. Inténtalo otra vez.'));
    } finally {
      setBusy(false);
    }
  };

  const on = device.endpoint !== null;
  const canPush = device.supported && Boolean(state.public_key);
  const agenda = state.offline.allowed && can('agenda.view') && hasModule('agenda');

  return (
    <section className="space-y-4 rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs" data-device-notices>
      <SectionTitle><Smartphone className="h-4 w-4 text-brand-accent" /> En este dispositivo</SectionTitle>
      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />

      <div className="flex items-start justify-between gap-4">
        <div className="min-w-0">
          <b className="block text-sm text-slate-800">Recibir avisos aunque no estés en la página</b>
          <p className="text-xs text-slate-500">
            {canPush ? 'Llegan los mismos avisos que elegiste arriba. El texto puede verse con la pantalla bloqueada.'
              : device.apple ? 'En iPhone y iPad necesitas iOS 16.4 o superior y abrir CitasPro360 desde el ícono de tu pantalla de inicio.' : 'Este navegador no permite avisos.'}
          </p>
          {device.apple && !device.installed && <p className="mt-1 text-xs text-slate-600">Toca <b>Compartir</b>, elige <b>Agregar a inicio</b> y entra desde el ícono.</p>}
        </div>
        <Switch checked={on} disabled={!canPush || busy} label="Recibir avisos en este dispositivo" onChange={(value) => run(() => (value ? turnOnPush(state.public_key!) : turnOffPush()))} />
      </div>
      {on && <Button variant="secondary" type="button" disabled={busy} onClick={() => run(async () => (await api.post<{ message: string }>('/push/test', { endpoint: device.endpoint })).data.message)} data-push-test>Enviar un aviso de prueba</Button>}

      {agenda && (
        <div className="flex items-start justify-between gap-4 border-t border-slate-100 pt-4" data-offline-agenda>
          <div className="min-w-0">
            <b className="block text-sm text-slate-800">Agenda de hoy sin internet</b>
            <p className="text-xs text-slate-500">Guarda en este dispositivo la hora, el nombre y el servicio de las citas de hoy, solo para mirarlas. Se borra al cerrar sesión y al cambiar el día.</p>
            <p className="mt-1 text-xs text-amber-800">La copia no va cifrada: quien tenga este dispositivo desbloqueado puede leerla.{state.offline.sensitive ? ' En un negocio de salud conviene dejarla apagada.' : ''}</p>
            {!device.installed && <p className="mt-1 text-xs text-slate-600">Funciona solo con la app instalada en este dispositivo.</p>}
          </div>
          <Switch checked={offline} label="Agenda de hoy sin internet" onChange={(value) => { savePref(id, value); setOffline(value); window.dispatchEvent(new Event(AGENDA_PREF_EVENT)); }} />
        </div>
      )}

      {install && !device.installed && (
        <Button variant="secondary" type="button" onClick={() => { void install.prompt(); setInstall(null); }} className="inline-flex items-center gap-1.5" data-install-panel><Download size={15} /> Instalar la app en este dispositivo</Button>
      )}
    </section>
  );
}
