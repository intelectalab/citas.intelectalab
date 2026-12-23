import type { Metadata } from 'next';
import { orNull } from '@/features/web/api';
import { getSite } from '@/features/web/site';
import { findStatus, marketFilters } from '@/features/marketplace/public/load';
import SearchPage, { ComingSoon, readSearch } from '@/features/marketplace/public/SearchPage';

type Props = { searchParams: Promise<Record<string, string | string[] | undefined>> };

export async function generateMetadata({ searchParams }: Props): Promise<Metadata> {
  const status = await findStatus();
  if (!status.search_open) {
    return { title: `Muy pronto: busca y reserva en ${status.zone}`, description: `El buscador de negocios de ${status.zone} abre muy pronto. Si tienes un negocio, ya puedes tener tu ficha.`, robots: { index: false, follow: true }, alternates: { canonical: '/buscar' } };
  }
  const raw = await searchParams;
  const filtered = Object.keys(raw).length > 0;
  const title = `Busca y reserva tu cita en ${status.zone}`;
  const description = `Salones, barberías, consultorios, veterinarias y más en ${status.zone}. Compara precios y reseñas, y reserva en línea.`;

  return { title, description, alternates: { canonical: '/buscar' }, robots: filtered ? { index: false, follow: true } : undefined, openGraph: { title, description, url: '/buscar' } };
}

export default async function BuscarPage({ searchParams }: Props) {
  const [status, { site }] = await Promise.all([findStatus(), getSite()]);
  if (!status.search_open) return <ComingSoon zone={status.zone} allowSignup={site.allow_signup} />;

  const [filters, raw] = await Promise.all([marketFilters().catch(orNull), searchParams]);
  const state = readSearch(raw);

  return (
    <SearchPage
      filters={filters ?? { groups: [], types: [], districts: [] }}
      state={state}
      heading={`Encuentra y reserva en ${status.zone}`}
      intro="Busca el servicio que necesitas, mira precios y reseñas, y reserva la hora que te acomoda."
    />
  );
}
