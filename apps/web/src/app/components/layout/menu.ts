'use client';

import { useMemo, useSyncExternalStore } from 'react';
import { useAuth } from '@/hooks/useAuth';
import { makeVocabulary, useVocabulary, type Vocabulary } from '@/hooks/useVocabulary';
import {
  CircleHelp,
  Images,
  MessageSquareHeart,
  Home,
  ChartColumn,
  Users,
  Building2,
  Contact,
  FileText,
  Store,
  Ticket,
  Settings,
  Briefcase,
  Layers,
  ShieldCheck,
  Wrench,
  ListOrdered,
  DatabaseBackup,
  CalendarDays,
  ClipboardList,
  ShoppingCart,
  Package,
  PackageOpen,
  Gift,
  Boxes,
  Mail,
  BadgeCheck,
  Megaphone,
  MessagesSquare,
  Workflow,
  CalendarClock,
  CalendarOff,
  Hourglass,
  Repeat,
  Timer,
  Clock,
  DoorOpen,
  Wallet,
  TicketPercent,
  TrendingDown,
  Receipt,
  Link2,
  Coins,
  UserCog,
  History,
  ArrowRightLeft,
  Truck,
  Sparkles,
  CreditCard,
  Palette,
  Percent,
  FileCheck2,
  LucideIcon,
  BookOpenText,
  LifeBuoy,
  HeartPulse,
  Filter,
  Globe,
  Newspaper,
  Bug,
  Layers3,
  LibraryBig,
  PanelsTopLeft,
} from 'lucide-react';

export interface MenuItem {
  name: string;
  href: string;
  icon: LucideIcon;
  feature?: string;
  requireAdmin?: boolean;
  requireProfessional?: boolean;
  module?: string;
  alsoModule?: string;
  perm?: string;
  saasAdminOnly?: boolean;
  ownOr?: string;
  tenantOnly?: boolean;
  walletOnly?: boolean;
  badge?: 'platform_transfers' | 'platform_leads' | 'platform_inbox' | 'payment_vouchers' | 'messages' | 'comments';
  exact?: boolean;
  gateModule?: boolean;
}

export interface MenuGroup {
  id: string;
  groupName?: string;
  groupIcon?: LucideIcon;
  requireAdmin?: boolean;
  platform?: boolean;
  open?: boolean;
  feature?: string;
  items: MenuItem[];
}

export interface VisibleGroup {
  group: MenuGroup;
  items: MenuItem[];
}

