'use client';

import { useEffect, useState } from 'react';
import { Check, RotateCcw } from 'lucide-react';
import { checkPrimary, cleanHex, tooSimilar } from '@/lib/brand';
import ColorPicker from './ColorPicker';

export interface Pair {
  dark: string;
  accent: string;
}

interface ColorPairProps {
  value: Pair;
  combos: (Pair & { name: string })[];
  originalLabel?: string;
  isOriginal?: boolean;
  disabled?: boolean;
  onChange: (pair: Pair) => void;
  onReset?: () => void;
}

const FIELDS = [
  { key: 'dark', label: 'Color principal', hint: 'Menú, títulos, enlaces y botones principales.' },
  { key: 'accent', label: 'Color de botones', hint: 'Botones de reservar, avisos y detalles.' },
] as const;

const same = (a: Pair, b: Pair) => a.dark.toUpperCase() === b.dark.toUpperCase() && a.accent.toUpperCase() === b.accent.toUpperCase();

function ColorCode({ id, label, hint, value, disabled, onChange }: { id: string; label: string; hint: string; value: string; disabled?: boolean; onChange: (value: string) => void }) {
  const [text, setText] = useState(value);
  const wrong = cleanHex(text) === null;

  useEffect(() => { setText((current) => (cleanHex(current) === value.toUpperCase() ? current : value.toUpperCase())); }, [value]);

  return (
    <div className="space-y-1.5" data-color-field={id}>
      <label htmlFor={`color-${id}`} className="block text-sm font-semibold text-slate-800">{label}</label>
      <span className="block text-xs text-slate-500">{hint}</span>
      <div className="flex items-center gap-2">
        <ColorPicker id={id} label={label} value={value} disabled={disabled} onChange={onChange} />
        <input
          id={`color-${id}`}
          data-color-input={id}
          value={text}
          maxLength={7}
          disabled={disabled}
          aria-invalid={wrong}
          onChange={(e) => {
            const raw = e.target.value.trim().toUpperCase();
            setText(raw);
            const color = cleanHex(raw);
            if (color) onChange(color);
          }}
          onBlur={() => setText(value.toUpperCase())}
          className={`w-28 h-11 text-sm border rounded-lg px-3 font-mono uppercase bg-white ${wrong ? 'border-rose-500' : 'border-slate-300'}`}
        />
      </div>
      {wrong && <span role="alert" className="block text-xs text-rose-700">Escribe # y seis letras o números, por ejemplo #0A5CF4. También vale el código corto, como #0AF.</span>}
    </div>
  );
}

export default function ColorPair({ value, combos, originalLabel = 'Volver a los originales', isOriginal, disabled, onChange, onReset }: ColorPairProps) {
  const check = checkPrimary(value.dark);

  return (
    <div className="space-y-5" data-color-pair>
      <div className="space-y-2">
        <span className="block text-sm font-semibold text-slate-800">Combinaciones listas</span>
        <div className="grid grid-cols-[repeat(auto-fill,minmax(8.5rem,1fr))] gap-2" role="radiogroup" aria-label="Combinaciones listas">
          {combos.map((combo) => {
            const selected = same(combo, value);
            return (
              <button key={combo.name} type="button" role="radio" aria-checked={selected} data-combo={combo.name} disabled={disabled} onClick={() => onChange({ dark: combo.dark, accent: combo.accent })} className={`min-h-11 rounded-lg border p-1.5 text-left cursor-pointer disabled:cursor-default ${selected ? 'border-brand ring-1 ring-brand' : 'border-slate-200 hover:border-slate-400'}`}>
                <span className="flex h-7 rounded-md overflow-hidden" aria-hidden="true">
                  <span className="flex-[2]" style={{ backgroundColor: combo.dark }} />
                  <span className="flex-1" style={{ backgroundColor: combo.accent }} />
                </span>
                <span className="mt-1 flex items-center justify-between gap-1 text-xs font-medium text-slate-700">{combo.name}{selected && <Check size={14} className="shrink-0" />}</span>
              </button>
            );
          })}
        </div>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
        {FIELDS.map(({ key, label, hint }) => (
          <ColorCode key={key} id={key} label={label} hint={hint} value={value[key]} disabled={disabled} onChange={(color) => onChange({ ...value, [key]: color })} />
        ))}
      </div>

      {!check.ok && (
        <p role="status" data-color-adjusted className="flex items-center gap-2 rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-800">
          <span className="w-5 h-5 rounded-sm shrink-0" style={{ backgroundColor: check.suggestion }} aria-hidden="true" />
          <span>Ese principal es muy claro para leerse sobre blanco. Lo oscurecemos a {check.suggestion}.</span>
        </p>
      )}
      {tooSimilar({ primary: check.suggestion, accent: value.accent }) && (
        <p role="status" data-color-similar className="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-800">Los dos colores se parecen mucho: los botones casi no se distinguirán del menú. Puedes guardarlos igual.</p>
      )}

      {onReset && !disabled && (
        <button type="button" data-reset-colors onClick={onReset} disabled={isOriginal} className="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-600 hover:text-brand-ink disabled:opacity-40 cursor-pointer disabled:cursor-default">
          <RotateCcw size={14} /> {originalLabel}
        </button>
      )}
    </div>
  );
}
