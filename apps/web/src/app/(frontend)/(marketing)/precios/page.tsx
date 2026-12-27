import type { Metadata } from 'next';
import { Check, Minus } from 'lucide-react';
import PricingPlans from '@/features/web/components/PricingPlans';
import { Faq, SignupBand } from '@/features/web/components/Sections';
import { clip, freeMonthsLabel, jsonLd, money, siteUrl, yearlyFreeMonths, type WebPlan } from '@/features/web/web';
import { getSite } from '@/features/web/site';
import { MODULE_LABELS, OPTIONAL_MODULE_KEYS, ensureModuleCatalog, type ModuleRow } from '@/lib/modules';
import { webGet } from '@/features/web/api';
import { shareImages } from '@/lib/brand';

export const revalidate = 60;

export async function generateMetadata(): Promise<Metadata> {
  const { site, plans } = await getSite();
  const from = plans.filter((plan) => plan.price_monthly > 0).sort((a, b) => a.price_monthly - b.price_monthly)[0];
  const title = `Precios y planes${from ? ` desde ${from.currency_symbol ?? 'S/'} ${from.price_monthly} al mes` : ''}`;
  const description = clip(`${site.texts.pricing_text || 'Planes por mes o por año.'} Compara ${plans.map((plan) => plan.name).join(', ')} y empieza con la prueba gratis.`);

  return { title, description, alternates: { canonical: '/precios' }, openGraph: { title, description, url: '/precios', images: shareImages(site.product_name) } };
}

const LIMITS: { key: string; label: string; unit?: string }[] = [
  { key: 'professionals', label: 'Profesionales' },
  { key: 'users', label: 'Cuentas del equipo' },
  { key: 'branches', label: 'Sedes' },
  { key: 'appointments_month', label: 'Citas al mes' },
];

const billingFaq = (freeMonths: number) => [
  { q: '¿Cuándo se me cobra?', a: 'Durante la prueba gratis no se cobra nada. Al activar tu plan se cobra el primer periodo, por mes o por año, y luego se renueva solo.' },
  { q: '¿Cuánto ahorro pagando el año?', a: freeMonths > 0 ? `Tienes ${freeMonthsLabel(freeMonths)}: pagas ${12 - freeMonths} meses y usas 12. El monto de cada plan se muestra al elegir «Pago anual».` : 'El precio anual sale más barato que pagar doce meses: la diferencia se muestra en cada plan al elegir «Pago anual».' },
  { q: '¿Puedo pagar por transferencia, Yape o Plin?', a: 'Sí, en el pago anual. El pago mensual se hace con tarjeta y cobro automático.' },
  { q: '¿Tengo un cupón, dónde lo uso?', a: 'Al crear tu cuenta, en el campo «Cupón», o después en Empresa → Tu plan. El descuento se aplica en tus primeros cobros.' },
  { q: '¿Emiten comprobante?', a: 'Sí, cada pago tiene su constancia y puedes descargarla desde Empresa.' },
];

function cell(plan: WebPlan, key: string) {
  const value = plan.limits?.[key];
  if (value === undefined || value === null || value === 0) return <Minus size={16} className="mx-auto text-slate-300" aria-label="No incluye" />;
  if (value < 0) return 'Sin límite';
  return value.toLocaleString('es-PE');
}

