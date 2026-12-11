'use client';

import { useState } from 'react';
import { CHILD_TEETH_ROWS, FACE_NAMES, FACE_STATES, TEETH_ROWS, TOOTH_STATES, type RecordValue } from '../records';

type ToothValue = string | Record<string, string>;
type Teeth = Record<string, ToothValue>;

interface OdontogramProps {
  value: RecordValue;
  onChange: (value: RecordValue) => void;
  disabled?: boolean;
}

const FILLS: Record<string, string> = {
  caries: '#fecdd3',
  restored: '#bae6fd',
  crown: '#fde68a',
  treatment: '#ddd6fe',
  missing: '#e2e8f0',
};

const STROKES: Record<string, string> = {
  caries: '#e11d48',
  restored: '#0284c7',
  crown: '#d97706',
  treatment: '#7c3aed',
  missing: '#64748b',
};

const SHAPES: Record<'top' | 'bottom' | 'left' | 'right' | 'center', string> = {
  top: '0,0 24,0 17,7 7,7',
  bottom: '7,17 17,17 24,24 0,24',
  left: '0,0 7,7 7,17 0,24',
  right: '24,0 24,24 17,17 17,7',
  center: '7,7 17,7 17,17 7,17',
};

const isPrimary = (tooth: string) => Number(tooth[0]) >= 5;

const faceAt = (tooth: string, upper: boolean, place: keyof typeof SHAPES): string => {
  if (place === 'center') return 'O';
  if (place === 'top') return upper ? 'V' : 'L';
  if (place === 'bottom') return upper ? 'L' : 'V';
  const rightSide = ['1', '4', '5', '8'].includes(tooth[0]);
  if (place === 'right') return rightSide ? 'M' : 'D';
  return rightSide ? 'D' : 'M';
};

const stateLabel = (key: string) => TOOTH_STATES.find((state) => state.key === key)?.label ?? 'Sana';

