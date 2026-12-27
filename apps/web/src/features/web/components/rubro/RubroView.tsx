import Link from 'next/link';
import { Check } from 'lucide-react';
import type { SitioSchemas } from '@/types/panel';
import { MODULE_LABELS } from '@/lib/modules';
import { money, type SitePayload, type WebBusinessType, type WebPlan } from '../../web';
import { duration, nearbyTypes, toneVars } from '../../rubros';
import ContactForm from '../ContactForm';
import { Testimonials } from '../HomeExtras';
import PricingPlans from '../PricingPlans';
import RubroMosaic from '../RubroMosaic';
import RubroPhoto from '../RubroPhoto';
import { Faq, PostCards, SignupBand } from '../Sections';
import type { SiteImageData } from '../SiteImage';
import RubroCatalog from './RubroCatalog';
import RubroHours from './RubroHours';

const WRAP = 'max-w-6xl mx-auto px-4 sm:px-6';
const TITLE = 'text-3xl sm:text-[2.6rem] leading-[1.12] font-semibold tracking-tight text-[var(--d)] text-balance';
const TOOLS = ['booking', 'records', 'packages', 'memberships', 'classes', 'walkin', 'inventory', 'quotes', 'marketing', 'commissions'];
const short = (name: string) => name.split(' (')[0];

