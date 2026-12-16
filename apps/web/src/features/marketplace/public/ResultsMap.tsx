'use client';

import { useState } from 'react';
import Link from 'next/link';
import { Map as MapIcon, X } from 'lucide-react';
import TileMap, { DISTRICT_CENTERS } from '@/features/marketplace/TileMap';
import { ratingText, type SearchCard } from './market';

export default function ResultsMap({ cards, district }: { cards: SearchCard[]; district?: string | null }) {
  const [open, setOpen] = useState(false);
  const [selected, setSelected] = useState<string | null>(null);

  const points = cards.flatMap((card) => {
    const place = card.locations.find((item) => item.latitude !== null && item.longitude !== null);
    return place ? [{ latitude: place.latitude as number, longitude: place.longitude as number, label: card.name, id: card.slug }] : [];
  });
  const chosen = cards.find((card) => card.slug === selected) ?? null;
  const center = (district && DISTRICT_CENTERS[district]) || points[0] || null;

  if (points.length === 0) return null;

  return (
    <div className={`flex flex-col items-end gap-3 ${open ? 'basis-full' : ''}`} data-results-map={open ? 'open' : 'closed'}>
      <button type="button" onClick={() => setOpen((value) => !value)} aria-expanded={open} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-bold text-brand-ink hover:bg-slate-50" data-map-toggle>
        {open ? <X size={16} /> : <MapIcon size={16} />} {open ? 'Ocultar mapa' : 'Ver mapa'}
      </button>
      {open && (
        <div className="w-full space-y-2">
          <TileMap points={points} center={center} zoom={district ? 14 : 13} height={360} selected={selected} onSelect={setSelected} label="Mapa de resultados" />
          {chosen ? (
            <Link href={`/negocio/${chosen.slug}`} className="flex items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 hover:border-brand-accent" data-map-card={chosen.slug}>
              <span className="min-w-0">
                <span className="block truncate text-sm font-black text-brand-ink">{chosen.name}</span>
                <span className="block text-xs text-slate-600">{[chosen.business_type, chosen.locations[0]?.district, chosen.rating !== null && chosen.reviews > 0 ? `★ ${ratingText(chosen.rating)}` : null].filter(Boolean).join(' · ')}</span>
              </span>
              <span className="shrink-0 text-xs font-bold text-brand-accent">Ver ficha</span>
            </Link>
          ) : (
            <p className="text-xs text-slate-500">Toca un punto para ver el negocio.</p>
          )}
        </div>
      )}
    </div>
  );
}
