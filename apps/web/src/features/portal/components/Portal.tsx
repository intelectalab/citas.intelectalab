'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import { BadgeCheck, BellRing, Boxes, Building2, ClipboardList, CalendarDays, CalendarPlus, CalendarX2, CreditCard, FileText, Gift, Home, KeyRound, Loader2, LogOut, Mail, Moon, MoreHorizontal, PawPrint, Phone, Sun, UserRound, Users, X } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import { useTheme } from '@/hooks/useTheme';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import BookingFlow, { type BookingPreset } from './BookingFlow';
import Switch from '@/app/components/common/Switch';
import PortalAppointmentCard from './PortalAppointmentCard';
import PortalAppointments from './PortalAppointments';
import PortalWaitlist from './PortalWaitlist';
import PortalClasses, { type PortalClassesData } from './PortalClasses';
import PortalPassword from './PortalPassword';
import PortalPackages, { type PortalPackage } from './PortalPackages';
import PortalMemberships, { type PortalMembership } from './PortalMemberships';
import PortalSurveys from './PortalSurveys';
import PortalHelp from './PortalHelp';
import PortalBenefits, { BenefitsSummary, hasBenefits, type PortalBenefitsData } from './PortalBenefits';
import PortalDependents from './PortalDependents';
import PortalProfileExtra from './PortalProfileExtra';
import Select from '@/app/components/common/Select';
import PortalQuotes, { type PortalQuotesData } from './PortalQuotes';
import PortalGiftCards, { type PortalGifts } from './PortalGiftCards';
import { takeGift } from '@/features/gift-cards/chosen';
import PortalShop, { type ShopData } from './PortalShop';
import { takePackage } from '@/features/packages/chosen';
import PortalRecords, { type PortalRecordsData } from './PortalRecords';
import PortalPrivacy, { PortalContact } from './PortalPrivacy';
import PortalEmail from './PortalEmail';
import LoadFailed from '@/app/components/common/LoadFailed';
import { portalError, type PortalAppointment, type PortalCatalog, type PortalOverview, type PortalWaitlistEntry } from '../portal';
import { money, momentOf, type PaymentLink } from '@/features/sales/sales';
import { PRODUCT_LOGO, PRODUCT_NAME, inkOn } from '@/lib/brand';
import { usePlatform } from '@/hooks/usePlatform';
import type { PortalSchemas } from '@/types/panel';

type Tab = 'home' | 'book' | 'appointments' | 'classes' | 'packages' | 'gifts' | 'memberships' | 'benefits' | 'quotes' | 'records' | 'profile' | 'privacy';

type Section = 'catalog' | 'waiting' | 'payLinks' | 'classes' | 'packages' | 'shop' | 'gifts' | 'quotes' | 'memberships' | 'benefits' | 'records';

const SECTION_NAMES: Record<Section, string> = {
  catalog: 'los servicios para reservar',
  waiting: 'tu lista de espera',
  payLinks: 'tus pagos pendientes',
  classes: 'las clases',
  packages: 'tus paquetes',
  shop: 'los paquetes a la venta',
  gifts: 'las gift cards',
  quotes: 'tus presupuestos',
  memberships: 'tus membresías',
  benefits: 'tus beneficios',
  records: 'tus indicaciones',
};

const joinNames = (names: string[]) => (names.length > 1 ? `${names.slice(0, -1).join(', ')} y ${names[names.length - 1]}` : names[0] ?? '');

const MAIN_TABS: Tab[] = ['home', 'book', 'appointments', 'profile'];

const usesModule = (overview: PortalOverview, m: string) => !overview.modules || overview.modules.includes(m);

const OTHER_REASON = '__other';
const CANCEL_REASONS = ['Tengo un inconveniente', 'Me siento mal', 'Estoy de viaje', 'Prefiero otra fecha'];