export default async function PricingPage() {
  await ensureModuleCatalog(() => webGet<ModuleRow[]>('/modules'));
  const { site, plans, addons = [] } = await getSite();
  const faq = billingFaq(yearlyFreeMonths(plans));
  const url = await siteUrl(site);
  const included = (plan: WebPlan) => new Set(Object.values(plan.modules ?? {}).flat());
  const modules = OPTIONAL_MODULE_KEYS.filter((key) => plans.some((plan) => included(plan).has(key)));
  const schema = plans.map((plan) => ({
    '@context': 'https://schema.org',
    '@type': 'Product',
    name: `${site.product_name} ${plan.name}`,
    description: plan.description || plan.tagline || undefined,
    brand: { '@type': 'Brand', name: site.product_name },
    offers: [
      { '@type': 'Offer', price: plan.price_monthly, priceCurrency: plan.currency, url: `${url}/precios`, availability: 'https://schema.org/InStock', priceSpecification: { '@type': 'UnitPriceSpecification', price: plan.price_monthly, priceCurrency: plan.currency, unitText: 'MONTH' } },
      ...(plan.price_yearly > 0 ? [{ '@type': 'Offer', price: plan.price_yearly, priceCurrency: plan.currency, url: `${url}/precios`, availability: 'https://schema.org/InStock', priceSpecification: { '@type': 'UnitPriceSpecification', price: plan.price_yearly, priceCurrency: plan.currency, unitText: 'ANN' } }] : []),
    ],
  }));
  const faqSchema = { '@context': 'https://schema.org', '@type': 'FAQPage', mainEntity: faq.map((item) => ({ '@type': 'Question', name: item.q, acceptedAnswer: { '@type': 'Answer', text: item.a } })) };

  return (
    <>
      <script type="application/ld+json" dangerouslySetInnerHTML={jsonLd([...schema, faqSchema])} />
      <section className="max-w-6xl mx-auto px-4 sm:px-6 py-12 sm:py-20 space-y-9">
        <div className="space-y-3 max-w-3xl">
          <h1 className="text-4xl sm:text-6xl font-semibold leading-[1.05] text-brand-ink tracking-tight text-balance">{site.texts.pricing_title}</h1>
          {site.texts.pricing_text && <p className="text-lg text-ink-soft">{site.texts.pricing_text}</p>}
        </div>
        <PricingPlans plans={plans} allowSignup={site.allow_signup} />
      </section>

      {plans.length > 0 && (
        <section className="max-w-6xl mx-auto px-4 sm:px-6 pb-14 space-y-4">
          <h2 className="text-2xl sm:text-3xl font-semibold text-brand-ink tracking-tight">Compara los planes</h2>
          <div className="overflow-x-auto" data-compare-plans role="region" aria-label="Comparación de planes" tabIndex={0}>
            <table className="w-full min-w-[560px] text-base">
              <thead>
                <tr className="border-b-2 border-slate-400 text-left">
                  <th className="px-4 py-3 font-semibold text-brand-ink">Incluye</th>
                  {plans.map((plan) => <th key={plan.id} className={`px-4 py-3 font-semibold text-center ${plan.is_popular ? 'text-brand-accent' : 'text-brand-ink'}`}>{plan.name}</th>)}
                </tr>
              </thead>
              <tbody>
                {LIMITS.filter((limit) => plans.some((plan) => plan.limits?.[limit.key])).map((limit) => (
                  <tr key={limit.key} className="border-t border-slate-100">
                    <td className="px-4 py-2.5 text-ink-soft">{limit.label}</td>
                    {plans.map((plan) => <td key={plan.id} className="px-4 py-2.5 text-center font-semibold text-slate-800">{cell(plan, limit.key)}</td>)}
                  </tr>
                ))}
                {modules.map((key) => (
                  <tr key={key} className="border-t border-slate-100">
                    <td className="px-4 py-2.5 text-slate-600">{MODULE_LABELS[key]}</td>
                    {plans.map((plan) => (
                      <td key={plan.id} className="px-4 py-2.5 text-center">
                        {included(plan).has(key) ? <Check size={16} className="mx-auto text-emerald-600" aria-label="Incluye" /> : <Minus size={16} className="mx-auto text-slate-300" aria-label="No incluye" />}
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <p className="text-ink-soft" data-whatsapp-price>Todos los planes pueden conectar su WhatsApp y enviar recordatorios. Meta te cobra cada mensaje aparte, en tu propia cuenta.</p>
        </section>
      )}

      {addons.length > 0 && (
        <section className="max-w-6xl mx-auto px-4 sm:px-6 pb-14 space-y-4" id="complementos" data-addons>
          <div className="space-y-1">
            <h2 className="text-2xl sm:text-3xl font-semibold text-brand-ink tracking-tight">Complementos</h2>
            <p className="text-ink-soft">Súmalos a cualquier plan cuando los necesites, desde la pantalla Empresa. Se cobran junto con tu plan.</p>
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-x-12">
            {addons.map((addon) => (
              <div key={addon.code} className="border-t border-slate-300 py-5 flex flex-col gap-1">
                <span className="flex items-start justify-between gap-3">
                  <span className="text-lg font-semibold text-brand-ink">{addon.name}</span>
                  <span className="shrink-0 font-semibold text-brand-ink tabular-nums">{money(addon.monthly_price, addon.currency_symbol)}<span className="font-normal text-ink-muted"> al mes</span></span>
                </span>
                {addon.description && <span className="text-ink-soft">{addon.description}</span>}
              </div>
            ))}
          </div>
        </section>
      )}

      <section className="max-w-6xl mx-auto px-4 sm:px-6 pb-14 space-y-5">
        <h2 className="text-2xl sm:text-3xl font-semibold text-brand-ink tracking-tight">Preguntas sobre pagos</h2>
        <Faq items={faq} />
      </section>

      <section className="max-w-6xl mx-auto px-4 sm:px-6 pb-16">
        <SignupBand site={site} />
      </section>
    </>
  );
}