const buildMenuGroups = (vocab: Vocabulary, hasModule: (key: string) => boolean): MenuGroup[] => [
  {
    id: 'home',
    items: [
      { name: 'Inicio', href: '/home', icon: Home },
      { name: 'Reportes', href: '/reports', icon: ChartColumn, perm: 'reports.view|reports.own', tenantOnly: true },
    ]
  },
  {
    id: 'saas-growth',
    groupName: 'Vender',
    groupIcon: Filter,
    platform: true,
    open: true,
    items: [
      { name: 'Interesados', href: '/admin/funnel', icon: Filter, badge: 'platform_leads' },
      { name: 'Bandeja', href: '/admin/inbox', icon: MessagesSquare, badge: 'platform_inbox' },
      { name: 'Campañas', href: '/admin/campaigns', icon: Megaphone, saasAdminOnly: true },
      { name: 'Automatizaciones', href: '/admin/automations', icon: Workflow, saasAdminOnly: true },
      { name: 'Contactos', href: '/admin/contacts', icon: Users, saasAdminOnly: true },
      { name: 'Recomienda y gana', href: '/admin/referrals', icon: Gift, saasAdminOnly: true },
    ]
  },
  {
    id: 'saas-tenants',
    groupName: 'Empresas',
    groupIcon: Building2,
    platform: true,
    open: true,
    items: [
      { name: 'Empresas', href: '/admin/tenants', icon: Building2 },
      { name: 'Salud de las empresas', href: '/admin/health', icon: HeartPulse },
      { name: 'Planes SaaS', href: '/admin/plans', icon: Ticket, saasAdminOnly: true },
      { name: 'Mensajería', href: '/admin/messaging', icon: Mail, saasAdminOnly: true },
      { name: 'Soporte', href: '/admin/support', icon: LifeBuoy },
      { name: 'Libro de Reclamaciones', href: '/admin/complaints', icon: BookOpenText, saasAdminOnly: true },
      { name: 'Marketplace', href: '/admin/marketplace', icon: Store },
    ]
  },
  {
    id: 'saas-billing',
    groupName: 'Cobros y reportes',
    groupIcon: Wallet,
    platform: true,
    items: [
      { name: 'Cobros', href: '/admin/cobros', icon: Wallet, saasAdminOnly: true, badge: 'platform_transfers' },
      { name: 'Cupones de planes', href: '/admin/plan-coupons', icon: TicketPercent, saasAdminOnly: true },
      { name: 'Plantillas de rubros', href: '/admin/business-types', icon: Layers, saasAdminOnly: true },
      { name: 'Reportes', href: '/admin/reports', icon: ChartColumn, saasAdminOnly: true },
    ]
  },
  {
    id: 'saas-content',
    groupName: 'Contenido',
    groupIcon: Globe,
    platform: true,
    items: [
      { name: 'Página de inicio', href: '/admin/site/home', icon: PanelsTopLeft, saasAdminOnly: true },
      { name: 'Blog', href: '/admin/blog', icon: Newspaper, saasAdminOnly: true },
      { name: 'Imágenes', href: '/admin/site/images', icon: Images, saasAdminOnly: true },
      { name: 'Colores', href: '/admin/site/colors', icon: Palette, saasAdminOnly: true },
      { name: 'Sitio web', href: '/admin/site', icon: Globe, saasAdminOnly: true },
      { name: 'Anuncios', href: '/admin/announcements', icon: Megaphone, saasAdminOnly: true },
      { name: 'Artículos de ayuda', href: '/admin/help', icon: LibraryBig, saasAdminOnly: true },
    ]
  },
  {
    id: 'saas-system',
    groupName: 'Sistema',
    groupIcon: ShieldCheck,
    platform: true,
    items: [
      { name: 'Usuarios', href: '/admin/platform-users', icon: UserCog, saasAdminOnly: true },
      { name: 'Bitácora', href: '/admin/audit', icon: History, saasAdminOnly: true },
      { name: 'Respaldos', href: '/admin/respaldos', icon: DatabaseBackup, saasAdminOnly: true },
      { name: 'Errores del sistema', href: '/admin/errors', icon: Bug, saasAdminOnly: true },
      { name: 'Trabajos en segundo plano', href: '/admin/queues', icon: Layers3, saasAdminOnly: true },
    ]
  },
  {
    id: 'agenda',
    groupName: 'Agenda',
    groupIcon: CalendarDays,
    items: [
      { name: 'Agenda', href: '/agenda', icon: CalendarDays, module: 'agenda', perm: 'agenda.view' },
      { name: 'Citas', href: '/appointments', icon: Ticket, module: 'agenda', perm: 'agenda.view' },
      { name: 'Cola sin cita', href: '/walkin', icon: ListOrdered, module: 'walkin', perm: 'walkin.view' },
      { name: 'Lista de espera', href: '/waitlist', icon: Hourglass, module: 'agenda', perm: 'waitlist.view' },
      { name: 'Controles y seguimiento', href: '/recalls', icon: Repeat, module: 'agenda', perm: 'recalls.view' },
      { name: 'Clases', href: '/classes', icon: CalendarClock, module: 'classes', perm: 'classes.view' },
      { name: 'Bloqueos y ausencias', href: '/blocks', icon: CalendarOff, module: 'agenda', perm: 'blocks.view' },
      { name: 'Tiempos de atención', href: '/attention-times', icon: Timer, module: 'agenda', perm: 'attention.view' },
    ]
  },
  {
    id: 'clinical',
    groupName: 'Atención',
    groupIcon: Layers,
    items: [
      { name: vocab.clients, href: '/customers', icon: Users, module: 'crm', perm: 'customers.view' },
      { name: 'Presupuestos', href: '/quotes', icon: FileText, module: 'quotes', perm: 'quotes.view' },
      { name: 'Fichas de atención', href: '/records', icon: ClipboardList, module: 'records', perm: 'records.view' },
    ]
  },
  {
    id: 'catalog',
    groupName: 'Equipo y catálogo',
    groupIcon: Layers,
    items: [
      { name: 'Servicios', href: '/services', icon: Wrench, module: 'agenda', perm: 'services.view' },
      { name: 'Precio en horas vacías', href: '/off-peak', icon: TrendingDown, module: 'agenda', perm: 'services.view' },
      { name: vocab.pros, href: '/professionals', icon: Contact, module: 'agenda', perm: 'professionals.view', exact: true },
      { name: 'Horarios del equipo', href: '/schedules', icon: Clock, module: 'agenda', perm: 'schedules.view' },
      { name: 'Salas y equipos', href: '/rooms', icon: DoorOpen, module: 'resources', perm: 'rooms.view' },
    ]
  },
  {
    id: 'crm',
    groupName: 'Ventas',
    groupIcon: Briefcase,
    items: [
      { name: 'Punto de venta', href: '/pos', icon: ShoppingCart, module: 'pos', perm: 'pos.view' },
      { name: 'Ventas', href: '/sales', icon: Receipt, module: 'pos', perm: 'sales.view' },
      { name: 'Links de pago', href: '/sales/links', icon: Link2, module: 'pos', perm: 'sales.view' },
      { name: 'Boletas y facturas', href: '/invoices', icon: FileText, module: 'pos', perm: 'sales.view' },
      { name: 'Pagos', href: '/payments', icon: Coins, module: 'pos', perm: 'payments.view' },
      { name: 'Pagos por revisar', href: '/payments/vouchers', icon: FileCheck2, module: 'pos', perm: 'payments.review', badge: 'payment_vouchers' },
      { name: 'Caja', href: '/cash', icon: Wallet, module: 'pos', perm: 'cash.view' },
      { name: 'Comisiones', href: '/commissions', icon: Percent, module: 'commissions', perm: 'commissions.view' },
    ]
  },
  {
    id: 'inventory',
    groupName: 'Inventario',
    groupIcon: Package,
    items: [
      { name: 'Productos y stock', href: '/products', icon: PackageOpen, module: 'inventory', perm: 'products.view' },
      { name: 'Kárdex', href: '/inventory/kardex', icon: History, module: 'inventory', perm: 'inventory.view' },
      { name: 'Traslados', href: '/inventory/transfers', icon: ArrowRightLeft, module: 'inventory', alsoModule: 'multi_branch', perm: 'inventory.view' },
      { name: 'Compras', href: '/inventory/purchases', icon: Truck, module: 'inventory', perm: 'inventory.view' },
    ]
  },
  {
    id: 'loyalty',
    groupName: 'Fidelización',
    groupIcon: Gift,
    items: [
      { name: 'Membresías', href: '/memberships', icon: BadgeCheck, module: 'memberships', perm: 'memberships.view' },
      { name: 'Paquetes', href: '/packages', icon: Boxes, module: 'packages', perm: 'packages.view' },
      { name: 'Puntos', href: '/loyalty/points', icon: Sparkles, module: 'loyalty', perm: 'loyalty.view' },
      { name: 'Gift cards', href: '/loyalty/gift-cards', icon: CreditCard, module: 'loyalty', perm: 'loyalty.view' },
    ]
  },
  {
    id: 'marketing',
    groupName: 'Marketing',
    groupIcon: Megaphone,
    items: [
      { name: 'Campañas', href: '/campaigns', icon: Megaphone, module: 'marketing', perm: 'campaigns.view' },
      { name: 'Automatizaciones', href: '/automations', icon: Workflow, module: 'automations', perm: 'automations.view' },
      { name: 'Saldo para correos', href: '/wallet', icon: Wallet, perm: 'wallet.view', tenantOnly: true, walletOnly: true },
      { name: 'Encuestas y reseñas', href: '/surveys', icon: MessageSquareHeart, module: 'surveys', perm: 'surveys.view', gateModule: true, badge: 'comments' },
      { name: 'Fotos de trabajos', href: '/works', icon: Images, perm: 'professionals.view|agenda.view', tenantOnly: true, ownOr: 'professionals.view' },
      { name: 'Marketplace', href: '/marketplace', icon: Store, perm: 'marketplace.view', tenantOnly: true },
      { name: 'Blog', href: '/posts', icon: Newspaper, module: 'blog', perm: 'blog.view', tenantOnly: true, gateModule: true },
      { name: 'Mensajes', href: '/messages', icon: Mail, perm: 'messages.view|messages.own', badge: 'messages' },
      { name: 'Cupones', href: '/coupons', icon: TicketPercent, module: 'pos', perm: 'coupons.view' },
    ]
  },
  {
    id: 'clinic-admin',
    groupName: 'Tu empresa',
    groupIcon: Building2,
    items: [
      { name: 'Sedes', href: '/branches', icon: Store, perm: 'branches.view' },
      { name: 'Empresa', href: '/companies', icon: Building2, perm: 'company.view' },
      { name: 'Libro de Reclamaciones', href: '/complaints', icon: BookOpenText, perm: 'complaints.view' },
      { name: 'Usuarios y roles', href: '/users', icon: UserCog, perm: 'users.view' },
      { name: 'Auditoría', href: '/audit', icon: History, perm: 'audit.view' },
      { name: 'Soporte', href: '/support', icon: LifeBuoy, tenantOnly: true },
      { name: 'Novedades', href: '/news', icon: Megaphone, tenantOnly: true },
    ]
  }
];

