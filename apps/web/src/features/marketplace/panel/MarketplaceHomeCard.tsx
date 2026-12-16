'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { ExternalLink, Store } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { monthName, type MarketplaceData } from './types';

const cardClass = 'bg-white rounded-tr-[2rem] rounded-bl-[2rem] rounded-tl-md rounded-br-md border border-slate-200/80 shadow-xs p-6';

export default function MarketplaceHomeCard() {
  const { can } = useAuth();
  const allowed = can('marketplace.view');
  const [data, setData] = useState<MarketplaceData | null>(null);

  useEffect(() => {
    if (!allowed) return;
    api.get<MarketplaceData>('/marketplace').then((res) => setData(res.data)).catch(() => setData(null));
  }, [allowed]);

  if (!allowed || !data?.published) return null;

  const { stats, previous } = data;

  return (
    <div className={cardClass} data-card="marketplace-home">
      <div className="flex items-center justify-between pb-4 border-b border-slate-100 mb-4">
        <h3 className="font-bold text-brand-ink text-sm flex items-center gap-2">
          <Store className="w-4 h-4 text-brand-accent" /> Marketplace
        </h3>
        <Link href="/marketplace" className="text-xs font-bold text-brand-accent hover:text-brand-ink flex items-center gap-1">
          Ver ficha <ExternalLink className="w-3 h-3" />
        </Link>
      </div>
      <p className="text-xs font-semibold text-slate-600 first-letter:uppercase">Reservas de {monthName(stats.month)}</p>
      <div className="grid grid-cols-3 gap-3 mt-3 text-center">
        {([['Reservas', stats.total, 'total'], ['Nuevos', stats.new, 'new'], ['De siempre', stats.known, 'known']] as const).map(([label, value, key]) => (
          <div key={key} className="rounded-xl bg-slate-50 border border-slate-200/60 py-3" data-marketplace-home-stat={key}>
            <span className="block text-2xl font-extrabold text-brand-ink">{value}</span>
            <span className="block text-[11px] font-semibold text-slate-600">{label}</span>
          </div>
        ))}
      </div>
      <p className="mt-3 text-[11px] text-slate-500">
        El mes pasado: {previous.total} {previous.total === 1 ? 'reserva' : 'reservas'}. «Nuevos» nunca habían reservado contigo; «de siempre» ya eran tus clientes.
      </p>
      {data.suspended && <p className="mt-2 text-[11px] font-semibold text-rose-700" data-marketplace-home-suspended>Tu ficha está suspendida. Revisa el motivo en la configuración.</p>}
    </div>
  );
}
