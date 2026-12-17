import Link from 'next/link';
import { Building2, Search } from 'lucide-react';
import type { SitePayload } from '../web';
import SiteMenu from './SiteMenu';
import { PRODUCT_LOGO, PRODUCT_NAME } from '@/lib/brand';

export const NAV = [
  { href: '/#funciones', label: 'Funciones' },
  { href: '/rubros', label: 'Rubros' },
  { href: '/precios', label: 'Precios' },
  { href: '/blog', label: 'Blog' },
];

export default function SiteHeader({ site, market = false }: { site: SitePayload; market?: boolean }) {
  const brand = site.brand;
  const logo = brand?.logo_url ?? (site.product_name === PRODUCT_NAME ? PRODUCT_LOGO.light : null);
  const demo = site.contact_form && site.content?.demo !== false;
  const menu = [...(market ? [{ href: '/buscar', label: 'Buscar negocios' }] : []), ...NAV, ...(demo ? [{ href: '/#demo', label: 'Agendar demo' }] : [])];

  return (
    <header className="w-full bg-white border-b border-slate-200/80 sticky top-0 z-40" data-site-header>
      <div className="max-w-6xl mx-auto px-4 sm:px-6 py-3.5 flex items-center justify-between gap-3">
        <Link href="/" className="flex items-center gap-2.5 min-w-0" aria-label={`${site.product_name}, inicio`}>
          {logo ? (
            <img src={logo} alt={site.product_name} className="h-9 max-w-44 object-contain" data-site-logo />
          ) : (
            <>
              <span className="min-w-9 h-9 px-1.5 rounded-xl bg-brand text-brand-soft flex items-center justify-center font-bold text-xs">
                {brand?.short_name ?? <Building2 className="w-5 h-5" />}
              </span>
              <span className="text-lg font-black tracking-tight text-brand-ink truncate">{site.product_name}</span>
            </>
          )}
        </Link>

        <nav className="hidden md:flex items-center gap-6" aria-label="Principal">
          {market && (
            <Link href="/buscar" data-cta="buscar" className="inline-flex items-center gap-1.5 text-sm font-bold text-brand-accent hover:text-brand-ink whitespace-nowrap">
              <Search className="w-4 h-4" /> Buscar negocios
            </Link>
          )}
          {NAV.map((item) => (
            <Link key={item.href} href={item.href} className="text-sm font-bold text-slate-600 hover:text-brand-ink">{item.label}</Link>
          ))}
        </nav>

        <div className="flex items-center gap-2 sm:gap-3 shrink-0">
          {demo && <Link href="/#demo" data-cta="demo" className="hidden lg:inline text-sm font-bold text-brand-accent hover:text-brand-ink whitespace-nowrap">Agendar demo</Link>}
          <Link href="/login" className="hidden sm:inline text-sm font-bold text-slate-600 hover:text-brand-ink whitespace-nowrap">Iniciar sesión</Link>
          {site.allow_signup && (
            <Link href="/register" data-cta="header" className="bg-brand hover:bg-brand-hover text-white font-bold text-xs sm:text-sm px-3.5 sm:px-4 py-2 rounded-xl shadow-sm whitespace-nowrap">Prueba gratis</Link>
          )}
          <SiteMenu items={menu} />
        </div>
      </div>
    </header>
  );
}