const TENANT_FOOTER: MenuItem[] = [
  { name: 'Personalización', href: '/personalization', icon: Palette, perm: 'settings.view' },
  { name: 'Configuración', href: '/settings', icon: Settings, perm: 'settings.view' },
  { name: 'Reglas del negocio', href: '/settings/reglas', icon: ListOrdered, perm: 'settings.view' },
  { name: 'Respaldos', href: '/settings/respaldos', icon: DatabaseBackup, perm: 'backups.manage' },
];

export interface ScreenRule {
  path: string;
  perm: string;
  exact?: boolean;
  module?: string;
}

const SCREENS_OUTSIDE_MENU: ScreenRule[] = [
  { path: '/messages/assistant', perm: 'messages.view', module: 'ai_assistant' },
  { path: '/messages/origen', perm: 'reports.view' },
  { path: '/settings/webhooks', perm: 'integrations.view' },
  { path: '/inventory', perm: 'inventory.view', module: 'inventory' },
  { path: '/loyalty', perm: 'loyalty.view', module: 'loyalty' },
];

export const SCREENS: ScreenRule[] = [
  ...buildMenuGroups(makeVocabulary({}), () => true)
    .filter((group) => !group.platform)
    .flatMap((group) => group.items),
  ...TENANT_FOOTER,
]
  .filter((item) => item.perm)
  .map((item): ScreenRule => ({
    path: item.href,
    perm: item.perm!,
    ...(item.exact ? { exact: true } : {}),
    ...(item.module ? { module: item.module } : {}),
  }))
  .concat(SCREENS_OUTSIDE_MENU)
  .sort((a, b) => b.path.length - a.path.length);

