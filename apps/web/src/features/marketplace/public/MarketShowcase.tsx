import Link from 'next/link';
import { ArrowRight, Search } from 'lucide-react';
import ResultCard from './ResultCard';
import { marketSearch, marketStatus } from './load';

type Props = {
  title: string;
  intro?: string;
  type?: string;
  limit?: number;
  searchBox?: boolean;
  className?: string;
};

const FEW = 3;

export default async function MarketShowcase({ title, intro, type, limit = 3, searchBox = false, className = '' }: Props) {
  const status = await marketStatus();
  if (!status.search_open) return null;

  const result = await marketSearch({ type });
  const cards = [...(result?.featured ?? []), ...(result?.items ?? [])]
    .filter((card, index, all) => all.findIndex((other) => other.slug === card.slug) === index)
    .slice(0, limit);
  if (cards.length === 0 && !searchBox) return null;

  const total = result?.total ?? cards.length;
  const more = type ? `/buscar?rubro=${encodeURIComponent(type)}` : '/buscar';

  return (
    <section className={`space-y-6 ${className}`} data-market-showcase={type ?? 'todos'}>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="space-y-1 max-w-2xl">
          <h2 className="text-2xl sm:text-3xl font-black text-brand-ink tracking-tight">{title}</h2>
          {intro && <p className="text-sm text-slate-500">{intro}</p>}
        </div>
        {cards.length > 0 && (
          <Link href={more} className="inline-flex items-center gap-1.5 text-sm font-bold text-brand-accent hover:text-brand-ink" data-market-more>
            Ver todos <ArrowRight className="w-4 h-4" />
          </Link>
        )}
      </div>

      {searchBox && (
        <form action="/buscar" method="get" role="search" className="flex flex-col sm:flex-row gap-2 max-w-2xl" data-market-search-box>
          <label className="relative flex-1">
            <span className="sr-only">¿Qué servicio buscas?</span>
            <Search className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-500" aria-hidden="true" />
            <input type="search" name="q" maxLength={80} placeholder="Corte, limpieza dental, uñas, vacunas..." className="w-full rounded-xl border border-slate-300 bg-white pl-10 pr-3 py-3 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-brand-accent/40" />
          </label>
          <button type="submit" className="bg-brand hover:bg-brand-hover text-white font-bold text-sm px-5 py-3 rounded-xl shadow-sm cursor-pointer">Buscar negocios</button>
        </form>
      )}

      {cards.length > 0 && (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
          {cards.map((card) => <ResultCard key={card.slug} card={card} dayText={null} />)}
        </div>
      )}

      {total < FEW && (
        <p className="text-sm text-slate-500" data-market-few>Pronto habrá más negocios en tu zona.</p>
      )}
    </section>
  );
}
