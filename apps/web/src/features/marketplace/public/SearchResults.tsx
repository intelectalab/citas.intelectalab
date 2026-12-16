import Link from 'next/link';
import { ChevronLeft, ChevronRight, SearchX } from 'lucide-react';
import ResultCard from './ResultCard';
import ResultsMap from './ResultsMap';
import { searchHref, type MarketSearch, type SearchState } from './market';

const pageButton = 'inline-flex items-center gap-1 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-bold text-brand-ink hover:bg-slate-50';

export default function SearchResults({ data, state, dayText }: { data: MarketSearch; state: SearchState; dayText: string | null }) {
  const all = [...data.featured, ...data.items];
  const href = (page: number) => searchHref({ ...state, pagina: page > 1 ? String(page) : '' });

  return (
    <div className="space-y-5" data-market-results={data.total}>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-slate-600" aria-live="polite"><strong className="text-brand-ink">{data.total}</strong> {data.total === 1 ? 'negocio encontrado' : 'negocios encontrados'}</p>
        <ResultsMap cards={all} district={state.distrito || null} />
      </div>

      {data.featured.length > 0 && (
        <section className="space-y-3 rounded-3xl border border-brand-accent/30 bg-brand-tint/60 p-3 sm:p-4" data-featured-block>
          <h2 className="text-sm font-black text-brand-soft-ink">Destacados</h2>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            {data.featured.map((card) => <ResultCard key={card.slug} card={card} dayText={dayText} />)}
          </div>
        </section>
      )}

      {data.items.length > 0 ? (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
          {data.items.map((card) => <ResultCard key={card.slug} card={card} dayText={dayText} />)}
        </div>
      ) : data.featured.length === 0 && (
        <div className="rounded-3xl border border-slate-200 bg-white p-8 text-center space-y-2" data-market-empty>
          <SearchX size={28} className="mx-auto text-slate-500" />
          <p className="font-bold text-brand-ink">No encontramos negocios con esos filtros</p>
          <p className="text-sm text-slate-600">Prueba con otra palabra, otro distrito o cualquier día.</p>
          <Link href="/buscar" className="inline-block pt-1 text-sm font-bold text-brand-accent hover:text-brand-ink">Ver todos los negocios</Link>
        </div>
      )}

      {data.pages > 1 && (
        <nav className="flex items-center justify-center gap-3" aria-label="Páginas" data-market-pager>
          {data.page > 1 ? <Link href={href(data.page - 1)} className={pageButton} rel="prev"><ChevronLeft size={15} /> Anterior</Link> : <span className={`${pageButton} opacity-40`} aria-hidden="true"><ChevronLeft size={15} /> Anterior</span>}
          <span className="text-xs font-medium text-slate-600">Página {data.page} de {data.pages}</span>
          {data.page < data.pages ? <Link href={href(data.page + 1)} className={pageButton} rel="next">Siguiente <ChevronRight size={15} /></Link> : <span className={`${pageButton} opacity-40`} aria-hidden="true">Siguiente <ChevronRight size={15} /></span>}
        </nav>
      )}
    </div>
  );
}
