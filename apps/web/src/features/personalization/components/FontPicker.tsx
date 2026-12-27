'use client';

import { Check } from 'lucide-react';
import OptionCard from '@/app/components/common/OptionCard';
import { FONTS, fontStack, type FontId } from '@/lib/brand';

interface FontPickerProps {
  value: FontId | null;
  disabled?: boolean;
  inherited?: FontId;
  onChange: (value: FontId | null) => void;
}

export default function FontPicker({ value, disabled = false, inherited, onChange }: FontPickerProps) {
  const options = [
    ...(inherited ? [{ id: null, name: 'La de la plataforma', hint: `Hoy es ${FONTS.find((font) => font.id === inherited)!.name}` }] : []),
    ...FONTS,
  ];

  return (
    <div data-font-picker>
      <span className="block text-sm font-semibold text-slate-800" id="font-picker">Letra</span>
      <div role="radiogroup" aria-labelledby="font-picker" className="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-2">
        {options.map((option) => {
          const selected = value === option.id;
          return (
            <OptionCard
              key={option.id ?? 'heredada'}
              type="button"
              role="radio"
              aria-checked={selected}
              selected={selected}
              disabled={disabled}
              data-font={option.id ?? 'heredada'}
              onClick={() => onChange(option.id)}
              className="flex items-center justify-between gap-3 rounded-xl border px-3 py-2.5 text-left disabled:opacity-60"
            >
              <span className="min-w-0">
                <span className="block text-base font-semibold text-brand-ink" style={{ fontFamily: fontStack(option.id ?? inherited!) }}>{option.name}</span>
                <span className="block text-xs text-slate-600">{option.hint}</span>
              </span>
              {selected && <Check size={16} className="shrink-0 text-brand-ink" />}
            </OptionCard>
          );
        })}
      </div>
    </div>
  );
}
