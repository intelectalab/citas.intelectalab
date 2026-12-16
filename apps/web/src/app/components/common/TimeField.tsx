'use client';

import { useEffect, useId, useRef, useState, type KeyboardEvent, type MouseEvent } from 'react';
import { Clock } from 'lucide-react';
import Floating from './Floating';
import { parseTypedTime, TYPED_TIME_KEYS } from '@/lib/typedDateTime';

interface TimeFieldProps {
  value: string;
  onChange: (value: string) => void;
  id?: string;
  ariaLabel?: string;
  placeholder?: string;
  step?: number;
  required?: boolean;
  disabled?: boolean;
  clearable?: boolean;
  size?: 'field' | 'compact';
  className?: string;
}

const pad = (n: number) => String(n).padStart(2, '0');
const HOURS = Array.from({ length: 24 }, (_, i) => pad(i));

export default function TimeField({
  value,
  onChange,
  id,
  ariaLabel,
  placeholder = '--:--',
  step = 5,
  required = false,
  disabled = false,
  clearable,
  size = 'field',
  className = '',
}: TimeFieldProps) {
  const triggerRef = useRef<HTMLButtonElement>(null);
  const hoursRef = useRef<HTMLDivElement>(null);
  const minutesRef = useRef<HTMLDivElement>(null);
  const focusOnOpen = useRef(false);
  const hintId = useId();
  const [open, setOpen] = useState(false);
  const [typed, setTyped] = useState<string | null>(null);
  const [problem, setProblem] = useState('');

  const current = /^\d{2}:\d{2}/.test(value) ? value.slice(0, 5) : '';
  const hour = current ? current.slice(0, 2) : '';
  const minute = current ? current.slice(3, 5) : '';
  const canClear = clearable ?? !required;

  const minutes = Array.from({ length: Math.ceil(60 / step) }, (_, i) => pad(i * step));
  if (minute && !minutes.includes(minute)) minutes.push(minute);
  minutes.sort();

  const hourStop = hour || pad(new Date().getHours());
  const minuteStop = minute || minutes[0];

  useEffect(() => {
    if (!open) return;
    [hoursRef.current, minutesRef.current].forEach((column) => {
      const selected = column?.querySelector<HTMLElement>('[aria-selected="true"]') ?? column?.querySelector<HTMLElement>('[tabindex="0"]');
      if (column && selected) column.scrollTop = selected.offsetTop - column.clientHeight / 2 + selected.clientHeight / 2;
    });
    if (focusOnOpen.current) {
      focusOnOpen.current = false;
      hoursRef.current?.querySelector<HTMLElement>('[tabindex="0"]')?.focus({ preventScroll: true });
    }
  }, [open]);

  const show = (keyboard: boolean) => {
    focusOnOpen.current = keyboard;
    setOpen(true);
  };

  const toggle = (event: MouseEvent) => {
    if (disabled) return;
    if (document.activeElement !== triggerRef.current) triggerRef.current?.focus({ preventScroll: true });
    if (open) setOpen(false);
    else show(event.detail === 0);
  };

  const commitTyped = (text: string, quiet = false) => {
    const time = parseTypedTime(text);
    if (time) {
      onChange(time);
      setTyped(null);
      setProblem('');
      setOpen(false);
      return;
    }
    if (quiet) {
      setTyped(null);
      setProblem('');
    } else {
      setProblem('Hora no válida. Escríbela como 10:30 o 1030.');
    }
  };

  const onTriggerKey = (event: KeyboardEvent<HTMLButtonElement>) => {
    if (disabled || event.ctrlKey || event.metaKey || event.altKey) return;
    if (TYPED_TIME_KEYS.test(event.key)) {
      event.preventDefault();
      setTyped((text) => `${text ?? ''}${event.key}`.slice(0, 5));
      setProblem('');
      return;
    }
    if (typed !== null) {
      if (event.key === 'Backspace') {
        event.preventDefault();
        setTyped(typed.length > 1 ? typed.slice(0, -1) : null);
        setProblem('');
      } else if (event.key === 'Enter') {
        event.preventDefault();
        commitTyped(typed);
      } else if (event.key === 'Escape') {
        event.preventDefault();
        setTyped(null);
        setProblem('');
      }
      return;
    }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (!open) show(true);
      else hoursRef.current?.querySelector<HTMLElement>('[tabindex="0"]')?.focus();
    }
  };

  const focusColumn = (column: HTMLDivElement | null) => column?.querySelector<HTMLElement>('[tabindex="0"]')?.focus();

  const onListKey = (event: KeyboardEvent<HTMLDivElement>, column: 'hours' | 'minutes') => {
    const options = Array.from(event.currentTarget.querySelectorAll<HTMLElement>('[role="option"]'));
    const index = options.indexOf(document.activeElement as HTMLElement);
    const go = (next: number) => {
      event.preventDefault();
      options[Math.max(0, Math.min(options.length - 1, next))]?.focus();
    };
    if (event.key === 'ArrowDown') go(index + 1);
    else if (event.key === 'ArrowUp') go(index - 1);
    else if (event.key === 'Home') go(0);
    else if (event.key === 'End') go(options.length - 1);
    else if (event.key === 'PageDown') go(index + 6);
    else if (event.key === 'PageUp') go(index - 6);
    else if (event.key === 'ArrowRight' && column === 'hours') {
      event.preventDefault();
      focusColumn(minutesRef.current);
    } else if (event.key === 'ArrowLeft' && column === 'minutes') {
      event.preventDefault();
      focusColumn(hoursRef.current);
    } else if (event.key === 'Escape') {
      triggerRef.current?.focus({ preventScroll: true });
    }
  };

  const optionClass = (selected: boolean) =>
    `w-full px-3 py-1.5 text-sm text-center rounded-md transition-colors ${
      selected ? 'bg-brand text-white font-semibold' : 'text-slate-700 hover:bg-slate-100'
    }`;

  return (
    <div className={`relative ${className || (size === 'compact' ? 'w-24' : 'w-full')}`}>
      <button
        ref={triggerRef}
        id={id}
        type="button"
        data-time-field
        aria-haspopup="dialog"
        aria-expanded={open}
        aria-label={ariaLabel}
        aria-describedby={hintId}
        aria-invalid={problem ? true : undefined}
        disabled={disabled}
        onClick={toggle}
        onKeyDown={onTriggerKey}
        onBlur={() => typed !== null && commitTyped(typed, true)}
        className={`w-full flex items-center justify-between gap-2 text-sm border rounded-lg text-left transition-all select-none ${
          size === 'compact' ? 'px-2.5 py-2' : 'px-3.5 py-2.5'
        } ${disabled ? 'bg-slate-50 text-slate-600 cursor-not-allowed' : 'bg-white cursor-pointer'} ${
          open ? 'border-brand ring-2 ring-brand/20' : problem ? 'border-rose-400 ring-2 ring-rose-100' : 'border-slate-200 hover:border-slate-300'
        }`}
      >
        <span data-time-typed={typed !== null || undefined} className={`tabular-nums ${typed !== null || current ? 'text-slate-800' : 'text-slate-500'}`}>{typed ?? (current || placeholder)}</span>
        <Clock size={15} className="text-slate-500 shrink-0" aria-hidden="true" />
      </button>

      <span id={hintId} className="sr-only">
        {current ? `Hora elegida: ${current}. ` : ''}Escribe la hora, por ejemplo 10:30 o 1030, y pulsa Enter, o pulsa la flecha hacia abajo para elegirla de la lista.
      </span>
      <span role="status" aria-live="polite" className="sr-only" data-time-problem>{problem}</span>

      {required && (
        <input
          tabIndex={-1}
          aria-hidden="true"
          required
          value={current}
          onChange={() => {}}
          className="absolute bottom-0 left-1/2 w-px h-px opacity-0 pointer-events-none"
        />
      )}

      <Floating
        anchorRef={triggerRef}
        open={open}
        onClose={() => setOpen(false)}
        role="dialog"
        ariaLabel={ariaLabel ? `Elegir hora: ${ariaLabel}` : 'Elegir hora'}
        className="w-44 bg-white border border-slate-200 rounded-xl shadow-xl overflow-hidden animate-in fade-in duration-150 flex flex-col"
      >
        <div className="grid grid-cols-2 px-2 pt-2 text-center text-[11px] font-medium text-slate-500" aria-hidden="true">
          <span>Hora</span>
          <span>Minutos</span>
        </div>

        <div className="grid grid-cols-2 gap-1 p-2 min-h-0">
          <div ref={hoursRef} role="listbox" aria-label="Hora" data-time-hours onKeyDown={(event) => onListKey(event, 'hours')} className="relative max-h-52 overflow-y-auto select-scroll space-y-0.5">
            {HOURS.map((option) => (
              <button
                key={option}
                type="button"
                role="option"
                aria-selected={option === hour}
                tabIndex={option === hourStop ? 0 : -1}
                data-hour={option}
                onClick={(event) => {
                  onChange(`${option}:${minute || '00'}`);
                  if (event.detail === 0) focusColumn(minutesRef.current);
                }}
                className={optionClass(option === hour)}
              >
                {option}
              </button>
            ))}
          </div>

          <div ref={minutesRef} role="listbox" aria-label="Minutos" data-time-minutes onKeyDown={(event) => onListKey(event, 'minutes')} className="relative max-h-52 overflow-y-auto select-scroll space-y-0.5">
            {minutes.map((option) => (
              <button
                key={option}
                type="button"
                role="option"
                aria-selected={option === minute}
                tabIndex={option === minuteStop ? 0 : -1}
                data-minute={option}
                onClick={() => { onChange(`${hour || '00'}:${option}`); setOpen(false); triggerRef.current?.focus({ preventScroll: true }); }}
                className={optionClass(option === minute)}
              >
                {option}
              </button>
            ))}
          </div>
        </div>

        {canClear && current && (
          <div className="px-3 py-2 border-t border-slate-100 text-right">
            <button type="button" data-time-clear onClick={() => { onChange(''); setOpen(false); triggerRef.current?.focus({ preventScroll: true }); }} className="text-xs font-medium text-slate-500 hover:text-red-600 transition-colors">
              Quitar hora
            </button>
          </div>
        )}
      </Floating>
    </div>
  );
}
