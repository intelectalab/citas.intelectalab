'use client';

import { Dispatch, SetStateAction, useEffect, useState } from 'react';
import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { motion, AnimatePresence } from 'framer-motion';
import { usePlatform } from '@/hooks/usePlatform';
import {
  Ticket,
  PanelLeftClose,
  PanelLeftOpen,
  ChevronDown,
  ListChecks,
  X,
} from 'lucide-react';
import { CHOOSE_MENU_EVENT, currentItem, recordRecent, useMenu, type MenuItem } from './menu';
import { useAuth } from '@/hooks/useAuth';
import { INBOX } from '@/features/messages/inbox';
import { useMenuPending, useMenuPendingLoader, usePlatformPending, usePlatformPendingLoader } from '@/hooks/useMenuPending';
import { PRODUCT_LOGO, initials, isLight, resolveColors, withProductLogo } from '@/lib/brand';

interface SidebarProps {
  isCollapsed: boolean;
  setIsCollapsed: Dispatch<SetStateAction<boolean>>;
  mobileOpen?: boolean;
  onClose?: () => void;
}

function Count({ value, badge, collapsed }: { value: number; badge: string; collapsed: boolean }) {
  if (value <= 0) return null;
  return (
    <span data-menu-badge={badge} className={`${collapsed ? 'absolute ml-6 -mt-5' : 'ml-auto'} min-w-6 h-5 px-1.5 shrink-0 rounded-full bg-coral-brand text-xs font-bold text-on-warn flex items-center justify-center`}>
      {value > 99 ? '99+' : value}
      <span className="sr-only"> pendientes</span>
    </span>
  );
}

function Entry({ item, active, collapsed, count, to = item.href }: { item: MenuItem; active: boolean; collapsed: boolean; count: number; to?: string }) {
  const Icon = item.icon;
  return (
    <Link
      href={to}
      title={collapsed ? item.name : undefined}
      aria-label={collapsed ? item.name : undefined}
      aria-current={active ? 'page' : undefined}
      onClick={() => window.dispatchEvent(new CustomEvent('menu:select', { detail: item.href }))}
      className={`group flex items-center gap-3 px-3 py-2.5 rounded-xl text-[15px] transition-colors ${collapsed ? 'justify-center' : ''} ${
        active ? 'bg-cta text-cta-on font-semibold' : 'font-medium text-slate-300 hover:bg-white/5 hover:text-white'
      }`}
    >
      <Icon className="w-[18px] h-[18px] shrink-0" strokeWidth={1.8} />
      {!collapsed && <span className="min-w-0 leading-snug">{item.name}</span>}
      <Count value={count} badge={item.badge ?? 'total'} collapsed={collapsed} />
    </Link>
  );
}

