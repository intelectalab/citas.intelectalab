'use client';

import Select from '@/app/components/common/Select';
import type { TaxChoice, TaxMode } from '../services';

interface TaxModeFieldProps {
  value: TaxChoice;
  onChange: (value: TaxChoice) => void;
  companyRate: number;
  what: string;
}

const labelClass = 'block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5';
const inputClass = 'w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none';

export default function TaxModeField({ value, onChange, companyRate, what }: TaxModeFieldProps) {
  const hints: Record<TaxMode, string> = {
    company: `Usa la tasa de tu empresa (Reglas del negocio → Ventas y caja). Si la cambias allí, ${what} cambia con ella.`,
    exonerated: 'La ley lo libera del IGV. En la boleta sale como «Op. exonerada».',
    unaffected: 'No entra en el IGV. En la boleta sale como «Op. inafecta».',
    custom: 'Solo para casos especiales, como la tasa reducida de restaurantes y hoteles. Confírmala con tu contador.',
  };

  return (
    <div className="space-y-2" data-tax-mode={value.mode}>
      <div className={value.mode === 'custom' ? 'grid grid-cols-1 sm:grid-cols-[minmax(0,1fr)_8rem] gap-3' : ''}>
        <div>
          <span className={labelClass}>IGV</span>
          <Select
            ariaLabel="IGV"
            clearable={false}
            value={value.mode}
            onChange={(e) => onChange({ mode: (String(e.target.value) || 'company') as TaxMode, rate: value.rate })}
            options={[
              { value: 'company', label: `Como la empresa (${companyRate} %)` },
              { value: 'exonerated', label: 'Exonerado (0 %)' },
              { value: 'unaffected', label: 'Inafecto (0 %)' },
              { value: 'custom', label: 'Otra tasa' },
            ]}
          />
        </div>
        {value.mode === 'custom' && (
          <label className="block">
            <span className={labelClass}>Tasa (%) *</span>
            <input
              type="number"
              step="0.01"
              min="0"
              max="100"
              name="tax_rate"
              value={value.rate}
              onChange={(e) => onChange({ mode: 'custom', rate: e.target.value })}
              className={inputClass}
            />
          </label>
        )}
      </div>
      <p className="text-xs text-slate-500" data-tax-hint>{hints[value.mode]}</p>
    </div>
  );
}
