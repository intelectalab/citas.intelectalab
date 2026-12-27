import { PRODUCT_LOGO, PRODUCT_NAME } from '@/lib/brand';
import type { PublicPlan } from '@/features/subscriptions/components/PlanCard';

import type { SitioSchemas } from '@/types/panel';
export type SiteFaq = SitioSchemas['SiteFaq'];

export type SitePayload = SitioSchemas['SitePayload'];

export type SiteHomeText = SitioSchemas['SiteHomeText'];

export type SiteTestimonial = SitioSchemas['SiteTestimonial'];

export type SiteContent = SitioSchemas['SiteContent'];

export type SiteAddon = SitioSchemas['SiteAddon'];

export const EMPTY_CONTENT: SiteContent = {
  promo: null, hero_video: null, video: null, trust_badges: [], results: [], testimonials: [], partners: null, popup: null, demo: true,
};

export const DEFAULT_HOME: SitioSchemas['SiteHomePublic'] = {
  sections: ['rubros', 'agenda', 'funciones', 'propia', 'clientes', 'results', 'testimonials', 'planes', 'badges', 'blog', 'preguntas', 'partners', 'demo'].map((id) => ({ id, on: true })),
  texts: {
    agenda: { title: 'Todo tu equipo en una sola agenda', text: null },
    funciones: { title: 'Lo que hoy haces a mano, resuelto', text: null },
    propia: { title: 'Tu negocio con su propia página y su propia app', text: null },
    clientes: { title: 'Conoces a cada cliente antes de que llegue', text: null },
    blog: { title: 'Ideas para llenar tu agenda', text: null },
    preguntas: { title: 'Preguntas frecuentes', text: null },
    demo: { title: 'Te llamamos', text: null },
  },
  big_rubros: [],
};

export function videoEmbed(url: string): string | null {
  const yt = url.match(/(?:youtube\.com\/(?:watch\?v=|embed\/|shorts\/)|youtu\.be\/)([A-Za-z0-9_-]{6,20})/);
  if (yt) return `https://www.youtube-nocookie.com/embed/${yt[1]}`;
  const vimeo = url.match(/vimeo\.com\/(?:video\/)?(\d{5,12})/);
  if (vimeo) return `https://player.vimeo.com/video/${vimeo[1]}`;
  return null;
}

export function secondsOf(time: string): number {
  const [m, s] = time.split(':').map(Number);
  return (m || 0) * 60 + (s || 0);
}

export type WebPlan = SitioSchemas['WebPlan'];

export type WebBusinessType = SitioSchemas['WebBusinessType'];

export type WebPost = SitioSchemas['WebPost'];

export type SiteData = SitioSchemas['SiteData'];

export type WebMessage = SitioSchemas['WebMessage'];

export const API_URL = process.env.NEXT_PUBLIC_API_URL || 'http://localhost:8000/api';

export const EMPTY_SITE: SitePayload = {
  product_name: 'CitasPro360',
  allow_signup: true,
  url: null,
  phone: null,
  whatsapp: null,
  whatsapp_message: '',
  email: null,
  seo_title: null,
  seo_description: null,
  canonical: null,
  noindex: false,
  socials: [],
  texts: { rubros_title: 'Hecho para tu rubro', rubros_text: '', pricing_title: 'Precios', pricing_text: '', cta_title: 'Prueba gratis', cta_text: '' },
  contact_form: false,
  faq: [],
  analytics: { ga4_id: null, meta_pixel_id: null },
  cookie_banner: true,
  cookie_text: '',
  legal_name: null,
  legal_tax_id: null,
  legal_address: null,
  landing: null,
  brand: null,
};

export async function siteUrl(site?: SitePayload | null): Promise<string> {
  const fixed = site?.url || process.env.NEXT_PUBLIC_SITE_URL;
  if (fixed) return fixed.replace(/\/$/, '');
  try {
    const { headers } = await import('next/headers');
    const list = await headers();
    const host = list.get('x-forwarded-host') ?? list.get('host');
    if (host) return `${list.get('x-forwarded-proto') ?? (host.startsWith('localhost') ? 'http' : 'https')}://${host}`;
  } catch {}
  return 'http://localhost:3000';
}

