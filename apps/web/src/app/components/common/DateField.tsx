'use client';

import { useEffect, useId, useRef, useState, type KeyboardEvent, type MouseEvent } from 'react';
import { CalendarDays, ChevronLeft, ChevronRight } from 'lucide-react';
import Floating from './Floating';
import MonthDays, { monthGrid } from './MonthDays';
import { formatDay, fromISO, toISO, todayISO } from '@/app/components/ui/table/dateFilters';
import { parseTypedDate, shiftISO, TYPED_DATE_KEYS } from '@/lib/typedDateTime';

interface DateFieldProps {
  value: string;
  onChange: (value: string) => void;
  id?: string;
  ariaLabel?: string;
  placeholder?: string;
  min?: string;
  max?: string;
  required?: boolean;
  disabled?: boolean;
  clearable?: boolean;
  size?: 'field' | 'compact';
  rounded?: 'lg' | 'xl';
  align?: 'left' | 'right';
  className?: string;
}

const MONTHS = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
const YEARS_PER_PAGE = 12;


const longDay = (iso: string) => fromISO(iso).toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

export default function DateField({
  value,
  onChange,
  id,
  ariaLabel,
  placeholder = 'Elige una fecha',
  min,
  max,
  required = false,
  disabled = false,
  clearable,
  size = 'field',
  rounded = 'lg',
  align = 'left',
  className = '',
}: DateFieldProps) {
  const triggerRef = useRef<HTMLButtonElement>(null);
  const daysRef = useRef<HTMLDivElement>(null);
  const focusDay = useRef(false);
  const hintId = useId();
  const [open, setOpen] = useState(false);
  const [view, setView] = useState<'days' | 'months' | 'years'>('days');
  const [cursor, setCursor] = useState(() => new Date());
  const [active, setActive] = useState('');
  const [typed, setTyped] = useState<string | null>(null);
  const [problem, setProblem] = useState('');

  const today = todayISO();
  const canClear = clearable ?? !required;
  const allowed = (iso: string) => (!min || iso >= min) && (!max || iso <= max);
  const start = () => value || (min && min > today ? min : max && max < today ? max : today);

  const show = (keyboard: boolean) => {
    const iso = start();
    setView('days');
    setCursor(fromISO(iso));
    setActive(iso);
    focusDay.current = keyboard;
    setOpen(true);
  };

  const toggle = (event: MouseEvent) => {
    if (disabled) return;
    if (document.activeElement !== triggerRef.current) triggerRef.current?.focus({ preventScroll: true });
    if (open) setOpen(false);
    else show(event.detail === 0);
  };

  const close = () => setOpen(false);

  const pick = (iso: string) => {
    onChange(iso);
    setTyped(null);
    setProblem('');
    setOpen(false);
    triggerRef.current?.focus({ preventScroll: true });
  };

  const outOfRange = (iso: string) => `El ${formatDay(iso)} no se puede elegir aquí: ${min && iso < min ? `la primera fecha es el ${formatDay(min)}` : `la última fecha es el ${formatDay(max ?? iso)}`}.`;

  const commitTyped = (text: string, quiet = false) => {
    const iso = parseTypedDate(text);
    if (iso && allowed(iso)) {
      onChange(iso);
      setTyped(null);
      setProblem('');
      setOpen(false);
      return true;
    }
    if (quiet) setTyped(null);
    if (iso) setProblem(outOfRange(iso));
    else setProblem(quiet ? '' : 'Fecha no válida. Escríbela como dd/mm/aaaa.');
    return false;
  };

  const onTriggerKey = (event: KeyboardEvent<HTMLButtonElement>) => {
    if (disabled || event.ctrlKey || event.metaKey || event.altKey) return;
    if (TYPED_DATE_KEYS.test(event.key)) {
      event.preventDefault();
      setTyped((current) => `${current ?? ''}${event.key}`.slice(0, 10));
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
      else {
        setView('days');
        focusDay.current = true;
        setActive((current) => current || start());
      }
    }
  };

  const year = cursor.getFullYear();
  const month = cursor.getMonth();
  const firstYear = year - (year % YEARS_PER_PAGE);
  const grid = monthGrid(year, month);
  const roving = grid.includes(active) ? active : toISO(new Date(year, month, 1));

  useEffect(() => {
    if (!open || view !== 'days' || !focusDay.current) return;
    daysRef.current?.querySelector<HTMLElement>(`[data-day="${roving}"]`)?.focus({ preventScroll: true });
  }, [open, view, roving]);

  const goTo = (iso: string) => {
    focusDay.current = true;
    setActive(iso);
    const date = fromISO(iso);
    if (date.getFullYear() !== year || date.getMonth() !== month) setCursor(new Date(date.getFullYear(), date.getMonth(), 1));
  };

  const onDaysKey = (event: KeyboardEvent<HTMLDivElement>) => {
    const from = roving;
    const weekday = (fromISO(from).getDay() + 6) % 7;
    const moves: Record<string, () => string> = {
      ArrowLeft: () => shiftISO(from, -1),
      ArrowRight: () => shiftISO(from, 1),
      ArrowUp: () => shiftISO(from, -7),
      ArrowDown: () => shiftISO(from, 7),
      Home: () => shiftISO(from, -weekday),
      End: () => shiftISO(from, 6 - weekday),
      PageUp: () => shiftISO(from, 0, event.shiftKey ? -12 : -1),
      PageDown: () => shiftISO(from, 0, event.shiftKey ? 12 : 1),
    };
    const move = moves[event.key];
    if (!move) return;
    event.preventDefault();
    goTo(move());
  };

  const move = (direction: 1 | -1) => {
    focusDay.current = false;
    if (view === 'days') setCursor(new Date(year, month + direction, 1));
    else if (view === 'months') setCursor(new Date(year + direction, month, 1));
    else setCursor(new Date(year + direction * YEARS_PER_PAGE, month, 1));
  };

  const title =
    view === 'days'
      ? cursor.toLocaleDateString('es-PE', { month: 'long', year: 'numeric' })
      : view === 'months'
        ? String(year)
        : `${firstYear} – ${firstYear + YEARS_PER_PAGE - 1}`;

  const cellClass = (selected: boolean, muted = false) =>
    `text-sm rounded-lg transition-colors ${
      selected ? 'bg-brand text-white font-semibold' : `${muted ? 'text-slate-300' : 'text-slate-700'} hover:bg-slate-100`
    }`;

  const shown = typed ?? (value ? formatDay(value) : placeholder);

  return (
    <div className={`relative ${className || 'w-full'}`}>
      <button
        ref={triggerRef}
        id={id}
        type="button"
        data-date-field
        aria-haspopup="dialog"
        aria-expanded={open}
        aria-label={ariaLabel}
        aria-describedby={hintId}
        aria-invalid={problem ? true : undefined}
        disabled={disabled}
        onClick={toggle}
        onKeyDown={onTriggerKey}
        onBlur={() => typed !== null && commitTyped(typed, true)}
        className={`w-full flex items-center justify-between gap-2 text-sm border text-left transition-all select-none ${
          rounded === 'xl' ? 'rounded-xl' : 'rounded-lg'
        } ${size === 'compact' ? 'px-2.5 py-2' : 'px-3.5 py-2.5'} ${
          disabled ? 'bg-slate-50 text-slate-600 cursor-not-allowed' : 'bg-white cursor-pointer'
        } ${open ? 'border-brand ring-2 ring-brand/20' : problem ? 'border-rose-400 ring-2 ring-rose-100' : 'border-slate-200 hover:border-slate-300'}`}
      >
        <span data-date-typed={typed !== null || undefined} className={`truncate ${typed !== null || value ? (disabled ? 'text-slate-600' : 'text-slate-800') : 'text-slate-500'}`}>
          {shown}
        </span>
        <CalendarDays size={16} className="text-slate-500 shrink-0" aria-hidden="true" />
      </button>

      <span id={hintId} className="sr-only">
        {value ? `Fecha elegida: ${longDay(value)}. ` : ''}Escribe la fecha como dd/mm/aaaa y pulsa Enter, o pulsa la flecha hacia abajo para abrir el calendario.
      </span>
      <span role="status" aria-live="polite" className={problem ? 'block mt-1 text-xs text-red-600' : 'sr-only'} data-date-problem>{problem}</span>

      {required && (
        <input
          tabIndex={-1}
          aria-hidden="true"
          required
          value={value}
          onChange={() => {}}
          className="absolute bottom-0 left-1/2 w-px h-px opacity-0 pointer-events-none"
        />
      )}

      <Floating
        anchorRef={triggerRef}
        open={open}
        onClose={close}
        align={align}
        role="dialog"
        ariaLabel={ariaLabel ? `Calendario: ${ariaLabel}` : 'Calendario'}
        className="w-72 bg-white border border-slate-200 rounded-xl shadow-xl overflow-hidden animate-in fade-in duration-150 flex flex-col"
      >
        <div
          className="p-3 min-h-0 overflow-y-auto select-scroll"
          data-date-calendar={view}
          onKeyDown={(event) => event.key === 'Escape' && triggerRef.current?.focus({ preventScroll: true })}
        >
          <div className="flex items-center justify-between">
            <button type="button" aria-label="Anterior" onClick={() => move(-1)} className="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 transition-colors">
              <ChevronLeft size={15} aria-hidden="true" />
            </button>
            <button
              type="button"
              data-date-title
              aria-live="polite"
              title={view === 'years' ? undefined : view === 'days' ? 'Elegir mes y año' : 'Elegir año'}
              disabled={view === 'years'}
              onClick={() => setView(view === 'days' ? 'months' : 'years')}
              className="px-2.5 py-1 rounded-lg text-sm font-semibold text-brand-ink first-letter:uppercase enabled:hover:bg-slate-100 transition-colors"
            >
              {title}
            </button>
            <button type="button" aria-label="Siguiente" onClick={() => move(1)} className="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 transition-colors">
              <ChevronRight size={15} aria-hidden="true" />
            </button>
          </div>

          {view === 'days' && (
            <MonthDays
              innerRef={daysRef}
              groupLabel={title}
              onKeyDown={onDaysKey}
              year={year}
              month={month}
              today={today}
              roving={roving}
              dayLabel={(iso) => `${longDay(iso)}${iso === today ? ', hoy' : ''}`}
              tone={(iso) => (!allowed(iso) ? 'blocked' : iso === value ? 'selected' : null)}
              onPick={pick}
            />
          )}

          {view === 'months' && (
            <div className="mt-3 grid grid-cols-3 gap-1.5">
              {MONTHS.map((name, index) => (
                <button
                  key={name}
                  type="button"
                  data-month={index}
                  onClick={() => { setCursor(new Date(year, index, 1)); setView('days'); }}
                  className={`h-10 ${cellClass(Boolean(value) && fromISO(value).getFullYear() === year && fromISO(value).getMonth() === index)}`}
                >
                  {name}
                </button>
              ))}
            </div>
          )}

          {view === 'years' && (
            <div className="mt-3 grid grid-cols-3 gap-1.5">
              {Array.from({ length: YEARS_PER_PAGE }, (_, i) => firstYear + i).map((option) => (
                <button
                  key={option}
                  type="button"
                  data-year={option}
                  onClick={() => { setCursor(new Date(option, month, 1)); setView('months'); }}
                  className={`h-10 ${cellClass(Boolean(value) && fromISO(value).getFullYear() === option)}`}
                >
                  {option}
                </button>
              ))}
            </div>
          )}

          <div className="mt-2.5 pt-2.5 border-t border-slate-100 flex items-center justify-between">
            {allowed(today) ? (
              <button type="button" data-date-today onClick={() => pick(today)} className="text-xs font-semibold text-brand-accent hover:text-brand-ink transition-colors">
                Hoy
              </button>
            ) : <span />}
            {canClear && value && (
              <button type="button" data-date-clear onClick={() => pick('')} className="text-xs font-medium text-slate-500 hover:text-red-600 transition-colors">
                Quitar fecha
              </button>
            )}
          </div>
        </div>
      </Floating>
    </div>
  );
}
