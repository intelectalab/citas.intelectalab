'use client';

import { cloneElement, isValidElement, useId, useRef, useState, type MouseEvent, type ReactElement, type ReactNode } from 'react';
import { Lock } from 'lucide-react';
import Floating from './Floating';
import { useAuth } from '@/hooks/useAuth';
import { isWritePermission, useReadOnly } from '@/hooks/useReadOnly';

export const noPermission = (what?: string) =>
  what
    ? `Tu cuenta no tiene permiso para ${what}. Pídeselo a quien administra tu empresa.`
    : 'Tu cuenta no tiene permiso para esto. Pídeselo a quien administra tu empresa.';

export const LOADING_ACCESS = 'Un momento: estamos cargando los permisos de tu cuenta.';

export function useCan(permission: string, what?: string) {
  const { can, user, loading } = useAuth();
  const { readOnly, reason: readOnlyReason } = useReadOnly();
  if (!can(permission)) return { allowed: false, reason: loading && !user ? LOADING_ACCESS : noPermission(what) };
  if (readOnly && isWritePermission(permission)) return { allowed: false, reason: readOnlyReason };
  return { allowed: true, reason: '' };
}

type Child = ReactElement<{ className?: string; onClick?: (event: MouseEvent) => void; disabled?: boolean; href?: string; 'aria-disabled'?: boolean; 'aria-describedby'?: string; tabIndex?: number }>;

interface LockedProps {
  reason: string;
  children: ReactNode;
  className?: string;
}

export function Locked({ reason, children, className = '' }: LockedProps) {
  const [open, setOpen] = useState(false);
  const anchor = useRef<HTMLSpanElement>(null);
  const id = useId();

  if (!isValidElement(children)) return <>{children}</>;
  const child = children as Child;

  const stop = (event: MouseEvent) => {
    event.preventDefault();
    event.stopPropagation();
    setOpen(true);
  };

  return (
    <span
      ref={anchor}
      className={`relative inline-flex ${className}`}
      data-locked
      onMouseEnter={() => setOpen(true)}
      onMouseLeave={() => setOpen(false)}
      onFocus={() => setOpen(true)}
      onBlur={() => setOpen(false)}
    >
      {cloneElement(child, {
        disabled: undefined,
        'aria-disabled': true,
        'aria-describedby': id,
        tabIndex: 0,
        onClick: stop,
        className: `${child.props.className ?? ''} opacity-55 cursor-not-allowed`,
      })}
      <Floating anchorRef={anchor} open={open} onClose={() => setOpen(false)} align="right" role="tooltip" className="w-64 bg-[#0F172A] text-[#FFFFFF] rounded-xl shadow-xl px-3.5 py-3">
        <span id={id} className="flex items-start gap-2 text-xs leading-relaxed" data-locked-reason>
          <Lock size={13} className="mt-0.5 shrink-0" aria-hidden="true" />
          {reason}
        </span>
      </Floating>
      {!open && <span id={id} className="sr-only">{reason}</span>}
    </span>
  );
}

interface CanProps {
  permission: string;
  what?: string;
  hide?: boolean;
  children: ReactNode;
  className?: string;
}

export default function Can({ permission, what, hide = false, children, className }: CanProps) {
  const { allowed, reason } = useCan(permission, what);
  if (allowed) return <>{children}</>;
  if (hide) return null;
  return <Locked reason={reason} className={className}>{children}</Locked>;
}
