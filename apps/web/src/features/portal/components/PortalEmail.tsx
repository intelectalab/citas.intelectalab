'use client';

import Button from '@/app/components/common/Button';
import { useState } from 'react';
import { Mail, ShieldCheck } from 'lucide-react';
import { api } from '@/lib/axios';
import { portalError } from '../portal';
import type { PortalSchemas } from '@/types/panel';

interface PortalEmailProps {
  email: string | null;
  verified: boolean;
  canVerify: boolean;
  onConfirmed: (email: string) => void;
}

const inputClass =
  'w-full text-sm border border-slate-200 rounded-xl px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800 bg-white';
const labelClass = 'block text-[11px] font-bold text-slate-500 uppercase tracking-wider mb-1.5';

export default function PortalEmail({ email, verified, canVerify, onConfirmed }: PortalEmailProps) {
  const [mode, setMode] = useState<'view' | 'change' | 'code'>('view');
  const [newEmail, setNewEmail] = useState('');
  const [password, setPassword] = useState('');
  const [challenge, setChallenge] = useState('');
  const [hint, setHint] = useState('');
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const send = async (target: string) => {
    try {
      setBusy(true);
      setError('');
      const res = await api.post<PortalSchemas['PortalEmailStart']>('/portal/email', { email: target, current_password: password || undefined });
      if (res.data.verified) {
        onConfirmed(target);
        setMode('view');
        return;
      }
      setChallenge(res.data.challenge ?? '');
      setHint(res.data.email_hint ?? target);
      setCode('');
      setMode('code');
    } catch (err) {
      setError(portalError(err, 'No se pudo enviar el código.'));
    } finally {
      setBusy(false);
    }
  };

  const confirm = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setBusy(true);
      setError('');
      const res = await api.post<PortalSchemas['PortalEmailConfirmed']>('/portal/email/confirm', { challenge, code });
      setPassword('');
      setNewEmail('');
      setMode('view');
      onConfirmed(res.data.email);
    } catch (err) {
      setError(portalError(err, 'No se pudo confirmar el código.'));
    } finally {
      setBusy(false);
    }
  };

  const cancel = () => {
    setMode('view');
    setError('');
    setPassword('');
  };

  return (
    <div data-row="email" data-verified={verified ? '1' : '0'}>
      <dt className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">Correo con el que ingresas</dt>
      <dd className="flex flex-wrap items-center gap-x-3 gap-y-1 font-semibold text-slate-800 break-all">
        <span className="flex items-center gap-1.5"><Mail size={14} className="text-slate-500 shrink-0" /> {email || 'Sin registrar'}</span>
        {email && verified && <span className="flex items-center gap-1 text-xs font-semibold text-emerald-700"><ShieldCheck size={13} /> Confirmado</span>}
        {email && !verified && <span className="text-xs font-semibold text-amber-700">Sin confirmar</span>}
        {canVerify && mode === 'view' && email && !verified && (
          <button type="button" data-action="verify-email" disabled={busy} onClick={() => send(email)} className="text-xs font-bold text-brand-accent hover:text-brand-ink disabled:opacity-50">
            Confirmar
          </button>
        )}
        {canVerify && mode === 'view' && (
          <button type="button" data-action="change-email" onClick={() => { setMode('change'); setError(''); }} className="text-xs font-bold text-brand-accent hover:text-brand-ink">
            Cambiar
          </button>
        )}
      </dd>

      {mode === 'change' && (
        <form className="space-y-3 pt-2" data-form="change-email" onSubmit={(e) => { e.preventDefault(); send(newEmail); }}>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label className={labelClass} htmlFor="portal-new-email">Correo nuevo</label>
              <input id="portal-new-email" type="email" required maxLength={190} autoComplete="email" className={inputClass} value={newEmail} onChange={(e) => setNewEmail(e.target.value)} />
            </div>
            <div>
              <label className={labelClass} htmlFor="portal-email-password">Tu contraseña</label>
              <input id="portal-email-password" type="password" required autoComplete="current-password" className={inputClass} value={password} onChange={(e) => setPassword(e.target.value)} />
            </div>
          </div>
          <p className="text-xs text-slate-500">Te enviaremos un código al correo nuevo. Tu correo no cambia hasta que lo escribas aquí.</p>
          <div className="flex items-center justify-end gap-3">
            <button type="button" onClick={cancel} className="px-4 py-2.5 text-sm font-bold text-slate-600 border border-slate-200 rounded-xl hover:bg-slate-50 transition-colors">Cancelar</button>
            <Button type="submit" disabled={busy} variant="primary">{busy ? 'Enviando...' : 'Enviar código'}</Button>
          </div>
        </form>
      )}

      {mode === 'code' && (
        <form className="space-y-3 pt-2" data-form="email-code" onSubmit={confirm}>
          <p className="text-sm text-slate-600">Te enviamos un código de 6 números a <strong>{hint}</strong>. Escríbelo aquí.</p>
          <div className="max-w-[12rem]">
            <label className={labelClass} htmlFor="portal-email-code">Código</label>
            <input id="portal-email-code" inputMode="numeric" autoComplete="one-time-code" required maxLength={12} className={inputClass} value={code} onChange={(e) => setCode(e.target.value)} />
          </div>
          <div className="flex items-center justify-end gap-3">
            <button type="button" onClick={cancel} className="px-4 py-2.5 text-sm font-bold text-slate-600 border border-slate-200 rounded-xl hover:bg-slate-50 transition-colors">Cancelar</button>
            <Button type="submit" disabled={busy} variant="primary">{busy ? 'Revisando...' : 'Confirmar'}</Button>
          </div>
        </form>
      )}

      {error && <p role="alert" className="mt-2 text-sm text-red-600 bg-red-50 border border-red-100 rounded-xl px-4 py-3">{error}</p>}
    </div>
  );
}
