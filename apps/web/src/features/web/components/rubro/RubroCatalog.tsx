'use client';

import { useState } from 'react';
import { money } from '../../web';
import { duration } from '../../rubros';

export default function RubroCatalog({ services }: { services: { name: string; minutes: number; price: number }[] }) {
  const [chosen, setChosen] = useState<number[]>([0]);
  const top = Math.max(1, ...services.map((service) => service.minutes));
  const picked = services.filter((_, index) => chosen.includes(index));
  const total = picked.reduce((sum, service) => sum + service.price, 0);

  return (
    <div className="overflow-hidden rounded-xl border border-slate-300" data-example-services>
      <ul className="divide-y divide-slate-200">
        {services.map((service, index) => {
          const on = chosen.includes(index);
          return (
            <li key={`${service.name}-${index}`}>
              <button type="button" aria-pressed={on} onClick={() => setChosen(on ? chosen.filter((item) => item !== index) : [...chosen, index])} className={`grid w-full min-h-16 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 px-4 sm:px-5 py-3 text-left text-[17px] text-ink cursor-pointer ${on ? 'bg-[color-mix(in_srgb,var(--a)_15%,white)]' : 'bg-white hover:bg-slate-50'}`}>
                <span className="font-medium">{service.name}</span>
                <b className="font-semibold tabular-nums">{service.price > 0 ? money(service.price) : 'Sin costo'}</b>
                <span className={`block h-1.5 rounded ${on ? 'bg-[var(--d)]' : 'bg-slate-300'}`} style={{ width: `${Math.max(12, (service.minutes / top) * 100)}%` }} aria-hidden="true" />
                <span className="text-right text-sm text-ink-soft">{service.minutes} min</span>
              </button>
            </li>
          );
        })}
      </ul>
      <p role="status" className="flex min-h-16 items-center justify-between gap-4 bg-[var(--d)] px-5 py-4 text-[17px] text-[var(--dt)]">
        {picked.length ? <><span>{picked.length} {picked.length > 1 ? 'servicios' : 'servicio'}, {duration(picked.reduce((sum, service) => sum + service.minutes, 0))}</span><b className="text-2xl font-semibold">{money(total)}</b></> : <span>Elige al menos un servicio</span>}
      </p>
    </div>
  );
}
