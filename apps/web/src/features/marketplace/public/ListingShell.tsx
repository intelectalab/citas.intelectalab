import Link from 'next/link';
import { BookOpenText, CalendarCheck } from 'lucide-react';
import SiteExtras from '@/features/web/components/SiteExtras';
import CookieSettingsLink from '@/features/web/components/CookieSettingsLink';
import { previewStyle, resolveColors } from '@/lib/brand';
import type { SitePayload } from '@/features/web/web';
import type { ListingIdentity } from './load';

type Props = {
  site: SitePayload;
  slug: string;
  name: string;
  identity: ListingIdentity | null;
  bookingPath: string;
  children: React.ReactNode;
};

export default function ListingShell({ site, slug, name, identity, bookingPath, children }: Props) {
  const logo = identity?.brand?.logo ?? null;
  const initials = identity?.initials || name.slice(0, 1).toUpperCase();
  const complaintsCode = identity?.code ?? null;
  const legal = `/negocio/${slug}/legal`;

  return (
    <div style={identity?.brand ? previewStyle(resolveColors(identity.brand), false) : undefined} className="theme-scope min-h-screen bg-app text-slate-800 font-sans flex flex-col overflow-x-clip" data-listing-shell>
      <header className="w-full bg-white border-b border-slate-200/80 sticky top-0 z-40" data-listing-header>
        <div className="max-w-6xl mx-auto px-4 sm:px-6 py-3 flex items-center justify-between gap-3 min-h-16">
          <div className="flex items-center gap-3 min-w-0">
            {logo ? (
              <img src={logo} alt="" className="h-10 max-w-32 object-contain shrink-0" />
            ) : (
              <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-brand text-sm font-black text-white" aria-hidden="true">{initials}</span>
            )}
            <span className="font-black text-brand-ink truncate">{name}</span>
          </div>
          <Link href={bookingPath} className="hidden lg:inline-flex items-center gap-2 shrink-0 rounded-xl bg-cta px-4 py-2 text-sm font-bold text-cta-on hover:bg-cta-hover" data-market-book="header">
            <CalendarCheck size={16} /> Reservar
          </Link>
        </div>
      </header>

      <main className="flex-1">{children}</main>

      <footer className="border-t border-slate-200/80 bg-white pb-20 lg:pb-0" data-listing-footer>
        <div className="max-w-6xl mx-auto px-4 sm:px-6 py-4 flex flex-wrap items-center gap-x-5 gap-y-2 text-xs text-slate-500">
          <Link href={`${legal}/reserva`} className="hover:text-brand-ink">Términos y condiciones</Link>
          <Link href={`${legal}/privacidad`} className="hover:text-brand-ink">Privacidad</Link>
          <span><Link href={`${legal}/cookies`} className="hover:text-brand-ink">Cookies</Link> <CookieSettingsLink /></span>
          {complaintsCode && (
            <Link href={`/reclamaciones/${complaintsCode}`} className="inline-flex items-center gap-1.5 font-semibold text-slate-600 hover:text-brand-ink"><BookOpenText size={14} /> Libro de Reclamaciones</Link>
          )}
        </div>
      </footer>

      <SiteExtras site={{ analytics: site.analytics, cookie_banner: site.cookie_banner, cookie_text: site.cookie_text, whatsapp: null, whatsapp_message: '' }} cookiesHref={`${legal}/cookies`} />
    </div>
  );
}
