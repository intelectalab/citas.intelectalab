'use client';

import { Lock, X } from 'lucide-react';
import React, { useEffect, useId, useRef, useState } from 'react';
import { useFocusTrap } from '@/hooks/useFocusTrap';
import { useReadOnly } from '@/hooks/useReadOnly';

const SUBMITS = 'button[type="submit"], input[type="submit"]';

interface FormDrawerProps {
  isOpen: boolean;
  onClose: () => void;
  title: string;
  subtitle?: string;
  icon?: React.ReactNode;
  children: React.ReactNode;
  maxWidth?: string;
  allowWhenReadOnly?: boolean;
}

export default function FormDrawer({ isOpen, onClose, title, subtitle, icon, children, maxWidth = 'max-w-xl', allowWhenReadOnly = false }: FormDrawerProps) {
  const panelRef = useRef<HTMLDivElement>(null);
  const titleId = useId();
  const reasonId = useId();
  const { readOnly, reason } = useReadOnly();
  const guard = readOnly && !allowWhenReadOnly;
  const [hasSubmit, setHasSubmit] = useState(false);
  const [nudged, setNudged] = useState(false);
  useFocusTrap(panelRef, isOpen, onClose);

  useEffect(() => {
    const panel = panelRef.current;
    if (!isOpen || !guard || !panel) return;
    const mark = () => {
      const buttons = Array.from(panel.querySelectorAll<HTMLElement>(SUBMITS));
      buttons.forEach((button) => {
        if (button.getAttribute('aria-disabled') !== 'true') button.setAttribute('aria-disabled', 'true');
        if (button.getAttribute('aria-describedby') !== reasonId) button.setAttribute('aria-describedby', reasonId);
      });
      setHasSubmit(buttons.length > 0);
    };
    mark();
    const observer = new MutationObserver(mark);
    observer.observe(panel, { childList: true, subtree: true });
    return () => observer.disconnect();
  }, [isOpen, guard, reasonId]);

  const block = (event: React.SyntheticEvent) => {
    event.preventDefault();
    event.stopPropagation();
    setNudged(true);
  };

  if (!isOpen) return null;

  return (
    <div className="fixed inset-0 z-50 overflow-hidden">
      <div 
        className="absolute inset-0 bg-slate-900/15 transition-opacity" 
        onClick={onClose}
      />

      <div className="absolute inset-y-0 right-0 max-w-full flex">
        <div ref={panelRef} role="dialog" aria-modal="true" aria-labelledby={titleId} tabIndex={-1} data-read-only={guard || undefined} onSubmitCapture={guard ? block : undefined} onClickCapture={guard ? (event) => { if ((event.target as HTMLElement).closest(SUBMITS)) block(event); } : undefined} className={`w-screen ${maxWidth} ${guard ? '[&_button[type=submit]]:opacity-55 [&_button[type=submit]]:cursor-not-allowed' : ''} focus:outline-none bg-white shadow-2xl border-l border-slate-200 flex flex-col transform transition-transform duration-300 ease-in-out`}>
          
          <div className="flex items-center justify-between gap-3 sm:gap-0 px-4 sm:px-6 py-4 sm:py-5 border-b border-slate-100 bg-slate-50/85">
            <div className="flex items-center gap-3">
              {icon && (
                <div className="p-2 bg-blue-50 text-brand-ink rounded-lg">
                  {icon}
                </div>
              )}
              <div>
                <h3 id={titleId} className="text-base font-bold text-slate-900">{title}</h3>
                {subtitle && <p className="text-xs text-slate-500">{subtitle}</p>}
              </div>
            </div>
            <button
              type="button"
              aria-label="Cerrar"
              onClick={onClose}
              className="text-slate-500 hover:text-slate-600 p-1.5 rounded-lg hover:bg-slate-100 transition-colors"
            >
              <X size={18} />
            </button>
          </div>

          {guard && hasSubmit && (
            <p id={reasonId} role="note" data-read-only-reason className={`flex items-start gap-2 px-4 sm:px-6 py-2.5 text-xs font-semibold leading-relaxed border-b transition-colors ${nudged ? 'bg-rose-100 text-rose-900 border-rose-200' : 'bg-rose-50 text-rose-800 border-rose-100'}`}>
              <Lock size={13} className="mt-0.5 shrink-0" aria-hidden="true" />
              {reason}
            </p>
          )}

          <div className="flex-1 overflow-y-auto p-4 sm:p-6">
            {children}
          </div>
        </div>
      </div>
    </div>
  );
}