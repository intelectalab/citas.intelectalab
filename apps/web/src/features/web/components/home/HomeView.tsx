import { Fragment } from 'react';
import Link from 'next/link';
import { DEFAULT_HOME, EMPTY_CONTENT, type SiteData } from '../../web';
import { DEFAULT_BIG } from '../../rubros';
import { Faq, PostCards } from '../Sections';
import { Partners, Results, Testimonials, TrustBadges } from '../HomeExtras';
import { VideoChapters } from '../SiteVideo';
import PricingPlans from '../PricingPlans';
import RubroWall from '../RubroWall';
import { ByHand, CallMe, Hero, KnowClients, SectionHead } from './HomeSections';
import OwnPage from './OwnPage';
import TeamAgenda from './TeamAgenda';

const LATER = '[content-visibility:auto] [contain-intrinsic-size:auto_720px]';
const WRAP = 'max-w-6xl mx-auto px-4 sm:px-6 py-16 sm:py-24 space-y-9';
const MORE = 'inline-block font-semibold text-brand-ink underline underline-offset-4 hover:text-brand-accent';

export default function HomeView({ data }: { data: SiteData }) {
  const { site, plans, business_types: types, posts, images } = data;
  const content = site.content ?? EMPTY_CONTENT;
  const home = site.home ?? DEFAULT_HOME;
  const text = (id: string) => home.texts[id] ?? DEFAULT_HOME.texts[id];

  const blocks: Record<string, () => React.ReactNode> = {
    rubros: () => types.length > 0 && (
      <section className={`${WRAP} ${LATER}`} id="rubros" data-home-section="rubros">
        <SectionHead title={site.texts.rubros_title} text={site.texts.rubros_text} />
        <RubroWall types={types} images={images} big={home.big_rubros.length ? home.big_rubros : DEFAULT_BIG} />
        <Link href="/rubros" className={MORE}>Ver qué trae cada rubro</Link>
      </section>
    ),
    agenda: () => (
      <section className={`${WRAP} ${LATER}`} data-home-section="agenda">
        <SectionHead {...text('agenda')} />
        <TeamAgenda />
      </section>
    ),
    funciones: () => <ByHand text={text('funciones')} />,
    propia: () => (
      <>
        <OwnPage types={types.map(({ slug, tones }) => ({ slug, tones }))} images={images} text={text('propia')} />
        {content.video && (
          <section className={`${WRAP} ${LATER}`} id="video">
            <SectionHead title={content.video.title || `Mira ${site.product_name} en acción`} />
            <VideoChapters video={content.video} />
          </section>
        )}
      </>
    ),
    clientes: () => <KnowClients text={text('clientes')} image={images?.clientes} />,
    results: () => <Results items={content.results} />,
    testimonials: () => <Testimonials items={content.testimonials} />,
    planes: () => plans.length > 0 && (
      <section className={WRAP} id="planes" data-home-section="planes">
        <SectionHead title={site.landing?.plans_title || site.texts.pricing_title} text={site.landing?.plans_text || site.texts.pricing_text} />
        <PricingPlans plans={plans} allowSignup={site.allow_signup} />
        <Link href="/precios" className={MORE}>Comparar planes en detalle</Link>
      </section>
    ),
    badges: () => <TrustBadges badges={content.trust_badges} />,
    blog: () => posts.length > 0 && (
      <section className={`${WRAP} ${LATER}`} data-home-section="blog">
        <SectionHead {...text('blog')} />
        <PostCards posts={posts.slice(0, 3)} images={images} />
        <Link href="/blog" className={MORE}>Ver todos los artículos</Link>
      </section>
    ),
    preguntas: () => site.faq.length > 0 && (
      <section className={`max-w-6xl mx-auto px-4 sm:px-6 py-16 sm:py-24 grid grid-cols-1 lg:grid-cols-[1fr_1.6fr] gap-8 lg:gap-14 ${LATER}`} data-home-section="preguntas">
        <SectionHead {...text('preguntas')} />
        <Faq items={site.faq} lines />
      </section>
    ),
    partners: () => <Partners partners={content.partners} allowContact={site.contact_form} />,
    demo: () => <CallMe site={site} text={text('demo')} image={images?.contacto} />,
  };

  return (
    <>
      <Hero site={site} plans={plans} image={images?.portada ?? (site.landing?.image_url ? { url: site.landing.image_url } : null)} />
      {home.sections.filter((section) => section.on && blocks[section.id]).map((section) => <Fragment key={section.id}>{blocks[section.id]()}</Fragment>)}
    </>
  );
}
