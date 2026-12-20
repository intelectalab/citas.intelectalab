'use client';

import { useEffect } from 'react';
import { isChunkLoadError, recoverFromChunkError, reportError } from '@/lib/reportError';
import ErrorScreen from '@/app/components/common/ErrorScreen';

export default function AppError({ error, retry }: { error: Error & { digest?: string }; retry: () => void }) {
  useEffect(() => {
    if (recoverFromChunkError(error)) return;
    reportError(error, { kind: error.digest ? `Error de pantalla ${error.digest}` : undefined });
  }, [error]);

  return <ErrorScreen kind="failure" onRetry={isChunkLoadError(error) ? () => window.location.reload() : retry} fullPage />;
}
