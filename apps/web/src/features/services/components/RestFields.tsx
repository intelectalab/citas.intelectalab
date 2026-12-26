'use client';

import { useState } from 'react';
import Switch from '@/app/components/common/Switch';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';

interface RestFieldsProps {
  start: number;
  minutes: number;
  duration: number;
  onChange: (rest: { rest_start_minutes: number; rest_minutes: number }) => void;
}

export default function RestFields({ start, minutes, duration, onChange }: RestFieldsProps) {
  const [open, setOpen] = useState(minutes > 0);
  const on = open || minutes > 0;
  const fits = start > 0 && minutes > 0 && start + minutes < duration;
  const third = Math.max(1, Math.floor(duration / 3));

  return (
    <div className="border border-slate-200 rounded-xl px-4 py-3 space-y-3" data-rest-fields>
      <div className="flex items-center justify-between gap-3">
        <div>
          <span className="block text-sm font-semibold text-slate-800">Tiene tiempo de reposo</span>
          <span className="block text-xs text-slate-500">Un rato en que quien atiende queda libre, como cuando actúa un tinte. En ese rato se puede atender a otra persona.</span>
        </div>
        <Switch checked={on} label="Tiene tiempo de reposo" onChange={(next) => { setOpen(next); onChange(next ? { rest_start_minutes: third, rest_minutes: third } : { rest_start_minutes: 0, rest_minutes: 0 }); }} />
      </div>
      {on && (
        <>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className={labelClass} htmlFor="rest-start">Empieza en el minuto</label>
              <input id="rest-start" type="number" min="1" max="720" className={inputClass} value={start || ''} onChange={(e) => onChange({ rest_start_minutes: Number(e.target.value), rest_minutes: minutes })} />
            </div>
            <div>
              <label className={labelClass} htmlFor="rest-minutes">Dura (min)</label>
              <input id="rest-minutes" type="number" min="1" max="720" className={inputClass} value={minutes || ''} onChange={(e) => onChange({ rest_start_minutes: start, rest_minutes: Number(e.target.value) })} />
            </div>
          </div>
          <p role="status" data-rest-summary className={`text-xs ${fits ? 'text-slate-600' : 'text-amber-800'}`}>
            {fits
              ? `Trabajas ${start} min, ${minutes} min de reposo y trabajas ${duration - start - minutes} min más.`
              : `El reposo tiene que empezar después del inicio y terminar antes de los ${duration} min que dura el servicio.`}
          </p>
        </>
      )}
    </div>
  );
}
