'use client';

import { useState } from 'react';
import { formatMoney } from '@/lib/currency';

const WIDTH = 320;
const HEIGHT = 84;
const PAD = 6;

const monthName = (month: string, style: 'short' | 'long') => new Date(`${month}-15T12:00:00`).toLocaleDateString('es-PE', { month: style }).replace('.', '');

export default function RevenueChart({ months, currency }: { months: { month: string; value: string }[]; currency: string }) {
  const [picked, setPicked] = useState<number | null>(null);
  if (months.length < 2) return <p className="text-sm text-pure/80 mt-4" data-revenue-short>La evolución aparece cuando haya pagos de dos meses.</p>;

  const values = months.map((item) => Number(item.value));
  const top = Math.max(...values, 1);
  const x = (index: number) => PAD + (index * (WIDTH - PAD * 2)) / (months.length - 1);
  const y = (value: number) => HEIGHT - PAD - (Math.max(0, value) / top) * (HEIGHT - PAD * 2);
  const line = values.map((value, index) => `${index ? 'L' : 'M'}${x(index)} ${y(value)}`).join(' ');
  const shown = picked ?? months.length - 1;

  return (
    <figure className="mt-4" data-revenue-chart>
      <div className="relative">
        <svg viewBox={`0 0 ${WIDTH} ${HEIGHT}`} className="block w-full h-24 text-cta" preserveAspectRatio="none" aria-hidden="true">
          <path d={`${line} L${x(months.length - 1)} ${HEIGHT} L${x(0)} ${HEIGHT} Z`} fill="currentColor" opacity="0.18" />
          <path d={line} fill="none" stroke="currentColor" strokeWidth="2" strokeLinejoin="round" vectorEffect="non-scaling-stroke" />
        </svg>
        <span aria-hidden="true" className="absolute w-2.5 h-2.5 rounded-full bg-cta ring-2 ring-brand-menu -translate-x-1/2 -translate-y-1/2" style={{ left: `${(x(shown) / WIDTH) * 100}%`, top: `${(y(values[shown]) / HEIGHT) * 100}%` }} />
        <div className="absolute inset-0 flex" onMouseLeave={() => setPicked(null)}>
          {months.map((item, index) => (
            <button key={item.month} type="button" data-revenue-month={item.month} aria-label={`${monthName(item.month, 'long')}: ${formatMoney(item.value, currency)}`} onMouseEnter={() => setPicked(index)} onFocus={() => setPicked(index)} onBlur={() => setPicked(null)} onClick={() => setPicked(index)} className="flex-1 min-w-0 cursor-pointer" />
          ))}
        </div>
      </div>
      <div className="flex justify-between text-xs text-pure/80 mt-1" aria-hidden="true">
        {months.map((item) => <span key={item.month}>{monthName(item.month, 'short')}</span>)}
      </div>
      <figcaption className="text-xs text-pure/80 mt-2" aria-live="polite">Pagos recibidos en {monthName(months[shown].month, 'long')}: <b className="text-pure tabular-nums">{formatMoney(months[shown].value, currency)}</b></figcaption>
    </figure>
  );
}