export default function Odontogram({ value, onChange, disabled = false }: OdontogramProps) {
  const teeth = (value && typeof value === 'object' && !Array.isArray(value) ? value : {}) as Teeth;
  const marked = Object.keys(teeth);
  const [child, setChild] = useState(() => marked.length > 0 && marked.every(isPrimary));
  const [brush, setBrush] = useState('caries');

  const save = (next: Teeth) => onChange(Object.keys(next).length ? (next as RecordValue) : null);

  const paint = (tooth: string, face: string) => {
    if (disabled) return;
    const next: Teeth = { ...teeth };
    const current = next[tooth];

    if (brush === 'clear') {
      delete next[tooth];
    } else if (FACE_STATES.includes(brush)) {
      const faces = typeof current === 'object' && current ? { ...current } : {};
      if (faces[face] === brush) delete faces[face]; else faces[face] = brush;
      if (Object.keys(faces).length) next[tooth] = faces; else delete next[tooth];
    } else if (current === brush) {
      delete next[tooth];
    } else {
      next[tooth] = brush;
    }

    save(next);
  };

  const rows = child ? CHILD_TEETH_ROWS : TEETH_ROWS;
  const half = rows[0].length / 2;
  const otherCount = marked.filter((tooth) => isPrimary(tooth) !== child).length;

  return (
    <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 space-y-3" data-odontogram data-dentition={child ? 'child' : 'adult'}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="inline-flex rounded-lg border border-slate-200 bg-white p-0.5">
          {[{ id: false, label: 'Adulto' }, { id: true, label: 'Niño (dientes de leche)' }].map((option) => (
            <button
              key={option.label}
              type="button"
              data-dentition-option={option.id ? 'child' : 'adult'}
              aria-pressed={child === option.id}
              onClick={() => setChild(option.id)}
              className={`px-2.5 py-1 text-[11px] font-semibold rounded-md transition-colors ${child === option.id ? 'bg-brand text-white' : 'text-slate-600 hover:bg-slate-100'}`}
            >
              {option.label}
            </button>
          ))}
        </div>
        {otherCount > 0 && (
          <span className="text-[11px] text-slate-500">
            {otherCount} {otherCount === 1 ? 'pieza marcada' : 'piezas marcadas'} en {child ? 'adulto' : 'niño'}
          </span>
        )}
      </div>

      <div className="overflow-x-auto">
        <div className="min-w-max space-y-2 mx-auto w-fit">
          {rows.map((row, rowIndex) => (
            <div key={rowIndex} className="flex justify-center gap-1">
              {row.map((tooth, index) => {
                const state = teeth[tooth];
                const whole = typeof state === 'string' ? state : null;
                const faces = typeof state === 'object' && state ? state : {};
                const upper = rowIndex === 0;
                const title = whole ? `Pieza ${tooth}: ${stateLabel(whole)}` : Object.keys(faces).length
                  ? `Pieza ${tooth}: ${Object.entries(faces).map(([face, s]) => `${stateLabel(s)} en ${FACE_NAMES[face] ?? face}`).join(', ')}`
                  : `Pieza ${tooth}: Sana`;

                return (
                  <div key={tooth} data-tooth={tooth} data-state={whole ?? (Object.keys(faces).length ? 'faces' : '')} title={title} className={`flex ${upper ? 'flex-col' : 'flex-col-reverse'} items-center gap-0.5 ${index === half ? 'ml-2' : ''}`}>
                    <span className="text-[10px] font-bold text-slate-500">{tooth}</span>
                    <svg viewBox="-1 -1 26 26" className="w-7 h-7" aria-label={title} role="group">
                      {(Object.keys(SHAPES) as (keyof typeof SHAPES)[]).map((place) => {
                        const face = faceAt(tooth, upper, place);
                        const faceState = whole ?? faces[face];
                        return (
                          <polygon
                            key={place}
                            points={SHAPES[place]}
                            data-face={face}
                            data-face-state={faceState ?? ''}
                            role={disabled ? undefined : 'button'}
                            aria-label={`Pieza ${tooth}, cara ${FACE_NAMES[face]}: ${faceState ? stateLabel(faceState) : 'Sana'}`}
                            onClick={() => paint(tooth, face)}
                            fill={faceState ? FILLS[faceState] : '#ffffff'}
                            stroke={faceState ? STROKES[faceState] : '#94a3b8'}
                            strokeWidth={0.8}
                            className={disabled ? '' : 'cursor-pointer hover:opacity-80'}
                          />
                        );
                      })}
                      {whole === 'missing' && <path d="M2 2 L22 22 M22 2 L2 22" stroke="#64748b" strokeWidth={1.5} pointerEvents="none" />}
                    </svg>
                  </div>
                );
              })}
            </div>
          ))}
        </div>
      </div>

      {!disabled && (
        <div className="flex flex-wrap justify-center gap-1.5" data-odontogram-brushes>
          {[...TOOTH_STATES, { key: 'clear', label: 'Sana (borrar)', className: 'bg-white border-slate-300 text-slate-600' }].map((state) => (
            <button
              key={state.key}
              type="button"
              data-brush={state.key}
              aria-pressed={brush === state.key}
              onClick={() => setBrush(state.key)}
              className={`flex items-center gap-1 px-2 py-1 rounded-md border text-[11px] font-semibold transition-colors ${brush === state.key ? 'border-brand-accent ring-2 ring-brand-accent/20 text-slate-800 bg-white' : 'border-slate-200 text-slate-600 bg-white hover:border-slate-300'}`}
            >
              <span className="w-3 h-3 rounded-sm border" style={{ backgroundColor: FILLS[state.key] ?? '#ffffff', borderColor: STROKES[state.key] ?? '#94a3b8' }} />
              {state.label}
            </button>
          ))}
        </div>
      )}
      {disabled ? (
        <div className="flex flex-wrap justify-center gap-x-3 gap-y-1">
          {TOOTH_STATES.map((state) => (
            <span key={state.key} className="flex items-center gap-1 text-[11px] text-slate-500">
              <span className="w-3 h-3 rounded-sm border" style={{ backgroundColor: FILLS[state.key], borderColor: STROKES[state.key] }} /> {state.label}
            </span>
          ))}
        </div>
      ) : (
        <p className="text-center text-[11px] text-slate-500">
          Elige qué marcar y haz clic en la cara del diente. Caries, restaurada y en tratamiento se marcan por cara; corona y ausente, en todo el diente.
        </p>
      )}
    </div>
  );
}