export function isMainAddress(site: Pick<SitePayload, 'canonical'>, url: string): boolean {
  return !site.canonical || site.canonical.replace(/\/$/, '') === url.replace(/\/$/, '');
}

const NETWORKS: [string, string[]][] = [
  ['Facebook', ['facebook.com', 'fb.com']],
  ['Instagram', ['instagram.com']],
  ['TikTok', ['tiktok.com']],
  ['YouTube', ['youtube.com']],
  ['LinkedIn', ['linkedin.com']],
  ['X', ['x.com', 'twitter.com']],
];

export function socialLinks(site: Pick<SitePayload, 'socials'>): { name: string; url: string }[] {
  return (site.socials ?? []).flatMap((url) => {
    let host = '';
    try { host = new URL(url).hostname.toLowerCase(); } catch {}
    const network = NETWORKS.find(([, domains]) => domains.some((domain) => host === domain || host.endsWith(`.${domain}`)));
    return network ? [{ name: network[0], url }] : [];
  });
}

export function organization(site: SitePayload, url: string) {
  const logo = site.brand?.logo_url || (site.product_name === PRODUCT_NAME ? PRODUCT_LOGO.light : null);
  const socials = site.socials ?? [];

  return {
    '@type': 'Organization',
    '@id': `${url}/#organizacion`,
    name: site.legal_name || site.product_name,
    ...(site.legal_name && site.legal_name !== site.product_name ? { alternateName: site.product_name } : {}),
    url,
    ...(logo ? { logo: new URL(logo, url).href } : {}),
    ...(site.email ? { email: site.email } : {}),
    ...(site.phone ? { telephone: site.phone } : {}),
    ...(site.legal_address ? { address: { '@type': 'PostalAddress', streetAddress: site.legal_address, addressCountry: 'PE' } } : {}),
    ...(socials.length ? { sameAs: socials } : {}),
  };
}

export function jsonLd(data: unknown): { __html: string } {
  return { __html: JSON.stringify(data).replace(/</g, '\\u003c') };
}

export function yearlyFreeMonths(plans: WebPlan[]): number {
  const months = plans
    .filter((plan) => plan.price_monthly > 0 && plan.price_yearly > 0)
    .map((plan) => 12 - plan.price_yearly / plan.price_monthly);
  const first = Math.round(months[0] ?? 0);
  return first > 0 && months.every((value) => Math.abs(value - first) < 0.02) ? first : 0;
}

export function freeMonthsLabel(months: number): string {
  return months === 1 ? '1 mes gratis' : `${months} meses gratis`;
}

export function yearlySaving(plan: WebPlan): number {
  return Math.max(0, Math.round(plan.price_monthly * 12 - plan.price_yearly));
}

export function money(value: number, symbol = 'S/'): string {
  return `${symbol} ${Number.isInteger(value) ? value : value.toFixed(2)}`;
}

export function clip(text: string, max = 160): string {
  const clean = text.replace(/\s+/g, ' ').trim();
  if (clean.length <= max) return clean;
  const cut = clean.slice(0, max - 1);
  return `${cut.slice(0, cut.lastIndexOf(' ') > 80 ? cut.lastIndexOf(' ') : cut.length).replace(/[,.;:]$/, '')}…`;
}

export function pageTitle(site: SitePayload, title: string): string {
  return `${title} | ${site.product_name}`;
}

export function offers(plans: WebPlan[], url: string) {
  return plans.map((plan) => ({
    '@type': 'Offer',
    name: plan.name,
    price: plan.price_monthly,
    priceCurrency: plan.currency,
    url: `${url}/precios`,
    category: 'Suscripción mensual',
  }));
}

export function shortDate(iso: string | null): string {
  if (!iso) return '';
  return new Date(iso).toLocaleDateString('es-PE', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'America/Lima' });
}
