'use client';

import { Store } from 'lucide-react';
import MarketplaceSettings from '@/features/marketplace/panel/MarketplaceSettings';

export default function Page() {
  return (
    <div className="space-y-5 pb-10 font-sans" data-marketplace-page>
      <div>
        <h1 className="flex items-center gap-2.5 text-2xl font-black text-brand-ink tracking-tight"><Store className="w-6 h-6 text-brand-accent" /> Marketplace</h1>
        <p className="text-sm text-slate-500 font-medium">Tu ficha en CitasPro360 para que te encuentren clientes nuevos de tu zona.</p>
      </div>
      <MarketplaceSettings />
    </div>
  );
}
