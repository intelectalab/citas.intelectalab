'use client';

import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { Lock, ShieldAlert } from 'lucide-react';
import { useAuth } from '@/hooks/useAuth';
import { MODULE_LABELS } from '@/lib/modules';

const SCREENS: { path: string; perm: string; exact?: boolean; module?: string }[] = [
  { path: '/agenda', perm: 'agenda.view' },
  { path: '/appointments', perm: 'agenda.view' },
  { path: '/walkin', perm: 'walkin.view' },
  { path: '/classes', perm: 'classes.view' },
  { path: '/waitlist', perm: 'waitlist.view' },
  { path: '/recalls', perm: 'recalls.view' },
  { path: '/blocks', perm: 'blocks.view' },
  { path: '/attention-times', perm: 'attention.view' },
  { path: '/customers', perm: 'customers.view' },
  { path: '/records', perm: 'records.view' },
  { path: '/services', perm: 'services.view' },
  { path: '/professionals', perm: 'professionals.view', exact: true },
  { path: '/schedules', perm: 'schedules.view' },
  { path: '/rooms', perm: 'rooms.view' },
  { path: '/pos', perm: 'pos.view' },
  { path: '/sales', perm: 'sales.view' },
  { path: '/payments/vouchers', perm: 'payments.review' },
  { path: '/payments', perm: 'payments.view' },
  { path: '/cash', perm: 'cash.view' },
  { path: '/coupons', perm: 'coupons.view' },
  { path: '/products', perm: 'products.view' },
  { path: '/packages', perm: 'packages.view' },
  { path: '/messages/assistant', perm: 'messages.view', module: 'ai_assistant' },
  { path: '/messages', perm: 'messages.view' },
  { path: '/campaigns', perm: 'campaigns.view' },
  { path: '/automations', perm: 'automations.view' },
  { path: '/surveys', perm: 'surveys.view', module: 'surveys' },
  { path: '/reports', perm: 'reports.view|reports.own' },
  { path: '/branches', perm: 'branches.view' },
  { path: '/companies', perm: 'company.view' },
  { path: '/complaints', perm: 'complaints.view' },
  { path: '/users', perm: 'users.view' },
  { path: '/settings/respaldos', perm: 'backups.manage' },
  { path: '/settings/webhooks', perm: 'integrations.view' },
  { path: '/settings', perm: 'settings.view' },
  { path: '/audit', perm: 'audit.view' },
  { path: '/personalization', perm: 'settings.view' },
  { path: '/inventory', perm: 'inventory.view' },
  { path: '/loyalty', perm: 'loyalty.view' },
  { path: '/quotes', perm: 'quotes.view' },
];

export default function ScreenGate({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();
  const { user, loading, can, hasModule } = useAuth();

  const screen = SCREENS.find((s) => pathname === s.path || (!s.exact && pathname.startsWith(`${s.path}/`)));
  const isStaffOfTenant = Boolean(user?.tenant) && !user?.is_saas_admin && !user?.is_saas_support;

  const moduleOff = Boolean(screen?.module) && !loading && isStaffOfTenant && !hasModule(screen!.module!);

  if (moduleOff) {
    return (
      <div className="max-w-2xl mx-auto pt-10 font-sans" data-screen-module-off={screen!.module}>
        <div className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-8 flex items-start gap-4">
          <span className="p-3 bg-brand-soft/20 text-brand-ink rounded-2xl shrink-0"><Lock size={24} /></span>
          <div className="space-y-2">
            <h1 className="text-xl font-black text-brand-ink tracking-tight">{MODULE_LABELS[screen!.module!] ?? 'Este módulo'} no está encendido para tu empresa</h1>
            <p className="text-sm text-slate-600">Depende de tu plan o de lo que tu empresa tiene encendido. Lo que ya se guardó no se borra: vuelve a aparecer cuando se encienda.</p>
            <Link href="/home" className="inline-flex items-center gap-2 pt-2 text-sm font-bold text-brand-accent hover:text-brand-ink transition-colors">
              Volver al inicio
            </Link>
          </div>
        </div>
      </div>
    );
  }

  if (!screen || loading || !isStaffOfTenant || !user?.permissions || can(screen.perm)) {
    return <>{children}</>;
  }

  return (
    <div className="max-w-2xl mx-auto pt-10 font-sans" data-screen-denied={screen.perm}>
      <div className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-8 flex items-start gap-4">
        <span className="p-3 bg-brand-soft/20 text-brand-ink rounded-2xl shrink-0"><ShieldAlert size={24} /></span>
        <div className="space-y-2">
          <h1 className="text-xl font-black text-brand-ink tracking-tight">Tu cuenta no tiene acceso a esta pantalla</h1>
          <p className="text-sm text-slate-600">
            {user.role_name ? `Tu rol (${user.role_name}) no la incluye. ` : ''}Si la necesitas para tu trabajo, pídesela a quien administra tu empresa: puede encendértela desde Usuarios y roles.
          </p>
          <Link href="/home" className="inline-flex items-center gap-2 pt-2 text-sm font-bold text-brand-accent hover:text-brand-ink transition-colors">
            Volver al inicio
          </Link>
        </div>
      </div>
    </div>
  );
}
