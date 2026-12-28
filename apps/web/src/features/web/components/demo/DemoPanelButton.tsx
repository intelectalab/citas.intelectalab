'use client';

import { useState } from 'react';
import type { SitioSchemas } from '@/types/panel';
import { api } from '@/lib/axios';
import { endDemo, startDemo } from '@/lib/session';
import TurnstileBox from '@/app/components/common/TurnstileBox';
import { apiError } from '@/features/appointments/appointments';

export default function DemoPanelButton({ rubro, minutes, captchaKey }: { rubro: string; minutes: number; captchaKey: string | null }) {
  const [asking, setAsking] = useState(false);
  const [token, setToken] = useState('');
  const [round, setRound] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const open = async () => {
    if (captchaKey && !asking) {
      setAsking(true);
      return;
    }
    try {
      setBusy(true);
      setError('');
      endDemo();
      const res = await api.post<SitioSchemas['DemoPanelAccess']>('/web/demo/panel', { rubro, ...(token ? { turnstile_token: token } : {}) });
      if (!startDemo(res.data.token, rubro)) {
        setError('Tu navegador no deja guardar la prueba. Revisa si tienes bloqueado el almacenamiento del sitio.');
        setBusy(false);
        return;
      }
      window.location.assign('/home');
    } catch (err) {
      setError(apiError(err, 'No se pudo abrir el panel de ejemplo. Inténtalo otra vez.'));
      setToken('');
      setRound((value) => value + 1);
      setBusy(false);
    }
  };

  return (
    <div className="space-y-3">
      {asking && captchaKey && <TurnstileBox siteKey={captchaKey} onToken={setToken} resetKey={round} />}
      <button type="button" disabled={busy || (asking && !token)} onClick={() => void open()} data-cta="demo-panel" className="inline-flex min-h-12 items-center rounded-lg bg-[var(--a)] px-5 font-semibold text-[var(--at)] cursor-pointer disabled:opacity-60 disabled:cursor-default">{busy ? 'Preparando tu panel…' : asking ? 'Entrar al panel' : 'Abrir el panel'}</button>
      <p className="text-[15px]">Dura {minutes} minutos y es solo para ti. No pide correo ni tarjeta.</p>
      {error && <p role="alert" className="rounded-lg bg-white px-3 py-2 text-[15px] font-semibold text-red-700">{error}</p>}
    </div>
  );
}