export default function Sidebar({ isCollapsed, setIsCollapsed, mobileOpen = false, onClose }: SidebarProps) {
  const pathname = usePathname();

  useEffect(() => {
    onClose?.();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pathname]);
  const { platform } = usePlatform();
  const { groups, footer, hasNoPlan, loading, userId, daily } = useMenu();
  const { user } = useAuth();
  const pending = useMenuPending();
  useMenuPendingLoader(Boolean(daily), userId);
  const platformPending = usePlatformPending();
  usePlatformPendingLoader(!loading && Boolean(user) && !user?.tenant && Boolean(user?.is_saas_admin || user?.is_saas_support), userId);

  useEffect(() => {
    if (loading) return;
    const current = currentItem([...groups.flatMap((g) => g.items), ...footer], pathname);
    if (current) recordRecent(userId, current.href);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pathname, loading, userId]);

  const [toggled, setToggled] = useState<Record<string, { open: boolean; path: string }>>({});

  const [brokenFace, setBrokenFace] = useState<string | null>(null);

  if (loading) return <div className="hidden lg:block w-60 bg-brand-menu h-screen" />;

  const platformBrand = withProductLogo(platform.look.brand, platform.product_name);
  const branding = user?.tenant ? user.tenant.branding : platformBrand;
  const lightMenu = isLight(resolveColors(branding).menu);
  const pickLogo = (b: { logo_url: string | null; logo_dark_url: string | null } | null | undefined) =>
    (lightMenu ? b?.logo_url ?? b?.logo_dark_url : b?.logo_dark_url ?? b?.logo_url) ?? null;
  const logo = pickLogo(platformBrand);
  const mark = platformBrand.short_name || platform.product_name.charAt(0).toUpperCase() || 'C';
  const productIcon = logo === PRODUCT_LOGO.light ? PRODUCT_LOGO.icon : logo === PRODUCT_LOGO.dark ? PRODUCT_LOGO.iconDark : null;
  const tenantLogo = user?.tenant ? pickLogo(branding) : null;
  const candidate = tenantLogo ?? pending?.photo ?? null;
  const tenantFace = candidate === brokenFace ? null : candidate;
  const personName = [user?.first_name, user?.last_name].filter(Boolean).join(' ') || 'Usuario';
  const personRole = user?.role_name ?? (user?.is_saas_admin ? 'Administrador SaaS' : user?.is_saas_support ? 'Soporte SaaS' : user?.is_tenant_admin ? 'Administrador' : 'Personal');

  const consoleLine = user?.is_saas_admin || user?.is_saas_support ? <span className="block text-[13px] text-slate-300 mt-0.5" data-console-line>Consola de la plataforma</span> : null;

  const targetOf = (item: MenuItem): string => (item.href === '/messages' && pending?.chats_first ? INBOX : item.href);

  const countOf = (item: MenuItem): number => {
    if (item.badge === 'payment_vouchers') return pending?.vouchers ?? user?.pending_vouchers ?? 0;
    if (item.badge === 'platform_transfers') return platformPending?.transfers ?? user?.platform_pending?.transfers ?? 0;
    if (item.badge === 'platform_leads') return platformPending?.leads ?? 0;
    if (item.badge === 'platform_inbox') return platformPending?.inbox ?? 0;
    if (item.badge === 'messages') return pending?.messages ?? 0;
    if (item.badge === 'comments') return pending?.comments ?? 0;
    return 0;
  };
  const sum = (items: MenuItem[]) => items.reduce((total, item) => total + countOf(item), 0);

  const everything = [...groups.flatMap((g) => g.items), ...footer];
  const here = currentItem(everything, pathname);
  const isHere = (item: MenuItem) => here?.href === item.href;

  const isOpen = (id: string, containsHere: boolean, byDefault: boolean) => {
    const choice = toggled[id];
    if (!choice) return byDefault || containsHere;
    return choice.open || (containsHere && choice.path !== pathname);
  };
  const toggle = (id: string, open: boolean) => setToggled((prev) => ({ ...prev, [id]: { open: !open, path: pathname } }));

  const block = (id: string, name: string, items: MenuItem[], byDefault: boolean) => {
    const containsHere = items.some(isHere);
    const open = isOpen(id, containsHere, byDefault);
    return (
      <div key={id} className="border-t border-white/15 mt-1 pt-1" data-menu-section={id}>
        {!isCollapsed && (
          <button
            type="button"
            onClick={() => toggle(id, open)}
            aria-expanded={open}
            data-group={id}
            className="w-full flex items-center gap-2 px-3 py-2 rounded-xl text-[14px] font-semibold text-white hover:bg-white/5 transition-colors cursor-pointer text-left"
          >
            <span>{name}</span>
            {!open && <span className="[&>span]:ml-0"><Count value={sum(items)} badge={`group-${id}`} collapsed={false} /></span>}
            <motion.span className="ml-auto" animate={{ rotate: open ? 180 : 0 }} transition={{ duration: 0.15 }}>
              <ChevronDown className="w-4 h-4" />
            </motion.span>
          </button>
        )}
        <AnimatePresence initial={false}>
          {(open || isCollapsed) && (
            <motion.div
              key={`content-${id}`}
              initial={isCollapsed ? false : { height: 0, opacity: 0 }}
              animate={{ height: 'auto', opacity: 1 }}
              exit={isCollapsed ? undefined : { height: 0, opacity: 0 }}
              transition={{ duration: 0.2 }}
              className="overflow-hidden space-y-0.5"
            >
              {items.map((item) => (
                <Entry key={item.href} item={item} active={isHere(item)} collapsed={isCollapsed} count={countOf(item)} to={targetOf(item)} />
              ))}
            </motion.div>
          )}
        </AnimatePresence>
      </div>
    );
  };

  return (
    <aside data-menu-tone={lightMenu ? 'light' : 'dark'} data-mobile-open={mobileOpen ? 'true' : 'false'} className={`app-menu bg-brand-menu text-slate-300 flex flex-col h-screen transition-all duration-300 select-none fixed inset-y-0 left-0 z-50 w-72 max-w-[85vw] lg:shadow-none lg:max-w-none lg:relative lg:inset-auto lg:z-auto lg:translate-x-0 ${mobileOpen ? 'translate-x-0 shadow-2xl' : '-translate-x-full'} ${isCollapsed ? 'lg:w-16' : 'lg:w-60'}`}>

      <div className={`p-4 flex items-center ${isCollapsed ? 'justify-center' : 'gap-3'}`} data-menu-brand>
        {user?.tenant ? (
          <>
            <span className={`${isCollapsed ? 'w-9 h-9' : 'w-11 h-11'} rounded-xl overflow-hidden shrink-0 flex items-center justify-center font-semibold ${tenantFace ? 'bg-white/10' : 'bg-cta text-cta-on'}`} data-menu-face={tenantLogo ? 'logo' : tenantFace ? 'photo' : 'initials'}>
              {tenantFace
                ? <img src={tenantFace} alt="" onError={() => setBrokenFace(tenantFace)} className={`w-full h-full ${tenantLogo ? 'object-contain' : 'object-cover'}`} />
                : <span className="text-[14px]">{(branding?.short_name || initials(user.tenant.name) || user.tenant.name.charAt(0)).slice(0, 4)}</span>}
            </span>
            {!isCollapsed && (
              <span className="min-w-0">
                <span className="block font-semibold text-[16px] leading-tight text-white line-clamp-2" title={user.tenant.name}>{user.tenant.name}</span>
                <span className="block text-[13px] text-slate-300">Panel del negocio</span>
              </span>
            )}
          </>
        ) : productIcon && isCollapsed ? (
          <img src={productIcon} alt={platform.product_name} className="w-8 h-8 object-contain" data-product-icon />
        ) : logo && !isCollapsed ? (
          <span className="min-w-0">
            <img src={logo} alt={platform.product_name} className="h-9 max-w-full object-contain object-left" />
            {consoleLine}
          </span>
        ) : (
          <>
            <div className={`${mark.length > 2 ? 'min-w-8 px-1.5 text-xs' : 'w-8'} h-8 bg-cta rounded-xl flex items-center justify-center text-cta-on font-semibold shrink-0`}>
              {isCollapsed && logo ? <img src={logo} alt={platform.product_name} className="w-6 h-6 object-contain" /> : mark}
            </div>
            {!isCollapsed && <span className="min-w-0"><span className="block font-semibold text-[17px] text-white tracking-tight truncate">{platform.product_name}</span>{consoleLine}</span>}
          </>
        )}
        {onClose && (
          <button type="button" aria-label="Cerrar el menú" onClick={onClose} className="lg:hidden ml-auto p-1.5 rounded-lg text-slate-300 hover:text-white hover:bg-white/10">
            <X className="w-5 h-5" />
          </button>
        )}
      </div>

      {hasNoPlan ? (
        <div className="flex-1 p-4 flex flex-col justify-center items-center text-center">
          {!isCollapsed ? (
            <div className="bg-white/5 border border-white/10 p-4 rounded-xl space-y-3">
              <span className="text-xs font-semibold text-brand-soft">Sin plan activo</span>
              <p className="text-xs text-slate-300">Elige un plan para activar tus herramientas.</p>
              <Link href="/home" className="block w-full py-2 px-3 bg-cta hover:bg-cta-hover text-cta-on font-semibold text-xs rounded-lg transition-colors">
                Elegir plan
              </Link>
            </div>
          ) : (
            <Link href="/home" title="Elige un plan" aria-label="Elige un plan" className="p-2 bg-cta text-cta-on rounded-lg">
              <Ticket className="w-5 h-5" />
            </Link>
          )}
        </div>
      ) : (
        <nav aria-label="Menú principal" className="flex-1 px-3 py-1 overflow-y-auto sidebar-scroll">
          {daily ? (
            <>
              <div className="space-y-0.5" data-menu-quick>
                {daily.quick.map((item) => <Entry key={item.href} item={item} active={isHere(item)} collapsed={isCollapsed} count={countOf(item)} to={targetOf(item)} />)}
              </div>
              {daily.sections.map((section) => block(section.id, section.name, section.items, false))}
            </>
          ) : groups.map(({ group, items }) => group.groupName
            ? block(group.id, group.groupName, items, !group.platform || Boolean(group.open))
            : (
              <div key={group.id} className="space-y-0.5">
                {items.map((item) => <Entry key={item.href} item={item} active={isHere(item)} collapsed={isCollapsed} count={countOf(item)} to={targetOf(item)} />)}
              </div>
            ))}
        </nav>
      )}

      <div className="p-3 border-t border-white/15 space-y-0.5" data-menu-foot>
        {!daily && footer.map((item) => <Entry key={item.href} item={item} active={isHere(item)} collapsed={isCollapsed} count={0} />)}

        {!isCollapsed && user && (
          <div className="px-3 pt-1.5 pb-1 min-w-0" data-menu-person>
            <span className="block text-[15px] font-semibold text-white truncate" title={personName}>{personName}</span>
            <span className="block text-[13px] text-slate-300 truncate">{personRole}</span>
          </div>
        )}

        <div className={`flex items-center ${isCollapsed ? 'flex-col' : 'gap-1'}`}>
          {daily && (
            <button
              type="button"
              onClick={() => { onClose?.(); window.dispatchEvent(new Event(CHOOSE_MENU_EVENT)); }}
              title={isCollapsed ? 'Elegir mi menú' : undefined}
              aria-label={isCollapsed ? 'Elegir mi menú' : undefined}
              data-choose-menu
              className="flex-1 flex items-center gap-2 px-3 py-2 rounded-xl text-[14px] font-medium text-slate-300 hover:bg-white/5 hover:text-white cursor-pointer"
            >
              <ListChecks className="w-4 h-4 shrink-0" />
              {!isCollapsed && 'Elegir mi menú'}
            </button>
          )}
          <button
            type="button"
            onClick={() => setIsCollapsed(!isCollapsed)}
            aria-label={isCollapsed ? 'Abrir el menú' : 'Achicar el menú'}
            title={isCollapsed ? 'Abrir el menú' : 'Achicar el menú'}
            className="hidden lg:flex items-center px-3 py-2 rounded-xl text-slate-300 hover:bg-white/5 hover:text-white cursor-pointer"
          >
            {isCollapsed ? <PanelLeftOpen className="w-4 h-4 shrink-0" /> : <PanelLeftClose className="w-4 h-4 shrink-0" />}
          </button>
        </div>
      </div>
    </aside>
  );
}
