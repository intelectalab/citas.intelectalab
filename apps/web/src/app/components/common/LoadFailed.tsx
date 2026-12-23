'use client';

import { Loader2, RotateCcw } from 'lucide-react';

interface LoadFailedProps {
  what: string;
  onRetry: () => void;
  retrying?: boolean;
}

export default function LoadFailed({ what, onRetry, retrying = false }: LoadFailedProps) {
  return (
    <div role="alert" data-load-failed className="flex flex-wrap items-center justify-between gap-3 text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-2xl px-4 py-3">
      <span className="flex-1 min-w-[12rem]">No pudimos cargar {what}. Revisa tu conexión y vuelve a intentarlo.</span>
      <button type="button" data-retry disabled={retrying} onClick={onRetry} className="inline-flex items-center gap-1.5 px-3.5 py-2 text-sm font-bold bg-white border border-amber-300 text-amber-900 rounded-xl hover:bg-amber-100 transition-colors disabled:opacity-60">
        {retrying ? <Loader2 size={14} className="animate-spin" /> : <RotateCcw size={14} />} Reintentar
      </button>
    </div>
  );
}
