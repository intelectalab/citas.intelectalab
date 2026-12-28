import type { Metadata } from 'next';
import { ClosingBand } from '@/features/web/components/Sections';
import RubroMosaic from '@/features/web/components/RubroMosaic';
import { MOSAIC_ORDER, groupPhrase, sortTypes } from '@/features/web/rubros';
import { clip, jsonLd, siteUrl } from '@/features/web/web';
import { getSite } from '@/features/web/site';
import { shareImages } from '@/lib/brand';

export const revalidate = 60;

export async function generateMetadata(): Promise<Metadata> {
  const { site, business_types } = await getSite();
  const title = 'Software para tu rubro';
  const description = clip(`${site.texts.rubros_text} ${business_types.map((type) => type.short_name).join(', ')}.`);

  return { title, description, alternates: { canonical: '/rubros' }, openGraph: { title, description, url: '/rubros', images: shareImages(site.product_name) } };
}

export default async function BusinessTypesPage() {
  const { site, business_types, rubro_groups, images } = await getSite();
  const groups = (rubro_groups ?? []).map((g) => ({ ...g, types: sortTypes(business_types.filter((t) => t.group === g.name), MOSAIC_ORDER) })).filter((g) => g.types.length > 0);
  const loose = business_types.filter((t) => !groups.some((g) => g.types.includes(t)));
  const url = await siteUrl(site);
  const schema = {
    '@context': 'https://schema.org',
    '@type': 'ItemList',
    name: `Rubros de ${site.product_name}`,
    itemListElement: business_types.map((type, index) => ({ '@type': 'ListItem', position: index + 1, name: type.name, url: `${url}/rubros/${type.slug}` })),
  };

  return (
    <>
      <script type="application/ld+json" dangerouslySetInnerHTML={jsonLd(schema)} />
      <section className="max-w-6xl mx-auto px-4 sm:px-6 py-12 sm:py-20 space-y-12 sm:space-y-16">
        <div className="max-w-3xl space-y-3">
          <h1 className="text-4xl sm:text-6xl font-semibold leading-[1.05] text-brand-ink tracking-tight text-balance">{site.texts.rubros_title}</h1>
          {site.texts.rubros_text && <p className="text-lg text-ink-soft">{site.texts.rubros_text}</p>}
        </div>
        {groups.map((group, index) => (
          <div key={group.name} className="space-y-5" data-rubro-group={group.name}>
            <div className="flex flex-wrap items-baseline gap-x-6 gap-y-1">
              <h2 className="text-2xl sm:text-[2.1rem] font-semibold leading-tight tracking-tight text-brand-ink">{group.name}</h2>
              <p className="text-ink-soft">{groupPhrase(group)}</p>
            </div>
            <RubroMosaic types={group.types} images={images} priority={index === 0} />
          </div>
        ))}
        {loose.length > 0 && <RubroMosaic types={sortTypes(loose, MOSAIC_ORDER)} images={images} priority={groups.length === 0} />}
      </section>
      <ClosingBand title="¿No ves tu negocio?" text="Hay una plantilla general. Te la mostramos." allowSignup={site.allow_signup} second={{ href: '/demostracion', label: 'Pedir una demostración' }} />
    </>
  );
}
