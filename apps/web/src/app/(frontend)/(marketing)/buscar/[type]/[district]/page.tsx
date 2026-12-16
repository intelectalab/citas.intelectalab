import type { Metadata } from 'next';
import { notFound } from 'next/navigation';
import { jsonLd, siteUrl } from '@/features/web/web';
import { getSite } from '@/features/web/site';
import { marketFilters, marketStatus } from '@/features/marketplace/public/load';
import SearchPage, { readSearch, runSearch } from '@/features/marketplace/public/SearchPage';
import { typePlural, type MarketFilters } from '@/features/marketplace/public/market';

type Props = { params: Promise<{ type: string; district: string }>; searchParams: Promise<Record<string, string | string[] | undefined>> };

const SLUG = /^[a-z0-9-]{1,100}$/;

async function resolve(type: string, district: string): Promise<{ filters: MarketFilters; typeName: string; districtName: string } | null> {
  if (!SLUG.test(type) || !SLUG.test(district)) return null;
  const status = await marketStatus();
  if (!status.search_open) return null;
  const filters = await marketFilters();
  if (!filters) return null;
  const foundType = filters.types.find((item) => item.slug === type);
  const foundDistrict = filters.districts.find((item) => item.slug === district);
  if (!foundType || !foundDistrict) return null;
  return { filters, typeName: typePlural(type, foundType.name), districtName: foundDistrict.name };
}

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const { type, district } = await params;
  const found = await resolve(type, district);
  if (!found) return { title: 'Página no encontrada', robots: { index: false } };
  const title = `${found.typeName} en ${found.districtName}: reserva tu cita`;
  const description = `${found.typeName} en ${found.districtName} con precios, horarios y reseñas de clientes. Elige y reserva en línea en minutos.`;
  const url = `/buscar/${type}/${district}`;

  return { title, description, alternates: { canonical: url }, openGraph: { title, description, url } };
}

export default async function TypeDistrictPage({ params, searchParams }: Props) {
  const { type, district } = await params;
  const [found, raw, { site }] = await Promise.all([resolve(type, district), searchParams, getSite()]);
  if (!found) notFound();

  const state = readSearch(raw, { rubro: type, distrito: district });
  const first = await runSearch(state);
  if (!first || first.total === 0) notFound();

  const url = await siteUrl(site);
  const heading = `${found.typeName} en ${found.districtName}`;
  const schema = [
    {
      '@context': 'https://schema.org',
      '@type': 'ItemList',
      name: heading,
      numberOfItems: first.total,
      itemListElement: [...first.featured, ...first.items].map((card, index) => ({ '@type': 'ListItem', position: index + 1, url: `${url}/negocio/${card.slug}`, name: card.name })),
    },
    {
      '@context': 'https://schema.org',
      '@type': 'BreadcrumbList',
      itemListElement: [
        { '@type': 'ListItem', position: 1, name: 'Inicio', item: url },
        { '@type': 'ListItem', position: 2, name: 'Buscar', item: `${url}/buscar` },
        { '@type': 'ListItem', position: 3, name: heading, item: `${url}/buscar/${type}/${district}` },
      ],
    },
  ];

  return (
    <>
      <script type="application/ld+json" dangerouslySetInnerHTML={jsonLd(schema)} />
      <SearchPage
        filters={found.filters}
        state={state}
        heading={heading}
        intro={`Compara ${found.typeName.toLowerCase()} en ${found.districtName}: precios desde, reseñas de clientes y horarios. Reserva en línea sin llamar.`}
        crumbs={[{ href: '/', label: 'Inicio' }, { href: '/buscar', label: 'Buscar' }]}
      />
    </>
  );
}
