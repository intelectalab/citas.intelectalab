import type { ReactNode } from 'react';

export function ErrorAlert({ message }: { message: ReactNode }) {
  if (!message) return null;

  return <p role="alert" className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-lg px-3 py-2">{message}</p>;
}

export function LoadError({ message, onRetry, className = '' }: { message: ReactNode; onRetry?: () => void; className?: string }) {
  if (!message) return null;

  return (
    <div role="alert" data-load-error className={`flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-sm text-red-600 bg-red-50 border border-red-100 rounded-lg px-3 py-2 ${className}`}>
      <span>{message}</span>
      {onRetry && <button type="button" data-retry onClick={onRetry} className="font-semibold text-red-700 underline underline-offset-2 hover:text-red-900">Reintentar</button>}
    </div>
  );
}

export function SuccessAlert({ message }: { message: ReactNode }) {
  if (!message) return null;

  return <p data-notice className="text-sm text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-lg px-3 py-2">{message}</p>;
}
