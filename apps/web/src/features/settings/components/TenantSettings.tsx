'use client';

import Button from '@/app/components/common/Button';
import SectionTitle from '@/app/components/common/SectionTitle';
import { useEffect, useMemo, useState } from 'react';
import { useRouter } from 'next/navigation';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import Link from 'next/link';
import { Building2, CalendarCheck, Check, CircleHelp, ListOrdered, Loader2, Lock, Puzzle, Timer } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import Switch from '@/app/components/common/Switch';
import Select from '@/app/components/common/Select';
import CurrencySettings from './CurrencySettings';
import CompanyAccessCard from './CompanyAccessCard';
import BookingPageSettings from './BookingPageSettings';
import SiteAddressSettings from './SiteAddressSettings';
import ChannelSettings from './ChannelSettings';
import IntegrationsSettings from './IntegrationsSettings';
import ApiSettings from '@/features/integrations/components/ApiSettings';
import MessagingSettings from './MessagingSettings';
import WhatsAppSettings from './WhatsAppSettings';
import DataExportsLog from './DataExportsLog';
import MarketplaceSettings from '@/features/marketplace/panel/MarketplaceSettings';
import { currencySymbol } from '@/lib/currency';
import { MODULE_HINTS, MODULE_OFF_EFFECTS } from '@/lib/modules';
import { useModuleCatalog } from '@/lib/useModuleCatalog';
import InfoTip from '@/app/components/common/InfoTip';
import { IDLE_OPTIONS, toIdle, fromIdle, hoursInput, LOCK_REASONS, cardClass, SECTION_GROUPS, FACTORY_FIELDS, readPath, writePath, sameValue, SECTION_LABELS, type SettingsPayload, type EquipmentDown, type CostMethod, type OnMiss, type MissAction, type QuoteCancelPolicy, type IdleValue, type SectionId, type FieldKind } from './settingsConfig';
import { CustomerGroupsCard, LoyaltyRulesCard, MembershipRulesCard, PaymentRulesCard, QuoteRulesCard } from './CustomerRulesCards';
import { BookingMissesCard, BookingRulesCard, ClassesRulesCard, PenaltyRulesCard, ResourcesRulesCard, WaitlistRulesCard, WalkinRulesCard } from './BookingRulesCards';
import { CommissionRulesCard, InventoryRulesCard, SalesRulesCard } from './SalesRulesCards';
import type { ConfiguracionSchemas } from '@/types/panel';