export default function RubroView({ data, site, plans, images, all }: { data: SitioSchemas['BusinessTypePage']; site: SitePayload; plans: WebPlan[]; images?: Record<string, SiteImageData>; all: WebBusinessType[] }) {
  const type = data.business_type;
  const content = type.content ?? null;
  const own = type.own_name || `tu ${type.short_name.toLowerCase()}`;
  const client = type.vocabulary.client || 'Cliente';
  const services = (type.categories ?? []).flatMap((category) => category.services).slice(0, 8);
  const main = services.find((service) => service.price >= 60) ?? services[0];
  const fields = type.record?.fields ?? [];
  const feats = content?.feats ?? [];
  const pains = content?.pains ?? [];
  const word = (text: string | null | undefined, fallback: string) => (text || fallback).toLowerCase();
  const dependents = type.vocabulary.dependents ? type.vocabulary.dependents.toLowerCase() : null;
  const steps = {
    booking: `Eligen servicio, ${word(type.vocabulary.pros, 'profesionales')} y horario desde tu página, a cualquier hora.`,
    reminder: `Cada ${word(client, 'cliente')} recibe su recordatorio y confirma con un toque.`,
    record: `La ficha de cada ${word(client, 'cliente')}${dependents ? ` y sus ${dependents}` : ''}`,
  };
  const off = new Set(type.modules_off ?? []);
  const tools = TOOLS.filter((key) => !off.has(key) && MODULE_LABELS[key]);
  const plan = plans.find((item) => item.slug === content?.plan) ?? null;
  const trial = Math.max(0, ...plans.map((item) => (item.trial_config?.has_trial === false ? 0 : item.trial_config?.trial_days ?? 0)));
  const dependent = type.vocabulary.dependent ?? null;
  const dependentName = type.slug === 'kids_therapy' ? 'Mateo' : 'Toby';
  const deposit = main ? Math.max(20, Math.round((main.price * 0.3) / 5) * 5) : 0;
  const image = data.image ?? images?.[`rubro:${type.slug}`] ?? null;
  const signup = `/register?rubro=${type.slug}`;
  const facts: [string, string][] = [
    ...(services.length ? [[`${services.length} servicios`, 'ya cargados, con precio y duración'] as [string, string]] : []),
    ...(fields.length ? [[`${fields.length} datos`, 'listos en la ficha de atención'] as [string, string]] : []),
    ...(trial ? [[`${trial} días gratis`, 'sin registrar tarjeta'] as [string, string]] : []),
    ...(plan && plan.price_monthly > 0 ? [[`${money(plan.price_monthly, plan.currency_symbol ?? 'S/')} al mes`, `${plan.name}, el plan que te conviene`] as [string, string]] : []),
  ];
  const nearby = nearbyTypes(all, type);
  const card = 'flex flex-col justify-between gap-6 rounded-xl border border-slate-300 bg-white p-6 sm:p-7';

  return (
    <div style={toneVars(type)} data-rubro-page={type.slug}>
      <section className={`relative overflow-hidden bg-[var(--d)] text-[var(--dt)] pt-6 ${facts.length ? 'pb-28' : 'pb-16'}`} data-business-hero={type.slug}>
        <svg viewBox="0 0 800 800" aria-hidden="true" className="absolute -right-72 top-96 lg:right-[calc(50%-40rem)] lg:-top-24 w-[800px] h-[800px] text-[var(--a)] opacity-50">
          {[130, 205, 280, 355].map((r) => <circle key={r} cx="400" cy="400" r={r} fill="none" stroke="currentColor" strokeWidth="1.5" />)}
        </svg>
        <div className={`${WRAP} relative space-y-8`}>
          <nav aria-label="Ruta" className="text-[15px]"><Link href="/" className="hover:underline">Inicio</Link> / <Link href="/rubros" className="hover:underline">Rubros</Link> / <span aria-current="page">{type.short_name}</span></nav>
          <div className={`grid grid-cols-1 gap-9 items-center ${image?.url ? 'lg:grid-cols-[1.08fr_1fr] lg:gap-16' : ''}`}>
            <div className="min-w-0">
              <h1 className="text-4xl sm:text-[3.6rem] font-semibold leading-[1.04] tracking-tight text-balance break-words">{content?.h1 ?? `El sistema de citas para ${own}`}</h1>
              {(content?.sub || type.description) && <p className="mt-5 mb-7 max-w-[46ch] text-lg sm:text-[19px] leading-relaxed">{content?.sub || type.description}</p>}
              <div className="flex flex-wrap gap-3">
                {site.allow_signup && <Link href={signup} data-cta="business" className="inline-flex min-h-13 items-center rounded-lg bg-[var(--a)] px-6 text-[17px] font-semibold text-[var(--at)]">Empieza gratis</Link>}
                <a href="#planes" className="inline-flex min-h-13 items-center rounded-lg border border-current px-6 text-[17px] font-semibold">Ver precios</a>
              </div>
            </div>
            {image?.url && (
              <div className="relative pb-4 pr-4">
                <span className="absolute left-4 top-4 right-0 bottom-0 rounded-xl bg-[var(--a)]" aria-hidden="true" />
                <div className="relative h-72 sm:h-[25.5rem] overflow-hidden rounded-xl bg-[color-mix(in_srgb,var(--d)_88%,white)]"><RubroPhoto image={image} sizes="(min-width: 1024px) 34rem, 100vw" priority /></div>
                {main && (
                  <>
                    <p className="absolute left-2 -bottom-3 lg:-left-8 lg:bottom-14 flex items-center gap-3 rounded-xl border border-slate-300 bg-white py-3 pl-3.5 pr-5 text-[15px] leading-snug text-ink"><span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-[var(--a)] text-[var(--at)]"><Check size={22} strokeWidth={3} aria-hidden="true" /></span><span><b className="block text-[17px] font-semibold text-[var(--d)]">Cita confirmada</b>{short(main.name)}, mañana 16:00</span></p>
                    {main.price > 0 && <p className="absolute right-0 top-4 lg:-right-2 lg:top-8 rounded-xl border border-slate-300 bg-white px-4 py-3 text-[15px] leading-snug text-ink">Adelanto por Yape<b className="block text-[22px] font-semibold text-[var(--d)]">{money(deposit)}</b></p>}
                  </>
                )}
              </div>
            )}
          </div>
        </div>
      </section>

      {facts.length > 0 && (
        <div className={WRAP}>
          <ul className="relative -mt-16 grid grid-cols-2 lg:grid-flow-col lg:auto-cols-fr lg:grid-cols-none gap-px overflow-hidden rounded-xl border border-slate-300 bg-slate-300" data-rubro-facts>
            {facts.map(([value, label]) => <li key={value} className="bg-white p-4 sm:p-6 leading-snug text-ink-soft last:odd:col-span-2 lg:last:odd:col-span-1"><b className="block text-lg sm:text-[22px] font-semibold text-[var(--d)]">{value}</b>{label}</li>)}
          </ul>
        </div>
      )}

      {pains.length > 0 && (
        <section className={`${WRAP} py-16 sm:py-22 space-y-9`} data-before-after>
          <h2 className={TITLE}>Lo que cambia en tu día</h2>
          <ul className="grid grid-cols-1 md:grid-cols-3 gap-5">
            {pains.map((pain) => (
              <li key={pain.before} className="grid grid-rows-[auto_1fr] md:row-span-2 md:grid-rows-subgrid gap-0 overflow-hidden rounded-xl">
                <div className="rounded-t-xl border border-b-0 border-slate-300 bg-white p-6 text-ink-soft"><span className="text-[15px]">Hoy</span><p className="mt-1 text-xl leading-snug">{pain.before}</p></div>
                <div className="border-t-[6px] border-[var(--a)] bg-[var(--d)] p-6 text-[var(--dt)]"><span className="text-[15px]">Con {site.product_name}</span><p className="mt-1 text-xl font-semibold leading-snug">{pain.after}</p></div>
              </li>
            ))}
          </ul>
        </section>
      )}

      {(feats.length > 0 || services.length > 0) && (
        <section className="border-y border-slate-200 bg-[color-mix(in_srgb,var(--a)_9%,white)]" data-business-benefits>
          <div className={`${WRAP} py-16 sm:py-22 space-y-9`}>
            <h2 className={TITLE}>Lo que {own} necesita</h2>
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-5">
              <article className="lg:col-span-2 grid grid-cols-1 lg:grid-cols-[1fr_1.15fr] items-center gap-6 lg:gap-11 rounded-xl bg-[var(--d)] p-6 sm:p-10 text-[var(--dt)]">
                <div><h3 className="text-[1.7rem] font-semibold leading-tight">Reservas que llegan solas</h3><p className="mt-2 text-lg">{steps.booking}</p></div>
                {services[0] && <RubroHours service={`${short(services[0].name)}, ${duration(services[0].minutes)}`} />}
              </article>
              <article className={card}>
                <div><h3 className="text-[1.3rem] font-semibold text-[var(--d)]">Menos inasistencias</h3><p className="mt-1.5 text-[17px] text-ink-soft">{steps.reminder}</p></div>
                <div className="grid gap-2 rounded-lg bg-[color-mix(in_srgb,var(--a)_14%,white)] p-4"><p className="w-fit max-w-[86%] rounded-xl rounded-tl bg-white px-3.5 py-2.5 text-ink">Hola, Rosa. Te esperamos mañana a las 16:00{dependent ? ` con ${dependentName}` : ''}. ¿Confirmas?</p><p className="ml-auto w-fit rounded-xl rounded-tr bg-[var(--d)] px-3.5 py-2.5 text-[var(--dt)]">Sí, confirmo</p></div>
              </article>
              <article className={card}>
                <div><h3 className="text-[1.3rem] font-semibold text-[var(--d)]">{steps.record}</h3><p className="mt-1.5 text-[17px] text-ink-soft">Antecedentes, notas y consentimientos en un solo lugar, siempre a mano.</p></div>
                {services.length > 0 && <ul className="ml-1.5 border-l-2 border-slate-300 pl-5 text-ink">{['Hoy', '12 nov', '3 oct'].map((when, index) => <li key={when} className="grid grid-cols-[4.6rem_minmax(0,1fr)] py-1.5"><b className="font-semibold text-[var(--d)]">{when}</b>{short((services[index] ?? services[0]).name)}</li>)}</ul>}
              </article>
            </div>
            {feats.length > 0 && (
              <ul className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-8 gap-y-7">
                {feats.map((feat) => <li key={feat.title} className="border-t-[5px] border-[var(--a)] pt-4"><h3 className="text-[1.3rem] font-semibold leading-snug text-[var(--d)]">{feat.title}</h3><p className="mt-1.5 text-[17px] text-ink-soft">{feat.text}</p></li>)}
              </ul>
            )}
          </div>
        </section>
      )}

      {(services.length > 0 || fields.length > 0) && (
        <section className={`${WRAP} py-16 sm:py-22 grid grid-cols-1 ${services.length && fields.length ? 'lg:grid-cols-[1.15fr_1fr]' : ''} gap-14 items-start`}>
          {services.length > 0 && (
            <div className="space-y-5 min-w-0">
              <div><h2 className="text-[1.7rem] sm:text-[2rem] font-semibold tracking-tight leading-tight text-[var(--d)]">Tu catálogo ya viene escrito</h2><p className="mt-2 text-[17px] text-ink-soft">Toca los servicios para armar una cita de ejemplo. Después cambias nombres, tiempos y precios.</p></div>
              <RubroCatalog services={services.map(({ name, minutes, price }) => ({ name, minutes, price }))} />
            </div>
          )}
          {fields.length > 0 && type.record && (
            <div className="min-w-0" data-business-record>
              <h2 className="text-[1.7rem] sm:text-[2rem] font-semibold tracking-tight leading-tight text-[var(--d)]">Y la ficha también</h2>
              <p className="mt-2 text-[17px] text-ink-soft">«{type.record.name}» trae los datos que se anotan en cada atención. Agregas o quitas campos.</p>
              <p className="mt-6 inline-block rounded-t-xl bg-[var(--a)] px-5 py-2 font-semibold text-[var(--at)]">Ficha de atención</p>
              <dl className="rounded-xl rounded-tl-none border border-slate-300 bg-white px-5 sm:px-6 pb-7 pt-2">
                {[[client, 'Rosa Huamán'], ...(dependent ? [[dependent, dependentName]] : []), ...fields.map((field) => [field, ''])].map(([label, value]) => <div key={label} className="grid grid-cols-[1fr_1.1fr] items-end gap-4 pt-4 leading-snug"><dt className="text-ink-soft">{label}</dt><dd className="min-h-7 border-b border-slate-500 font-semibold text-[var(--d)]">{value || <span className="sr-only">Por llenar</span>}</dd></div>)}
              </dl>
            </div>
          )}
        </section>
      )}

      {tools.length > 0 && (
        <section className={`${WRAP} pb-20`}>
          <h2 className="text-[1.4rem] font-semibold text-[var(--d)]">También tienes a mano</h2>
          <ul className="mt-3.5 flex flex-wrap gap-2.5">{tools.map((key) => <li key={key} className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-ink">{MODULE_LABELS[key]}</li>)}</ul>
        </section>
      )}

      {plans.length > 0 && (
        <section className="scroll-mt-20 border-y border-slate-200 bg-[color-mix(in_srgb,var(--a)_9%,white)]" id="planes">
          <div className={`${WRAP} py-16 sm:py-22 space-y-7`}><h2 className={TITLE}>Elige el plan para {own}</h2><PricingPlans plans={plans} allowSignup={site.allow_signup} recommended={content?.plan ?? null} /></div>
        </section>
      )}

      {content && content.faq.length > 0 && (
        <section className={`${WRAP} py-16 sm:py-22 grid grid-cols-1 lg:grid-cols-[1fr_1.7fr] gap-8 lg:gap-16`} data-business-faq><h2 className={TITLE}>Lo que suelen preguntar</h2><Faq items={content.faq} lines /></section>
      )}

      <Testimonials items={data.testimonials ?? []} title={`Lo que dicen en ${type.short_name.toLowerCase()}`} />

      {data.posts.length > 0 && <section className={`${WRAP} py-16 space-y-8`}><h2 className={TITLE}>Ideas para {own}</h2><PostCards posts={data.posts} images={images} /></section>}

      <section className="bg-[color-mix(in_srgb,var(--a)_6%,white)]">
        <div className={`${WRAP} py-16 sm:py-20 grid grid-cols-1 ${site.contact_form ? 'lg:grid-cols-2' : ''} gap-6 lg:gap-12 items-start`}><SignupBand site={site} rubro={type.slug} />{site.contact_form && <ContactForm businessType={type.slug} />}</div>
      </section>

      {nearby.length > 0 && <section className={`${WRAP} py-16 sm:py-22 space-y-7`}><h2 className={TITLE.replace('text-[var(--d)]', 'text-brand-ink')}>Mira otros rubros</h2><RubroMosaic types={nearby} images={images} four /></section>}
    </div>
  );
}
