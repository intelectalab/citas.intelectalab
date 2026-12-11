'use client';

import Badge from '@/app/components/common/Badge';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { useState } from 'react';
import { KeyRound } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import Switch from '@/app/components/common/Switch';
import { AppModal } from '@/app/components/ui/modals/AppModal';

import type { ClientesSchemas } from '@/types/panel';
export type PortalAccess = ClientesSchemas['PortalAccess'];
type Privacy = ClientesSchemas['CustomerShow']['privacy'];

interface CustomerPortalAccessProps {
  customer: { id: string; first_name: string; email?: string | null; portal_access?: PortalAccess; email_verified_at?: string | null };
  privacy?: Privacy;
  clientWord: string;
  onChanged: () => void;
}

const STATES: Record<PortalAccess, { label: string; badge: string }> = {
  active: { label: 'Activo', badge: 'bg-emerald-50 text-emerald-700' },
  pending: { label: 'Aún no ingresa', badge: 'bg-sky-50 text-sky-700' },
  invited: { label: 'Enlace enviado', badge: 'bg-sky-50 text-sky-700' },
  not_invited: { label: 'Sin enlace', badge: 'bg-slate-100 text-slate-600' },
  disabled: { label: 'Apagado', badge: 'bg-slate-100 text-slate-600' },
  no_email: { label: 'Falta su correo', badge: 'bg-amber-50 text-amber-700' },
  no_document: { label: 'Falta su documento', badge: 'bg-amber-50 text-amber-700' },
};

const longDate = (value: string) => new Date(value).toLocaleDateString('es-PE', { day: 'numeric', month: 'long', year: 'numeric' });

export default function CustomerPortalAccess({ customer, privacy, clientWord, onChanged }: CustomerPortalAccessProps) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [confirmReset, setConfirmReset] = useState(false);
  const { can } = useAuth();
  const canEdit = can('customers.edit');

  const access: PortalAccess = customer.portal_access ?? 'no_email';
  const byLink = access === 'invited' || access === 'not_invited';
  const hasAccess = access === 'active' || access === 'pending' || access === 'disabled' || byLink;
  const word = clientWord.toLowerCase();

  const run = async (request: () => Promise<{ data?: { message?: string } } | unknown>, done: string, fromServer = false) => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = (await request()) as { data?: { message?: string } } | undefined;
      setNotice(fromServer && res?.data?.message ? res.data.message : done);
      onChanged();
    } catch (err: any) {
      setError(err?.response?.data?.message || 'No se pudo completar.');
    } finally {
      setBusy(false);
      setConfirmReset(false);
    }
  };

  const toggle = (enabled: boolean) =>
    run(() => api.put(`/customers/${customer.id}/portal-access`, { enabled }), enabled ? 'Acceso encendido.' : 'Acceso apagado. Sus sesiones abiertas se cerraron.');

  const reset = () =>
    run(() => api.post(`/customers/${customer.id}/portal-access/reset`), 'Listo.', true);

  const explanation: Record<PortalAccess, string> = {
    active: `Ingresa con ${customer.email} y la contraseña que eligió.`,
    pending: `Puede ingresar con ${customer.email}. Su contraseña es su número de documento; al entrar tendrá que crear la suya.`,
    invited: `Le enviamos a ${customer.email} un enlace para crear su contraseña. Si no le llegó, revisen que el correo esté bien escrito o envíenlo otra vez.`,
    not_invited: `Para que entre a su portal, envíale un enlace a ${customer.email}: con él crea su contraseña y confirma que el correo es suyo. También puede pedirlo en «¿Olvidaste tu contraseña?».`,
    disabled: `No puede ingresar. Enciéndelo para que vuelva a entrar con ${customer.email}.`,
    no_email: `Registra su correo para que pueda ingresar a su portal.`,
    no_document: `Registra su número de documento: será su contraseña la primera vez que ingrese.`,
  };

  return (
    <div className="pt-4 border-t border-slate-100 space-y-3" data-card="portal-access" data-access={access}>
      <div className="flex items-center justify-between gap-3">
        <span className="flex items-center gap-1.5 text-[11px] font-bold text-slate-500 uppercase tracking-wider">
          <KeyRound size={13} /> Acceso al portal
        </span>
        <Badge tone={STATES[access].badge} nowrap>{STATES[access].label}</Badge>
      </div>

      <p className="text-sm text-slate-600 leading-relaxed">{explanation[access]}</p>

      {customer.email && (
        <p className="text-xs text-slate-500" data-row="email-verified">
          {customer.email_verified_at ? `Correo confirmado el ${longDate(customer.email_verified_at)}.` : 'Correo sin confirmar: se confirma cuando usa el enlace o el código que le llega.'}
        </p>
      )}

      {privacy && (
        <p className="text-xs text-slate-500" data-row="privacy" data-pending={privacy.pending ? '1' : '0'}>
          {privacy.accepted_at
            ? privacy.pending
              ? `Aceptó la política de privacidad el ${longDate(privacy.accepted_at)}, pero la política cambió después: se le pedirá otra vez al entrar al portal.`
              : `Aceptó la política de privacidad el ${longDate(privacy.accepted_at)}.`
            : 'Aún no acepta la política de privacidad: se le pedirá al entrar al portal.'}
        </p>
      )}

      {hasAccess && canEdit && (
        <div className="flex items-center justify-between gap-3">
          <label className="flex items-center gap-3 cursor-pointer">
            <Switch checked={access !== 'disabled'} onChange={toggle} disabled={busy} label={`Acceso de ${customer.first_name} al portal`} />
            <span className="text-sm font-semibold text-slate-700">{access === 'disabled' ? 'Apagado' : 'Encendido'}</span>
          </label>

          {byLink && (
            <button
              type="button"
              data-action="send-portal-link"
              disabled={busy}
              onClick={reset}
              className="text-xs font-bold text-brand-accent hover:text-brand-ink transition-colors disabled:opacity-50"
            >
              {access === 'invited' ? 'Enviar otra vez' : 'Enviar enlace'}
            </button>
          )}

          {access === 'active' && (
            <button
              type="button"
              data-action="reset-portal"
              disabled={busy}
              onClick={() => setConfirmReset(true)}
              className="text-xs font-bold text-brand-accent hover:text-brand-ink transition-colors disabled:opacity-50"
            >
              Olvidó su contraseña
            </button>
          )}
        </div>
      )}

      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      <AppModal
        isOpen={confirmReset}
        title="Restablecer su contraseña"
        message={`Si la empresa usa el enlace por correo, le enviaremos a ${customer.email} un enlace para crear una contraseña nueva. Si no, su contraseña volverá a ser su número de documento y se cerrarán sus sesiones abiertas. Al ingresar, el ${word} tendrá que crear una nueva.`}
        confirmText="Sí, restablecer"
        cancelText="Cancelar"
        isLoading={busy}
        onConfirm={reset}
        onClose={() => setConfirmReset(false)}
      />
    </div>
  );
}