export default function Portal() {
  const { user, loading: authLoading, logout } = useAuth();
  const vocab = useVocabulary();
  const { theme, toggleTheme } = useTheme();
  const { platform } = usePlatform();
  const isStaff = !!user && user.account_type !== 'customer';

  const [overview, setOverview] = useState<PortalOverview | null>(null);
  const [catalog, setCatalog] = useState<PortalCatalog | null>(null);
  const [waiting, setWaiting] = useState<PortalWaitlistEntry[]>([]);
  const [payLinks, setPayLinks] = useState<PaymentLink[]>([]);
  const [tab, setTab] = useState<Tab>('home');
  const [moreOpen, setMoreOpen] = useState(false);
  const [rescheduling, setRescheduling] = useState<PortalAppointment | null>(null);
  const [cancelling, setCancelling] = useState<PortalAppointment | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [phone, setPhone] = useState('');
  const [editingPhone, setEditingPhone] = useState(false);
  const [editingPassword, setEditingPassword] = useState(false);
  const [cancelReason, setCancelReason] = useState('');
  const [cancelOther, setCancelOther] = useState('');
  const [older, setOlder] = useState<PortalAppointment[]>([]);
  const [hasOlder, setHasOlder] = useState<boolean | null>(null);
  const [loadingOlder, setLoadingOlder] = useState(false);
  const [failed, setFailed] = useState<Section[]>([]);
  const [retrying, setRetrying] = useState(false);
  const [bookPreset, setBookPreset] = useState<BookingPreset | null>(null);

  useEffect(() => {
    if (isStaff) window.location.replace('/home');
  }, [isStaff]);

  const load = useCallback(() => {
    api.get<PortalOverview>('/portal/overview')
      .then((res) => { setOverview(res.data); setPhone(res.data.customer.phone ?? ''); setError(''); })
      .catch((err) => setError(portalError(err, 'No se pudo cargar tu información.')));
  }, []);

  const refresh = useCallback(() => {
    api.get<PortalOverview>('/portal/overview')
      .then((res) => setOverview((current) => (current && JSON.stringify(current) === JSON.stringify(res.data) ? current : res.data)))
      .catch(() => undefined);
  }, []);

  useEffect(() => {
    if (!user || isStaff) return;
    load();
  }, [user, isStaff, load]);

  const loadSection = useCallback(<T,>(section: Section, path: string, show: (data: T) => void, hide: () => void) =>
    api.get<T>(path)
      .then((res) => { show(res.data); return true; })
      .catch((err) => {
        const unavailable = [403, 404].includes(err?.response?.status);
        if (unavailable) hide();
        return unavailable;
      })
      .then((ok) => setFailed((current) => (ok ? (current.includes(section) ? current.filter((s) => s !== section) : current) : current.includes(section) ? current : [...current, section]))), []);

  const loadWaiting = useCallback(() =>
    loadSection<PortalWaitlistEntry[]>('waiting', '/portal/waitlist', (data) => setWaiting(Array.isArray(data) ? data : []), () => setWaiting([])), [loadSection]);

  useEffect(() => {
    if (!overview || tab === 'book' || cancelling) return;

    const tick = () => {
      if (document.visibilityState !== 'visible') return;
      refresh();
      if (overview.policies.booking_enabled) loadWaiting();
    };
    const timer = window.setInterval(tick, 60000);
    const onVisible = () => { if (document.visibilityState === 'visible') tick(); };
    document.addEventListener('visibilitychange', onVisible);

    return () => {
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, [overview, tab, cancelling, refresh, loadWaiting]);

  const loadOlder = () => {
    const list = [...(overview?.appointments ?? []), ...older];
    const oldest = list.reduce<PortalAppointment | null>((min, a) => (!min || a.starts_at < min.starts_at ? a : min), null);
    if (!oldest) return;
    setLoadingOlder(true);
    api.get<PortalSchemas['PortalOlderAppointments']>('/portal/appointments/older', { params: { before: oldest.id } })
      .then((res) => { setOlder((current) => [...current, ...res.data.appointments.filter((a) => !current.some((c) => c.id === a.id))]); setHasOlder(res.data.older); })
      .catch((err) => setError(portalError(err, 'No se pudieron cargar tus citas anteriores.')))
      .finally(() => setLoadingOlder(false));
  };

  const mustChangePassword = Boolean(overview?.customer.must_change_password);
  const privacyPending = Boolean(overview?.privacy_pending);
  const locked = mustChangePassword || privacyPending;

  const loadPayLinks = useCallback(() =>
    loadSection<PortalSchemas['PortalPaymentLinksData']>('payLinks', '/portal/payment-links', (data) => setPayLinks(data.links ?? []), () => setPayLinks([])), [loadSection]);

  useEffect(() => {
    if (!overview?.policies.booking_enabled || mustChangePassword) return;
    loadPayLinks();
  }, [overview, mustChangePassword, loadPayLinks]);

  const [packages, setPackages] = useState<PortalPackage[] | null>(null);
  const [memberships, setMemberships] = useState<PortalMembership[] | null>(null);
  const [benefits, setBenefits] = useState<PortalBenefitsData | null>(null);
  const [quotes, setQuotes] = useState<PortalQuotesData | null>(null);
  const [shop, setShop] = useState<ShopData | null>(null);
  const [chosen, setChosen] = useState<string | null>(null);
  const [gifts, setGifts] = useState<PortalGifts | null>(null);
  const [classes, setClasses] = useState<PortalClassesData | null>(null);
  const [records, setRecords] = useState<PortalRecordsData | null>(null);

  const loadClasses = useCallback(() => loadSection<PortalClassesData>('classes', '/portal/classes', setClasses, () => setClasses(null)), [loadSection]);

  useEffect(() => {
    if (!overview || mustChangePassword || !usesModule(overview, 'classes')) return;
    loadClasses();
  }, [overview, mustChangePassword, loadClasses]);

  const loadPackages = useCallback(() =>
    loadSection<PortalSchemas['PortalPackagesData']>('packages', '/portal/packages', (data) => setPackages(data.packages ?? []), () => setPackages(null)), [loadSection]);
  const loadQuotes = useCallback(() => loadSection<PortalQuotesData>('quotes', '/portal/quotes', setQuotes, () => setQuotes(null)), [loadSection]);
  const loadMemberships = useCallback(() =>
    loadSection<PortalSchemas['PortalMembershipsData']>('memberships', '/portal/memberships', (data) => setMemberships(data.memberships ?? []), () => setMemberships(null)), [loadSection]);
  const loadBenefits = useCallback(() => loadSection<PortalBenefitsData>('benefits', '/portal/benefits', setBenefits, () => setBenefits(null)), [loadSection]);
  const loadShop = useCallback(() => loadSection<ShopData>('shop', '/portal/shop', (data) => {
    setShop(data);
    const wanted = takePackage();
    if (!wanted) return;
    if (data.packages.some((item) => item.id === wanted)) {
      setChosen(wanted);
      setTab('packages');
    } else {
      setNotice('El paquete que elegiste ya no está a la venta en línea aquí. Pregunta en la sede o mira los demás paquetes.');
    }
  }, () => setShop(null)), [loadSection]);
  const loadGifts = useCallback(() => loadSection<PortalGifts>('gifts', '/portal/gift-cards', (data) => {
    setGifts(data);
    if (!takeGift()) return;
    if (data.offer) setTab('gifts');
    else setNotice('Las gift cards ya no se venden en línea aquí. Pregunta en la sede.');
  }, () => setGifts(null)), [loadSection]);
  const loadRecords = useCallback(() => loadSection<PortalRecordsData>('records', '/portal/records', setRecords, () => setRecords(null)), [loadSection]);
  const loadCatalog = useCallback(() => loadSection<PortalCatalog>('catalog', '/portal/catalog', setCatalog, () => setCatalog(null)), [loadSection]);

  const loaders = useMemo<Record<Section, () => Promise<unknown>>>(() => ({
    catalog: loadCatalog, waiting: loadWaiting, payLinks: loadPayLinks, classes: loadClasses, packages: loadPackages,
    shop: loadShop, gifts: loadGifts, quotes: loadQuotes, memberships: loadMemberships, benefits: loadBenefits, records: loadRecords,
  }), [loadCatalog, loadWaiting, loadPayLinks, loadClasses, loadPackages, loadShop, loadGifts, loadQuotes, loadMemberships, loadBenefits, loadRecords]);

  const retry = (sections: Section[]) => {
    setRetrying(true);
    Promise.all(sections.map((section) => loaders[section]())).finally(() => setRetrying(false));
  };

  useEffect(() => {
    if (!overview || mustChangePassword || !(usesModule(overview, 'packages') || usesModule(overview, 'quotes'))) return;
    loadPackages();
  }, [overview, mustChangePassword, loadPackages]);

  useEffect(() => {
    if (!overview || mustChangePassword) return;
    if (usesModule(overview, 'quotes')) loadQuotes();
    if (usesModule(overview, 'memberships')) loadMemberships();
    loadBenefits();
    loadShop();
    if (usesModule(overview, 'loyalty')) loadGifts();
    if (usesModule(overview, 'records')) loadRecords();
  }, [overview, mustChangePassword, loadQuotes, loadMemberships, loadBenefits, loadShop, loadGifts, loadRecords]);

  const lateWarning = (appointment: PortalAppointment) => {
    const lateCancel = appointment.late_cancel;
    if (lateCancel) {
      const fee = lateCancel.fee > 0 ? ` Se genera un cargo de ${money(lateCancel.fee, lateCancel.currency)} por cancelar tarde, que queda en tu cuenta y pagas en tu próxima visita.` : '';
      const counts = overview?.policies?.late_cancel_counts && appointment.source === 'online' ? ' Además cuenta como una falta.' : '';
      return ` Ya pasó el plazo para cancelar sin costo.${fee}${counts}`;
    }
    const hours = overview?.policies?.cancel_window_hours ?? 24;
    const late = (new Date(appointment.starts_at).getTime() - Date.now()) / 3600000 < hours;
    return late && overview?.policies?.late_cancel_counts && appointment.source === 'online' ? ` Faltan menos de ${hours} ${hours === 1 ? 'hora' : 'horas'}: cancelar ahora cuenta como una falta.` : '';
  };

  const depositWarning = (appointment: PortalAppointment) => {
    if (appointment.package) {
      const hours = overview?.policies?.cancel_window_hours ?? 24;
      const onTime = (new Date(appointment.starts_at).getTime() - Date.now()) / 3600000 >= hours;
      return appointment.package.late_policy === 'lose' && !onTime
        ? ` Faltan menos de ${hours} ${hours === 1 ? 'hora' : 'horas'}: la sesión de tu paquete ${appointment.package.name} se pierde.`
        : ` La sesión vuelve a tu paquete ${appointment.package.name}.`;
    }
    const deposit = appointment.deposit;
    if (!deposit || deposit.outcome) return '';
    const hoursLeft = (new Date(appointment.starts_at).getTime() - Date.now()) / 3600000;
    return hoursLeft >= deposit.refund_hours || overview?.policies?.noshow_keep_deposit === false
      ? (deposit.on_cancel === 'refund' ? ` Se te devolverá el adelanto de ${money(deposit.amount, deposit.currency)}.` : ` El adelanto de ${money(deposit.amount, deposit.currency)} quedará como saldo a favor para tu próxima compra o cita.`)
      : ` Faltan menos de ${deposit.refund_hours} ${deposit.refund_hours === 1 ? 'hora' : 'horas'} para tu cita: el adelanto de ${money(deposit.amount, deposit.currency)} no se devuelve.`;
  };

  const dropPayLink = async (link: PaymentLink) => {
    try {
      const res = await api.post<PortalSchemas['PortalPaymentLinksData']>(`/portal/payment-links/${link.id}/cancel`);
      setPayLinks(res.data.links ?? []);
      setNotice(link.purpose === 'deposit' ? 'Listo: no se reservó esa cita y no se te cobró nada.' : 'Listo: no se hizo la compra y no se te cobró nada.');
    } catch (err) {
      setError(portalError(err, 'No se pudo cancelar.'));
    }
  };

  useEffect(() => {
    if (!overview?.policies.booking_enabled || catalog || mustChangePassword) return;

    loadCatalog();
    loadWaiting();
  }, [overview?.policies.booking_enabled, catalog, mustChangePassword, loadCatalog, loadWaiting]);

  if (authLoading || !user || isStaff || (!overview && !error)) {
    return (
      <div className="min-h-screen flex flex-col items-center justify-center gap-3">
        <Loader2 className="w-8 h-8 text-brand-accent animate-spin" />
        <p className="text-sm font-medium text-slate-600">Cargando tu portal...</p>
      </div>
    );
  }

  const tenant = user.tenant;
  const policies = overview?.policies;
  const appointments = overview?.appointments ?? [];
  const upcoming = appointments.filter((a) => a.is_upcoming).reverse();
  const past = [...appointments.filter((a) => !a.is_upcoming), ...older.filter((a) => !appointments.some((b) => b.id === a.id))];
  const moreOlder = hasOlder ?? Boolean(overview?.older);
  const ownControls = overview?.controls ?? [];
  const next = upcoming[0] ?? null;
  const block = overview?.booking_block ?? null;
  const canBook = Boolean(policies?.booking_enabled) && !block?.blocked;
  const texts = overview?.look?.texts;
  const contact = overview?.look?.contact ?? null;

  const act = async (run: () => Promise<unknown>, done: string) => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      await run();
      setNotice(done);
      load();
    } catch (err) {
      setError(portalError(err, 'No se pudo completar. Inténtalo otra vez.'));
    } finally {
      setBusy(false);
    }
  };

  const confirm = (appointment: PortalAppointment) =>
    act(() => api.post(`/portal/appointments/${appointment.id}/confirm`), 'Gracias: tu asistencia quedó confirmada.');

  const cancel = async () => {
    if (!cancelling) return;
    const appointment = cancelling;
    const reason = cancelReason === OTHER_REASON ? cancelOther.trim() : cancelReason;
    await act(() => api.post(`/portal/appointments/${appointment.id}/cancel`, { reason: reason || null }), 'Tu cita fue cancelada.');
    setCancelling(null);
    setCancelReason('');
    setCancelOther('');
  };

  const startReschedule = (appointment: PortalAppointment) => {
    setRescheduling(appointment);
    setBookPreset(null);
    setNotice('');
    setError('');
    setTab('book');
  };

  const openTab = (target: Tab) => {
    setRescheduling(null);
    setBookPreset(null);
    setNotice('');
    setError('');
    setTab(target);
  };

  const bookControl = (preset: BookingPreset) => {
    openTab('book');
    setBookPreset(preset);
  };

  const nextControl = ownControls.find((c) => c.status !== 'booked');
  const missing = failed.filter((section) => section !== 'catalog');

  const savePhone = () => act(() => api.put('/portal/profile', { phone }), 'Actualizamos tu celular.').then(() => setEditingPhone(false));

  const cardActions = { busy, onConfirm: confirm, onReschedule: startReschedule, onCancel: setCancelling, onMiss: policies?.confirm_on_miss, arriveMinutes: policies?.arrive_minutes, windowHours: policies?.booking_enabled ? policies?.cancel_window_hours : undefined, contactPhone: contact?.phone ?? contact?.branches?.[0]?.phone ?? null, policies };

  const tabs: { id: Tab; label: string; icon: React.ReactNode }[] = [
    { id: 'home', label: 'Inicio', icon: <Home size={16} /> },
    ...(canBook ? [{ id: 'book' as Tab, label: 'Reservar', icon: <CalendarPlus size={16} /> }] : []),
    { id: 'appointments', label: 'Mis citas', icon: <CalendarDays size={16} /> },
    ...(classes && (classes.classes.length > 0 || classes.mine.length > 0) ? [{ id: 'classes' as Tab, label: 'Clases', icon: <Users size={16} /> }] : []),
    ...((packages && packages.length > 0) || (shop && shop.packages.length > 0) ? [{ id: 'packages' as Tab, label: 'Paquetes', icon: <Boxes size={16} /> }] : []),
    ...(gifts && (gifts.offer || gifts.bought.length > 0) ? [{ id: 'gifts' as Tab, label: 'Regalar', icon: <Gift size={16} /> }] : []),
    ...(memberships && memberships.length > 0 ? [{ id: 'memberships' as Tab, label: 'Membresías', icon: <BadgeCheck size={16} /> }] : []),
    ...(hasBenefits(benefits) ? [{ id: 'benefits' as Tab, label: 'Mis beneficios', icon: <Gift size={16} /> }] : []),
    ...(quotes && quotes.quotes.length > 0 ? [{ id: 'quotes' as Tab, label: 'Presupuestos', icon: <FileText size={16} /> }] : []),
    ...(records && records.records.length > 0 ? [{ id: 'records' as Tab, label: 'Indicaciones', icon: <ClipboardList size={16} /> }] : []),
    { id: 'profile', label: 'Mis datos', icon: <UserRound size={16} /> },
  ];
  const crowded = tabs.length > 5;
  const isMain = (id: Tab) => !crowded || MAIN_TABS.includes(id);
  const moreTabs = tabs.filter((item) => !isMain(item.id));
  const moreActive = moreTabs.some((item) => item.id === tab);
  const chooseTab = (id: Tab) => {
    setMoreOpen(false);
    openTab(id);
  };

  return (
    <div className="theme-scope min-h-screen bg-slate-100/70 font-sans text-ink">
      <header className="bg-white border-b border-slate-200 sticky top-0 z-30">
        <div className="px-4 sm:px-6 lg:px-8 py-3 flex items-center justify-between gap-4 lg:max-w-6xl lg:mx-auto" data-portal-bar>
          <div className="flex items-center gap-3 min-w-0">
            {tenant?.branding?.logo_url ? (
              <img src={tenant.branding.logo_url} alt={tenant.name} className="h-10 max-w-36 object-contain shrink-0" data-portal-logo />
            ) : (
              <span className="min-w-10 h-10 px-1.5 rounded-2xl flex items-center justify-center text-white text-xs font-black shrink-0" style={{ backgroundColor: tenant?.color ?? 'var(--brand-solid)', color: tenant?.color ? inkOn(tenant.color) : 'var(--brand-on)' }}>
                {tenant?.branding?.short_name ?? <Building2 className="w-5 h-5" />}
              </span>
            )}
            <div className="min-w-0">
              <p className="text-base font-black text-brand-ink tracking-tight truncate">{tenant?.name}</p>
              <p className="text-[11px] text-slate-500 font-medium truncate" data-portal-subtitle>{texts?.subtitle || `Portal de ${vocab.client.toLowerCase()}`}</p>
            </div>
          </div>
          <div className="flex items-center gap-3 shrink-0">
            <button
              type="button"
              data-portal-theme={theme}
              onClick={toggleTheme}
              title={theme === 'dark' ? 'Usar tema claro' : 'Usar tema oscuro'}
              aria-label={theme === 'dark' ? 'Usar tema claro' : 'Usar tema oscuro'}
              className="p-2 rounded-xl text-slate-500 hover:text-brand-ink hover:bg-slate-100 transition-colors cursor-pointer"
            >
              {theme === 'dark' ? <Sun className="w-4 h-4" /> : <Moon className="w-4 h-4" />}
            </button>
            <button type="button" onClick={logout} aria-label="Cerrar sesión" title="Cerrar sesión" className="inline-flex items-center gap-2 p-2 sm:p-0 text-xs font-bold text-brand-accent hover:text-brand-ink transition-colors cursor-pointer">
              <LogOut className="w-4 h-4" /> <span className="hidden sm:inline">Cerrar sesión</span>
            </button>
          </div>
        </div>

      </header>

      <div className="lg:flex lg:items-start lg:gap-8 lg:max-w-6xl lg:mx-auto lg:px-8">
      {!locked && (
        <nav
          aria-label="Secciones del portal"
          data-portal-nav
          className="fixed bottom-0 inset-x-0 z-30 flex bg-white border-t border-slate-200 shadow-[0_-4px_16px_rgba(0,0,0,0.06)] pb-[env(safe-area-inset-bottom)] lg:sticky lg:top-24 lg:inset-x-auto lg:bottom-auto lg:z-auto lg:mt-6 lg:w-56 lg:shrink-0 lg:flex-col lg:gap-1 lg:p-2 lg:pb-2 lg:rounded-3xl lg:border lg:border-slate-200/80 lg:shadow-xs"
        >
          {tabs.map((item) => {
            const active = tab === item.id;
            return (
              <button
                key={item.id}
                type="button"
                data-tab={item.id}
                aria-current={active ? 'page' : undefined}
                onClick={() => chooseTab(item.id)}
                className={`${isMain(item.id) ? 'flex' : 'hidden lg:flex'} relative flex-1 min-w-0 flex-col items-center justify-center gap-0.5 px-1 pt-2 pb-1.5 text-[11px] font-bold leading-tight transition-colors lg:flex-none lg:flex-row lg:justify-start lg:gap-3 lg:px-4 lg:py-2.5 lg:text-sm lg:rounded-2xl ${
                  active ? 'text-brand-ink lg:bg-brand-soft/25' : 'text-slate-500 hover:text-slate-800 lg:hover:bg-slate-50'
                }`}
              >
                {active && <span aria-hidden className="absolute top-0 inset-x-4 h-0.5 rounded-full bg-brand lg:hidden" />}
                <span className="shrink-0 [&>svg]:w-5 [&>svg]:h-5 lg:[&>svg]:w-4 lg:[&>svg]:h-4">{item.icon}</span>
                <span className="max-w-full truncate">{item.label}</span>
              </button>
            );
          })}
          {moreTabs.length > 0 && (
            <button
              type="button"
              data-portal-more
              aria-expanded={moreOpen}
              onClick={() => setMoreOpen((open) => !open)}
              className={`relative flex-1 min-w-0 flex flex-col items-center justify-center gap-0.5 px-1 pt-2 pb-1.5 text-[11px] font-bold leading-tight transition-colors lg:hidden ${moreActive || moreOpen ? 'text-brand-ink' : 'text-slate-500 hover:text-slate-800'}`}
            >
              {moreActive && <span aria-hidden className="absolute top-0 inset-x-4 h-0.5 rounded-full bg-brand" />}
              <MoreHorizontal className="w-5 h-5" />
              <span>Más</span>
            </button>
          )}
        </nav>
      )}

      {moreOpen && moreTabs.length > 0 && (
        <div className="fixed inset-0 z-20 lg:hidden" data-portal-more-panel>
          <button type="button" aria-label="Cerrar" onClick={() => setMoreOpen(false)} className="absolute inset-0 bg-slate-900/30" />
          <div className="absolute inset-x-0 bottom-0 bg-white rounded-t-3xl shadow-xl px-4 pt-4 pb-[calc(5rem+env(safe-area-inset-bottom))]">
            <div className="flex items-center justify-between pb-2">
              <p className="text-sm font-extrabold text-brand-ink">Más secciones</p>
              <button type="button" aria-label="Cerrar" onClick={() => setMoreOpen(false)} className="p-1.5 rounded-xl text-slate-500 hover:bg-slate-100"><X size={18} /></button>
            </div>
            <ul className="space-y-1">
              {moreTabs.map((item) => (
                <li key={item.id}>
                  <button
                    type="button"
                    data-tab-more={item.id}
                    onClick={() => chooseTab(item.id)}
                    className={`w-full flex items-center gap-3 px-3.5 py-3 text-sm font-bold rounded-2xl transition-colors ${tab === item.id ? 'bg-brand-soft/25 text-brand-ink' : 'text-slate-700 hover:bg-slate-50'}`}
                  >
                    {item.icon} {item.label}
                  </button>
                </li>
              ))}
            </ul>
          </div>
        </div>
      )}

      <main className={`max-w-3xl mx-auto px-4 sm:px-6 py-6 space-y-5 lg:flex-1 lg:min-w-0 lg:px-0 ${locked ? '' : 'pb-28 lg:pb-6'}`}>
        {error && <p role="alert" className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-xl px-4 py-3">{error}</p>}
        {notice && <p data-notice className="text-sm text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-xl px-4 py-3">{notice}</p>}

        {overview && !locked && tab !== 'book' && missing.length > 0 && (
          <LoadFailed what={joinNames(missing.map((section) => SECTION_NAMES[section]))} retrying={retrying} onRetry={() => retry(missing)} />
        )}

        {overview && !locked && tab !== 'book' && payLinks.map((link) => (
          <section key={link.id} data-portal-pay-link className="bg-white rounded-2xl border border-brand-soft shadow-xs p-4 flex flex-wrap items-center gap-3">
            <span className="p-2.5 rounded-xl bg-brand-soft/20 text-brand-ink shrink-0"><CreditCard size={18} /></span>
            <span className="flex-1 min-w-[12rem]">
              <span className="block text-sm font-bold text-brand-ink">{link.purpose === 'deposit' ? 'Tienes un adelanto por pagar' : 'Tienes un pago pendiente'} · {money(link.amount, link.currency)}</span>
              <span className="block text-xs text-slate-500">{link.description} · vence {momentOf(link.expires_at)}</span>
              {link.purpose === 'deposit' && <span className="block text-xs text-slate-500">Tu cita se reserva al pagar. Si otra persona toma el horario antes, este pago se anula.</span>}
            </span>
            <span className="flex gap-2">
              <Link href={`/pay/${link.token}?desde=portal`} data-portal-pay className="px-4 py-2 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover transition-colors">Pagar</Link>
              {(link.can_drop ?? link.purpose === 'deposit') && (
                <button type="button" data-portal-pay-drop onClick={() => dropPayLink(link)} className="px-3 py-2 text-sm font-semibold text-slate-600 hover:text-red-600 transition-colors">Ya no quiero</button>
              )}
            </span>
          </section>
        ))}

        {overview && mustChangePassword && (
          <PortalPassword forced onDone={() => { setNotice('Tu contraseña quedó guardada. Ya puedes usar tu portal.'); load(); }} />
        )}

        {overview && !locked && tab === 'home' && (
          <>
            <div className="space-y-1">
              <h1 className="text-2xl sm:text-3xl font-black text-brand-ink tracking-tight">Hola, {overview.customer.first_name}</h1>
              <p className="text-sm text-slate-600 font-medium">
                {next ? 'Esta es tu próxima cita.' : 'No tienes citas próximas.'}
              </p>
            </div>

            {texts?.welcome && (
              <p data-portal-welcome className="text-sm text-brand-ink bg-brand-soft/15 border border-brand-soft/50 rounded-2xl px-4 py-3 whitespace-pre-line">{texts.welcome}</p>
            )}

            <PortalSurveys />

            {next ? (
              <PortalAppointmentCard appointment={next} featured {...cardActions} />
            ) : (
              <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-6 flex items-start gap-4">
                <span className="p-2.5 bg-brand-soft/20 text-brand-ink rounded-xl shrink-0"><CalendarDays className="w-5 h-5" /></span>
                <div className="space-y-1">
                  <h2 className="text-sm font-bold text-brand-ink">{canBook ? (texts?.book_title || 'Reserva cuando quieras') : 'Reserva de citas'}</h2>
                  <p className="text-xs text-slate-500 font-medium leading-relaxed" data-portal-book-text>
                    {canBook
                      ? (texts?.book_text || 'Elige el servicio, el día y la hora que te acomoden.')
                      : (texts?.no_booking_text || `Para agendar una cita, comunícate con ${tenant?.name}. Aquí verás las que tengas.`)}
                  </p>
                </div>
              </section>
            )}

            {block && policies?.booking_enabled && (block.blocked || (block.limit !== null && block.misses > 0)) && (
              <section data-booking-block={block.blocked ? 'blocked' : 'warning'} className={`flex items-start gap-3 px-5 py-4 rounded-2xl border ${block.blocked ? 'bg-rose-50 border-rose-200' : 'bg-amber-50 border-amber-200'}`}>
                <span className={`p-2 bg-white rounded-xl shrink-0 ${block.blocked ? 'text-rose-600' : 'text-amber-600'}`}><CalendarX2 size={18} /></span>
                <span>
                  <span className={`block text-sm font-bold ${block.blocked ? 'text-rose-800' : 'text-amber-800'}`}>
                    {block.blocked ? 'Por ahora no puedes reservar en línea' : `Tienes ${block.misses} ${block.misses === 1 ? 'inasistencia' : 'inasistencias'} a citas reservadas en línea`}
                  </span>
                  <span className={`block text-xs ${block.blocked ? 'text-rose-700' : 'text-amber-700'}`}>
                    {block.blocked || block.deposit_required
                      ? block.message
                      : policies?.miss?.action === 'deposit'
                        ? `Al llegar a ${block.limit}, tus reservas por aquí llevarán un adelanto. Si no vas a poder asistir, cancela o cambia tu cita a tiempo.`
                        : `Al llegar a ${block.limit} ya no podrás reservar por aquí. Si no vas a poder asistir, cancela o cambia tu cita a tiempo.`}
                  </span>
                </span>
              </section>
            )}

            {ownControls.length > 0 && (
              <section data-portal-controls className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 space-y-3">
                <h2 className="text-sm font-extrabold text-brand-ink uppercase tracking-wider">Tus próximos controles</h2>
                <ul className="space-y-1.5">
                  {ownControls.map((control) => (
                    <li key={control.id} data-portal-control={control.id} className={`text-sm rounded-xl px-3.5 py-2 ${control.overdue ? 'bg-amber-50 text-amber-800' : 'bg-sky-50 text-sky-800'}`}>
                      <span className="font-bold">{control.label}</span>: {new Date(`${control.due_date}T12:00:00`).toLocaleDateString('es-PE', { day: 'numeric', month: 'long' })}
                      {control.status === 'booked' ? ' · ya está agendado' : control.overdue ? ' · ya toca' : ''}
                    </li>
                  ))}
                </ul>
                {canBook && nextControl && (
                  <button type="button" data-action="book-own-control" onClick={() => bookControl({ serviceId: nextControl.service_id })} className="inline-flex items-center gap-1.5 text-sm font-bold text-brand-accent hover:text-brand-ink">
                    <CalendarPlus size={15} /> Reservar mi control
                  </button>
                )}
              </section>
            )}

            {quotes && quotes.quotes.some((q) => q.can_answer) && (
              <button
                type="button"
                data-action="see-quotes"
                onClick={() => openTab('quotes')}
                className="w-full flex items-center gap-3 px-5 py-4 text-left bg-sky-50 border border-sky-200 rounded-2xl hover:border-sky-400 transition-colors"
              >
                <span className="p-2 bg-white text-sky-600 rounded-xl shrink-0"><FileText size={18} /></span>
                <span>
                  <span className="block text-sm font-bold text-sky-800">Tienes un presupuesto por responder</span>
                  <span className="block text-xs text-sky-700">Revísalo en &quot;Presupuestos&quot; y acéptalo o cuéntanos por qué no te interesa.</span>
                </span>
              </button>
            )}

            {waiting.some((entry) => entry.days.length > 0) && (
              <button
                type="button"
                data-action="see-waiting"
                onClick={() => openTab('appointments')}
                className="w-full flex items-center gap-3 px-5 py-4 text-left bg-emerald-50 border border-emerald-200 rounded-2xl hover:border-emerald-400 transition-colors"
              >
                <span className="p-2 bg-white text-emerald-600 rounded-xl shrink-0"><BellRing size={18} /></span>
                <span>
                  <span className="block text-sm font-bold text-emerald-800">Se liberó un horario que estabas esperando</span>
                  <span className="block text-xs text-emerald-700">Míralo en "Mis citas" y resérvalo antes de que lo tome otra persona.</span>
                </span>
              </button>
            )}

            {canBook && (
              <button
                type="button"
                data-action="book"
                onClick={() => openTab('book')}
                className="w-full flex items-center justify-center gap-2 px-5 py-3.5 text-sm font-bold bg-cta text-cta-on rounded-2xl hover:bg-cta-hover shadow-sm transition-colors"
              >
                <CalendarPlus size={18} /> Reservar una cita
              </button>
            )}

            {upcoming.length > 1 && (
              <button type="button" onClick={() => openTab('appointments')} className="text-sm font-bold text-brand-accent hover:text-brand-ink transition-colors">
                Tienes {upcoming.length - 1} {upcoming.length - 1 === 1 ? 'cita más' : 'citas más'} · Ver todas
              </button>
            )}

            {benefits && <BenefitsSummary data={benefits} currency={benefits.currency} onOpen={hasBenefits(benefits) ? () => openTab('benefits') : undefined} />}

            {contact && <PortalContact contact={contact} />}

            <PortalHelp />
          </>
        )}

        {overview && !locked && tab === 'book' && (
          !catalog && failed.includes('catalog') ? (
            <LoadFailed what={SECTION_NAMES.catalog} retrying={retrying} onRetry={() => retry(['catalog'])} />
          ) : !catalog ? (
            <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={15} className="animate-spin" /> Cargando servicios...</p>
          ) : (
            <BookingFlow
              key={rescheduling?.id ?? `new-${bookPreset?.serviceId ?? ''}`}
              overview={overview}
              catalog={catalog}
              reschedule={rescheduling}
              preset={bookPreset}
              onDone={() => { load(); openTab('appointments'); }}
              onSaved={refresh}
              onExit={() => openTab(rescheduling ? 'appointments' : 'home')}
              onWaitlisted={() => { loadWaiting(); openTab('appointments'); setNotice('Te anotamos en la lista de espera. Cuando se libere un horario que te sirva, lo verás aquí.'); }}
              onDependentAdded={(dependent) => setOverview({ ...overview, dependents: { ...overview.dependents, items: [...overview.dependents.items, dependent] } })}
            />
          )
        )}

        {overview && !locked && tab === 'appointments' && (
          <>
            <PortalWaitlist
              entries={waiting}
              proWord={vocab.pro}
              onChanged={(text) => { loadWaiting(); load(); setError(''); setNotice(text); }}
            />
            <PortalAppointments upcoming={upcoming} past={past} policies={policies} proWord={vocab.pro} actions={cardActions} hasOlder={moreOlder} loadingOlder={loadingOlder} onLoadOlder={loadOlder} />
          </>
        )}

        {overview && !locked && tab === 'classes' && classes && (
          <PortalClasses
            data={classes}
            proWord={vocab.pro}
            onChanged={(message) => { setError(''); setNotice(message); loadClasses(); }}
            onError={(message) => { setNotice(''); setError(message); loadClasses(); }}
          />
        )}

        {overview && !locked && tab === 'packages' && (
          <>
            {packages && packages.length > 0 && <PortalPackages packages={packages} onBook={canBook ? () => setTab('book') : undefined} />}
            {shop && shop.packages.length > 0 && <PortalShop data={shop} chosen={chosen} onPaid={(name) => { setError(''); setNotice(`Listo: pagaste ${name} con tus puntos y ya está a tu nombre.`); loadPackages(); loadShop(); }} />}
          </>
        )}

        {overview && !locked && tab === 'gifts' && gifts && <PortalGiftCards data={gifts} onChanged={(next, text) => { setGifts(next); setError(''); setNotice(text); }} />}

        {overview && !locked && tab === 'memberships' && memberships && <PortalMemberships memberships={memberships} />}

        {overview && !locked && tab === 'benefits' && benefits && <PortalBenefits data={benefits} currency={benefits.currency} />}

        {overview && !locked && tab === 'quotes' && quotes && (
          <PortalQuotes
            data={quotes}
            onBook={canBook ? () => setTab('book') : undefined}
            onChanged={(next, text) => { setQuotes(next); setError(''); setNotice(text); loadPackages(); }}
          />
        )}

        {overview && !locked && tab === 'records' && records && <PortalRecords data={records} />}

        {overview && !locked && tab === 'profile' && (
          <>
            {overview.consents && (
              <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 space-y-3" data-card="portal-consents">
                <h2 className="text-sm font-extrabold text-brand-ink uppercase tracking-wider">Promociones y avisos</h2>
                <p className="text-xs text-slate-500 -mt-1.5">Tú eliges si quieres recibir promociones de {tenant?.name}. Puedes cambiarlo cuando quieras; los avisos de tus citas van aparte.</p>
                {([['email', 'Recibir promociones por correo', 'promo'], ['marketing', 'Recibir promociones por WhatsApp', 'promo'], ['whatsapp', 'Recibir los avisos de mis citas por WhatsApp', 'notice'], ['sms', 'Recibir los avisos de mis citas por SMS', 'notice']] as ['email' | 'marketing' | 'whatsapp' | 'sms', string, 'promo' | 'notice'][]).map(([channel, label, kind]) => (
                  <div key={channel} className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 px-4 py-3" data-consent={channel}>
                    <span className="text-sm text-slate-700">{label}</span>
                    <Switch
                      checked={Boolean(overview.consents![channel]?.granted)}
                      label={label}
                      onChange={(on) => api.put<PortalSchemas['PortalConsentsData']>('/portal/consents', { [channel]: on })
                        .then((res) => { setOverview({ ...overview, consents: res.data.consents }); setNotice(kind === 'notice' ? (on ? 'Listo: te enviaremos los avisos de tus citas por ese medio.' : 'Listo: ya no te enviaremos avisos por ese medio.') : (on ? 'Listo: te avisaremos de nuestras promociones.' : 'Listo: ya no te enviaremos promociones por ese medio.')); })
                        .catch((err) => setError(portalError(err, 'No se pudo guardar.')))}
                    />
                  </div>
                ))}
              </section>
            )}

            <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 space-y-3" data-card="profile">
              <h2 className="text-sm font-extrabold text-brand-ink uppercase tracking-wider">Tus datos</h2>
              <p className="text-xs text-slate-500 -mt-1.5">{texts?.profile_note || `Para corregir tu nombre o tu documento, comunícate con ${tenant?.name}.`}</p>
              <dl className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm">
                <div>
                  <dt className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">Nombre</dt>
                  <dd className="font-semibold text-slate-800">{overview.customer.first_name} {overview.customer.last_name}</dd>
                </div>
                <div>
                  <dt className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">Código</dt>
                  <dd className="font-semibold text-slate-800 font-mono">{overview.customer.code}</dd>
                </div>
                <div className="sm:col-span-2">
                  <PortalEmail
                    email={overview.customer.email ?? null}
                    verified={Boolean(overview.customer.email_verified)}
                    canVerify={Boolean(overview.customer.can_verify_email)}
                    onConfirmed={(email) => { setOverview({ ...overview, customer: { ...overview.customer, email, email_verified: true, pending_email: null } }); setError(''); setNotice('Listo: tu correo quedó confirmado.'); }}
                  />
                </div>
                <div className="sm:col-span-2">
                  <dt className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">Celular</dt>
                  {editingPhone ? (
                    <dd className="flex items-center gap-2 mt-1">
                      <input
                        type="tel"
                        aria-label="Tu celular"
                        maxLength={30}
                        value={phone}
                        onChange={(e) => setPhone(e.target.value)}
                        className="flex-1 text-sm border border-slate-200 rounded-xl px-3.5 py-2 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand"
                      />
                      <button type="button" data-action="save-phone" disabled={busy} onClick={savePhone} className="px-4 py-2 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">
                        Guardar
                      </button>
                    </dd>
                  ) : (
                    <dd className="flex items-center gap-3 font-semibold text-slate-800">
                      <span className="flex items-center gap-1.5"><Phone size={14} className="text-slate-500" /> {overview.customer.phone || 'Sin registrar'}</span>
                      <button type="button" data-action="edit-phone" onClick={() => setEditingPhone(true)} className="text-xs font-bold text-brand-accent hover:text-brand-ink">
                        Cambiar
                      </button>
                    </dd>
                  )}
                  <p className="text-xs text-slate-500 mt-1">Lo usamos para avisarte de tus citas.</p>
                </div>
                <div className="sm:col-span-2" data-row="password">
                  <dt className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">Contraseña</dt>
                  {editingPassword ? (
                    <dd className="mt-1">
                      <PortalPassword
                        onDone={() => { setEditingPassword(false); setError(''); setNotice('Tu contraseña quedó guardada.'); }}
                        onCancel={() => setEditingPassword(false)}
                      />
                    </dd>
                  ) : (
                    <dd className="flex items-center gap-3 font-semibold text-slate-800">
                      <span className="flex items-center gap-1.5"><KeyRound size={14} className="text-slate-500" /> ••••••••</span>
                      <button type="button" data-action="edit-password" onClick={() => setEditingPassword(true)} className="text-xs font-bold text-brand-accent hover:text-brand-ink">
                        Cambiar
                      </button>
                    </dd>
                  )}
                </div>
                <div className="sm:col-span-2" data-row="privacy">
                  <dt className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">Política de privacidad</dt>
                  <dd className="flex flex-wrap items-center gap-3 font-semibold text-slate-800">
                    <span>{overview.privacy_accepted_at ? `La aceptaste el ${new Date(overview.privacy_accepted_at).toLocaleDateString('es-PE', { day: 'numeric', month: 'long', year: 'numeric' })}` : 'Aún no la aceptas'}</span>
                    <button type="button" data-action="open-privacy" onClick={() => openTab('privacy')} className="text-xs font-bold text-brand-accent hover:text-brand-ink">
                      Leerla
                    </button>
                  </dd>
                </div>
              </dl>

              <PortalProfileExtra
                birthDate={overview.customer.birth_date ?? null}
                district={overview.customer.district ?? null}
                address={overview.customer.address ?? null}
                onSaved={(values) => { setOverview({ ...overview, customer: { ...overview.customer, ...values } }); setError(''); setNotice('Guardamos tus datos.'); }}
                onError={(message) => { setNotice(''); setError(message); }}
              />

              {overview.dependents.enabled && (
                <div className="pt-3 border-t border-slate-100 space-y-2">
                  <span className="flex items-center gap-1.5 text-[11px] font-bold text-slate-500 uppercase tracking-wider"><PawPrint size={13} /> {vocab.dependents}</span>
                  <PortalDependents
                    key={overview.dependents.items.length}
                    canBook={canBook}
                    onBook={bookControl}
                  />
                </div>
              )}
            </section>
          </>
        )}

        {overview && !mustChangePassword && privacyPending && (
          <PortalPrivacy
            forced
            pending
            acceptedAt={overview.privacy_accepted_at ?? null}
            onAccepted={(at) => { setOverview({ ...overview, privacy_accepted_at: at, privacy_pending: false }); setNotice('Gracias: quedó registrado que aceptaste la política de privacidad. Ya puedes usar tu portal.'); }}
          />
        )}

        {overview && !locked && tab === 'privacy' && (
          <PortalPrivacy
            pending={false}
            acceptedAt={overview.privacy_accepted_at ?? null}
            onAccepted={(at) => { setOverview({ ...overview, privacy_accepted_at: at, privacy_pending: false }); setNotice('Gracias: quedó registrado que aceptaste la política de privacidad.'); }}
            onBack={() => openTab('profile')}
          />
        )}

        {overview && !locked && (
          <footer className="pt-4 text-center text-xs text-slate-600" data-portal-footer>
            {tenant?.name} ·{' '}
            <button type="button" data-action="footer-privacy" onClick={() => openTab('privacy')} className="underline hover:text-brand-ink">Política de privacidad</button>
            {(tenant as any)?.complaints_code && (
              <>
                {' · '}
                <a href={`/reclamaciones/${(tenant as any).complaints_code}`} target="_blank" rel="noreferrer" data-portal-complaints className="underline hover:text-brand-ink">Libro de Reclamaciones</a>
              </>
            )}
            <a href="/" target="_blank" rel="noreferrer" data-portal-made-with className="mt-3 flex w-fit mx-auto items-center gap-1.5 text-[11px] text-slate-600 hover:text-brand-ink transition-colors">
              Hecho con
              {platform.product_name === PRODUCT_NAME && (
                <img src={theme === 'dark' ? PRODUCT_LOGO.iconDark : PRODUCT_LOGO.icon} alt="" className="h-4 w-4 object-contain" />
              )}
              <span className="font-bold">{platform.product_name}</span>
            </a>
          </footer>
        )}
      </main>
      </div>

      <AppModal
        isOpen={cancelling !== null}
        type="confirm"
        variant="danger"
        title="¿Cancelar tu cita?"
        message={cancelling ? (
          <div className="space-y-3 text-left" data-cancel-form>
            <p>{`${cancelling.service?.name} · ${cancelling.starts_at.slice(8, 10)}/${cancelling.starts_at.slice(5, 7)} a las ${cancelling.starts_at.slice(11, 16)}. El horario quedará libre para otra persona.${depositWarning(cancelling)}${lateWarning(cancelling)}`}</p>
            <Select
              label={overview?.policies?.cancel_reason_required ? 'Cuéntanos el motivo' : 'Cuéntanos el motivo (opcional)'}
              placeholder="Elige un motivo"
              value={cancelReason}
              onChange={(e) => setCancelReason(String(e.target.value))}
              options={[...CANCEL_REASONS.map((r) => ({ value: r, label: r })), { value: OTHER_REASON, label: 'Otro motivo' }]}
            />
            {cancelReason === OTHER_REASON && (
              <input
                type="text"
                maxLength={200}
                aria-label="Escribe el motivo"
                placeholder="Escribe el motivo"
                value={cancelOther}
                onChange={(e) => setCancelOther(e.target.value)}
                className="w-full text-sm border border-slate-200 rounded-xl px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand"
              />
            )}
          </div>
        ) : ''}
        confirmText="Sí, cancelar"
        cancelText="No, mantenerla"
        isLoading={busy}
        onConfirm={cancel}
        onClose={() => setCancelling(null)}
      />
    </div>
  );
}
