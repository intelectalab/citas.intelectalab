'use client';

import { useState, useEffect } from 'react';
import Link from 'next/link';
import Sidebar from '@/app/components/layout/Sidebar';
import Navbar from '@/app/components/layout/Navbar';
import MenuChooser from '@/app/components/layout/MenuChooser';
import ScreenGate from '@/app/components/layout/ScreenGate';
import ChangePasswordGate from '@/features/auth/components/ChangePasswordGate';
import IdleLogout from '@/app/components/layout/IdleLogout';
import PanelApp from '@/features/device/PanelApp';
import { AuthProvider, useAuth } from '@/hooks/useAuth';
import DemoBanner from '@/app/components/layout/DemoBanner';
import BrandStyle from '@/app/components/layout/BrandStyle';
import BillingBanner from '@/features/billing/components/BillingBanner';
import PlanPurchaseFrame from '@/features/web/components/PlanPurchaseFrame';
import SupportAccessBanner from '@/features/support/components/SupportAccessBanner';
import { useTheme } from '@/hooks/useTheme';
import { useMediaQuery } from '@/hooks/useMediaQuery';

function StaffOnly({ children }: { children: React.ReactNode }) {
  const { user, loading } = useAuth();
  const isCustomer = user?.account_type === 'customer';
  const signedOut = !loading && !user;

  useEffect(() => {
    if (isCustomer) {
      window.location.replace('/portal');
    }
  }, [isCustomer]);

  useEffect(() => {
    if (!signedOut) return;
    const timer = setTimeout(() => window.location.replace('/login'), 1500);
    return () => clearTimeout(timer);
  }, [signedOut]);

  if (isCustomer) return null;
  if (signedOut) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-app px-4" data-signed-out>
        <div className="bg-white rounded-2xl border border-slate-200 shadow-xs px-6 py-5 text-center space-y-2 max-w-sm">
          <p className="text-base font-bold text-brand-ink">Inicia sesión para continuar</p>
          <p className="text-sm text-slate-500">Te llevamos a la página de ingreso...</p>
          <Link href="/login" className="inline-block text-sm font-bold text-brand-accent hover:text-brand-ink">Ir ahora</Link>
        </div>
      </div>
    );
  }
  return <>{children}</>;
}

function ImpersonationBanner() {
  const { user, stopImpersonation } = useAuth();

  if (!user?.impersonator) return null;

  return (
    <div className="bg-amber-400 text-on-warn px-3 sm:px-6 py-2 flex flex-wrap sm:flex-nowrap items-center justify-between gap-2 sm:gap-4 text-xs font-semibold">
      <span>
        Sesión de soporte: estás dentro de <strong>{user.tenant?.name}</strong> como su administrador
        {user.impersonator.name ? ` (${user.impersonator.name})` : ''}. Lo que hagas queda registrado.
      </span>
      <button
        type="button"
        onClick={stopImpersonation}
        className="shrink-0 px-3 py-1 rounded-lg bg-brand text-white font-bold hover:bg-brand-hover transition-colors cursor-pointer"
      >
        Salir y volver a la consola
      </button>
    </div>
  );
}

export default function DashboardLayout({
  children,
}: {
  children: React.ReactNode;
}) {
  const [isCollapsed, setIsCollapsed] = useState(false);
  const [mounted, setMounted] = useState(false);
  const [menuOpen, setMenuOpen] = useState(false);
  const isDesktop = useMediaQuery('(min-width: 1024px)');

  useEffect(() => {
    setMounted(true);
  }, []);

  useTheme();

  return (
    <AuthProvider>
      <StaffOnly>
      <IdleLogout />
      <PanelApp />
      <BrandStyle />
      <PlanPurchaseFrame />
      <div className={`flex h-screen overflow-hidden ${mounted ? 'bg-brand-menu' : 'bg-brand-menu'}`}>
        {menuOpen && !isDesktop && (
          <button type="button" aria-label="Cerrar el menú" onClick={() => setMenuOpen(false)} className="fixed inset-0 z-40 bg-slate-900/50 lg:hidden" />
        )}
        <Sidebar isCollapsed={isCollapsed && isDesktop} setIsCollapsed={setIsCollapsed} mobileOpen={menuOpen} onClose={() => setMenuOpen(false)} />

        <div className="theme-scope flex-1 flex flex-col min-w-0 bg-app lg:rounded-tl-3xl overflow-hidden shadow-inner">
          <DemoBanner />
          <ImpersonationBanner />
          <SupportAccessBanner />
          <BillingBanner />
          <Navbar onOpenMenu={() => setMenuOpen(true)} />
          <main className="flex-1 overflow-y-auto p-3 sm:p-6">
            <ChangePasswordGate><ScreenGate>{children}</ScreenGate></ChangePasswordGate>
          </main>
          <MenuChooser />
        </div>
      </div>
      </StaffOnly>
    </AuthProvider>
  );
}