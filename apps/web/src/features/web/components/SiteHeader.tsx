import Link from 'next/link';
import { Building2 } from 'lucide-react';
import type { SitePayload } from '../web';
import SiteMenu from './SiteMenu';
import { PRODUCT_LOGO, PRODUCT_NAME } from '@/lib/brand';

export const NAV = [
  { href: '/#funciones', label: 'Funciones' },
  { href: '/rubros', label: 'Rubros' },
  { href: '/precios', label: 'Precios' },
  { href: '/blog', label: 'Blog' },
];

export default function SiteHeader({ site }: { site: SitePayload }) {
  const brand = site.brand;
  const logo = brand?.logo_dark_url ?? brand?.logo_url ?? (site.product_name === PRODUCT_NAME ? PRODUCT_LOGO.dark : null);
  const onWhite = Boolean(brand?.logo_url && !brand.logo_dark_url);
  const demo = site.content?.demo !== false;
  const menu = [...NAV, ...(demo ? [{ href: '/demostracion', label: 'Pedir demostración' }] : [])];

  return (
    <header className="w-full bg-brand text-white sticky top-0 z-40" data-site-header>
      <div className="max-w-6xl mx-auto px-4 sm:px-6 py-3.5 flex items-center justify-between gap-3">
        <Link href="/" className="flex items-center gap-2.5 min-w-0" aria-label={`${site.product_name}, inicio`}>
          {logo ? (
            <img src={logo} alt={site.product_name} className={`h-10 max-w-48 object-contain ${onWhite ? 'rounded-lg bg-white p-1' : ''}`} data-site-logo />
          ) : (
            <>
              <span className="min-w-9 h-9 px-1.5 rounded-xl bg-white text-brand-ink flex items-center justify-center font-bold text-xs">
                {brand?.short_name ?? <Building2 className="w-5 h-5" />}
              </span>
              <span className="text-lg font-semibold tracking-tight truncate">{site.product_name}</span>
            </>
          )}
        </Link>

        <nav className="hidden lg:flex items-center gap-7" aria-label="Principal">
          {NAV.map((item) => (
            <Link key={item.href} href={item.href} className="font-medium hover:underline underline-offset-8">{item.label}</Link>
          ))}
        </nav>

        <div className="flex items-center gap-2 sm:gap-3 shrink-0">
          {demo && <Link href="/demostracion" data-cta="demo" className="hidden lg:inline font-medium hover:underline underline-offset-8 whitespace-nowrap">Pedir demostración</Link>}
          <Link href="/login" className="hidden sm:inline font-semibold hover:underline underline-offset-8 whitespace-nowrap">Iniciar sesión</Link>
          {site.allow_signup && (
            <Link href="/register" data-cta="header" className="hidden sm:inline-flex min-h-11 items-center rounded-lg bg-cta px-4 font-semibold text-cta-on hover:bg-cta-hover whitespace-nowrap">Empieza gratis</Link>
          )}
          <SiteMenu items={menu} />
        </div>
      </div>
    </header>
  );
}
