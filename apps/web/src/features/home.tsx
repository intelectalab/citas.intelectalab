'use client';

import { AlertTriangle, Loader2 } from 'lucide-react';
import { useAuth } from '@/hooks/useAuth';
import PlanSelection from '@/features/subscriptions/PlanSelection';
import PlatformHome from '@/features/platform/home/PlatformHome';
import AnnouncementsBar from '@/features/announcements/components/AnnouncementsBar';
import BusinessHome from '@/features/dashboard/home/BusinessHome';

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
  const active = isPlatform || Boolean(user?.demo) || account?.tenant?.subscription?.status === 'active' || Boolean(account?.has_active_subscription) || Boolean(account?.plan_slug);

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
      {user?.tenant ? <BusinessHome /> : <PlatformHome admin={Boolean(user?.is_saas_admin)} />}
    </div>
  );
}
