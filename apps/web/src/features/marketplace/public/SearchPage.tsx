import Link from 'next/link';
import { ArrowRight, CalendarCheck, MapPin, Search, Store } from 'lucide-react';
import SearchBar from './SearchBar';
import SearchResults from './SearchResults';
import { orNull } from '@/features/web/api';
import { marketSearch } from './load';
import { dayFromParam, dayLabel, type MarketFilters, type SearchState } from './market';

type Raw = Record<string, string | string[] | undefined>;

const one = (value: string | string[] | undefined) => (Array.isArray(value) ? value[0] : value)?.trim() ?? '';
const slugOk = (value: string) => (/^[a-z0-9-]{1,100}$/.test(value) ? value : '');
const coord = (value: string, max: number) => {
  const number = Number(value);
  return value !== '' && Number.isFinite(number) && Math.abs(number) <= max ? number.toFixed(3) : '';
};

export function readSearch(raw: Raw, fixed: Partial<SearchState> = {}): SearchState & { pagina: number } {
  const lat = coord(one(raw.lat), 90);
  const lng = coord(one(raw.lng), 180);
  return {
    q: one(raw.q).slice(0, 80),
    grupo: slugOk(one(raw.grupo)),
    rubro: slugOk(one(raw.rubro)),
    distrito: slugOk(one(raw.distrito)),
    dia: dayFromParam(one(raw.dia)) === null ? '' : one(raw.dia),
    lat: lat && lng ? lat : '',
    lng: lat && lng ? lng : '',
    ...fixed,
    pagina: Math.min(100, Math.max(1, Number.parseInt(one(raw.pagina), 10) || 1)),
  };
}

export async function runSearch(state: SearchState & { pagina: number }) {
  return marketSearch({
    q: state.q,
    group: state.grupo,
    type: state.rubro,
    district: state.distrito,
    day: dayFromParam(state.dia),
    lat: state.lat ? Number(state.lat) : null,
    lng: state.lng ? Number(state.lng) : null,
    page: state.pagina,
  });
}

export default async function SearchPage({ filters, state, heading, intro, crumbs }: { filters: MarketFilters; state: SearchState & { pagina: number }; heading: string; intro: string; crumbs?: { href: string; label: string }[] }) {
  const data = await runSearch(state).catch(orNull);
  const { pagina, ...plain } = state;

  return (
    <div className="max-w-6xl mx-auto px-4 sm:px-6 py-6 sm:py-10 space-y-6" data-market-search-page data-page={pagina}>
      <header className="space-y-2">
        {crumbs && (
          <nav aria-label="Ruta" className="text-xs text-slate-500">
            {crumbs.map((crumb) => <span key={crumb.href}><Link href={crumb.href} className="hover:text-brand-ink">{crumb.label}</Link> / </span>)}
            <span aria-current="page">{heading}</span>
          </nav>
        )}
        <h1 className="text-2xl sm:text-4xl font-black text-brand-ink tracking-tight">{heading}</h1>
        <p className="text-sm sm:text-base text-slate-600 max-w-2xl">{intro}</p>
      </header>
      <SearchBar key={JSON.stringify(plain)} filters={filters} initial={plain} />
      {data ? (
        <SearchResults data={data} state={plain} dayText={dayLabel(state.dia)} />
      ) : (
        <p className="rounded-2xl border border-slate-200 bg-white p-5 text-sm text-slate-600" role="alert">No pudimos cargar los resultados. Inténtalo otra vez en un momento.</p>
      )}
    </div>
  );
}

export function ComingSoon({ zone, allowSignup }: { zone: string; allowSignup: boolean }) {
  const steps = [
    { icon: Search, title: 'Buscas lo que necesitas', text: 'Un corte, una limpieza dental o el baño de tu mascota, cerca de ti.' },
    { icon: MapPin, title: 'Comparas cerca de ti', text: 'Precios desde, reseñas de clientes reales y cómo llegar.' },
    { icon: CalendarCheck, title: 'Reservas en un minuto', text: 'Eliges el día y la hora libre, sin llamar ni crear cuenta.' },
  ];

  return (
    <div className="max-w-4xl mx-auto px-4 sm:px-6 py-12 sm:py-20 space-y-10" data-market-coming-soon>
      <header className="text-center space-y-4">
        <span className="inline-flex items-center gap-1.5 rounded-full bg-brand-tint px-3 py-1 text-xs font-bold text-brand-soft-ink">Muy pronto</span>
        <h1 className="text-3xl sm:text-5xl font-black text-brand-ink tracking-tight">Muy pronto en {zone}</h1>
        <p className="mx-auto max-w-2xl text-sm sm:text-base text-slate-600">
          Estamos preparando un buscador para que encuentres negocios de tu zona y reserves tu cita en línea. Lo abriremos cuando haya suficientes negocios para que siempre encuentres buenas opciones cerca de ti.
        </p>
      </header>
      <ol className="grid grid-cols-1 md:grid-cols-3 gap-4">
        {steps.map((step) => (
          <li key={step.title} className="rounded-2xl border border-slate-200 bg-white p-5">
            <step.icon className="h-6 w-6 text-brand-accent" />
            <h2 className="mt-3 font-bold text-brand-ink">{step.title}</h2>
            <p className="mt-1 text-sm text-slate-600">{step.text}</p>
          </li>
        ))}
      </ol>
      <section className="rounded-3xl border border-slate-200 bg-white p-6 sm:p-8 flex flex-col sm:flex-row sm:items-center gap-5" data-market-business-cta>
        <span className="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-brand-tint text-brand-soft-ink"><Store size={24} /></span>
        <div className="flex-1 space-y-1">
          <h2 className="text-lg font-black text-brand-ink">¿Tienes un negocio?</h2>
          <p className="text-sm text-slate-600">Ya puedes tener tu ficha con fotos, servicios, horarios y reseñas. Aparece en Google desde el primer día y tus clientes reservan desde ahí. Cuando abra el buscador, también saldrás aquí.</p>
        </div>
        {allowSignup && (
          <Link href="/register" className="inline-flex items-center justify-center gap-2 rounded-xl bg-brand px-5 py-3 text-sm font-bold text-white hover:bg-brand-hover" data-cta="marketplace">
            Probar gratis y crear mi ficha <ArrowRight size={16} className="text-brand-soft" />
          </Link>
        )}
      </section>
    </div>
  );
}