export const screenFor = (pathname: string) =>
  SCREENS.find((s) => pathname === s.path || (!s.exact && pathname.startsWith(`${s.path}/`)));

export type ModuleScreen = { name: string; needs?: string };

export const screensByModule = (vocab: Vocabulary): Record<string, ModuleScreen[]> => {
  const screens: Record<string, ModuleScreen[]> = {};
  for (const group of buildMenuGroups(vocab, () => true)) {
    for (const item of group.items) {
      if (!item.module) continue;
      for (const key of item.module.split('|')) {
        (screens[key] ??= []).push({ name: item.name, needs: item.alsoModule });
      }
    }
  }
  return screens;
};

const RECENT_KEY = 'menu.recent';
const RECENT_MAX = 6;

const recentKey = (userId?: string | number | null) => `${RECENT_KEY}.${userId ?? 'anon'}`;

export const readRecent = (userId?: string | number | null): string[] => {
  try {
    const value = JSON.parse(window.localStorage.getItem(recentKey(userId)) ?? '[]');
    return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [];
  } catch {
    return [];
  }
};

export const recordRecent = (userId: string | number | null | undefined, href: string) => {
  try {
    const next = [href, ...readRecent(userId).filter((item) => item !== href)].slice(0, RECENT_MAX);
    window.localStorage.setItem(recentKey(userId), JSON.stringify(next));
  } catch {}
};

