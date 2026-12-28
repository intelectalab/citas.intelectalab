import type { ReactNode } from 'react';

export default function Figures({ items, label }: { items: { label: string; value: ReactNode; note?: string }[]; label: string }) {
  return (
    <dl aria-label={label} className="grid grid-cols-2 gap-3 lg:grid-cols-4" data-figures>
      {items.map((item) => (
        <div key={item.label} className="min-w-0 rounded-2xl border border-slate-200 bg-white p-4">
          <dt className="text-xs font-semibold text-slate-600">{item.label}</dt>
          <dd className="mt-1 break-words text-2xl font-extrabold tabular-nums text-brand-ink">{item.value}</dd>
          {item.note && <dd className="mt-0.5 text-xs text-slate-600">{item.note}</dd>}
        </div>
      ))}
    </dl>
  );
}
