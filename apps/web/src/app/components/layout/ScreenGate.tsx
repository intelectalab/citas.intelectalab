'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { Lock, MapPinOff, ShieldAlert } from 'lucide-react';
import { useAuth } from '@/hooks/useAuth';
import { MODULE_LABELS } from '@/lib/modules';
import { useModuleCatalog } from '@/lib/useModuleCatalog';
import GrowthOffer from '@/features/campaigns/components/GrowthOffer';
import { screenFor } from './menu';

export default function ScreenGate({ children }: { children: React.ReactNode }) {
  useModuleCatalog();
  const pathname = usePathname();
  const { user, loading, can, hasModule } = useAuth();
  const [outOfScope, setOutOfScope] = useState<{ path: string; message?: string } | null>(null);

  useEffect(() => {
    const listen = (event: Event) => setOutOfScope((event as CustomEvent<{ path: string; message?: string }>).detail);
    window.addEventListener('screen-out-of-scope', listen);
    return () => window.removeEventListener('screen-out-of-scope', listen);
  }, []);

  const screen = screenFor(pathname);
  const isStaffOfTenant = Boolean(user?.tenant) && !user?.is_saas_admin && !user?.is_saas_support;

  const moduleOff = Boolean(screen?.module) && !loading && isStaffOfTenant && !hasModule(screen!.module!);

  if (outOfScope && outOfScope.path === pathname) {
    return (
      <div className="max-w-2xl mx-auto pt-10 font-sans" data-screen-out-of-scope>
        <div className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-8 flex items-start gap-4">
          <span className="p-3 bg-amber-50 text-amber-600 rounded-2xl shrink-0"><MapPinOff size={24} /></span>
          <div className="space-y-2">
            <h1 className="text-xl font-black text-brand-ink tracking-tight">Esto es de otra sede o de otra persona</h1>
            <p className="text-sm text-slate-600">{outOfScope.message || 'Tu cuenta solo trabaja con lo suyo.'} Si necesitas verlo, pídeselo a quien administra tu empresa.</p>
            <Link href="/home" className="inline-flex items-center gap-2 pt-2 text-sm font-bold text-brand-accent hover:text-brand-ink transition-colors">
              Volver al inicio
            </Link>
          </div>
        </div>
      </div>
    );
  }

  if (moduleOff && (screen!.module === 'marketing' || screen!.module === 'automations') && can(screen!.perm)) {
    return <GrowthOffer module={screen!.module} />;
  }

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
          <h1 className="text-xl font-black text-brand-ink tracking-tight">{user.demo ? 'Esta pantalla no se abre en la prueba' : 'Tu cuenta no tiene acceso a esta pantalla'}</h1>
          <p className="text-sm text-slate-600">
            {user.demo ? 'Aquí puedes usar la agenda, las citas y los clientes. Con tu cuenta gratis ves todo lo demás.' : `${user.role_name ? `Tu rol (${user.role_name}) no la incluye. ` : ''}Si la necesitas para tu trabajo, pídesela a quien administra tu empresa: puede encendértela desde Usuarios y roles.`}
          </p>
          <Link href="/home" className="inline-flex items-center gap-2 pt-2 text-sm font-bold text-brand-accent hover:text-brand-ink transition-colors">
            Volver al inicio
          </Link>
        </div>
      </div>
    </div>
  );
}