export const matchesPath = (href: string, pathname: string) => pathname === href || pathname.startsWith(`${href}/`);

export const QUICK_MAX = 9;

const SUGGESTED: Record<string, string[]> = {
  admin: ['/home', '/agenda', '/customers', '/messages', '/pos', '/cash', '/professionals', '/products', '/reports'],
  professional: ['/home', '/agenda', '/customers', '/records', '/recalls', '/reports'],
  reception: ['/home', '/agenda', '/pos', '/customers', '/messages', '/waitlist', '/cash'],
  cashier: ['/home', '/pos', '/cash', '/sales', '/payments', '/invoices', '/customers'],
};

const QUICK_EVENT = 'menu:quick';

export const CHOOSE_MENU_EVENT = 'menu:choose';

const quickKey = (userId?: string | number | null) => `menu.quick.${userId ?? 'anon'}`;

const quickRaw = (userId?: string | number | null) => {
  try {
    return window.localStorage.getItem(quickKey(userId));
  } catch {
    return null;
  }
};

export const saveQuick = (userId: string | number | null | undefined, hrefs: string[] | null) => {
  try {
    if (hrefs) window.localStorage.setItem(quickKey(userId), JSON.stringify(hrefs.slice(0, QUICK_MAX)));
    else window.localStorage.removeItem(quickKey(userId));
  } catch {}
  window.dispatchEvent(new Event(QUICK_EVENT));
};

const parseQuick = (raw: string | null): string[] | null => {
  try {
    const value = JSON.parse(raw ?? 'null');
    return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : null;
  } catch {
    return null;
  }
};

const watchQuick = (notify: () => void) => {
  window.addEventListener(QUICK_EVENT, notify);
  window.addEventListener('storage', notify);
  return () => {
    window.removeEventListener(QUICK_EVENT, notify);
    window.removeEventListener('storage', notify);
  };
};

export interface MenuSection {
  id: string;
  name: string;
  items: MenuItem[];
}

export interface DailyMenu {
  quick: MenuItem[];
  sections: MenuSection[];
  chosen: boolean;
}

export const currentItem = (items: MenuItem[], pathname: string): MenuItem | null =>
  items.filter((item) => matchesPath(item.href, pathname)).sort((a, b) => b.href.length - a.href.length)[0] ?? null;

export const suggestedFor = (roles: string[], isAdmin: boolean): string[] =>
  isAdmin ? SUGGESTED.admin : SUGGESTED[['professional', 'reception', 'cashier'].find((role) => roles.includes(role)) ?? 'admin'];

const LEFTOVER_GROUP = 'clinic-admin';
const SETTINGS_GROUP = 'settings';

export const SETTINGS_NAME = 'Ajustes y ayuda';

