'use client';

import { useRef } from 'react';
import { ImagePlus, Loader2, RotateCcw } from 'lucide-react';
import Button from '@/app/components/common/Button';

type Props = { label: string; busy?: boolean; disabled?: boolean; onPick: (file: File) => void; onReset?: () => void; resetLabel?: string; name: string; describedBy?: string };

export const IMAGE_HINT = 'JPG, PNG o WEBP de hasta 10 MB. En el celular puedes tomarla con la cámara.';

export default function ImagePick({ label, busy = false, disabled = false, onPick, onReset, resetLabel = 'Volver a la original', name, describedBy }: Props) {
  const ref = useRef<HTMLInputElement>(null);
  return (
    <div className="flex flex-wrap items-center gap-2">
      <input ref={ref} type="file" accept="image/png,image/jpeg,image/webp" className="hidden" tabIndex={-1} aria-hidden="true" data-image-input={name} onChange={(e) => { const file = e.target.files?.[0]; e.target.value = ''; if (file) onPick(file); }} />
      <Button variant="secondary" type="button" disabled={disabled || busy} aria-describedby={describedBy} onClick={() => ref.current?.click()} className="inline-flex items-center gap-1.5 disabled:opacity-50" data-image-pick={name}>
        {busy ? <Loader2 size={15} className="animate-spin" /> : <ImagePlus size={15} />} {label}
      </Button>
      {onReset && (
        <button type="button" disabled={disabled || busy} onClick={onReset} className="inline-flex cursor-pointer items-center gap-1.5 rounded-xl px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-50" data-image-reset={name}>
          <RotateCcw size={14} /> {resetLabel}
        </button>
      )}
    </div>
  );
}
