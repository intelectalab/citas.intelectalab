'use client';

import type { KeyboardEvent, Ref } from 'react';
import { WEEKDAY_LETTERS as WEEKDAYS } from '@/lib/dates';
import { fromISO, toISO } from '@/app/components/ui/table/dateFilters';

export type DayTone = 'selected' | 'inside' | 'blocked' | null;

export const monthGrid = (year: number, month: number): string[] => {
  const first = new Date(year, month, 1);
  const start = new Date(year, month, 1 - ((first.getDay() + 6) % 7));
  return Array.from({ length: 42 }, (_, i) => toISO(new Date(start.getFullYear(), start.getMonth(), start.getDate() + i)));
};

interface MonthDaysProps {
  year: number;
  month: number;
  today: string;
  tone: (iso: string) => DayTone;
  onPick: (iso: string) => void;
  roving?: string;
  dayLabel?: (iso: string) => string;
  groupLabel?: string;
  onKeyDown?: (event: KeyboardEvent<HTMLDivElement>) => void;
  innerRef?: Ref<HTMLDivElement>;
}

export default function MonthDays({ year, month, today, tone, onPick, roving, dayLabel, groupLabel, onKeyDown, innerRef }: MonthDaysProps) {
  return (
    <div ref={innerRef} role={groupLabel ? 'group' : undefined} aria-label={groupLabel} onKeyDown={onKeyDown} className="mt-2 grid grid-cols-7 gap-y-0.5 text-center">
      {WEEKDAYS.map((day) => (
        <span key={day} aria-hidden="true" className="py-1 text-[11px] font-medium text-slate-500">{day}</span>
      ))}

      {monthGrid(year, month).map((iso) => {
        const date = fromISO(iso);
        const kind = tone(iso);
        const outside = date.getMonth() !== month;
        const look =
          kind === 'selected'
            ? 'bg-brand text-white font-semibold'
            : kind === 'inside'
              ? 'bg-brand-soft/25 text-brand-ink'
              : kind === 'blocked'
                ? 'text-slate-300 line-through cursor-not-allowed'
                : `${outside ? 'text-slate-300' : 'text-slate-700'} hover:bg-slate-100`;

        return (
          <button
            key={iso}
            type="button"
            data-day={iso}
            aria-label={dayLabel?.(iso)}
            aria-pressed={kind === 'selected'}
            aria-disabled={kind === 'blocked' || undefined}
            tabIndex={roving === undefined ? undefined : iso === roving ? 0 : -1}
            onClick={() => kind !== 'blocked' && onPick(iso)}
            className={`h-8 text-sm rounded-lg transition-colors ${look} ${iso === today && kind !== 'selected' ? 'ring-1 ring-inset ring-brand-accent' : ''}`}
          >
            {date.getDate()}
          </button>
        );
      })}
    </div>
  );
}
