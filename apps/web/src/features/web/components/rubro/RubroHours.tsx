'use client';

import { useState } from 'react';

const HOURS = ['9:00', '10:30', '12:00', '15:00', '16:30', '18:00'];

export default function RubroHours({ service }: { service: string }) {
  const [hour, setHour] = useState('15:00');

  return (
    <div role="group" aria-label="Prueba elegir una hora" className="rounded-xl bg-white p-4 sm:p-6 text-ink" data-rubro-hours>
      <p className="font-semibold text-[var(--d)]">{service}</p>
      <div className="my-3.5 grid grid-cols-3 gap-2">
        {HOURS.map((value) => <button key={value} type="button" disabled={value === '10:30'} aria-pressed={value === hour} onClick={() => setHour(value)} className={`min-h-12 rounded-lg border font-semibold cursor-pointer disabled:cursor-default disabled:line-through disabled:text-ink-muted disabled:border-slate-300 ${value === hour ? 'bg-[var(--a)] text-[var(--at)] border-[var(--a)]' : 'border-slate-500 bg-white'}`}>{value}</button>)}
      </div>
      <p role="status">Reservada para las {hour}</p>
    </div>
  );
}
