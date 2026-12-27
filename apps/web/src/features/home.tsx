'use client';

import Link from 'next/link';
import { AlertTriangle, Building2, ChevronRight, Layers, Loader2, Settings, Ticket } from 'lucide-react';
import { useAuth } from '@/hooks/useAuth';
import PlanSelection from '@/features/subscriptions/PlanSelection';
import PlatformHomeCards from '@/features/platform/components/PlatformHomeCards';
import AnnouncementsBar from '@/features/announcements/components/AnnouncementsBar';
import BusinessHome from '@/features/dashboard/home/BusinessHome';

const greeting = () => {
  const hour = new Date().getHours();
  return hour < 12 ? 'Buenos días' : hour < 19 ? 'Buenas tardes' : 'Buenas noches';
};

const PLATFORM_LINKS = [
  { label: 'Empresas', icon: Building2, href: '/admin/tenants' },
  { label: 'Planes', icon: Ticket, href: '/admin/plans' },
  { label: 'Plantillas de rubros', icon: Layers, href: '/admin/business-types' },
  { label: 'Configuración', icon: Settings, href: '/admin/configuration' },
];

function PlatformHome({ name, admin }: { name: string; admin: boolean }) {
  const today = new Date().toLocaleDateString('es-ES', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });

  return (
    <>
      <header className="pt-2 pb-4 border-b border-slate-200 space-y-1">
        <p className="text-sm text-slate-600 first-letter:uppercase">{today}</p>
        <h1 className="text-2xl md:text-3xl font-bold text-brand-ink">{greeting()}{name ? `, ${name}` : ''}</h1>
        <p className="text-sm text-slate-600">Consola de la plataforma.</p>
      </header>
      {admin && <PlatformHomeCards />}
      <nav aria-label="Accesos de la consola" data-card="quick" className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        {PLATFORM_LINKS.filter((item) => admin || item.href === '/admin/tenants').map(({ label, icon: Icon, href }) => (
          <Link key={href} href={href} className="flex items-center gap-3 p-4 bg-white rounded-2xl border border-slate-200 text-sm font-semibold text-brand-ink hover:border-slate-300 hover:bg-slate-50 transition-colors">
            <Icon className="w-4 h-4 text-brand-accent" /> <span className="flex-1">{label}</span> <ChevronRight className="w-4 h-4 text-slate-500" />
          </Link>
        ))}
      </nav>
    </>
  );
}

export default function HomePage() {
  const { user, loading } = useAuth();

  if (loading) {
    return (
      <div className="min-h-[60vh] flex flex-col items-center justify-center gap-3">
        <Loader2 className="w-8 h-8 text-brand-accent animate-spin" />
        <p className="text-sm font-medium text-slate-500">Cargando información del sistema...</p>
      </div>
    );
  }

  const isPlatform = Boolean(user?.is_saas_admin) || Boolean(user?.is_saas_support);
  const account = user as { has_active_subscription?: boolean; plan_slug?: string | null; tenant?: { subscription?: { status?: string } } | null } | null;
  const active = isPlatform || account?.tenant?.subscription?.status === 'active' || Boolean(account?.has_active_subscription) || Boolean(account?.plan_slug);

  if (!active) {
    return (
      <div className="max-w-7xl mx-auto space-y-6 pb-10 font-sans text-ink">
        <div className="p-4 bg-amber-50 border border-amber-200 text-amber-800 rounded-2xl flex items-center gap-3 text-sm font-semibold">
          <AlertTriangle className="w-5 h-5 shrink-0 text-amber-600" />
          <span>Tu empresa no cuenta con un plan o suscripción activa. Elige uno para seguir usando el sistema.</span>
        </div>
        <PlanSelection isEmbedded />
      </div>
    );
  }

  return (
    <div className="max-w-7xl mx-auto space-y-5 pb-10 font-sans text-ink">
      <AnnouncementsBar />
      {user?.tenant ? <BusinessHome /> : <PlatformHome name={[user?.first_name, user?.last_name].filter(Boolean).join(' ')} admin={Boolean(user?.is_saas_admin)} />}
    </div>
  );
}
