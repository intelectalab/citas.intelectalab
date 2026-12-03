'use client';

import { TEETH_ROWS } from '@/features/records/records';
import { teethInZone, zoneFromTeeth } from '../teeth';

export { teethInZone, zoneFromTeeth };

interface Props {
  zone: string;
  onChange: (zone: string) => void;
}

export default function TeethPicker({ zone, onChange }: Props) {
  const selected = teethInZone(zone);

  const toggle = (tooth: string) => {
    const next = selected.includes(tooth) ? selected.filter((t) => t !== tooth) : [...selected, tooth];
    onChange(zoneFromTeeth(next));
  };

  return (
    <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 space-y-2" data-teeth-picker role="group" aria-label="Piezas del tratamiento">
      {TEETH_ROWS.map((row, rowIndex) => (
        <div key={rowIndex} className="grid grid-cols-8 gap-1 sm:flex sm:gap-1">
          {row.map((tooth, index) => {
            const on = selected.includes(tooth);
            return (
              <button
                key={tooth}
                type="button"
                data-tooth={tooth}
                aria-pressed={on}
                aria-label={`Pieza ${tooth}`}
                onClick={() => toggle(tooth)}
                className={`flex-1 min-w-0 h-9 sm:h-8 rounded-md border text-[11px] sm:text-[10px] font-bold flex items-center justify-center transition-colors ${index === 8 ? 'sm:ml-1.5' : ''} ${on ? 'bg-brand text-white border-brand' : 'bg-white border-slate-200 text-slate-500 hover:border-brand'}`}
              >
                {tooth}
              </button>
            );
          })}
        </div>
      ))}
      <p className="text-[11px] font-medium text-slate-500">Toca las piezas que entran en este tratamiento. Arriba el maxilar superior y abajo el inferior.</p>
    </div>
  );
}