export default function TenantSettings() {
  useModuleCatalog();
  const { user, loading: authLoading, refetchUser, can } = useAuth();
  const vocab = useVocabulary();
  const [data, setData] = useState<SettingsPayload | null>(null);
  const [modulesOff, setModulesOff] = useState<string[]>([]);
  const [statusNames, setStatusNames] = useState<Record<string, string>>({});
  const [bookingRules, setBookingRules] = useState<{ deadline: string; onMiss: OnMiss; release: string; cancel: string } | null>(null);
  const [equipmentDown, setEquipmentDown] = useState<EquipmentDown | null>(null);
  const [salesRules, setSalesRules] = useState<{ includeTax: boolean; taxRate: string; requireCash: boolean; partial: boolean; tolerance: string; autoRegister: boolean; refundDays: string; payFirst: boolean; arriveMinutes: string; reviewOver: string; approvalOver: string; tips: boolean; maxDiscount: string } | null>(null);
  const [commissionRules, setCommissionRules] = useState<{ base: 'net' | 'gross'; onProducts: boolean; onPackageUse: boolean; autoApprove: boolean } | null>(null);
  const [inventoryRules, setInventoryRules] = useState<{ allowNegative: boolean; consumeOnService: boolean; transferTwoStep: boolean; costMethod: CostMethod; alertMinStock: boolean } | null>(null);
  const [loyaltyRules, setLoyaltyRules] = useState<{ pointsEnabled: boolean; amountPerPoint: string; pointValue: string; minRedeemPoints: string; pointsValidityDays: string; giftCardsEnabled: boolean; giftCardValidityDays: string; vipMultiplier: string } | null>(null);
  const [quoteRules, setQuoteRules] = useState<{ validityDays: string; allowInstallments: boolean; autoCreateSale: boolean; trackClinicalZones: boolean; planValidityDays: string; cancelPolicy: QuoteCancelPolicy; portalAccept: boolean } | null>(null);
  const [walkinRules, setWalkinRules] = useState<{ selfCheckin: boolean; maxWait: string } | null>(null);
  const [classRules, setClassRules] = useState<{ waitlist: boolean; autoPromote: boolean; leaveHours: string } | null>(null);
  const [waitlistRules, setWaitlistRules] = useState<{ enabled: boolean; mode: 'all' | 'first'; hours: string; ready: boolean } | null>(null);
  const [graceDays, setGraceDays] = useState<string | null>(null);
  const [penaltyRules, setPenaltyRules] = useState<{ enabled: boolean; noShow: string; lateCancel: string; windowHours: number } | null>(null);
  const [misses, setMisses] = useState<{ action: MissAction; limit: string; days: string; lateCancel: boolean; windowHours: number; depositPercent: string } | null>(null);
  const [paymentRules, setPaymentRules] = useState<{ requireDeposit: boolean; depositMinutes: string; refundHours: string; onCancel: 'credit' | 'refund'; linkHours: string } | null>(null);
  const [idle, setIdle] = useState<IdleValue>({ choice: '30', custom: '' });
  const [idleRoles, setIdleRoles] = useState<{ id: string; name: string; value: IdleValue | null }[]>([]);
  const [helpOn, setHelpOn] = useState(true);
  const [mfaAdmin, setMfaAdmin] = useState(true);
  const [lockAttempts, setLockAttempts] = useState('5');
  const [mfaReady, setMfaReady] = useState(false);
  const [portalIdle, setPortalIdle] = useState<{ on: boolean } & IdleValue>({ on: false, choice: '30', custom: '' });
  const [groups, setGroups] = useState<{ inactive: string; frequent: string; vip: string; scope: string } | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState<{ type: 'ok' | 'error'; text: string; section?: SectionId } | null>(null);
  const [active, setActive] = useState<SectionId>('empresa');
  const [baseline, setBaseline] = useState<Partial<Record<SectionId, string>>>({});
  const [externalDirty, setExternalDirty] = useState<Partial<Record<SectionId, boolean>>>({});
  const [pending, setPending] = useState<{ section?: SectionId; href?: string } | null>(null);
  const router = useRouter();

  const isAdmin = can('settings.view');
  const canSave = can('settings.edit');

  const apply = (payload: SettingsPayload) => {
    setData(payload);
    applyState(payload);
  };

  const applyState = (payload: SettingsPayload) => {
    setModulesOff(payload.modules.filter((m) => m.can_toggle && !m.enabled).map((m) => m.key));
    setStatusNames(Object.fromEntries(
      (payload.appointment_statuses ?? []).filter((s) => s.name !== s.default_name).map((s) => [s.key, s.name]),
    ));
    setBookingRules(payload.booking_rules ? {
      deadline: String(payload.booking_rules.confirm_deadline_hours),
      onMiss: payload.booking_rules.confirm_on_miss,
      release: String(payload.booking_rules.confirm_release_hours),
      cancel: String(payload.booking_rules.cancel_window_hours),
    } : null);
    setEquipmentDown(payload.resources ? payload.resources.equipment_down : null);
    setSalesRules(payload.sales_rules ? {
      includeTax: payload.sales_rules.prices_include_tax,
      taxRate: String(payload.sales_rules.tax_rate),
      requireCash: payload.sales_rules.require_open_cash,
      partial: payload.sales_rules.partial_payments,
      tolerance: String(payload.sales_rules.cash_tolerance),
      autoRegister: payload.sales_rules.auto_register ?? true,
      refundDays: String(payload.sales_rules.refund_days ?? 30),
      payFirst: payload.sales_rules.pay_before_service ?? true,
      arriveMinutes: String(payload.sales_rules.arrive_minutes ?? 15),
      reviewOver: String(payload.sales_rules.cash_review_over ?? 0),
      approvalOver: String(payload.sales_rules.refund_approval_over ?? 0),
      tips: payload.sales_rules.tips_enabled ?? false,
      maxDiscount: String(payload.sales_rules.max_discount ?? 0),
    } : null);
    setCommissionRules(payload.commission_rules ? {
      base: payload.commission_rules.base,
      onProducts: payload.commission_rules.on_products,
      onPackageUse: payload.commission_rules.on_package_use,
      autoApprove: payload.commission_rules.auto_approve,
    } : null);
    setInventoryRules(payload.inventory_rules ? {
      allowNegative: payload.inventory_rules.allow_negative,
      consumeOnService: payload.inventory_rules.consume_on_service,
      transferTwoStep: payload.inventory_rules.transfer_two_step,
      costMethod: payload.inventory_rules.cost_method,
      alertMinStock: payload.inventory_rules.alert_min_stock,
    } : null);
    setLoyaltyRules(payload.loyalty_rules ? {
      pointsEnabled: payload.loyalty_rules.points_enabled,
      amountPerPoint: String(payload.loyalty_rules.amount_per_point),
      pointValue: String(payload.loyalty_rules.point_value),
      minRedeemPoints: String(payload.loyalty_rules.min_redeem_points),
      pointsValidityDays: String(payload.loyalty_rules.points_validity_days),
      giftCardsEnabled: payload.loyalty_rules.gift_cards_enabled,
      giftCardValidityDays: String(payload.loyalty_rules.gift_card_validity_days),
      vipMultiplier: String(payload.loyalty_rules.vip_multiplier ?? 2),
    } : null);
    setQuoteRules(payload.quote_rules ? {
      validityDays: String(payload.quote_rules.validity_days),
      allowInstallments: payload.quote_rules.allow_installments,
      autoCreateSale: payload.quote_rules.auto_create_sale,
      trackClinicalZones: payload.quote_rules.track_clinical_zones,
      planValidityDays: String(payload.quote_rules.plan_validity_days ?? 365),
      cancelPolicy: payload.quote_rules.cancel_policy ?? 'unused_quote',
      portalAccept: payload.quote_rules.portal_accept ?? true,
    } : null);
    setPenaltyRules(payload.penalty_rules ? {
      enabled: payload.penalty_rules.enabled,
      noShow: String(payload.penalty_rules.no_show_percent),
      lateCancel: String(payload.penalty_rules.late_cancel_percent),
      windowHours: payload.penalty_rules.window_hours,
    } : null);
    setGraceDays(payload.membership_rules ? String(payload.membership_rules.grace_days) : null);
    setWalkinRules(payload.walkin_rules ? {
      selfCheckin: payload.walkin_rules.self_checkin,
      maxWait: String(payload.walkin_rules.max_wait),
    } : null);
    setClassRules(payload.classes_rules ? {
      waitlist: payload.classes_rules.waitlist,
      autoPromote: payload.classes_rules.auto_promote,
      leaveHours: String(payload.classes_rules.portal_leave_hours),
    } : null);
    setWaitlistRules(payload.waitlist_rules ? {
      enabled: payload.waitlist_rules.enabled,
      mode: payload.waitlist_rules.notify_mode,
      hours: String(payload.waitlist_rules.reply_hours),
      ready: payload.waitlist_rules.offers_ready !== false,
    } : null);
    setMisses(payload.booking_misses ? { action: payload.booking_misses.action, limit: String(payload.booking_misses.limit), days: String(payload.booking_misses.block_days), lateCancel: Boolean(payload.booking_misses.count_late_cancel), windowHours: payload.booking_misses.window_hours ?? 24, depositPercent: String(payload.booking_misses.deposit_percent ?? 50) } : null);
    setPaymentRules(payload.payment_rules ? {
      requireDeposit: payload.payment_rules.require_deposit,
      depositMinutes: String(payload.payment_rules.deposit_minutes),
      refundHours: String(payload.payment_rules.deposit_refund_hours),
      onCancel: payload.payment_rules.deposit_on_cancel === 'refund' ? 'refund' : 'credit',
      linkHours: String(payload.payment_rules.link_hours),
    } : null);
    setGroups(payload.customer_groups ? { inactive: String(payload.customer_groups.inactive_days), frequent: String(payload.customer_groups.frequent_visits), vip: String(payload.customer_groups.vip_spend), scope: payload.customer_groups.manager_scope ?? 'branch' } : null);
    setIdle(toIdle(payload.session_idle_minutes ?? 30));
    setIdleRoles((payload.session_idle_roles ?? []).map((role) => ({ id: role.id, name: role.name, value: role.minutes ? toIdle(role.minutes) : null })));
    setHelpOn(payload.help_enabled ?? true);
    setMfaAdmin(payload.mfa_admin ?? true);
    setLockAttempts(String(payload.lock_attempts ?? 5));
    setMfaReady(Boolean(payload.mfa_ready));
    const portalMinutes = payload.session_portal_idle_minutes ?? 0;
    setPortalIdle(portalMinutes > 0 ? { on: true, ...toIdle(portalMinutes) } : { on: false, choice: '30', custom: '' });
  };

  useEffect(() => {
    if (authLoading) return;

    if (!isAdmin) {
      setLoading(false);
      return;
    }

    api.get<ConfiguracionSchemas['TenantSettings']>('/tenant-settings')
      .then((res) => apply(res.data))
      .catch(() => setMessage({ type: 'error', text: 'No se pudo cargar la configuración.' }))
      .finally(() => setLoading(false));
  }, [authLoading, isAdmin]);

  const setHours = (field: 'deadline' | 'release' | 'cancel', value: string) => {
    setMessage(null);
    setBookingRules((current) => (current ? { ...current, [field]: value.replace(/\D/g, '').slice(0, 3) } : current));
  };

  const toggleModule = (key: string) => {
    setMessage(null);
    setModulesOff((prev) => (prev.includes(key) ? prev.filter((k) => k !== key) : [...prev, key]));
  };

  const payloadOf = (id: SectionId): Record<string, unknown> | null => {
    switch (id) {
      case 'modulos': return { modules_off: [...modulesOff].sort() };
      case 'fases': return { appointment_statuses: statusNames };
      case 'ayuda': return { help_enabled: helpOn };
      case 'seguridad': return { session_idle_minutes: fromIdle(idle), session_idle_roles: Object.fromEntries(idleRoles.map((role) => [role.id, role.value ? fromIdle(role.value) : null])), session_portal_idle_minutes: portalIdle.on ? fromIdle(portalIdle) : 0, ...(user?.is_tenant_admin ? { mfa_admin: mfaAdmin, lock_attempts: Number(lockAttempts) } : {}) };
      case 'grupos': return groups ? { customer_groups: { inactive_days: Number(groups.inactive || 0), frequent_visits: Number(groups.frequent || 0), vip_spend: Number(groups.vip || 0), manager_scope: groups.scope } } : null;
      case 'salas': return equipmentDown ? { equipment_down: equipmentDown } : null;
      case 'ventas': return salesRules ? {
          sales_rules: {
            prices_include_tax: salesRules.includeTax,
            tax_rate: Number(salesRules.taxRate || 0),
            require_open_cash: salesRules.requireCash,
            partial_payments: salesRules.partial,
            cash_tolerance: Number(salesRules.tolerance || 0),
            auto_register: salesRules.autoRegister,
            refund_days: Number(salesRules.refundDays || 0),
            pay_before_service: salesRules.payFirst,
            arrive_minutes: Number(salesRules.arriveMinutes || 0),
            cash_review_over: Number(salesRules.reviewOver || 0),
            refund_approval_over: Number(salesRules.approvalOver || 0),
            tips_enabled: salesRules.tips,
            max_discount: Number(salesRules.maxDiscount || 0),
          },
        } : null;
      case 'inventario': return inventoryRules ? {
          inventory_rules: {
            allow_negative: inventoryRules.allowNegative,
            consume_on_service: inventoryRules.consumeOnService,
            transfer_two_step: inventoryRules.transferTwoStep,
            cost_method: inventoryRules.costMethod,
            alert_min_stock: inventoryRules.alertMinStock,
          },
        } : null;
      case 'comisiones': return commissionRules ? {
          commission_rules: {
            base: commissionRules.base,
            on_products: commissionRules.onProducts,
            on_package_use: commissionRules.onPackageUse,
            auto_approve: commissionRules.autoApprove,
          },
        } : null;
      case 'fidelizacion': return loyaltyRules ? {
          loyalty_rules: {
            points_enabled: loyaltyRules.pointsEnabled,
            amount_per_point: Number(loyaltyRules.amountPerPoint || 10),
            point_value: Number(loyaltyRules.pointValue || 0.5),
            min_redeem_points: Number(loyaltyRules.minRedeemPoints || 1),
            points_validity_days: Number(loyaltyRules.pointsValidityDays || 0),
            gift_cards_enabled: loyaltyRules.giftCardsEnabled,
            gift_card_validity_days: Number(loyaltyRules.giftCardValidityDays || 0),
            vip_multiplier: Math.min(5, Math.max(1, Number(loyaltyRules.vipMultiplier || 1))),
          },
        } : null;
      case 'presupuestos': return quoteRules ? {
          quote_rules: {
            validity_days: Number(quoteRules.validityDays || 0),
            allow_installments: quoteRules.allowInstallments,
            auto_create_sale: quoteRules.autoCreateSale,
            track_clinical_zones: quoteRules.trackClinicalZones,
            plan_validity_days: Number(quoteRules.planValidityDays || 0),
            cancel_policy: quoteRules.cancelPolicy,
            portal_accept: quoteRules.portalAccept,
          },
        } : null;
      case 'penalidades': return penaltyRules ? {
          penalty_rules: {
            enabled: penaltyRules.enabled,
            no_show_percent: Number(penaltyRules.noShow || 0),
            late_cancel_percent: Number(penaltyRules.lateCancel || 0),
          },
        } : null;
      case 'membresias': return graceDays !== null ? { membership_rules: { grace_days: Number(graceDays || 0) } } : null;
      case 'walkin': return walkinRules ? {
          walkin_rules: {
            self_checkin: walkinRules.selfCheckin,
            max_wait: Number(walkinRules.maxWait || 90),
          },
        } : null;
      case 'clases': return classRules ? {
          classes_rules: {
            waitlist: classRules.waitlist,
            auto_promote: classRules.autoPromote,
            portal_leave_hours: Number(classRules.leaveHours || 0),
          },
        } : null;
      case 'espera': return waitlistRules ? {
          waitlist_rules: {
            enabled: waitlistRules.enabled,
            notify_mode: waitlistRules.mode,
            reply_hours: Number(waitlistRules.hours || 2),
          },
        } : null;
      case 'inasistencias': return misses ? { booking_misses: { action: misses.action, limit: Number(misses.limit || 1), block_days: Number(misses.days || 0), count_late_cancel: misses.lateCancel, ...(misses.action === 'deposit' ? { deposit_percent: Math.min(100, Math.max(1, Number(misses.depositPercent || 50))) } : {}) } } : null;
      case 'adelantos': return paymentRules ? {
          payment_rules: {
            require_deposit: paymentRules.requireDeposit,
            deposit_minutes: Number(paymentRules.depositMinutes || 0),
            deposit_refund_hours: Number(paymentRules.refundHours || 0),
            deposit_on_cancel: paymentRules.onCancel,
            link_hours: Number(paymentRules.linkHours || 0),
          },
        } : null;
      case 'reservas': return bookingRules ? {
          booking_rules: {
            confirm_deadline_hours: Number(bookingRules.deadline || 0),
            confirm_on_miss: bookingRules.onMiss,
            confirm_release_hours: Number(bookingRules.release || 0),
            cancel_window_hours: Number(bookingRules.cancel || 0),
          },
        } : null;
      default: return null;
    }
  };

  const snapshot = (id: SectionId) => {
    const payload = payloadOf(id);
    return payload ? JSON.stringify(payload) : undefined;
  };

  const ALL_IDS = SECTION_GROUPS.flatMap((g) => g.sections.map((s) => s.id));

  useEffect(() => {
    if (!data) return;
    setBaseline(Object.fromEntries(ALL_IDS.map((id) => [id, snapshot(id)])));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [data]);

  const isDirty = (id: SectionId) => Boolean(externalDirty[id]) || (baseline[id] !== undefined && snapshot(id) !== baseline[id]);

  const dirtyHandlers = useMemo(() => Object.fromEntries(SECTION_GROUPS.flatMap((g) => g.sections.map((s) => [s.id, (dirty: boolean) => {
    setExternalDirty((current) => (Boolean(current[s.id]) === dirty ? current : { ...current, [s.id]: dirty }));
  }]))) as Record<SectionId, (dirty: boolean) => void>, []);
  const markExternal = (id: SectionId) => dirtyHandlers[id];

  const saveSection = async (id: SectionId) => {
    const payload = payloadOf(id);
    if (!payload) return;
    try {
      setSaving(true);
      setMessage(null);
      const res = await api.put<ConfiguracionSchemas['TenantSettings']>('/tenant-settings', payload);
      apply(res.data);
      await refetchUser();
      setMessage({ type: 'ok', text: 'Guardado.', section: id });
    } catch (err: any) {
      const errors = err.response?.data?.errors;
      const first = errors ? (Object.values(errors)[0] as string[])[0] : null;
      setMessage({ type: 'error', text: first || err.response?.data?.message || 'No se pudo guardar.', section: id });
    } finally {
      setSaving(false);
    }
  };

  const activeDirty = data ? isDirty(active) : false;

  useEffect(() => {
    const fromHash = () => {
      const hash = window.location.hash.replace('#', '') as SectionId;
      if ((hash as string) === 'vocabulario') { router.replace('/personalization#vocabulario'); return; }
      if (ALL_IDS.includes(hash)) { setActive(hash); return; }
      const query = new URLSearchParams(window.location.search).get('seccion') as SectionId | null;
      if (query && ALL_IDS.includes(query)) setActive(query);
    };
    fromHash();
    window.addEventListener('hashchange', fromHash);
    return () => window.removeEventListener('hashchange', fromHash);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    if (!activeDirty) return;
    const onUnload = (event: BeforeUnloadEvent) => { event.preventDefault(); event.returnValue = ''; };
    const onClick = (event: MouseEvent) => {
      const link = (event.target as HTMLElement | null)?.closest?.('a[href]') as HTMLAnchorElement | null;
      if (!link || link.target === '_blank' || event.metaKey || event.ctrlKey) return;
      const url = new URL(link.href, window.location.href);
      if (url.origin !== window.location.origin || url.pathname === window.location.pathname) return;
      event.preventDefault();
      event.stopPropagation();
      setPending({ href: url.pathname + url.search + url.hash });
    };
    window.addEventListener('beforeunload', onUnload);
    document.addEventListener('click', onClick, true);
    return () => {
      window.removeEventListener('beforeunload', onUnload);
      document.removeEventListener('click', onClick, true);
    };
  }, [activeDirty]);

  const openSection = (id: SectionId, force = false) => {
    if (id === active) return;
    if (!force && activeDirty) {
      setPending({ section: id });
      return;
    }
    setMessage(null);
    setActive(id);
    window.history.replaceState(null, '', `#${id}`);
  };

  const leave = () => {
    const target = pending;
    setPending(null);
    if (data) apply(data);
    setExternalDirty({});
    if (target?.section) openSection(target.section, true);
    else if (target?.href) router.push(target.href);
  };

  if (authLoading || loading) {
    return (
      <div className="min-h-[60vh] flex items-center justify-center">
        <Loader2 className="w-8 h-8 text-brand-accent animate-spin" />
      </div>
    );
  }

  if (!isAdmin || !data) {
    return (
      <div className="max-w-2xl mx-auto pt-10 font-sans text-[#1F2937]">
        <div className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-8 flex items-start gap-4">
          <span className="p-3 bg-brand-soft/20 text-brand-ink rounded-2xl shrink-0">
            <Lock className="w-6 h-6" />
          </span>
          <div className="space-y-2">
            <h1 className="text-xl font-black text-brand-ink tracking-tight">Configuración de la empresa</h1>
            <p className="text-sm text-slate-500 font-medium leading-relaxed">
              {message?.text ?? 'Solo el administrador de la empresa puede ver y cambiar esta configuración.'}
            </p>
          </div>
        </div>
      </div>
    );
  }

  const renderIdle = (row: string, label: string, value: IdleValue, change: (next: IdleValue) => void, inputId: string) => (
    <div className="flex flex-wrap items-center gap-3" data-row={row}>
      <span className="text-sm font-semibold text-slate-800">{label}</span>
      <div className="w-48">
        <Select
          ariaLabel={label}
          options={IDLE_OPTIONS}
          value={value.choice}
          onChange={(e) => { if (e.target.value === '') return; setMessage(null); change({ choice: String(e.target.value), custom: value.custom || '30' }); }}
        />
      </div>
      {value.choice === 'custom' ? (
        <>
          <input id={inputId} inputMode="numeric" aria-label="Minutos sin actividad" value={value.custom} onChange={(e) => { setMessage(null); change({ ...value, custom: e.target.value.replace(/\D/g, '').slice(0, 4) }); }} className={hoursInput} />
          <span className="text-sm text-slate-600">minutos sin actividad.</span>
          <span className="w-full text-xs text-slate-500">Entre 5 minutos y 1440 (24 horas).</span>
        </>
      ) : (
        <span className="text-sm text-slate-600">sin actividad.</span>
      )}
    </div>
  );

  const toggleable = data.modules.filter((m) => m.can_toggle);
  const core = data.modules.filter((m) => m.locked === 'core');
  const unavailable = data.modules.filter((m) => !m.can_toggle && m.locked !== 'core');

  const available: Record<SectionId, boolean> = {
    empresa: true,
    modulos: true,
    moneda: true,
    ayuda: Boolean(user?.is_tenant_admin),
    fases: (data.appointment_statuses?.length ?? 0) > 0,
    pagina: true,
    marketplace: can('marketplace.view'),
    reservas: Boolean(bookingRules),
    inasistencias: Boolean(misses),
    salas: Boolean(equipmentDown),
    walkin: Boolean(walkinRules),
    clases: Boolean(classRules),
    espera: Boolean(waitlistRules),
    penalidades: Boolean(penaltyRules),
    ventas: Boolean(salesRules),
    presupuestos: Boolean(quoteRules),
    inventario: Boolean(inventoryRules),
    comisiones: Boolean(commissionRules),
    fidelizacion: Boolean(loyaltyRules),
    membresias: graceDays !== null,
    adelantos: Boolean(paymentRules),
    integraciones: Boolean(paymentRules),
    correo: true,
    whatsapp: true,
    grupos: Boolean(groups),
    seguridad: true,
    descargas: can('users.view'),
  };

  const index = SECTION_GROUPS
    .map((group) => ({ ...group, sections: group.sections.filter((s) => available[s.id]) }))
    .filter((group) => group.sections.length > 0);

  const current: SectionId = available[active] ? active : 'empresa';
  const show = (id: SectionId) => current === id;

  const currentShape = (id: SectionId): Record<string, unknown> | null => {
    const payload = payloadOf(id);
    if (!payload) return null;
    return id === 'salas' ? { resources: { equipment_down: payload.equipment_down } } : payload;
  };

  const showValue = (kind: FieldKind, value: unknown) => {
    if (typeof kind === 'object') return kind[String(value)] ?? String(value);
    if (kind === 'bool') return value ? 'Sí' : 'No';
    const amount = Number(value);
    if (kind === 'hours') return amount === 1 ? '1 hora' : `${amount} horas`;
    if (kind === 'days') return amount === 1 ? '1 día' : `${amount} días`;
    if (kind === 'minutes') return amount === 0 ? 'Nunca' : `${amount} min`;
    if (kind === 'percent') return `${amount} %`;
    if (kind === 'money') return `${currencySymbol()} ${amount}`;
    return String(amount);
  };

  const changedFields = (id: SectionId) => {
    const shape = currentShape(id);
    if (!shape || !data?.factory) return [];
    return (FACTORY_FIELDS[id] ?? []).flatMap((field) => {
      const now = readPath(shape, field.path);
      const factory = readPath(data.factory, field.path);
      if (now === undefined || factory === undefined || factory === null || sameValue(now, factory)) return [];
      return [{ ...field, now, factory }];
    });
  };

  const resetField = (id: SectionId, path: string) => {
    const shape = currentShape(id);
    if (!data || !shape || !data.factory) return;
    let merged: SettingsPayload = data;
    for (const field of FACTORY_FIELDS[id] ?? []) {
      const now = readPath(shape, field.path);
      if (now !== undefined) merged = writePath(merged, field.path, now);
    }
    merged = writePath(merged, path, readPath(data.factory, path));
    setMessage(null);
    applyState(merged);
  };

  const factoryBox = (id: SectionId) => {
    const changed = changedFields(id);
    if (changed.length === 0) return null;
    return (
      <div className="rounded-xl border border-amber-200 bg-amber-50/60 px-4 py-3 space-y-2" data-factory-box={id}>
        <p className="text-xs font-semibold text-amber-800">Valores distintos a los de fábrica de tu rubro</p>
        <ul className="space-y-1.5">
          {changed.map((field) => (
            <li key={field.path} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-sm" data-factory-field={field.path}>
              <span className="text-slate-700">
                <span className="font-semibold">{field.label}:</span> {showValue(field.kind, field.now)}
                <span className="text-slate-500"> · de fábrica: {showValue(field.kind, field.factory)}</span>
              </span>
              <button
                type="button"
                onClick={() => resetField(id, field.path)}
                disabled={!canSave}
                className="text-xs font-semibold text-brand-ink hover:underline disabled:opacity-50 disabled:no-underline"
                data-factory-reset={field.path}
              >
                Restablecer
              </button>
            </li>
          ))}
        </ul>
        <p className="text-[11px] text-slate-500">Al restablecer se pone el valor de fábrica; recuerda guardar.</p>
      </div>
    );
  };

  const saveBar = (id: SectionId) => (
    <>
    {factoryBox(id)}
    <div className="flex flex-wrap items-center justify-end gap-4 pt-4 border-t border-slate-100" data-save-bar={id}>
      {message?.section === id && (
        <span className={`text-sm font-medium ${message.type === 'ok' ? 'text-emerald-600' : 'text-red-600'}`} data-save-message>{message.text}</span>
      )}
      {isDirty(id) && message?.section !== id && <span className="text-xs text-amber-700" data-unsaved>Tienes cambios sin guardar.</span>}
      <Button
        type="button"
        data-save-section={id}
        onClick={() => saveSection(id)}
        disabled={saving || !canSave || !isDirty(id)}
        title={canSave ? undefined : 'Tu cuenta puede ver la configuración, pero no cambiarla.'} variant="primary"
      >
        {saving ? 'Guardando...' : 'Guardar'}
      </Button>
    </div>
    </>
  );

  return (
    <div className="space-y-6 pb-10 font-sans text-[#1F2937]">
      <div>
        <h1 className="text-2xl font-black text-brand-ink tracking-tight">Configuración de la empresa</h1>
        <p className="text-sm text-slate-500 font-medium">Elige una sección a la izquierda. Cada sección se guarda con su propio botón.</p>
      </div>

      <div className="lg:hidden" data-settings-select>
        <Select
          ariaLabel="Sección"
          clearable={false}
          value={current}
          onChange={(e) => { if (e.target.value) openSection(e.target.value as SectionId); }}
          options={index.flatMap((group) => group.sections.map((s) => ({ value: s.id, label: `${group.title} · ${s.label}` })))}
        />
        <Link href="/settings/reglas" data-rules-link-mobile className="mt-2 inline-flex items-center gap-2 text-sm font-semibold text-brand-accent">
          <ListOrdered size={15} /> Todas las reglas del negocio
        </Link>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-[15rem_minmax(0,1fr)] gap-6 items-start">
        <nav className="hidden lg:block sticky top-4 bg-white rounded-2xl border border-slate-200/80 shadow-xs p-3 space-y-3" aria-label="Secciones de la configuración" data-settings-index>
          {index.map((group) => (
            <div key={group.title}>
              <span className="block px-3 pb-1 text-xs font-bold text-brand-ink">{group.title}</span>
              {group.sections.map((s) => {
                const selected = current === s.id;
                return (
                  <button
                    key={s.id}
                    type="button"
                    data-section-link={s.id}
                    aria-current={selected ? 'page' : undefined}
                    onClick={() => openSection(s.id)}
                    className={`w-full flex items-center justify-between gap-2 text-left px-3 py-1.5 rounded-lg text-sm transition-colors ${
                      selected ? 'bg-brand-soft/20 text-brand-ink font-semibold' : 'text-slate-600 hover:bg-slate-50 hover:text-brand-ink'
                    }`}
                  >
                    <span className="truncate">{s.label}</span>
                    {selected && activeDirty && <span className="w-2 h-2 rounded-full bg-amber-500 shrink-0" title="Cambios sin guardar" />}
                  </button>
                );
              })}
            </div>
          ))}
          <div className="border-t border-slate-100 pt-3">
            <Link href="/settings/reglas" data-rules-link className="flex items-center gap-2 px-3 py-1.5 rounded-lg text-sm font-semibold text-brand-accent hover:bg-slate-50">
              <ListOrdered size={15} /> Todas las reglas del negocio
            </Link>
          </div>
        </nav>

        <div className="min-w-0 space-y-6" data-settings-section={current}>
      {show('empresa') && (
      <section className={cardClass}>
        <SectionTitle>
          <Building2 className="w-4 h-4 text-brand-accent" /> Datos y código
        </SectionTitle>
        <dl className="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">
          {[
            ['Nombre', data.tenant.name],
            ['Rubro', data.tenant.business_type_name ?? '—'],
            ['Plan', data.tenant.plan_name ?? 'Sin plan activo'],
            ['Código de empresa', data.tenant.code],
          ].map(([label, value]) => (
            <div key={label}>
              <dt className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">{label}</dt>
              <dd className="font-semibold text-slate-800">{value}</dd>
            </div>
          ))}
        </dl>
        <p className="text-xs text-slate-500">
          Tus {vocab.clients.toLowerCase()} usan el código de empresa para crear su cuenta desde la pantalla de ingreso; desde tu página de reservas no les hace falta. El rubro y el plan los cambia el equipo de la plataforma.
        </p>
        <CompanyAccessCard
          canSave={canSave}
          allowSignup={data.tenant.allow_customer_signup}
          onChanged={(values) => {
            setData((prev) => (prev ? { ...prev, tenant: { ...prev.tenant, ...values } } : prev));
            if (values.code) refetchUser();
          }}
        />
      </section>
      )}

      {show('modulos') && (
      <section className={cardClass}>
        <div>
          <SectionTitle>
            <Puzzle className="w-4 h-4 text-brand-accent" /> Módulos
          </SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">
            Puedes apagar los módulos que no uses y volver a encenderlos cuando quieras. Al apagar uno deja de verse en el menú de todo tu equipo.
          </p>
        </div>

        {toggleable.length === 0 ? (
          <p className="text-sm text-slate-500">Tu empresa no tiene módulos opcionales disponibles.</p>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-2">
            {toggleable.map((module) => {
              const isOn = !modulesOff.includes(module.key);
              return (
                <label
                  key={module.key}
                  className="flex items-center justify-between gap-3 border border-slate-200 rounded-xl px-4 py-3 cursor-pointer hover:bg-slate-50 transition-colors"
                >
                  <span className="flex items-center gap-1.5 min-w-0">
                    <span className={`text-sm font-semibold ${isOn ? 'text-slate-800' : 'text-slate-500'}`}>{module.name}</span>
                    {MODULE_HINTS[module.key] && <InfoTip text={MODULE_HINTS[module.key]} title={module.name} label={`Qué permite ${module.name}`} />}
                  </span>
                  <Switch checked={isOn} onChange={() => toggleModule(module.key)} label={module.name} />
                </label>
              );
            })}
          </div>
        )}

        {toggleable.some((m) => m.enabled && modulesOff.includes(m.key)) && (
          <div data-module-off-effects className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 space-y-1.5">
            <p className="font-semibold">Al guardar, esto deja de funcionar:</p>
            <ul className="space-y-1 list-disc pl-5">
              {toggleable.filter((m) => m.enabled && modulesOff.includes(m.key)).map((m) => (
                <li key={m.key}><span className="font-semibold">{m.name}:</span> {MODULE_OFF_EFFECTS[m.key] ?? 'Deja de verse en el menú de todo tu equipo.'}</li>
              ))}
            </ul>
            <p className="text-xs">No se borra nada: todo lo registrado vuelve a verse si lo enciendes otra vez.</p>
          </div>
        )}

        {(core.length > 0 || unavailable.length > 0) && (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-6 pt-2 border-t border-slate-100">
            {core.length > 0 && (
              <div className="space-y-2" data-core-modules>
                <span className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">Siempre activos</span>
                <p className="text-xs text-slate-500">Son la base del sistema y vienen en todos los planes: no se apagan.</p>
                <ul className="flex flex-wrap gap-1.5">
                  {core.map((module) => (
                    <li key={module.key} className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 text-xs font-semibold">
                      <Check className="w-3 h-3 shrink-0" /> {module.name}
                    </li>
                  ))}
                </ul>
              </div>
            )}
            {unavailable.length > 0 && (
            <div className="space-y-2">
              <span className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">No disponibles para tu empresa</span>
              <ul className="space-y-1.5">
                {unavailable.map((module) => (
                  <li key={module.key} className="flex items-center justify-between gap-2 text-sm text-slate-500">
                    <span className="flex items-center gap-2">
                      <Lock className="w-3.5 h-3.5 shrink-0" /> {module.name}
                    </span>
                    <span className="text-[11px] font-medium shrink-0">{module.locked ? LOCK_REASONS[module.locked] : ''}</span>
                  </li>
                ))}
              </ul>
              {unavailable.some((module) => module.locked === 'plan') && can('admin.plan') && (
                <Link href="/companies?tab=plan" data-upgrade-plan className="inline-flex items-center gap-1.5 mt-1 px-3.5 py-2 text-xs font-bold bg-brand text-white rounded-xl hover:bg-brand-hover">
                  Mejorar plan
                </Link>
              )}
            </div>
            )}
          </div>
        )}
        {saveBar('modulos')}
      </section>
      )}


      {show('fases') && (data.appointment_statuses?.length ?? 0) > 0 && (
        <section className={cardClass}>
          <div>
            <SectionTitle>
              <CalendarCheck className="w-4 h-4 text-brand-accent" /> Fases de la cita
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Las fases por las que pasa una cita son fijas. Puedes cambiar el nombre con que las ve tu equipo; deja un campo vacío para usar el nombre de siempre.
            </p>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4">
            {data.appointment_statuses!.map((status, index) => (
              <div key={status.key}>
                <label className="block text-[11px] font-bold text-slate-600 uppercase tracking-wider mb-1.5">
                  {index + 1}. {status.default_name}
                </label>
                <input
                  type="text"
                  maxLength={30}
                  aria-label={`Nombre de la fase ${status.default_name}`}
                  value={statusNames[status.key] ?? ''}
                  onChange={(e) => { setMessage(null); setStatusNames({ ...statusNames, [status.key]: e.target.value }); }}
                  placeholder={status.default_name}
                  className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                />
              </div>
            ))}
          </div>
          {saveBar('fases')}
        </section>
      )}

      {show('reservas') && bookingRules && (
        <BookingRulesCard data={data} bookingRules={bookingRules} setHours={setHours} Number={Number} setMessage={setMessage} setBookingRules={setBookingRules} saveBar={saveBar} />
      )}

      {show('salas') && equipmentDown && (
        <ResourcesRulesCard equipmentDown={equipmentDown} setMessage={setMessage} setEquipmentDown={setEquipmentDown} saveBar={saveBar} />
      )}

      {show('walkin') && walkinRules && (
        <WalkinRulesCard walkinRules={walkinRules} user={user} setMessage={setMessage} setWalkinRules={setWalkinRules} saveBar={saveBar} />
      )}

      {show('clases') && classRules && (
        <ClassesRulesCard classRules={classRules} setMessage={setMessage} setClassRules={setClassRules} saveBar={saveBar} />
      )}

      {show('espera') && waitlistRules && (
        <WaitlistRulesCard waitlistRules={waitlistRules} setMessage={setMessage} setWaitlistRules={setWaitlistRules} saveBar={saveBar} />
      )}

      {show('penalidades') && penaltyRules && (
        <PenaltyRulesCard penaltyRules={penaltyRules} setMessage={setMessage} setPenaltyRules={setPenaltyRules} saveBar={saveBar} />
      )}

      {show('moneda') && <CurrencySettings onDirtyChange={markExternal('moneda')} />}

      {show('pagina') && <BookingPageSettings />}
      {show('pagina') && <SiteAddressSettings />}
      {show('pagina') && <ChannelSettings />}

      {show('marketplace') && <MarketplaceSettings />}

      {show('ayuda') && (
      <section className={cardClass} data-card="help">
        <div>
          <SectionTitle>
            <CircleHelp className="w-4 h-4 text-brand-accent" /> Autoayuda
          </SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">
            Un botón <span className="font-semibold text-slate-700">?</span> arriba, junto a la campana, explica la pantalla donde está cada persona: para qué sirve, qué hace cada botón y cómo se hacen las tareas de todos los días. En el menú aparece además <span className="font-semibold text-slate-700">Autoayuda</span>, con la guía de todas sus pantallas. Cada persona ve solo lo que su cuenta le permite hacer.
          </p>
        </div>

        <div className="flex items-center justify-between gap-4" data-row="help-switch">
          <span>
            <span className="block text-sm font-semibold text-slate-800">Mostrar la ayuda a mi equipo</span>
            <span className="block text-xs text-slate-500 mt-0.5">Apagada, el botón ? y Autoayuda dejan de verse para todos. Solo el administrador puede cambiarlo.</span>
          </span>
          <Switch checked={helpOn} onChange={(on) => { setMessage(null); setHelpOn(on); }} label="Mostrar la ayuda a mi equipo" />
        </div>
        {saveBar('ayuda')}
      </section>
      )}

      {show('ventas') && salesRules && (
        <SalesRulesCard salesRules={salesRules} setMessage={setMessage} setSalesRules={setSalesRules} saveBar={saveBar} vocab={vocab} />
      )}

      {show('inventario') && inventoryRules && (
        <InventoryRulesCard inventoryRules={inventoryRules} setMessage={setMessage} setInventoryRules={setInventoryRules} saveBar={saveBar} />
      )}

      {show('comisiones') && commissionRules && (
        <CommissionRulesCard vocab={vocab} commissionRules={commissionRules} setMessage={setMessage} setCommissionRules={setCommissionRules} saveBar={saveBar} />
      )}

      {show('fidelizacion') && loyaltyRules && (
        <LoyaltyRulesCard loyaltyRules={loyaltyRules} setMessage={setMessage} setLoyaltyRules={setLoyaltyRules} Math={Math} Number={Number} saveBar={saveBar} />
      )}

      {show('presupuestos') && quoteRules && (
        <QuoteRulesCard quoteRules={quoteRules} setMessage={setMessage} setQuoteRules={setQuoteRules} vocab={vocab} saveBar={saveBar} />
      )}

      {show('membresias') && graceDays !== null && (
        <MembershipRulesCard graceDays={graceDays} setMessage={setMessage} setGraceDays={setGraceDays} saveBar={saveBar} />
      )}

      {show('adelantos') && paymentRules && (
        <PaymentRulesCard paymentRules={paymentRules} setMessage={setMessage} setPaymentRules={setPaymentRules} data={data} saveBar={saveBar} />
      )}

      {show('integraciones') && paymentRules && <IntegrationsSettings canSave={canSave} onDirtyChange={markExternal('integraciones')} />}
      {show('integraciones') && <ApiSettings />}

      {show('correo') && <MessagingSettings part="email" canSave={canSave} company={user?.tenant?.name ?? ''} onDirtyChange={markExternal('correo')} />}

      {show('whatsapp') && <WhatsAppSettings canSave={canSave} onDirtyChange={markExternal('whatsapp')} />}

      {show('inasistencias') && misses && (
        <BookingMissesCard vocab={vocab} misses={misses} setMessage={setMessage} setMisses={setMisses} Number={Number} saveBar={saveBar} />
      )}

      {show('grupos') && groups && (
        <CustomerGroupsCard groups={groups} setMessage={setMessage} setGroups={setGroups} Math={Math} Number={Number} vocab={vocab} String={String} saveBar={saveBar} />
      )}

      {show('seguridad') && (
      <section className={cardClass} data-card="session-idle">
        <div>
          <SectionTitle>
            <Timer className="w-4 h-4 text-brand-accent" /> Cierre de sesión
          </SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">
            Si nadie mueve el mouse, escribe ni toca la pantalla durante ese tiempo, la sesión se cierra sola. Un minuto antes aparece un aviso para seguir conectado.
          </p>
        </div>

        {renderIdle('session-idle', 'Cerrar la sesión de tu equipo tras', idle, (next) => setIdle(next), 'idle-minutes')}
        {idleRoles.length > 0 && (
        <div className="pt-4 border-t border-slate-100 space-y-3" data-row="idle-by-role">
          <div>
            <span className="block text-sm font-semibold text-slate-800">Tiempo distinto por rol</span>
            <span className="block text-xs text-slate-500 mt-0.5">Cada rol usa el tiempo de tu equipo, salvo que le pongas otro. Por ejemplo, más tiempo para quien atiende sin tocar la computadora.</span>
          </div>
          {idleRoles.map((role) => (
            <div key={role.id} className="flex flex-wrap items-center gap-3" data-idle-role={role.name}>
              <span className="w-40 text-sm text-slate-700 truncate">{role.name}</span>
              <div className="w-56">
                <Select
                  ariaLabel={`Tiempo sin actividad de ${role.name}`}
                  clearable={false}
                  options={[{ value: 'default', label: `Como el equipo (${fromIdle(idle) || 30} min)` }, ...IDLE_OPTIONS]}
                  value={role.value ? role.value.choice : 'default'}
                  onChange={(e) => {
                    setMessage(null);
                    const choice = String(e.target.value);
                    setIdleRoles(idleRoles.map((r) => (r.id === role.id ? { ...r, value: choice === 'default' ? null : { choice, custom: r.value?.custom || '30' } } : r)));
                  }}
                />
              </div>
              {role.value?.choice === 'custom' && (
                <>
                  <input inputMode="numeric" aria-label={`Minutos sin actividad de ${role.name}`} value={role.value.custom} onChange={(e) => { setMessage(null); setIdleRoles(idleRoles.map((r) => (r.id === role.id && r.value ? { ...r, value: { ...r.value, custom: e.target.value.replace(/\D/g, '').slice(0, 4) } } : r))); }} className={hoursInput} />
                  <span className="text-sm text-slate-600">minutos</span>
                </>
              )}
            </div>
          ))}
        </div>
        )}

        <div className="pt-4 border-t border-slate-100 space-y-3" data-row="portal-idle-switch">
          <div className="flex items-center justify-between gap-4">
            <span>
              <span className="block text-sm font-semibold text-slate-800">Desconectar también a los clientes del portal</span>
              <span className="block text-xs text-slate-500 mt-0.5">Apagado, el cliente sigue conectado en su celular hasta que cierre sesión.</span>
            </span>
            <Switch checked={portalIdle.on} onChange={(on) => { setMessage(null); setPortalIdle({ ...portalIdle, on }); }} label="Desconectar también a los clientes del portal" />
          </div>
          {portalIdle.on && renderIdle('portal-idle', 'Cerrar la sesión del cliente tras', portalIdle, (next) => setPortalIdle({ ...portalIdle, ...next }), 'portal-idle-minutes')}
        </div>

        <div className="pt-4 border-t border-slate-100 space-y-2" data-row="mfa-admin">
          <div className="flex items-center justify-between gap-4">
            <span>
              <span className="block text-sm font-semibold text-slate-800">Pedir un código por correo a los administradores al entrar</span>
              <span className="block text-xs text-slate-500 mt-0.5">Después de la contraseña, el administrador escribe un código de 6 dígitos que le llega al correo. Puede marcar su computadora como de confianza por 30 días. A otras personas se les puede pedir desde su página en Usuarios.</span>
            </span>
            <Switch checked={mfaAdmin} disabled={!user?.is_tenant_admin} onChange={(on) => { setMessage(null); setMfaAdmin(on); }} label="Pedir un código por correo a los administradores al entrar" />
          </div>
          {!mfaReady && <p className="text-xs text-amber-800 bg-amber-50 border border-amber-100 rounded-lg px-3 py-2">Todavía no se pide: el equipo de la plataforma aún no conecta el correo desde el que salen los códigos.</p>}
          {!user?.is_tenant_admin && <p className="text-xs text-slate-500">Solo el administrador de la empresa cambia esto.</p>}
        </div>

        <div className="pt-4 border-t border-slate-100 space-y-2" data-row="lock-attempts">
          <div className="flex flex-wrap items-center justify-between gap-4">
            <span className="min-w-0 flex-1">
              <span className="block text-sm font-semibold text-slate-800">Bloquear la cuenta tras varios intentos fallidos</span>
              <span className="block text-xs text-slate-500 mt-0.5">Si alguien escribe mal la contraseña esas veces seguidas, la cuenta se bloquea 15 minutos y le llega un correo. Si vuelve a pasar el mismo día, el bloqueo dura el doble cada vez, hasta 4 horas. En Usuarios se puede quitar el bloqueo antes.</span>
            </span>
            <div className="w-full sm:w-44">
              <Select
                ariaLabel="Intentos antes de bloquear la cuenta"
                clearable={false}
                disabled={!user?.is_tenant_admin}
                options={[3, 4, 5, 6, 7, 8, 9, 10].map((n) => ({ value: String(n), label: `${n} intentos` }))}
                value={lockAttempts}
                onChange={(e) => { setMessage(null); setLockAttempts(String(e.target.value)); }}
              />
            </div>
          </div>
        </div>
        {saveBar('seguridad')}
      </section>
      )}

      {show('descargas') && can('users.view') && <DataExportsLog className={cardClass} />}
        </div>
      </div>

      <AppModal
        isOpen={pending !== null}
        type="confirm"
        variant="danger"
        title="¿Salir sin guardar?"
        message={`Tienes cambios sin guardar en "${SECTION_LABELS[current]}". Si sales ahora, se pierden.`}
        confirmText="Salir sin guardar"
        cancelText="Seguir editando"
        onConfirm={leave}
        onClose={() => setPending(null)}
      />
    </div>
  );
}
