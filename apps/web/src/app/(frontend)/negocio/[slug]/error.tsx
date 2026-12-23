'use client';

import { useEffect } from 'react';
import { RotateCw, TriangleAlert } from 'lucide-react';
import { isChunkLoadError, recoverFromChunkError, reportError } from '@/lib/reportError';
import Button from '@/app/components/common/Button';

export default function ListingError({ error, retry }: { error: Error & { digest?: string }; retry: () => void }) {
  useEffect(() => {
    if (recoverFromChunkError(error)) return;
    reportError(error, { kind: error.digest ? `Error de pantalla ${error.digest}` : undefined });
  }, [error]);

  return (
    <div data-listing-error className="min-h-screen bg-[#F2F2F2] flex items-center justify-center px-4">
      <div className="w-full max-w-lg bg-white rounded-3xl border border-slate-200 shadow-sm p-8 sm:p-10 text-center">
        <div className="mx-auto mb-6 w-16 h-16 rounded-2xl bg-brand-soft/25 text-brand-accent flex items-center justify-center">
          <TriangleAlert size={30} />
        </div>
        <h1 className="text-2xl font-extrabold text-brand-ink mb-3">Esta página no cargó</h1>
        <p className="text-sm text-slate-600 leading-relaxed mb-8">Es una falla de momento. Espera unos segundos y vuelve a intentarlo.</p>
        <Button
          variant="primary"
          type="button"
          onClick={isChunkLoadError(error) ? () => window.location.reload() : retry}
          className="inline-flex items-center justify-center gap-2"
        >
          <RotateCw size={16} /> Intentar de nuevo
        </Button>
      </div>
    </div>
  );
}