export const dailyMenu = (groups: VisibleGroup[], footer: MenuItem[], suggested: string[], choice: string[] | null): DailyMenu => {
  const all = [...groups.flatMap((entry) => entry.items), ...footer];
  const pick = (hrefs: string[]) => hrefs.map((href) => all.find((item) => item.href === href)).filter((item): item is MenuItem => Boolean(item));
  const own = choice ? pick(['/home', ...choice.filter((href) => href !== '/home')]) : [];
  const chosen = own.length > 1;
  const quick = (chosen ? own : pick(suggested)).slice(0, QUICK_MAX);
  const rest = (items: MenuItem[]) => items.filter((item) => !quick.includes(item));
  const loose = rest(groups.filter(({ group }) => !group.groupName).flatMap((entry) => entry.items));
  const sections: MenuSection[] = groups.flatMap(({ group, items }) => (group.groupName ? [{ id: group.id, name: group.groupName, items: rest(items) }] : []));
  if (loose.length > 0) {
    const company = sections.find((section) => section.id === LEFTOVER_GROUP);
    if (company) company.items = [...loose, ...company.items];
    else sections.push({ id: LEFTOVER_GROUP, name: 'Tu empresa', items: loose });
  }
  sections.push({ id: SETTINGS_GROUP, name: SETTINGS_NAME, items: rest(footer) });
  return { quick, sections: sections.filter((section) => section.items.length > 0), chosen };
};

const OFF_IN_DEMO = ['/off-peak', '/works', '/support'];

export function useMenu() {
  const { user, hasFeature, hasModule, can, loading } = useAuth();
  const vocab = useVocabulary();

  const isSaasAdmin = Boolean(user?.is_saas_admin);
  const isSuperAdmin = Boolean(isSaasAdmin || user?.is_saas_support);
  const hasNoPlan = !isSuperAdmin && !user?.plan_slug && !user?.demo;

  const groups: VisibleGroup[] = loading || hasNoPlan ? [] : buildMenuGroups(vocab, hasModule).flatMap((group) => {
    if (isSuperAdmin ? !group.platform && group.id !== 'home' : group.platform) return [];
    if (group.feature && !hasFeature(group.feature)) return [];

    const items = group.items.filter((item) => {
      if (item.saasAdminOnly && !isSaasAdmin) return false;
      if (item.tenantOnly && isSuperAdmin) return false;
      if (user?.demo && OFF_IN_DEMO.includes(item.href)) return false;
      if (item.walletOnly && !user?.wallet_enabled) return false;
      if (item.requireAdmin && !user?.is_tenant_admin) return false;
      if (item.perm && !isSuperAdmin && !can(item.perm)) return false;
      if (item.ownOr && !user?.own_professional && !can(item.ownOr)) return false;
      if (item.feature && !hasFeature(item.feature)) return false;
      if (item.module && !hasModule(item.module)) return false;
      if (item.alsoModule && !hasModule(item.alsoModule)) return false;
      return true;
    });

    return items.length > 0 ? [{ group, items }] : [];
  });

  const help: MenuItem[] = !loading && !isSuperAdmin && user?.help_enabled ? [{ name: 'Autoayuda', href: '/help', icon: CircleHelp }] : [];

  const footer: MenuItem[] = loading ? []
    : isSaasAdmin ? [
        { name: 'Personalización', href: '/admin/personalization', icon: Palette },
        { name: 'Configuración', href: '/admin/configuration', icon: Settings },
      ]
    : !isSuperAdmin ? [
        ...TENANT_FOOTER.filter((item) => can(item.perm!)),
      ]
    : [];

  const userId = user?.id ?? null;
  const raw = useSyncExternalStore(watchQuick, () => quickRaw(userId), () => null);
  const choice = useMemo(() => parseQuick(raw), [raw]);
  const foot = [...footer, ...help];
  const daily = isSuperAdmin || loading || hasNoPlan ? null : dailyMenu(groups, foot, suggestedFor([...(user?.roles ?? [])], Boolean(user?.is_tenant_admin)), choice);

  return { groups, footer: foot, hasNoPlan, loading, userId, daily };
}
