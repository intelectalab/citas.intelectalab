'use client';

import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useCallback, useEffect, useRef, useState } from 'react';
import { CheckCircle2, Circle, CreditCard, ExternalLink, KeyRound, MessageCircle, Send } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import type { CanalesSchemas } from '@/types/panel';
import { loadFacebook, openSignup, type SignupSession } from '../embeddedSignup';

type State = CanalesSchemas['WhatsAppConnectionState'];
type Sdk = Awaited<ReturnType<typeof loadFacebook>>;

const TONES: Record<State['state'], string> = {
  disconnected: 'bg-slate-50 text-slate-700 border-slate-200',
  connected: 'bg-emerald-50 text-emerald-800 border-emerald-200',
  needs_card: 'bg-amber-50 text-amber-900 border-amber-200',
  ready: 'bg-emerald-50 text-emerald-800 border-emerald-200',
  error: 'bg-rose-50 text-rose-800 border-rose-200',
};

const POLL_EVERY = 5000;
const POLL_TIMES = 36;

const primary = 'flex items-center justify-center gap-1.5 px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors disabled:opacity-50';
const secondary = 'flex items-center justify-center gap-1.5 px-4 py-2.5 text-sm font-semibold border border-slate-200 rounded-xl text-slate-700 hover:bg-slate-50 disabled:opacity-50';

