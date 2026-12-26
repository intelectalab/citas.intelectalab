'use client';

import { addDays, formatDate, todayISO } from '../appointments';

interface DayChipsProps {
  value: string;
  onChange: (date: string) => void;
  days?: number;
}

export const dayName = (date: string, today = todayISO()): string => {
  if (date === today) return 'Hoy';
  if (date === addDays(today, 1)) return 'Mañana';
  return formatDate(date, { weekday: 'short' }).replace('.', '');
};

export default function DayChips({ value, onChange, days = 7 }: DayChipsProps) {
  const today = todayISO();

  return (
    <div role="group" aria-label="Día de la cita" data-day-chips className="flex gap-1.5 overflow-x-auto pb-1 select-scroll">
      {Array.from({ length: days }, (_, index) => addDays(today, index)).map((day) => (
        <button
          key={day}
          type="button"
          data-day-chip={day}
          aria-pressed={value === day}
          aria-label={formatDate(day, { weekday: 'long', day: 'numeric', month: 'long' })}
          onClick={() => onChange(day)}
          className={`shrink-0 flex-1 min-w-[4rem] px-2 py-1.5 rounded-lg border text-center transition-colors ${value === day ? 'bg-brand text-white border-brand' : 'bg-white text-slate-700 border-slate-200 hover:border-brand-accent'}`}
        >
          <span className="block text-xs font-semibold first-letter:uppercase">{dayName(day, today)}</span>
          <span className="block text-sm font-bold tabular-nums">{Number(day.slice(8, 10))}</span>
        </button>
      ))}
    </div>
  );
}
