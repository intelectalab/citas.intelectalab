import Link from 'next/link';
import { BadgeCheck, BookOpenText, Mail, MessageCircle, Phone, ShieldCheck } from 'lucide-react';
import { socialLinks, type SitePayload, type WebBusinessType } from '../web';
import CookieSettingsLink from './CookieSettingsLink';
import { PRODUCT_LOGO, PRODUCT_NAME } from '@/lib/brand';

export default function SiteFooter({ site, businessTypes, groups = [] }: { site: SitePayload; businessTypes: WebBusinessType[]; groups?: { name: string }[] }) {
  const year = new Date().getFullYear();
  const grouped = groups
    .map((g) => ({ name: g.name, types: businessTypes.filter((t) => t.group === g.name) }))
    .filter((g) => g.types.length > 0);
  const badges = site.content?.trust_badges ?? [];
  const socials = socialLinks(site);

  return (
    <footer className="bg-brand text-white" data-site-footer>
      <div className="max-w-6xl mx-auto px-4 sm:px-6 py-10 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-8 text-sm">
        <div className="space-y-2">
          {site.product_name === PRODUCT_NAME && !site.brand?.logo_url && !site.brand?.logo_dark_url
            ? <img src={PRODUCT_LOGO.dark} alt={site.product_name} className="h-8 w-auto" />
            : <span className="block text-base font-semibold text-white">{site.product_name}</span>}
          {site.landing?.description && <p className="text-white text-[13px] leading-relaxed">{site.landing.description}</p>}
          {site.legal_name && <p className="text-[13px] text-white">{site.legal_name}{site.legal_tax_id ? ` · RUC ${site.legal_tax_id}` : ''}</p>}
          {socials.length > 0 && (
            <div className="pt-2" data-footer-socials>
              <span className="block font-bold text-white">Síguenos</span>
              <ul className="mt-1.5 flex flex-wrap gap-x-4 gap-y-1.5">
                {socials.map(({ name, url }) => (
                  <li key={url}><a href={url} target="_blank" rel="noopener noreferrer" className="text-white hover:underline underline-offset-4">{name}</a></li>
                ))}
              </ul>
            </div>
          )}
        </div>
        <div className="space-y-2">
          <span className="block font-bold text-white">Rubros</span>
          {grouped.length > 0 ? (
            <div className="space-y-3" data-footer-groups>
              {grouped.map((group) => (
                <div key={group.name}>
                  <span className="block text-[13px] font-bold text-white mb-1">{group.name}</span>
                  <ul className="space-y-1">
                    {group.types.map((type) => (
                      <li key={type.slug}><Link href={`/rubros/${type.slug}`} className="text-white hover:underline underline-offset-4">{type.short_name}</Link></li>
                    ))}
                  </ul>
                </div>
              ))}
              <Link href="/rubros" className="block font-semibold text-white underline underline-offset-4">Ver todos</Link>
            </div>
          ) : (
            <ul className="space-y-1.5">
              {businessTypes.slice(0, 6).map((type) => (
                <li key={type.slug}><Link href={`/rubros/${type.slug}`} className="text-white hover:underline underline-offset-4">{type.short_name}</Link></li>
              ))}
              <li><Link href="/rubros" className="font-semibold text-white underline underline-offset-4">Ver todos</Link></li>
            </ul>
          )}
        </div>
        <div className="space-y-2">
          <span className="block font-bold text-white">Producto</span>
          <ul className="space-y-1.5">
            <li><Link href="/precios" className="text-white hover:underline underline-offset-4">Precios</Link></li>
            <li><Link href="/demostracion" className="text-white hover:underline underline-offset-4">Pedir demostración</Link></li>
            <li><Link href="/blog" className="text-white hover:underline underline-offset-4">Blog</Link></li>
            <li><Link href="/register" className="text-white hover:underline underline-offset-4">Empieza gratis</Link></li>
            <li><Link href="/login" className="text-white hover:underline underline-offset-4">Iniciar sesión</Link></li>
          </ul>
        </div>
        <div className="space-y-2">
          <span className="block font-bold text-white">Contacto y legal</span>
          <ul className="space-y-1.5">
            {site.whatsapp && <li><a href={`https://wa.me/${site.whatsapp}?text=${encodeURIComponent(site.whatsapp_message)}`} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 text-white hover:underline underline-offset-4"><MessageCircle size={14} /> WhatsApp</a></li>}
            {site.phone && <li><a href={`tel:${site.phone.replace(/\s/g, '')}`} className="inline-flex items-center gap-1.5 text-white hover:underline underline-offset-4"><Phone size={14} /> {site.phone}</a></li>}
            {site.email && <li><a href={`mailto:${site.email}`} className="inline-flex items-center gap-1.5 text-white hover:underline underline-offset-4 break-all"><Mail size={14} className="shrink-0" /> {site.email}</a></li>}
            <li><Link href="/legal/terminos" className="text-white hover:underline underline-offset-4">Términos y condiciones</Link></li>
            <li><Link href="/legal/privacidad" className="text-white hover:underline underline-offset-4">Privacidad</Link></li>
            <li><Link href="/legal/cookies" className="text-white hover:underline underline-offset-4">Cookies</Link> <CookieSettingsLink /></li>
            <li><Link href="/reclamaciones" data-landing-complaints className="inline-flex items-center gap-1.5 font-semibold text-white hover:underline underline-offset-4"><BookOpenText size={14} /> Libro de Reclamaciones</Link></li>
          </ul>
        </div>
      </div>
      <div className="border-t border-white/25">
        <div className="max-w-6xl mx-auto px-4 sm:px-6 py-4 flex flex-wrap items-center gap-x-5 gap-y-2 text-[13px] text-white" data-footer-trust>
          <Link href="/legal/privacidad" className="inline-flex items-center gap-1.5 hover:underline"><ShieldCheck size={14} className="text-white" /> Tus datos se protegen según la Ley N.° 29733</Link>
          {badges.map((badge) => (
            <span key={badge.label} className="inline-flex items-center gap-1.5" title={badge.detail ?? undefined}><BadgeCheck size={14} className="text-white" /> {badge.label}</span>
          ))}
        </div>
      </div>
      <div className="border-t border-white/25">
        <div className="max-w-6xl mx-auto px-4 sm:px-6 py-4 flex flex-wrap items-center justify-between gap-2 text-[13px] text-white" data-landing-footer>
          <span>© {year} {site.product_name}</span>
          {site.brand?.made_by && (
            site.brand.made_by_url
              ? <a href={site.brand.made_by_url} target="_blank" rel="noreferrer" className="font-semibold text-white underline underline-offset-4">{site.brand.made_by}</a>
              : <span className="font-semibold">{site.brand.made_by}</span>
          )}
        </div>
      </div>
    </footer>
  );
}
