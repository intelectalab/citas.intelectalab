'use client';

import { useState } from 'react';
import { ShoppingBag } from 'lucide-react';
import { money } from '@/features/sales/sales';
import { buyPackageLink } from '@/features/packages/chosen';
import type { PublicSite } from './types';

export default function SitePackages({ packages, slug, signup, demo, preview = false }: { packages: PublicSite['packages']; slug: string; signup: boolean; demo: boolean; preview?: boolean }) {
  const [tried, setTried] = useState<string | null>(null);
  const button = 'inline-flex w-full items-center justify-center gap-2 rounded-xl bg-cta px-4 py-3 text-sm font-bold text-cta-on hover:bg-cta-hover';

  return (
    <ul className="grid grid-cols-1 gap-4 @xl:grid-cols-2 @3xl:grid-cols-3">
      {(packages ?? []).map((item) => (
        <li key={item.id} className="flex flex-col gap-4 rounded-2xl border border-slate-200 bg-white p-5" data-site-package={item.id}>
          <div className="space-y-1.5">
            <h3 className="break-words text-lg font-bold text-ink">{item.name}</h3>
            <ul className="text-sm text-ink-soft">{item.items.map((line, index) => <li key={index}>{line.sessions} × {line.name}</li>)}</ul>
            {item.description && <p className="whitespace-pre-line break-words text-sm text-ink-soft">{item.description}</p>}
          </div>
          <div className="mt-auto space-y-3">
            <div>
              <p className="text-2xl font-black tabular-nums text-brand-ink">{money(item.price, item.currency)}</p>
              {item.savings > 0 && <p className="text-sm text-ink-soft">Por separado serían <span className="whitespace-nowrap">{money(item.normal_total, item.currency)}</span>. Ahorras <span className="whitespace-nowrap">{money(item.savings, item.currency)}</span>.</p>}
              <p className="text-sm text-ink-soft">Válido {item.validity_days} {item.validity_days === 1 ? 'día' : 'días'} desde la compra</p>
            </div>
            {demo || preview
              ? <button type="button" onClick={() => setTried(item.id)} className={button} data-package-demo><ShoppingBag size={16} aria-hidden="true" /> Comprar</button>
              : <a href={buyPackageLink(item.id, slug, signup)} className={button} aria-label={`Comprar ${item.name}`} data-package-buy><ShoppingBag size={16} aria-hidden="true" /> Comprar</a>}
            {demo && tried === item.id && <p role="status" className="text-sm font-semibold text-ink">Es un negocio de ejemplo: aquí no se compra ni se cobra nada.</p>}
          </div>
        </li>
      ))}
    </ul>
  );
}
