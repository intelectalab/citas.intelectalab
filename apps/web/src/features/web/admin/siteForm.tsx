import { useId } from 'react';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';

export const primaryButton = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-brand px-4 text-sm font-bold text-white hover:bg-brand-hover disabled:opacity-50 cursor-pointer';
export const plainButton = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-slate-300 bg-white px-4 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50 cursor-pointer';

export function TextInput({ label, value, onChange, max, area, hint, name }: { label: string; value: string | null; onChange: (value: string) => void; max: number; area?: boolean; hint?: string; name?: string }) {
  const id = useId();
  const props = { id, name, maxLength: max, value: value ?? '', onChange: (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => onChange(e.target.value), className: inputClass };

  return (
    <div>
      <label className={labelClass} htmlFor={id}>{label}</label>
      {area ? <textarea rows={3} {...props} /> : <input {...props} />}
      <p className="mt-1 flex justify-between gap-3 text-xs text-slate-500"><span>{hint}</span><span>{(value ?? '').length}/{max}</span></p>
    </div>
  );
}
