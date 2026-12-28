import type { Metadata } from 'next';
import type { SitioSchemas } from '@/types/panel';
import { shareImages } from '@/lib/brand';
import { webGet } from '@/features/web/api';
import { getSite } from '@/features/web/site';
import { clip, jsonLd } from '@/features/web/web';
import { ClosingBand, Faq } from '@/features/web/components/Sections';
import SiteImage from '@/features/web/components/SiteImage';
import DemoForm from '@/features/web/components/demo/DemoForm';
import DemoTry from '@/features/web/components/demo/DemoTry';

export const revalidate = 60;

type Payload = SitioSchemas['DemoPageData'];

const TITLE = 'text-3xl sm:text-[2.4rem] leading-tight font-semibold tracking-tight text-brand-ink';
const BARS = ['bg-cta', 'bg-violet-brand', 'bg-green-brand'];

export async function generateMetadata(): Promise<Metadata> {
  const [{ site }, data] = await Promise.all([getSite(), webGet<Payload>('/web/demo')]);
  const title = 'Pide una demostración gratis';
  const description = clip(data?.page.text ?? `Una persona del equipo te muestra ${site.product_name} con servicios como los tuyos.`);

  return { title, description, alternates: { canonical: '/demostracion' }, openGraph: { title, description, url: '/demostracion', images: shareImages(site.product_name) } };
}

export default async function DemoPage() {
  const [{ site, business_types, images }, data] = await Promise.all([getSite(), webGet<Payload>('/web/demo')]);
  const page = data?.page ?? null;
  const minutes = page?.minutes ?? 0;
  const cuts = [0, Math.round(minutes / 4), Math.round((minutes * 3) / 4), minutes];
  const steps = page?.steps ?? [];
  const schema = page?.faq.length ? { '@context': 'https://schema.org', '@type': 'FAQPage', mainEntity: page.faq.map((item) => ({ '@type': 'Question', name: item.q, acceptedAnswer: { '@type': 'Answer', text: item.a } })) } : null;
  const types = business_types.map(({ slug, short_name }) => ({ value: slug, label: short_name }));

  return (
    <>
      {schema && <script type="application/ld+json" dangerouslySetInnerHTML={jsonLd(schema)} />}
      <section className="relative bg-brand text-white" data-demo-hero>
        <div className="max-w-6xl mx-auto px-4 sm:px-6 grid grid-cols-1 lg:grid-cols-[1fr_1.05fr] gap-9 lg:gap-12 py-10 sm:py-14">
          <div className="flex flex-col gap-6 min-w-0">
            <h1 className="text-4xl sm:text-[3.4rem] font-semibold leading-[1.05] tracking-tight text-balance">{page?.title ?? `Mira ${site.product_name} funcionando con tu negocio`}</h1>
            {page?.text && <p className="text-lg sm:text-xl leading-relaxed">{page.text}</p>}
            {page && page.points.length > 0 && <ul className="space-y-1.5 font-semibold">{page.points.map((point) => <li key={point}>{point}</li>)}</ul>}
            <SiteImage image={images?.demo} sizes="(min-width: 1024px) 36rem, 100vw" className="hidden lg:block w-full flex-1 min-h-64 max-h-96 rounded-3xl" priority />
          </div>
          {data?.open && data.days.length > 0 ? <DemoForm days={data.days} types={types} /> : (
            <div className="self-start rounded-3xl bg-white p-6 sm:p-8 text-ink space-y-3" data-demo-closed>
              <h2 className="text-2xl font-semibold text-brand-ink">Por ahora no recibimos pedidos desde aquí</h2>
              <p className="text-ink-soft">Escríbenos y coordinamos la demostración contigo.</p>
              <p className="flex flex-wrap gap-x-5 gap-y-2 font-semibold text-brand-ink">
                {site.whatsapp && <a href={`https://wa.me/${site.whatsapp}?text=${encodeURIComponent(site.whatsapp_message)}`} target="_blank" rel="noopener noreferrer" className="underline underline-offset-4">WhatsApp</a>}
                {site.phone && <a href={`tel:${site.phone.replace(/\s/g, '')}`} className="underline underline-offset-4">{site.phone}</a>}
                {site.email && <a href={`mailto:${site.email}`} className="underline underline-offset-4 break-all">{site.email}</a>}
              </p>
            </div>
          )}
          <SiteImage image={images?.demo} sizes="100vw" className="lg:hidden w-full h-64 rounded-3xl" />
        </div>
      </section>

      {steps.length === 3 && (
        <section className="max-w-6xl mx-auto px-4 sm:px-6 py-16 sm:py-20 space-y-8" data-demo-steps>
          <h2 className={TITLE}>Qué pasa en esos {minutes} minutos</h2>
          <ol className="grid grid-cols-1 lg:grid-cols-[1fr_2fr_1fr] gap-x-1 gap-y-8">
            {steps.map((step, index) => <li key={step.title}><span className={`block h-2.5 ${BARS[index]}`} aria-hidden="true" /><p className="mt-5 text-ink-muted">Minutos {cuts[index]} a {cuts[index + 1]}</p><h3 className="mt-1 text-xl font-semibold text-brand-ink">{step.title}</h3><p className="mt-1.5 max-w-[42ch] pr-4 text-ink-soft">{step.text}</p></li>)}
          </ol>
        </section>
      )}

      <DemoTry types={business_types.map(({ slug, short_name, tagline, tones, examples, own_name }) => ({ slug, short_name, tagline, tones, examples, own_name }))} images={images} allowSignup={site.allow_signup} examples={data?.examples} />

      {page && (page.prepare.length > 0 || page.faq.length > 0) && (
        <section className="max-w-6xl mx-auto px-4 sm:px-6 py-16 sm:py-20 grid grid-cols-1 lg:grid-cols-2 gap-12">
          {page.prepare.length > 0 && <div className="space-y-4"><h2 className={TITLE}>Qué tener a la mano</h2><p className="text-lg text-ink-soft">No hace falta preparar nada, pero con esto la demostración te sirve más.</p><ul className="divide-y divide-slate-300 border-t border-slate-300">{page.prepare.map((item) => <li key={item} className="py-4 text-lg text-brand-ink">{item}</li>)}</ul></div>}
          {page.faq.length > 0 && <div className="space-y-4"><h2 className={TITLE}>Antes de pedirla</h2><Faq items={page.faq} lines /></div>}
        </section>
      )}

      <ClosingBand title={page?.closing_title ?? 'También puedes empezar por tu cuenta'} text={page?.closing_text} allowSignup={site.allow_signup} second={{ href: '/precios', label: 'Ver precios' }} />
    </>
  );
}
