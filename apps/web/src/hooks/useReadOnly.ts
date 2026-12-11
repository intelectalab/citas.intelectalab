'use client';

import { useAuth } from '@/hooks/useAuth';

export const READ_ONLY_STATES = ['locked', 'none'];

export const READ_ONLY_REASON =
  'Tu empresa está en solo lectura porque el plan no está pagado: puedes ver y exportar tus datos, pero no agendar, vender ni cambiar nada. El administrador puede pagarlo en Mi empresa → Plan.';

const WRITE_ACTIONS = new Set(['create', 'edit', 'delete', 'import', 'cancel', 'confirm', 'manage', 'rules']);
const OPEN_MODULES = new Set(['billing', 'account', 'support', 'complaints', 'notifications']);

export const isWritePermission = (permission: string) =>
  permission.split('|').every((name) => {
    const parts = name.split('.');
    return parts.length > 1 && !OPEN_MODULES.has(parts[0]) && WRITE_ACTIONS.has(parts[parts.length - 1]);
  });

export function useReadOnly() {
  const { user } = useAuth();
  const billing = user?.tenant?.billing;
  const readOnly = Boolean(billing && READ_ONLY_STATES.includes(billing.state));
  return { readOnly, reason: readOnly ? billing?.message || READ_ONLY_REASON : '' };
}
