import { clip, money, siteUrl, type SiteData, type WebBusinessType, type WebPlan } from '@/features/web/web';
import { getSite } from '@/features/web/site';
import { marketSitemap } from '@/features/marketplace/public/load';

export const revalidate = 300;

function plain(text: string | null | undefined): string {
  return (text ?? '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
}

function planLines(plan: WebPlan): string {
  const symbol = plan.currency_symbol || 'S/';
  const trial = plan.trial_config?.has_trial === false ? 0 : plan.trial_config?.trial_days ?? 0;
  const prices = plan.price_monthly > 0
    ? `${money(plan.price_monthly, symbol)} al mes${plan.price_yearly > 0 ? ` o ${money(plan.price_yearly, symbol)} al año` : ''}`
    : 'Gratis';
  const parts = [prices, trial > 0 ? `${trial} días de prueba gratis sin tarjeta` : null, plain(plan.tagline || plan.description) || null].filter(Boolean);
  return `- **${plan.name}**: ${parts.join('. ')}.`;
}

function rubroLines(type: WebBusinessType, url: string): string {
  const services = (type.categories ?? []).flatMap((category) => category.services.map((service) => service.name)).slice(0, 6);
  const text = [plain(type.description), services.length ? `Servicios que suele agendar: ${services.join(', ')}` : ''].filter(Boolean).join('. ');
  return `- [${type.name}](${url}/rubros/${type.slug})${text ? `: ${clip(text, 280)}` : ''}`;
}

const LISTINGS_MAX = 40;

async function listingLines(url: string): Promise<string[]> {
  const map = await marketSitemap();
  return (map?.listings ?? []).slice(0, LISTINGS_MAX).map((item) => {
    const details = [item.business_type, item.districts.join(', ')].filter(Boolean).join(', ');
    return `- [${item.name}](${url}/negocio/${item.slug})${details ? `: ${details}` : ''}`;
  });
}

function build(data: SiteData, url: string, listings: string[] = []): string {
  const { site, plans, business_types } = data;
  const name = site.product_name;
  const summary = plain(site.seo_description) || 'Sistema en línea de citas, clientes y caja para negocios de servicios en Perú.';
  const paid = [...plans].sort((a, b) => a.price_monthly - b.price_monthly);
  const contact = [site.email ? `Correo: ${site.email}` : null, site.phone ? `Teléfono: ${site.phone}` : null, site.whatsapp ? `WhatsApp: ${site.whatsapp}` : null].filter(Boolean);

  const out = [
    `# ${name}`,
    '',
    `> ${summary}`,
    '',
    `${name} es un software en la nube para negocios que trabajan con citas: agenda en línea que los clientes reservan solos, recordatorios por correo y WhatsApp, fichas de clientes, caja con boletas y facturas electrónicas, paquetes, membresías, campañas y reportes. Funciona en computadora y celular, sin instalar nada.${site.legal_name ? ` Lo ofrece ${site.legal_name}${site.legal_tax_id ? ` (RUC ${site.legal_tax_id})` : ''}.` : ''}`,
    '',
    '## Para qué negocios sirve',
    '',
    ...(business_types.length ? business_types.map((type) => rubroLines(type, url)) : ['- Negocios de servicios con citas: salones, barberías, spas, clínicas, consultorios y veterinarias.']),
    '',
    '## Planes y precios',
    '',
    ...(paid.length ? paid.map(planLines) : ['- Ver precios vigentes en la página de precios.']),
    '',
    `Precios en soles (PEN). Detalle completo y comparación de planes: ${url}/precios`,
    '',
  ];

  if (site.faq.length) {
    out.push('## Preguntas frecuentes', '');
    site.faq.forEach((item) => out.push(`### ${plain(item.q)}`, '', plain(item.a), ''));
  }

  if (listings.length) {
    out.push('## Negocios con ficha publicada', '', `Negocios que usan ${name} y publicaron su ficha. En cada una se ven servicios con precio desde, horarios, reseñas de clientes atendidos y el enlace para reservar.`, '', ...listings, '');
  }

  out.push(
    '## Enlaces',
    '',
    `- [Inicio](${url})`,
    `- [Precios](${url}/precios)`,
    `- [Rubros](${url}/rubros)`,
    `- [Blog](${url}/blog)`,
    ...(site.allow_signup ? [`- [Crear cuenta gratis](${url}/register)`] : []),
    `- [Términos](${url}/legal/terminos) y [privacidad](${url}/legal/privacidad)`,
    '',
  );

  if (contact.length) out.push('## Contacto', '', ...contact.map((line) => `- ${line}`), '');

  return out.join('\n');
}

export async function GET(): Promise<Response> {
  const data = await getSite();
  const url = await siteUrl(data.site);
  const listings = await listingLines(url).catch(() => []);

  return new Response(build(data, url, listings), {
    headers: { 'Content-Type': 'text/markdown; charset=utf-8', 'Cache-Control': 'public, max-age=300, s-maxage=300' },
  });
}
