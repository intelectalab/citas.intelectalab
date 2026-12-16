'use client';

import { useState, useTransition } from 'react';
import { useRouter } from 'next/navigation';
import { Loader2, LocateFixed, Search, SlidersHorizontal, X } from 'lucide-react';
import Select from '@/app/components/common/Select';
import Sheet from './Sheet';
import { SHORT_DAYS, WEEKDAYS, searchHref, type MarketFilters, type SearchState } from './market';

const DAY_OPTIONS = [
  { value: 'hoy', label: 'Hoy' },
  { value: 'manana', label: 'Mañana' },
  ...[1, 2, 3, 4, 5, 6, 0].map((day) => ({ value: SHORT_DAYS[day], label: WEEKDAYS[day] })),
];


export default function SearchBar({ filters, initial }: { filters: MarketFilters; initial: SearchState }) {
  const router = useRouter();
  const [pending, startTransition] = useTransition();
  const [state, setState] = useState(initial);
  const [sheet, setSheet] = useState(false);
  const [locating, setLocating] = useState(false);

  const go = (next: SearchState) => {
    setState(next);
    startTransition(() => router.push(searchHref(next)));
  };

  const types = filters.types.filter((type) => !state.grupo || !type.group || filters.groups.find((group) => group.slug === state.grupo)?.name === type.group);
  const groupOptions = filters.groups.map((group) => ({ value: group.slug, label: `${group.name} (${group.total})` }));
  const typeOptions = types.map((type) => ({ value: type.slug, label: `${type.name} (${type.total})` }));
  const districtOptions = filters.districts.map((district) => ({ value: district.slug, label: `${district.name} (${district.total})`, group: district.zone ? 'En la zona' : 'Otros distritos' }));
  const active = [state.grupo, state.rubro, state.distrito, state.dia].filter(Boolean).length;
  const near = Boolean(state.lat && state.lng);

  const locate = () => {
    if (!('geolocation' in navigator)) return;
    setLocating(true);
    navigator.geolocation.getCurrentPosition(
      (position) => {
        setLocating(false);
        go({ ...state, lat: position.coords.latitude.toFixed(3), lng: position.coords.longitude.toFixed(3) });
      },
      () => setLocating(false),
      { enableHighAccuracy: false, timeout: 10000, maximumAge: 600000 },
    );
  };

  const fields = (live: boolean) => {
    const update = (patch: Partial<SearchState>) => {
      const next = { ...state, ...patch };
      if (live) go(next);
      else setState(next);
    };
    return (
      <>
        {groupOptions.length > 1 && (
          <Select label={live ? undefined : 'Tipo de negocio'} ariaLabel="Tipo de negocio" variant={live ? 'chip' : 'field'} placeholder="Todos los negocios" options={groupOptions} value={state.grupo} onChange={(e) => update({ grupo: String(e.target.value), rubro: '' })} />
        )}
        <Select label={live ? undefined : 'Rubro'} ariaLabel="Rubro" variant={live ? 'chip' : 'field'} placeholder="Todos los rubros" options={typeOptions} value={state.rubro} onChange={(e) => update({ rubro: String(e.target.value) })} />
        <Select label={live ? undefined : 'Distrito'} ariaLabel="Distrito" variant={live ? 'chip' : 'field'} placeholder="Todos los distritos" options={districtOptions} value={state.distrito} onChange={(e) => update({ distrito: String(e.target.value) })} />
        <Select label={live ? undefined : 'Día'} ariaLabel="Día" variant={live ? 'chip' : 'field'} placeholder="Cualquier día" options={DAY_OPTIONS} value={state.dia} onChange={(e) => update({ dia: String(e.target.value) })} />
      </>
    );
  };

  return (
    <div className="space-y-3" data-market-search>
      <form
        role="search"
        onSubmit={(event) => { event.preventDefault(); go(state); }}
        className="flex items-center gap-2 rounded-2xl border border-slate-200 bg-white p-1.5 pl-3.5 shadow-sm focus-within:border-brand-accent"
      >
        <Search size={18} className="shrink-0 text-slate-500" />
        <input
          type="search"
          value={state.q}
          onChange={(event) => setState({ ...state, q: event.target.value })}
          maxLength={80}
          placeholder="¿Qué buscas? Ej.: corte de cabello"
          aria-label="¿Qué buscas?"
          className="min-w-0 flex-1 bg-transparent py-2 text-sm text-slate-800 placeholder:text-slate-500 focus:outline-hidden"
          data-search-input
        />
        <button type="submit" className="inline-flex items-center gap-1.5 rounded-xl bg-brand px-4 py-2.5 text-sm font-bold text-white hover:bg-brand-hover" data-search-submit>
          {pending ? <Loader2 size={15} className="animate-spin" /> : <Search size={15} className="sm:hidden" />}<span className="hidden sm:inline">Buscar</span>
        </button>
      </form>

      <div className="flex flex-wrap items-center gap-2">
        <button type="button" onClick={() => setSheet(true)} className="md:hidden inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-bold text-brand-ink" data-filters-open>
          <SlidersHorizontal size={15} /> Filtros{active ? ` (${active})` : ''}
        </button>
        <div className="hidden md:flex flex-wrap items-center gap-2" data-filters-inline>{fields(true)}</div>
        {near ? (
          <button type="button" onClick={() => go({ ...state, lat: '', lng: '' })} className="inline-flex items-center gap-1.5 rounded-xl border border-brand-accent bg-brand-tint px-3.5 py-2 text-sm font-bold text-brand-soft-ink" data-near="on">
            <LocateFixed size={15} /> Cerca de ti <X size={14} aria-label="Quitar" />
          </button>
        ) : (
          <button type="button" onClick={locate} disabled={locating} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-bold text-brand-ink hover:bg-slate-50 disabled:opacity-60" data-near="off">
            {locating ? <Loader2 size={15} className="animate-spin" /> : <LocateFixed size={15} />} Cerca de mí
          </button>
        )}
        {(active > 0 || state.q || near) && (
          <button type="button" onClick={() => go({ q: '', grupo: '', rubro: '', distrito: '', dia: '', lat: '', lng: '' })} className="text-xs font-semibold text-slate-600 underline-offset-2 hover:underline" data-filters-clear>Quitar filtros</button>
        )}
      </div>

      <Sheet
        open={sheet}
        onClose={() => setSheet(false)}
        title="Filtros"
        name="filters"
        footer={<button type="button" onClick={() => { setSheet(false); go(state); }} className="w-full rounded-xl bg-brand px-4 py-3 text-sm font-bold text-white hover:bg-brand-hover" data-filters-apply>Ver resultados</button>}
      >
        <div className="space-y-4">{fields(false)}</div>
      </Sheet>
    </div>
  );
}
