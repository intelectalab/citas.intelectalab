import type { ReactNode } from 'react';
import type { InicioSchemas } from '@/types/panel';

export type HomeData = InicioSchemas['HomeData'];
export type HomeGrowth = InicioSchemas['HomeGrowth'];
export type HomeMate = InicioSchemas['HomeMate'];
export type HomeTurn = InicioSchemas['HomeTurn'];

export const linkClass = 'text-sm font-semibold text-brand-accent underline underline-offset-4 decoration-1 hover:text-brand-ink transition-colors cursor-pointer';
export const outlineClass = 'inline-flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-lg border border-slate-300 bg-white text-sm font-semibold text-brand-ink hover:bg-slate-50 transition-colors cursor-pointer disabled:opacity-50';
export const solidClass = 'inline-flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-lg bg-brand text-white text-sm font-semibold hover:bg-brand-hover transition-colors cursor-pointer disabled:opacity-50';
export const ctaClass = 'inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-lg bg-cta text-cta-on text-sm font-bold hover:bg-cta-hover transition-colors cursor-pointer disabled:opacity-50';

export const plural = (count: number, one: string, many: string) => `${count} ${count === 1 ? one : many}`;

export function Panel({ title, action, children, card, className = '' }: { title: string; action?: ReactNode; children: ReactNode; card: string; className?: string }) {
  return (
    <section data-card={card} className={`relative bg-white rounded-3xl border border-slate-200 p-4 sm:p-5 min-w-0 ${className}`}>
      <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 mb-4">
        <h2 className="text-base font-bold text-brand-ink">{title}</h2>
        {action}
      </div>
      {children}
    </section>
  );
}
