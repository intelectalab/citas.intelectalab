'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { ExternalLink } from 'lucide-react';
import { api } from '@/lib/axios';
import Badge from '@/app/components/common/Badge';
import SectionTitle from '@/app/components/common/SectionTitle';
import { ErrorAlert } from '@/app/components/common/Alert';
import { apiError } from '@/features/appointments/appointments';
import RubroSignDrawer from './RubroSignDrawer';

import type { SitioSchemas } from '@/types/panel';

export default function RubroPagesCard() {
  const [items, setItems] = useState<SitioSchemas['RubroPageRow'][]>([]);
  const [error, setError] = useState('');
  const [signing, setSigning] = useState<SitioSchemas['RubroPageRow'] | null>(null);

  useEffect(() => {
    api.get<SitioSchemas['RubroPagesList']>('/admin/web/rubros').then((res) => setItems(res.data.items)).catch((err) => setError(apiError(err, 'No se pudieron cargar las páginas de rubro.')));
  }, []);

  return (
    <section className="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 sm:p-6 space-y-4" data-rubro-pages>
      <SectionTitle>Páginas de rubro</SectionTitle>
      <p className="text-xs text-slate-500">Cada rubro tiene su propia página en el sitio. Entra a una para cambiar su título, sus beneficios, sus preguntas, su imagen y cómo sale en Google.</p>
      <ErrorAlert message={error} />
      <ul className="grid grid-cols-1 md:grid-cols-2 gap-2">
        {items.map((item) => (
          <li key={item.slug} className="flex items-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 min-w-0">
            <Link href={`/admin/site/rubros/${item.slug}`} className="flex-1 min-w-0 text-sm font-semibold text-brand-accent hover:text-brand-ink">{item.name}</Link>
            <button type="button" onClick={() => setSigning(item)} aria-label={`Editar el letrero de ${item.name}`} className="min-h-10 px-1 text-[13px] font-semibold text-slate-600 underline underline-offset-2 hover:text-brand-ink cursor-pointer">Letrero</button>
            {item.noindex && <Badge tone="bg-amber-50 text-amber-800" nowrap>Fuera de Google</Badge>}
            {item.edited && <Badge tone="bg-emerald-50 text-emerald-700" nowrap>Editada</Badge>}
            <a href={`/rubros/${item.slug}`} target="_blank" rel="noopener noreferrer" aria-label={`Ver la página de ${item.name}`} className="p-1.5 rounded-lg text-slate-500 hover:text-brand-ink hover:bg-slate-50 shrink-0"><ExternalLink size={15} /></a>
          </li>
        ))}
      </ul>
      {signing && <RubroSignDrawer key={signing.slug} row={signing} onClose={() => setSigning(null)} onSaved={(row) => setItems((old) => old.map((item) => (item.slug === row.slug ? row : item)))} />}
    </section>
  );
}