export default function WhatsAppConnection({ canSave, version, onChange }: { canSave: boolean; version: string; onChange: () => void }) {
  const [data, setData] = useState<State | null>(null);
  const [drawer, setDrawer] = useState<'connect' | 'pin' | 'test' | null>(null);
  const [session, setSession] = useState<SignupSession | null>(null);
  const [sdk, setSdk] = useState<Sdk | null>(null);
  const [pin, setPin] = useState('');
  const [phone, setPhone] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const polls = useRef(0);

  const load = useCallback(() => api.get<State>('/integrations/whatsapp/state').then((res) => setData(res.data)).catch((err) => setError(apiError(err, 'No se pudo ver el estado de WhatsApp.'))), []);

  useEffect(() => { load(); }, [load, version]);

  const waiting = data?.test_waiting ?? false;

  useEffect(() => {
    if (!waiting) return;
    polls.current = 0;
    const timer = setInterval(() => {
      polls.current += 1;
      if (polls.current > POLL_TIMES) clearInterval(timer);
      else load();
    }, POLL_EVERY);
    return () => clearInterval(timer);
  }, [waiting, load]);

  if (!data || (!data.available && data.state === 'disconnected' && !data.display_phone)) return null;

  const close = () => { setDrawer(null); setError(''); setPin(''); };

  const prepare = async () => {
    setDrawer('connect');
    setError('');
    setNotice('');
    setSession(null);
    setSdk(null);
    try {
      const res = await api.get<SignupSession>('/integrations/whatsapp/signup');
      setSdk(await loadFacebook(res.data));
      setSession(res.data);
    } catch (err) {
      setError(apiError(err, err instanceof Error && !('response' in err) ? err.message : 'No se pudo preparar la conexión.'));
    }
  };

  const settle = (next: State) => {
    setData(next);
    if (next.needs_pin) {
      setDrawer('pin');
      return;
    }
    setDrawer(null);
    setNotice('Tu WhatsApp quedó conectado. Ahora registra tu tarjeta en Meta y envía una prueba.');
    onChange();
  };

  const connect = async () => {
    if (!sdk || !session) return;
    setBusy(true);
    setError('');
    let answer: Awaited<ReturnType<typeof openSignup>>;
    try {
      answer = await openSignup(sdk, session);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'No se pudo abrir la ventana de Meta.');
      setBusy(false);
      return;
    }
    try {
      settle((await api.post<State>('/integrations/whatsapp/signup', { ...answer, state: session.state })).data);
    } catch (err) {
      const message = apiError(err, 'No se pudo terminar la conexión.');
      await prepare();
      setError(message);
    } finally {
      setBusy(false);
    }
  };

  const sendPin = async () => {
    try {
      setBusy(true);
      setError('');
      settle((await api.post<State>('/integrations/whatsapp/pin', { pin })).data);
      setPin('');
    } catch (err) {
      setError(apiError(err, 'No se pudo comprobar el PIN.'));
    } finally {
      setBusy(false);
    }
  };

  const sendTest = async () => {
    try {
      setBusy(true);
      setError('');
      const res = await api.post<CanalesSchemas['WhatsAppResult']>('/messaging/whatsapp/test', { to: phone });
      await load();
      if (res.data.ok) {
        setDrawer(null);
        setNotice('Prueba enviada. Cuando llegue a tu celular, aquí aparecerá «Listo».');
      } else {
        setError(res.data.message ?? 'La prueba no salió.');
      }
    } catch (err) {
      setError(apiError(err, 'La prueba no salió.'));
    } finally {
      setBusy(false);
    }
  };

  const off = data.state === 'disconnected';
  const embedded = data.connection === 'embedded' && !off;

  return (
    <div className="space-y-4" data-wa-connection={data.state}>
      {data.connection === 'embedded' && (
        <div className={`rounded-xl border px-4 py-3 ${TONES[data.state]}`} role="status">
          <span className="block text-sm font-bold">{data.label}{data.display_phone ? ` · ${data.display_phone}` : ''}</span>
          <span className="block text-sm mt-0.5">{data.message}</span>
        </div>
      )}

      {data.needs_pin && canSave && (
        <button type="button" data-wa-pin onClick={() => { setDrawer('pin'); setError(''); }} className={secondary}><KeyRound size={14} /> Escribir el PIN de {data.pin_phone || 'mi número'}</button>
      )}

      {(data.available || embedded || data.state === 'needs_card') && (
        <ol className="rounded-xl border border-slate-200 divide-y divide-slate-100" data-wa-steps>
          {data.steps.map((step) => (
            <li key={step.key} className="flex flex-col sm:flex-row sm:items-center gap-3 px-4 py-3" data-wa-step={step.key} data-done={step.done}>
              <span className="flex items-start gap-3 flex-1">
                {step.done ? <CheckCircle2 size={18} className="mt-0.5 shrink-0 text-emerald-600" aria-hidden="true" /> : <Circle size={18} className="mt-0.5 shrink-0 text-slate-500" aria-hidden="true" />}
                <span>
                  <span className="block text-sm font-bold text-brand-ink">{step.label}{step.done && <span className="sr-only"> (hecho)</span>}</span>
                  <span className="block text-xs text-slate-500 mt-0.5">{step.hint}</span>
                </span>
              </span>
              {canSave && step.key === 'connect' && data.available && (
                <button type="button" data-wa-connect onClick={prepare} className={off ? primary : secondary}><MessageCircle size={14} /> {off ? 'Conectar mi WhatsApp' : 'Volver a conectar'}</button>
              )}
              {step.key === 'card' && !off && !step.done && (
                <a href={data.card_url} target="_blank" rel="noopener noreferrer" data-wa-card className={secondary}><CreditCard size={14} /> Registrar mi tarjeta en Meta <ExternalLink size={12} /></a>
              )}
              {canSave && step.key === 'test' && !off && (
                <button type="button" data-wa-test onClick={() => { setDrawer('test'); setError(''); }} className={secondary}><Send size={14} /> Enviar prueba</button>
              )}
            </li>
          ))}
        </ol>
      )}

      <SuccessAlert message={notice} />
      {!drawer && <ErrorAlert message={error} />}

      <FormDrawer isOpen={drawer === 'connect'} onClose={close} title="Conectar mi WhatsApp" subtitle="Se abre una ventana de Meta" icon={<MessageCircle size={18} />}>
        <div className="space-y-4">
          <p className="text-sm text-slate-600">Ten a la mano:</p>
          <ul className="list-disc pl-5 space-y-1.5 text-sm text-slate-600">
            <li>Tu usuario y contraseña de Facebook.</li>
            <li>El celular del número que vas a conectar, para recibir el código.</li>
            <li>El nombre y la dirección de tu negocio.</li>
          </ul>
          <p className="text-sm text-slate-600">{session?.coexistence ? 'Si ya usas ese número en la app WhatsApp Business, puedes elegir seguir usándola en tu celular.' : 'Usa un número que no esté activo en la app de WhatsApp. Si lo está, bórralo ahí primero: guarda antes una copia de tus conversaciones.'}</p>
          <p className="text-xs text-slate-500">Si cierras la ventana antes de terminar, no cambia nada.</p>
          <ErrorAlert message={error} />
          <div className="flex justify-end gap-2 pt-2">
            <button type="button" onClick={close} className="px-4 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-100 rounded-xl">Cancelar</button>
            {error && !session
              ? <button type="button" data-wa-retry onClick={prepare} className={primary}>Reintentar</button>
              : <button type="button" data-wa-continue disabled={busy || !session} onClick={connect} className={primary}>{busy ? 'Conectando...' : session ? 'Continuar con Facebook' : 'Preparando...'}</button>}
          </div>
        </div>
      </FormDrawer>

      <FormDrawer isOpen={drawer === 'pin'} onClose={close} title="Escribe el PIN de tu número" subtitle={data.pin_phone ?? undefined} icon={<KeyRound size={18} />}>
        <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); sendPin(); }}>
          <p className="text-sm text-slate-600">Tu número ya tenía la verificación en dos pasos. Escribe ese PIN de 6 números para terminar. Lo encuentras o lo cambias en WhatsApp → Ajustes → Cuenta → Verificación en dos pasos.</p>
          <label className="block space-y-1">
            <span className={labelClass}>PIN</span>
            <input aria-label="PIN de 6 números" inputMode="numeric" autoComplete="off" maxLength={6} className={`${inputClass} font-mono`} value={pin} onChange={(e) => setPin(e.target.value.replace(/\D/g, ''))} />
          </label>
          <ErrorAlert message={error} />
          <div className="flex justify-end"><button type="submit" disabled={busy || pin.length !== 6} className={primary}>{busy ? 'Comprobando...' : 'Terminar la conexión'}</button></div>
        </form>
      </FormDrawer>

      <FormDrawer isOpen={drawer === 'test'} onClose={close} title="Enviar un mensaje de prueba" subtitle="Llega a tu celular con un texto de ejemplo de Meta" icon={<Send size={18} />}>
        <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); sendTest(); }}>
          <label className="block space-y-1">
            <span className={labelClass}>Tu celular</span>
            <input aria-label="Celular para recibir la prueba" inputMode="tel" maxLength={30} className={inputClass} placeholder="987 654 321" value={phone} onChange={(e) => setPhone(e.target.value)} />
          </label>
          <p className="text-xs text-slate-500">Usa un número distinto al que conectaste.</p>
          <ErrorAlert message={error} />
          <div className="flex justify-end"><button type="submit" disabled={busy || phone.replace(/\D/g, '').length < 7} className={primary}>{busy ? 'Enviando...' : 'Enviar prueba'}</button></div>
        </form>
      </FormDrawer>
    </div>
  );
}
