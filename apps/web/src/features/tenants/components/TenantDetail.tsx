'use client';

import { DEFAULT_BRAND } from '@/lib/brand';
import SectionTitle from '@/app/components/common/SectionTitle';
import TenantAuditCard from '@/features/audit/components/TenantAuditCard';
import React, { useEffect, useState } from 'react';
import Select from '@/app/components/common/Select';
import DateField from '@/app/components/common/DateField';
import Link from 'next/link';
import { useParams } from 'next/navigation';
import {
  ArrowLeft, Ban, Building2, Calendar, CalendarCheck, Clock, CreditCard, Hash, Layers, Loader2, LogIn,
  Mail, MapPin, MessageCircle, Puzzle, Receipt, RefreshCw, RotateCcw, Send, Settings2, ShieldAlert, Sparkles,
  Stethoscope, Store, Type, UserRound, Users
} from 'lucide-react';
import { api } from '@/lib/axios';
import type { EmpresasConsolaSchemas, PlanesSchemas, RubrosSchemas } from '@/types/panel';
import { useAuth } from '@/hooks/useAuth';
import { usePlatform } from '@/hooks/usePlatform';
import Switch from '@/app/components/common/Switch';
import { CORE_MODULE_LABELS, MODULE_GROUPS, MODULE_LABELS } from '@/lib/modules';
import { useModuleCatalog } from '@/lib/useModuleCatalog';
import { SUBSCRIPTION_STATUS, TENANT_STATUS } from '../tenantStatus';
import CourtesyDrawer, { type CourtesyTarget } from './CourtesyDrawer';
import StandingCard from './StandingCard';
import WriteOwnerDrawer from './WriteOwnerDrawer';
import TenantWalletDrawer from '@/features/wallet/components/TenantWalletDrawer';
import MemberAccessDrawer, { type TenantMember } from './MemberAccessDrawer';
import ImpersonateDrawer from '@/features/support/components/ImpersonateDrawer';
import { CancelDeletionDrawer, CancelSubscriptionDrawer, DeleteTenantDrawer, MarkPastDueDrawer, ReactivatePlanDrawer, VoidPaymentDrawer } from './TenantDeletionDrawers';
import ReceiptButton from '@/features/billing/components/ReceiptButton';
import BusinessTypeChangePreview from './BusinessTypeChangePreview';
import BusinessTypeUndo from './BusinessTypeUndo';
import { BILLING_STATES, PAYMENT_KINDS, PAYMENT_STATUS, cardLabel, type Billing, type PlanPayment } from '@/features/billing/billing';
import { rubroOptions } from '@/features/business-types/groups';

type TenantDetailData = EmpresasConsolaSchemas['TenantDetail'];

const OFF_REASONS: Record<string, string> = {
  no_subscription: 'Sin suscripción vigente',
  plan: 'Fuera de su plan',
  platform: 'Apagado por la plataforma',
  tenant: 'Apagado por la empresa',
};

const SOURCES: Record<TenantDetailData['modules'][number]['source'], string> = {
  core: 'Lo tienen todas las empresas',
  plan: 'Incluido en su plan',
  addon: 'Lo paga como complemento',
  courtesy: 'De cortesía',
  none: 'No lo tiene',
};

const USAGE: Record<string, { label: string; icon: React.ReactNode; tint: string; iconColor: string }> = {
  users: { label: 'Usuarios', icon: <UserRound size={18} />, tint: 'bg-sky-50 border-sky-100', iconColor: 'text-sky-600 bg-sky-100' },
  branches: { label: 'Sedes', icon: <Store size={18} />, tint: 'bg-violet-50 border-violet-100', iconColor: 'text-violet-600 bg-violet-100' },
  professionals: { label: 'Profesionales', icon: <Stethoscope size={18} />, tint: 'bg-teal-50 border-teal-100', iconColor: 'text-teal-600 bg-teal-100' },
  appointments_month: { label: 'Citas este mes', icon: <CalendarCheck size={18} />, tint: 'bg-amber-50 border-amber-100', iconColor: 'text-amber-600 bg-amber-100' },
  whatsapp_month: { label: 'Envíos por WhatsApp este mes', icon: <MessageCircle size={18} />, tint: 'bg-emerald-50 border-emerald-100', iconColor: 'text-emerald-600 bg-emerald-100' },
  campaign_emails_month: { label: 'Correos de campañas este mes', icon: <MessageCircle size={18} />, tint: 'bg-sky-50 border-sky-100', iconColor: 'text-sky-600 bg-sky-100' },
  sms_month: { label: 'SMS este mes', icon: <MessageCircle size={18} />, tint: 'bg-slate-50 border-slate-200', iconColor: 'text-slate-600 bg-slate-100' },
};

const formatDate = (value?: string | null) => (value ? new Date(/^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T00:00:00` : value).toLocaleDateString('es-PE') : 'Sin fecha');

const card = 'bg-white rounded-3xl border border-slate-200/80 shadow-xs p-6';
const labelClass = 'block text-xs text-slate-500 font-semibold mb-1';
const inputClass =
  'w-full text-sm border border-slate-200 rounded-xl px-3 py-2 bg-white text-slate-800 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand';
const primaryButton =
  'px-4 py-2 bg-brand text-white text-xs font-bold rounded-xl hover:bg-brand-hover transition-colors shadow-sm disabled:opacity-50 cursor-pointer';
const ghostButton =
  'px-4 py-2 border border-slate-200 bg-white text-slate-700 text-xs font-bold rounded-xl hover:bg-slate-50 transition-colors disabled:opacity-50 cursor-pointer';

function CardTitle({ icon, title, aside }: { icon: React.ReactNode; title: string; aside?: React.ReactNode }) {
  return (
    <div className="flex items-center justify-between gap-3 mb-4">
      <SectionTitle>
        <span className="text-brand-accent">{icon}</span> {title}
      </SectionTitle>
      {aside}
    </div>
  );
}

function UsageTile({ item }: { item: { key: string; used: number; limit: number | null } }) {
  const { platform } = usePlatform();
  const warnAt = platform.usage_warning_percent / 100;
  const dangerAt = platform.usage_danger_percent / 100;
  const meta = USAGE[item.key] ?? { label: item.key, icon: <Sparkles size={18} />, tint: 'bg-slate-50 border-slate-100', iconColor: 'text-slate-600 bg-slate-100' };
  const hasLimit = item.limit !== null && item.limit > 0;
  const ratio = hasLimit ? item.used / (item.limit as number) : 0;
  const percent = Math.round(ratio * 100);
  const level = !hasLimit ? 'none' : ratio > 1 ? 'over' : ratio >= dangerAt ? 'high' : ratio >= warnAt ? 'mid' : 'ok';
  const ring = { none: 'var(--color-slate-300)', ok: 'var(--accent)', mid: 'var(--color-amber-500)', high: 'var(--color-rose-500)', over: 'var(--color-rose-600)' }[level];
  const note = {
    none: item.key === 'whatsapp_month' ? 'Meta se los cobra al negocio' : 'Sin límite en su plan',
    ok: `Le quedan ${((item.limit ?? 0) - item.used).toLocaleString('es-PE')}`,
    mid: `Le quedan ${((item.limit ?? 0) - item.used).toLocaleString('es-PE')}`,
    high: item.used === item.limit ? 'Llegó al límite' : `Solo le quedan ${((item.limit ?? 0) - item.used).toLocaleString('es-PE')}`,
    over: `Pasó el límite por ${(item.used - (item.limit ?? 0)).toLocaleString('es-PE')}`,
  }[level];

  const radius = 26;
  const circumference = 2 * Math.PI * radius;

  return (
    <div className={`rounded-3xl border p-5 flex items-center justify-between gap-3 ${meta.tint}`}>
      <div className="min-w-0 space-y-2">
        <span className={`inline-flex p-2 rounded-xl ${meta.iconColor}`}>{meta.icon}</span>
        <div>
          <span className="block text-xs font-bold text-slate-500">{meta.label}</span>
          <span className="block text-2xl font-black text-brand-ink leading-tight">
            {item.used.toLocaleString('es-PE')}
            <span className="text-sm font-semibold text-slate-500"> / {hasLimit ? (item.limit as number).toLocaleString('es-PE') : '∞'}</span>
          </span>
          <span className={`block text-xs font-semibold ${level === 'over' || level === 'high' ? 'text-rose-600' : level === 'mid' ? 'text-amber-700' : 'text-slate-500'}`}>{note}</span>
        </div>
      </div>
      <svg width="68" height="68" viewBox="0 0 68 68" className="shrink-0" role="img" aria-label={hasLimit ? `${percent}% del límite` : 'Sin límite'}>
        <circle cx="34" cy="34" r={radius} fill="none" stroke="var(--ring-track)" strokeWidth="7" />
        <circle
          cx="34" cy="34" r={radius} fill="none" stroke={ring} strokeWidth="7" strokeLinecap="round"
          strokeDasharray={circumference}
          strokeDashoffset={circumference * (1 - Math.min(1, ratio))}
          transform="rotate(-90 34 34)"
        />
        <text x="34" y="38" textAnchor="middle" className="fill-brand-ink text-[13px] font-extrabold">{hasLimit ? `${percent}%` : '—'}</text>
      </svg>
    </div>
  );
}

export default function TenantDetail() {
  useModuleCatalog();
  const params = useParams<{ id: string }>();
  const { user } = useAuth();
  const [entering, setEntering] = useState(false);
  const [drawer, setDrawer] = useState<'' | 'delete' | 'undelete' | 'reactivate' | 'cancel-plan' | 'past-due'>('');
  const [voiding, setVoiding] = useState<TenantDetailData['invoices'][number] | null>(null);
  const canManage = Boolean(user?.is_saas_admin);
  const [writing, setWriting] = useState(false);
  const [gifting, setGifting] = useState(false);
  const [courtesy, setCourtesy] = useState<CourtesyTarget | null>(null);

  const [detail, setDetail] = useState<TenantDetailData | null>(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [accessFor, setAccessFor] = useState<TenantMember | null>(null);
  const [notice, setNotice] = useState<{ type: 'ok' | 'error'; text: string } | null>(null);

  const [plans, setPlans] = useState<PlanesSchemas['SaaSPlanListed'][]>([]);
  const [businessTypes, setBusinessTypes] = useState<RubrosSchemas['BusinessType'][]>([]);

  const [suspendReason, setSuspendReason] = useState('');
  const [reactivateReason, setReactivateReason] = useState('');
  const [businessTypeId, setBusinessTypeId] = useState('');
  const [installTemplate, setInstallTemplate] = useState(false);
  const [typePreview, setTypePreview] = useState(false);
  const [planId, setPlanId] = useState('');
  const [payment, setPayment] = useState({ billing_cycle: 'monthly', amount: '', reference: '' });
  const [extendDate, setExtendDate] = useState('');
  const [platformOff, setPlatformOff] = useState<string[]>([]);

  const apply = (data: TenantDetailData) => {
    setDetail(data);
    setBusinessTypeId(data.business_type?.id ?? '');
    setPlanId(data.subscription?.plan?.id ?? '');
    setPayment({ billing_cycle: data.subscription?.billing_cycle ?? 'monthly', amount: '', reference: '' });
    setPlatformOff(data.modules.filter((m) => m.platform_off).map((m) => m.key));
  };

  useEffect(() => {
    api.get<TenantDetailData>(`/tenants/${params.id}`)
      .then((res) => apply(res.data))
      .catch((err) => setNotice({ type: 'error', text: err.response?.status === 404 ? 'Esta empresa no existe.' : 'No se pudo cargar la empresa.' }))
      .finally(() => setLoading(false));
  }, [params.id]);

  useEffect(() => {
    if (!canManage) return;
    api.get<PlanesSchemas['SaaSPlanList']>('/saas-plans').then((res) => setPlans(res.data?.data ?? [])).catch(() => setPlans([]));
    api.get<RubrosSchemas['BusinessType'][]>('/admin/business-types').then((res) => setBusinessTypes(res.data ?? [])).catch(() => setBusinessTypes([]));
  }, [canManage]);

  const run = async (request: () => Promise<{ data: TenantDetailData }>, okText: string) => {
    try {
      setBusy(true);
      setNotice(null);
      const res = await request();
      apply(res.data);
      setNotice({ type: 'ok', text: okText });
    } catch (err: any) {
      const errors = err.response?.data?.errors;
      const first = errors ? (Object.values(errors)[0] as string[])[0] : null;
      setNotice({ type: 'error', text: first || err.response?.data?.message || 'No se pudo completar la acción.' });
    } finally {
      setBusy(false);
    }
  };

  const courtesyDone = async (text: string) => {
    setCourtesy(null);
    await run(() => api.get<TenantDetailData>(`/tenants/${params.id}`), text);
  };

  const handleImpersonate = () => setEntering(true);

  if (loading) {
    return (
      <div className="min-h-[60vh] flex items-center justify-center">
        <Loader2 className="w-8 h-8 text-brand-accent animate-spin" />
      </div>
    );
  }

  if (!detail) {
    return (
      <div className="max-w-2xl mx-auto pt-10 text-center space-y-3">
        <p className="text-sm text-slate-500 font-medium">{notice?.text}</p>
        <Link href="/admin/tenants" className="inline-block text-xs font-bold text-brand-accent hover:text-brand-ink">Volver a Empresas</Link>
      </div>
    );
  }

  const status = TENANT_STATUS[detail.status] ?? TENANT_STATUS.inactive;
  const color = detail.settings?.brand_color || detail.business_type?.color || DEFAULT_BRAND.primary;
  const subscription = detail.subscription;
  const selectedPlan = plans.find((plan) => plan.id === planId);
  const defaultAmount = subscription?.plan && subscription.charge !== undefined && payment.billing_cycle === subscription.billing_cycle
    ? subscription.charge
    : subscription?.plan
    ? (payment.billing_cycle === 'yearly' ? subscription.plan.price_yearly : subscription.plan.price_monthly)
    : 0;
  const daysLeft = subscription?.ends_at ? Math.ceil((new Date(subscription.ends_at).getTime() - Date.now()) / 86400000) : null;
  const savedPlatformOff = detail.modules.filter((m) => m.platform_off).map((m) => m.key);
  const modulesDirty = [...platformOff].sort().join() !== [...savedPlatformOff].sort().join();
  const enabledCount = detail.modules.filter((m) => m.enabled).length;
  const moduleByKey = Object.fromEntries(detail.modules.map((m) => [m.key, m]));
  const settings = detail.settings;
  const vocabularyOverrides = Object.entries(settings?.vocabulary_overrides ?? {});
  const rulesOverrides = Object.keys(settings?.rules_overrides ?? {}).length;

  const renderModule = (key: string, label: string) => {
    const module = moduleByKey[key];
    if (!module) return null;
    const canToggle = canManage && module.in_plan && module.source !== 'courtesy' && !module.is_core;
    const isPlatformOff = platformOff.includes(key);

    return (
      <li key={key} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-1.5" data-tenant-module={key} data-module-source={module.source}>
        <span className="flex items-center gap-2 min-w-0">
          <span className={`w-2 h-2 rounded-full shrink-0 ${module.enabled ? 'bg-emerald-500' : 'bg-slate-300'}`} />
          <span className="min-w-0">
            <span className={`block text-sm ${module.enabled ? 'text-slate-800 font-medium' : 'text-slate-500'}`}>{label}</span>
            <span className="block text-xs text-slate-500">{module.source === 'courtesy' && module.courtesy_until ? `De cortesía hasta el ${formatDate(module.courtesy_until)}` : SOURCES[module.source]}</span>
          </span>
        </span>
        <span className="flex items-center gap-2 shrink-0">
          {!module.enabled && module.off_reason !== 'plan' && <span className="text-xs text-slate-500">{OFF_REASONS[module.off_reason ?? ''] ?? ''}</span>}
          {canManage && module.source === 'none' && module.off_reason === 'plan' && (
            <button type="button" data-give-courtesy={key} disabled={busy} onClick={() => setCourtesy({ key, name: label, until: null })} aria-label={`Dar ${detail.courtesy_days} días de ${label}`} className="px-2.5 py-1 rounded-lg border border-slate-300 bg-white text-xs font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50 cursor-pointer">Dar {detail.courtesy_days} días</button>
          )}
          {canManage && module.source === 'courtesy' && (
            <button type="button" data-end-courtesy={key} disabled={busy} onClick={() => setCourtesy({ key, name: label, until: module.courtesy_until })} aria-label={`Quitar la cortesía de ${label}`} className="px-2.5 py-1 rounded-lg text-xs font-semibold text-rose-700 hover:bg-rose-50 disabled:opacity-50 cursor-pointer">Quitar</button>
          )}
          {canToggle && (
            <Switch
              checked={!isPlatformOff}
              onChange={() => setPlatformOff((prev) => (isPlatformOff ? prev.filter((k) => k !== key) : [...prev, key]))}
              label={`${label} para esta empresa`}
            />
          )}
        </span>
      </li>
    );
  };

  return (
    <div className="space-y-5 pb-10 font-sans text-ink">
      <nav className="flex items-center gap-2 text-sm">
        <Link
          href="/admin/tenants"
          className="inline-flex items-center gap-2 pl-2.5 pr-3.5 py-2 rounded-xl bg-white border border-slate-200 font-bold text-brand-ink hover:bg-slate-50 hover:border-slate-300 shadow-xs transition-colors"
        >
          <ArrowLeft size={16} /> Empresas
        </Link>
        <span className="text-slate-300">/</span>
        <span className="font-semibold text-slate-500 truncate">{detail.name}</span>
      </nav>

      {detail.deletion && (
        <div className="p-3.5 rounded-2xl border border-rose-200 bg-rose-50 text-sm text-rose-700 flex flex-wrap items-center justify-between gap-3" data-tenant-deletion>
          <span>
            <span className="font-bold">Borrado programado.</span> Sus datos se borran el {formatDate(detail.deletion.delete_on)} ({detail.deletion.days_left === 1 ? 'falta 1 día' : `faltan ${detail.deletion.days_left} días`}).
            {detail.deletion.reason ? ` Motivo: ${detail.deletion.reason}` : ''}
          </span>
          {canManage && !detail.deletion.deleted && (
            <button type="button" data-tenant-undelete disabled={busy} onClick={() => setDrawer('undelete')} className="px-4 py-2 bg-white border border-rose-200 text-rose-700 text-xs font-bold rounded-xl hover:bg-rose-100 transition-colors disabled:opacity-50 shrink-0 cursor-pointer">
              Anular el borrado
            </button>
          )}
        </div>
      )}

      {notice && (
        <div className={`p-3.5 rounded-2xl border text-sm font-medium ${notice.type === 'ok' ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-red-50 border-red-200 text-red-600'}`}>
          {notice.text}
        </div>
      )}

      <div className="grid grid-cols-1 xl:grid-cols-12 gap-5">
        <section className="xl:col-span-8 bg-white rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden flex flex-col">
          <div className="h-2" style={{ backgroundColor: color }} />
          <div className="p-6 flex flex-wrap items-start justify-between gap-4 flex-1">
            <div className="flex items-start gap-4 min-w-0">
              <span className="p-4 rounded-2xl shrink-0" style={{ backgroundColor: `${color}1A`, color }}>
                <Building2 className="w-8 h-8" />
              </span>
              <div className="min-w-0 space-y-1.5">
                <div className="flex flex-wrap items-center gap-2">
                  <h1 className="text-2xl font-black text-brand-ink tracking-tight">{detail.name}</h1>
                  <span className={`px-2.5 py-0.5 text-xs rounded-full font-semibold ${status.className}`}>{status.label}</span>
                  {detail.lifecycle && detail.lifecycle.key !== 'active' && detail.lifecycle.key !== 'suspended' && <span className="px-2.5 py-0.5 text-xs rounded-full font-semibold bg-amber-50 text-amber-700" data-tenant-lifecycle={detail.lifecycle.key}>{detail.lifecycle.label}{detail.lifecycle.read_only ? ' · solo lectura' : ''}</span>}
                </div>
                <p className="text-xs text-slate-500 font-mono">slug: {detail.slug}</p>
                {detail.company && (
                  <p className="text-sm text-slate-600">
                    <span className="font-semibold">{detail.company.legal_name || detail.company.trade_name}</span>
                    {detail.company.tax_id ? ` · RUC ${detail.company.tax_id}` : ''}
                  </p>
                )}
                {detail.company && (detail.company.district || detail.company.department || detail.company.phone) && (
                  <p className="flex items-center gap-1.5 text-xs text-slate-500">
                    <MapPin size={13} className="text-slate-500" />
                    {[detail.company.address, detail.company.district, detail.company.department, detail.company.phone].filter(Boolean).join(' · ')}
                  </p>
                )}
              </div>
            </div>
            <div className="flex flex-wrap gap-2">
            <button type="button" data-write-owner-open onClick={() => setWriting(true)} className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors flex items-center gap-2 cursor-pointer">
              <Send size={16} /> Escribir al dueño
            </button>
            {canManage && (
              <button type="button" data-gift-balance onClick={() => setGifting(true)} className="px-4 py-2.5 text-sm font-bold bg-white border border-slate-300 text-brand-ink rounded-xl hover:bg-slate-50 transition-colors flex items-center gap-2 cursor-pointer">
                <Mail size={16} /> Saldo para correos
              </button>
            )}
            <button
              type="button"
              onClick={handleImpersonate}
              disabled={busy || !detail.can_impersonate}
              title={!detail.can_impersonate ? 'La empresa no tiene una cuenta de dueño activa' : 'Abre su panel como su administrador. El ingreso queda registrado.'}
              className="px-4 py-2.5 text-sm font-bold bg-amber-400 text-on-warn rounded-xl hover:bg-amber-300 shadow-sm transition-colors disabled:opacity-50 flex items-center gap-2 cursor-pointer"
            >
              <LogIn size={16} /> Entrar al panel
            </button>
            </div>
          </div>

          <div className="grid grid-cols-2 md:grid-cols-4 divide-x divide-slate-100 border-t border-slate-100 bg-slate-50/60">
            {[
              { icon: <Layers size={14} />, label: 'Rubro', value: detail.business_type?.short_name ?? 'Sin rubro' },
              { icon: <Hash size={14} />, label: 'Código de empresa', value: detail.code },
              { icon: <Clock size={14} />, label: 'Zona horaria', value: detail.timezone },
              { icon: <Calendar size={14} />, label: 'Registrada', value: formatDate(detail.created_at) },
            ].map((item) => (
              <div key={item.label} className="px-6 py-3.5">
                <span className="flex items-center gap-1.5 text-xs font-bold text-slate-500">{item.icon} {item.label}</span>
                <span className="block text-sm font-bold text-slate-800 mt-0.5">{item.value}</span>
              </div>
            ))}
          </div>
        </section>

        <section className="xl:col-span-4 rounded-3xl p-6 text-white bg-brand flex flex-col justify-between gap-5">
          <div className="flex items-start justify-between gap-3">
            <div>
              <span className="flex items-center gap-1.5 text-xs font-bold text-brand-soft">
                <CreditCard size={14} /> Plan
              </span>
              <h2 className="text-2xl font-black tracking-tight mt-1">{subscription?.plan?.name ?? 'Sin plan'}</h2>
              {subscription?.plan && !subscription.plan.is_public_catalog && (
                <span className="inline-block mt-1 px-2 py-0.5 rounded-md bg-white/15 text-xs font-semibold">A medida</span>
              )}
            </div>
            {subscription && (
              <span className={`px-2.5 py-1 rounded-lg text-xs font-bold ${subscription.is_current ? 'bg-white/15' : 'bg-rose-500 text-white'}`}>
                {SUBSCRIPTION_STATUS[subscription.status] ?? subscription.status}
                {!subscription.is_current && ['active', 'trialing'].includes(subscription.status) ? ' · vencida' : ''}
              </span>
            )}
          </div>

          {subscription?.plan ? (
            <>
              <div>
                <span className="text-4xl font-black" data-tenant-charge>{subscription.plan.currency || 'PEN'} {subscription.charge ?? (subscription.billing_cycle === 'yearly' ? subscription.plan.price_yearly : subscription.plan.price_monthly)}</span>
                <span className="text-sm font-medium text-white"> / {subscription.billing_cycle === 'yearly' ? 'año' : 'mes'}</span>
                {subscription.charge !== undefined && subscription.list_price !== undefined && Number(subscription.charge) !== Number(subscription.list_price) && (
                  <span className="block text-xs text-white mt-1">Lo que se cobra, con descuentos y complementos. Precio del plan: {subscription.plan.currency || 'PEN'} {subscription.list_price}.</span>
                )}
                {subscription.mrr !== undefined && subscription.billing_cycle === 'yearly' && Number(subscription.mrr) > 0 && (
                  <span className="block text-xs text-white">Ingreso mensual: {subscription.plan.currency || 'PEN'} {subscription.mrr}.</span>
                )}
              </div>
              <div className="grid grid-cols-2 gap-3 text-xs">
                <div className="rounded-2xl bg-white/10 px-3.5 py-2.5">
                  <span className="block text-white font-semibold">Inició</span>
                  <span className="block font-bold">{formatDate(subscription.starts_at)}</span>
                </div>
                <div className="rounded-2xl bg-white/10 px-3.5 py-2.5">
                  <span className="block text-white font-semibold">Vence</span>
                  <span className="block font-bold">
                    {subscription.ends_at ? formatDate(subscription.ends_at) : 'Sin vencimiento'}
                    {daysLeft !== null && subscription.is_current && (
                      <span className={`ml-1 font-semibold ${daysLeft <= 7 ? 'text-amber-300' : 'text-white'}`}>· en {daysLeft} {daysLeft === 1 ? 'día' : 'días'}</span>
                    )}
                  </span>
                </div>
              </div>
            </>
          ) : (
            <p className="text-sm text-white">Esta empresa no tiene una suscripción. Sin plan no tiene módulos.</p>
          )}
        </section>

        {detail.standing && <StandingCard standing={detail.standing} className={`xl:col-span-12 ${card}`} />}

        <section className="xl:col-span-12 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-5">
          {detail.usage.map((item) => <UsageTile key={item.key} item={item} />)}
        </section>

        <section className={`xl:col-span-7 ${card}`}>
          <CardTitle
            icon={<Puzzle size={16} />}
            title="Qué puede usar"
            aside={<span className="px-2.5 py-1 rounded-lg bg-emerald-50 border border-emerald-100 text-xs font-bold text-emerald-700">{enabledCount} de {detail.modules.length} activos</span>}
          />
          <p className="text-xs text-slate-500 mb-4">
            Lo que tiene sale de su plan, menos lo que apaga su rubro, la plataforma y ella misma.
            {canManage ? ' El interruptor decide cuáles de los módulos de su plan tiene encendidos; para darle uno que su plan no incluye, dáselo unos días de cortesía o cámbiale el plan.' : ''}
          </p>

          <div className="flex flex-wrap gap-2 mb-4">
            {Object.entries(CORE_MODULE_LABELS).map(([key, label]) => (
              <span key={key} className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-brand/5 text-xs font-semibold text-brand-ink">
                <span className={`w-2 h-2 rounded-full ${moduleByKey[key]?.enabled ? 'bg-emerald-500' : 'bg-slate-300'}`} /> {label} · base
              </span>
            ))}
          </div>

          <div className="columns-1 md:columns-2 gap-x-8" data-module-columns>
            {MODULE_GROUPS.map((group) => (
              <div key={group.key} className="break-inside-avoid mb-4">
                <span className="block text-xs font-bold text-slate-500 mb-1">{group.title}</span>
                <ul className="divide-y divide-slate-100">
                  {group.items.map((item) => renderModule(item.key, item.label))}
                </ul>
              </div>
            ))}
          </div>

          {canManage && (
            <div className="flex justify-end pt-4 mt-4 border-t border-slate-100">
              <button
                type="button"
                disabled={busy || !modulesDirty}
                onClick={() => run(() => api.put<TenantDetailData>(`/tenants/${detail.id}/modules`, { modules_off: platformOff }), 'Módulos actualizados.')}
                className={primaryButton}
              >
                Guardar módulos
              </button>
            </div>
          )}
        </section>

        <section className={`xl:col-span-5 ${card} space-y-5`}>
          <CardTitle icon={<CreditCard size={16} />} title="Suscripción y cobros" />

          {canManage ? (
            <>
              <div className="space-y-2">
                <span className={labelClass}>Cambiar plan</span>
                <div className="flex items-center gap-2">
                  <Select
                    ariaLabel="Plan"
                    clearable={false}
                    placeholder="Selecciona un plan"
                    value={planId}
                    onChange={(e) => setPlanId(String(e.target.value))}
                    options={plans.filter((plan) => plan.status === 'active' || plan.id === subscription?.plan?.id).map((plan) => ({ value: plan.id, label: `${plan.name} · ${plan.currency || 'PEN'} ${plan.price_monthly}/mes${plan.is_public_catalog ? '' : ' (a medida)'}` }))}
                  />
                  <button
                    type="button"
                    disabled={busy || !planId || planId === subscription?.plan?.id}
                    onClick={() => (subscription && !subscription.is_current
                      ? setDrawer('reactivate')
                      : run(() => api.put<TenantDetailData>(`/tenants/${detail.id}/plan`, { plan_id: planId }), `Plan cambiado a ${selectedPlan?.name ?? 'el seleccionado'}.`))}
                    className={`${primaryButton} shrink-0`}
                  >
                    Cambiar
                  </button>
                </div>
                <p className="text-xs text-slate-500">
                  {subscription && !subscription.is_current
                    ? 'Su suscripción no está vigente: cambiar el plan no la reactiva sola. Te pediremos confirmar y el motivo.'
                    : 'Incluye planes a medida. Si su suscripción está vigente conserva sus fechas. Si lo que usa no cabe en el plan nuevo, no se cambia.'}
                </p>
              </div>

              {subscription && (
                <>
                  <div className="space-y-2 pt-4 border-t border-slate-100">
                    <span className={labelClass}>Registrar pago</span>
                    <div className="grid grid-cols-3 gap-2">
                      <Select
                        ariaLabel="Ciclo de pago"
                        clearable={false}
                        value={payment.billing_cycle}
                        onChange={(e) => setPayment({ ...payment, billing_cycle: String(e.target.value) })}
                        options={[{ value: 'monthly', label: 'Mensual' }, { value: 'yearly', label: 'Anual' }]}
                      />
                      <input type="number" min="0" step="0.01" value={payment.amount} onChange={(e) => setPayment({ ...payment, amount: e.target.value })} className={inputClass} placeholder={`Monto (${defaultAmount})`} />
                      <input type="text" maxLength={255} value={payment.reference} onChange={(e) => setPayment({ ...payment, reference: e.target.value })} className={inputClass} placeholder="N.º operación" />
                    </div>
                    <div className="flex items-center justify-between gap-3">
                      <p className="text-xs text-slate-500">Deja la suscripción activa y suma un periodo.</p>
                      <button
                        type="button"
                        disabled={busy}
                        onClick={() => run(
                          () => api.post<TenantDetailData>(`/tenants/${detail.id}/subscription/payments`, {
                            billing_cycle: payment.billing_cycle,
                            amount: payment.amount === '' ? null : Number(payment.amount),
                            reference: payment.reference || null,
                          }),
                          'Pago registrado.'
                        )}
                        className={`${primaryButton} shrink-0`}
                      >
                        Registrar pago
                      </button>
                    </div>
                  </div>

                  <div className="space-y-2 pt-4 border-t border-slate-100">
                    <span className={labelClass}>Vencimiento</span>
                    <div className="flex flex-wrap items-center gap-2">
                      <DateField ariaLabel="Nueva fecha de vencimiento" size="compact" rounded="xl" className="flex-1 min-w-[9rem]" value={extendDate} onChange={setExtendDate} />
                      <button
                        type="button"
                        disabled={busy || !extendDate}
                        onClick={() => run(() => api.put<TenantDetailData>(`/tenants/${detail.id}/subscription/extend`, { ends_at: extendDate }), 'Vencimiento actualizado.')}
                        className={`${ghostButton} shrink-0`}
                      >
                        Mover
                      </button>
                      {subscription.status !== 'canceled' && (
                        <button
                          type="button"
                          disabled={busy}
                          onClick={() => setDrawer('cancel-plan')}
                          className="px-4 py-2 border border-rose-200 text-rose-600 text-xs font-bold rounded-xl hover:bg-rose-50 transition-colors disabled:opacity-50 shrink-0 cursor-pointer"
                        >
                          Cancelar suscripción
                        </button>
                      )}
                    </div>
                    {detail.billing?.state === 'active' && subscription.status === 'active' && (
                      <button type="button" data-tenant-past-due disabled={busy} onClick={() => setDrawer('past-due')} className={`${ghostButton} shrink-0`}>
                        Marcar pago vencido
                      </button>
                    )}
                    <p className="text-xs text-slate-500">Mover no registra cobro. Al cancelar, la empresa queda sin módulos de inmediato. Ambos piden el motivo.</p>
                  </div>
                </>
              )}

              {!detail.deletion && (
                <div className="space-y-2 pt-4 border-t border-slate-100">
                  <span className={labelClass}>Borrar empresa</span>
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="text-xs text-slate-500 flex-1 min-w-[12rem]">Queda desactivada desde ahora y sus datos se borran a los 90 días. Se puede anular dentro del plazo.</p>
                    <button type="button" data-tenant-delete disabled={busy} onClick={() => setDrawer('delete')} className="px-4 py-2 border border-rose-200 text-rose-600 text-xs font-bold rounded-xl hover:bg-rose-50 transition-colors disabled:opacity-50 shrink-0 cursor-pointer">
                      Borrar empresa
                    </button>
                  </div>
                </div>
              )}
            </>
          ) : (
            <p className="text-xs text-slate-500">Los cambios de plan y los cobros los hace el administrador SaaS.</p>
          )}

          {detail.billing && (
            <div className="space-y-2 pt-4 border-t border-slate-100" data-tenant-billing-detail>
              <span className={labelClass}>Cobro del plan</span>
              <div className="flex flex-wrap items-center gap-2 text-xs">
                <span className={`px-2 py-0.5 rounded-md font-semibold ${(BILLING_STATES[detail.billing.state] ?? BILLING_STATES.none).badge}`}>{detail.billing.reason === 'canceled' ? 'Cancelado' : (BILLING_STATES[detail.billing.state] ?? BILLING_STATES.none).label}</span>
                <span className="text-slate-600">
                  {cardLabel(detail.billing.card) ?? 'Sin tarjeta guardada: paga cada periodo o se registra a mano'}
                </span>
                {detail.billing.state === 'grace' && (detail.billing.overdue?.readonly_on ?? detail.billing.grace_ends_at) && <span className="text-amber-700 font-semibold">Pasa a solo lectura el {formatDate(detail.billing.overdue?.readonly_on ?? detail.billing.grace_ends_at ?? '')}</span>}
                {detail.billing.state === 'locked' && detail.billing.overdue?.cancel_on && <span className="text-rose-700 font-semibold">Se cancela el {formatDate(detail.billing.overdue.cancel_on)}</span>}
                {detail.billing.overdue?.last_failure && <span className="text-rose-700 font-semibold">Último rechazo: {detail.billing.overdue.last_failure}</span>}
                {detail.billing.card?.failed_at && <span className="text-rose-700 font-semibold">Cobro fallido el {formatDate(detail.billing.card.failed_at)}</span>}
              </div>
              {(detail.plan_payments ?? []).length > 0 && (
                <ul className="space-y-1.5 max-h-40 overflow-y-auto pr-1">
                  {(detail.plan_payments ?? []).map((row) => (
                    <li key={row.id} className="flex items-center justify-between gap-3 px-3 py-2 bg-slate-50 border border-slate-100 rounded-xl text-xs">
                      <span className="min-w-0 truncate">
                        <span className="font-semibold text-slate-800">{PAYMENT_KINDS[row.kind]}</span>
                        <span className="text-slate-500"> · {formatDate(row.at)}{row.provider === 'simulated' ? ' · simulado' : ''}{row.message ? ` · ${row.message}` : ''}</span>
                      </span>
                      <span className="flex items-center gap-2 shrink-0">
                        {row.kind !== 'card' && <span className="font-bold text-slate-800">{row.currency} {row.amount.toFixed(2)}</span>}
                        <span className={`px-2 py-0.5 rounded-md font-semibold ${PAYMENT_STATUS[row.status].badge}`}>{PAYMENT_STATUS[row.status].label}</span>
                      </span>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          )}

          <div className="space-y-2 pt-4 border-t border-slate-100">
            <span className={labelClass}>Cobros ({detail.invoices.length})</span>
            {detail.invoices.length > 0 ? (
              <ul className="space-y-2 max-h-56 overflow-y-auto pr-1">
                {detail.invoices.map((invoice) => (
                  <li key={invoice.id} className="flex items-center justify-between gap-3 p-3 bg-slate-50 border border-slate-100 rounded-2xl text-xs">
                    <div className="flex items-center gap-3 min-w-0">
                      <Receipt size={16} className="text-slate-500 shrink-0" />
                      <div className="min-w-0">
                        <p className="font-bold text-slate-900">{invoice.currency} {Number(invoice.amount).toFixed(2)}</p>
                        <p className="text-xs text-slate-500 truncate">
                          {formatDate(invoice.invoice_date)}
                          {invoice.period_start && invoice.period_end ? ` · cubre ${formatDate(invoice.period_start)} – ${formatDate(invoice.period_end)}` : ''}
                          {invoice.reference ? ` · ${invoice.reference}` : ''}
                        </p>
                      </div>
                    </div>
                    <span className="flex items-center gap-2 shrink-0">
                      <span className={`px-2 py-0.5 text-xs rounded-md font-semibold ${invoice.status_slug === 'paid' ? 'bg-emerald-50 text-emerald-600' : 'bg-white border border-slate-200 text-slate-700'}`}>
                        {invoice.status ?? 'Sin estado'}
                      </span>
                      {invoice.status_slug === 'paid' && <ReceiptButton path={`/admin/billing/invoices/${invoice.id}/receipt`} />}
                      {invoice.can_void && (
                        <button type="button" data-void-plan-payment-open disabled={busy} onClick={() => setVoiding(invoice)} className="px-2 py-0.5 text-xs font-bold text-rose-600 border border-rose-200 rounded-md hover:bg-rose-50 disabled:opacity-50 cursor-pointer">
                          Anular
                        </button>
                      )}
                    </span>
                  </li>
                ))}
              </ul>
            ) : (
              <p className="text-xs text-slate-500 italic">Aún no hay cobros registrados.</p>
            )}
          </div>
        </section>

        <section className={`xl:col-span-4 ${card}`}>
          <CardTitle icon={<Settings2 size={16} />} title="Su configuración" />
          <p className="text-xs text-slate-500 mb-4">Lo que la empresa ajustó por su cuenta. Solo ella lo cambia, desde su panel.</p>

          <div className="space-y-4">
            <div>
              <span className={labelClass}><Type size={11} className="inline mr-1" />Cómo nombra a su gente</span>
              <div className="flex flex-wrap gap-1.5">
                {['clients', 'pros', ...(settings?.dependents.enabled ? ['dependents'] : [])].map((key) => (
                  <span key={key} className="px-2.5 py-1 rounded-lg bg-slate-100 text-xs font-semibold text-slate-700">{settings?.vocabulary[key]}</span>
                ))}
              </div>
              <p className="text-xs text-slate-500 mt-1.5">
                {vocabularyOverrides.length > 0
                  ? `Cambió ${vocabularyOverrides.length} ${vocabularyOverrides.length === 1 ? 'término' : 'términos'} del rubro: ${vocabularyOverrides.map(([, value]) => value).join(', ')}.`
                  : 'Usa los términos de su rubro, sin cambios.'}
              </p>
            </div>

            <div className="pt-4 border-t border-slate-100">
              <span className={labelClass}>Módulos que tiene apagados</span>
              {settings && settings.modules_off.length > 0 ? (
                <div className="flex flex-wrap gap-1.5">
                  {settings.modules_off.map((key) => (
                    <span key={key} className="px-2.5 py-1 rounded-lg bg-slate-100 text-xs font-medium text-slate-600 line-through decoration-slate-300">{MODULE_LABELS[key] ?? key}</span>
                  ))}
                </div>
              ) : (
                <p className="text-xs text-slate-500">Ninguno: usa todo lo que su plan le da.</p>
              )}
            </div>

            <div className="grid grid-cols-2 gap-3 pt-4 border-t border-slate-100">
              <div className="rounded-2xl bg-slate-50 border border-slate-100 px-3.5 py-3">
                <span className="block text-xl font-black text-brand-ink">{rulesOverrides}</span>
                <span className="block text-xs font-semibold text-slate-500">reglas que cambió</span>
              </div>
              <div className="rounded-2xl bg-slate-50 border border-slate-100 px-3.5 py-3">
                <span className={`block text-sm font-black ${settings?.allow_customer_signup ? 'text-emerald-600' : 'text-slate-500'}`}>{settings?.allow_customer_signup ? 'Abierto' : 'Cerrado'}</span>
                <span className="block text-xs font-semibold text-slate-500">registro de clientes con su código</span>
              </div>
            </div>
          </div>
        </section>

        <section className={`xl:col-span-4 ${card}`}>
          <CardTitle icon={<Layers size={16} />} title="Rubro" />
          <div className="flex items-center gap-3 mb-4">
            <span className="p-3 rounded-2xl" style={{ backgroundColor: `${detail.business_type?.color ?? DEFAULT_BRAND.accent}1A`, color: detail.business_type?.color ?? DEFAULT_BRAND.accent }}>
              <Layers size={20} />
            </span>
            <div>
              <span className="block text-base font-black text-brand-ink">{detail.business_type?.name ?? 'Sin rubro'}</span>
              {detail.business_type && canManage && (
                <Link href={`/admin/business-types/${detail.business_type.id}`} className="text-xs font-bold text-brand-accent hover:underline">Ver la plantilla del rubro</Link>
              )}
            </div>
          </div>

          {(detail.business_profile_outdated?.length ?? 0) > 0 && (
            <div className="flex items-start gap-2 p-3 mb-4 bg-amber-50 border border-amber-200 rounded-2xl text-xs text-amber-800">
              <RefreshCw size={14} className="shrink-0 mt-0.5" />
              <span>La plantilla de su rubro cambió y esta empresa conserva la versión anterior. Los cambios se aplican desde la plantilla.</span>
            </div>
          )}

          {canManage && (
            <BusinessTypeUndo
              tenantId={detail.id}
              refreshKey={detail}
              onDone={(text) => { setNotice({ type: 'ok', text }); api.get<TenantDetailData>(`/tenants/${detail.id}`).then((res) => apply(res.data)).catch(() => undefined); }}
              onError={(text) => setNotice({ type: 'error', text })}
            />
          )}

          {canManage ? (
            <div className="space-y-2">
              <span className={labelClass}>Cambiar rubro</span>
              <div className="flex items-center gap-2">
                <Select
                  ariaLabel="Rubro"
                  clearable={false}
                  placeholder="Selecciona un rubro"
                  value={businessTypeId}
                  onChange={(e) => setBusinessTypeId(String(e.target.value))}
                  options={rubroOptions(businessTypes, (type) => `${type.name}${type.status !== 'active' ? ' (inactivo)' : ''}`)}
                />
                <button
                  type="button"
                  disabled={busy || !businessTypeId || businessTypeId === detail.business_type?.id}
                  onClick={() => setTypePreview(true)}
                  className={`${primaryButton} shrink-0`}
                >
                  Cambiar
                </button>
              </div>
              <label className="flex items-start gap-2 text-xs text-slate-600 cursor-pointer">
                <input type="checkbox" checked={installTemplate} onChange={(e) => setInstallTemplate(e.target.checked)} className="mt-0.5 rounded border-slate-300 text-brand-ink focus:ring-brand" />
                Copiar el catálogo inicial del rubro nuevo (solo si aún no tiene servicios)
              </label>
              <BusinessTypeChangePreview
                tenantId={detail.id}
                businessTypeId={businessTypeId}
                installTemplate={installTemplate}
                open={typePreview}
                busy={busy}
                onClose={() => setTypePreview(false)}
                onConfirm={() => { setTypePreview(false); run(() => api.put<TenantDetailData>(`/tenants/${detail.id}/business-type`, { business_type_id: businessTypeId, install_template: installTemplate }), 'Rubro actualizado.'); }}
              />
              <p className="text-xs text-slate-500">Cambian sus nombres y sus reglas, y sus módulos vuelven a empezar como los del rubro nuevo (los que ese rubro deja apagados quedan apagados). Sus servicios y fichas no se tocan.</p>
            </div>
          ) : (
            <p className="text-xs text-slate-500">El rubro lo cambia el administrador SaaS.</p>
          )}
        </section>

        <section className={`xl:col-span-4 rounded-3xl border p-6 ${detail.status === 'active' ? 'bg-white border-slate-200/80 shadow-xs' : 'bg-rose-50 border-rose-200'}`}>
          <CardTitle icon={<ShieldAlert size={16} />} title="Acceso" />
          {detail.status === 'active' ? (
            <>
              <p className="text-xs text-slate-500 mb-3">
                La empresa puede iniciar sesión. Al suspenderla nadie de ella entra y sus sesiones abiertas se cierran; sus datos se conservan.
              </p>
              {canManage && (
                <div className="space-y-2">
                  <input type="text" maxLength={255} value={suspendReason} onChange={(e) => setSuspendReason(e.target.value)} className={inputClass} placeholder="Motivo. Ej. Uso indebido de la cuenta" aria-label="Motivo de la suspensión" />
                  <button
                    type="button"
                    disabled={busy || suspendReason.trim().length < 5}
                    onClick={() => run(() => api.post<TenantDetailData>(`/tenants/${detail.id}/suspend`, { reason: suspendReason.trim() }), 'Empresa suspendida.')}
                    className="w-full px-4 py-2.5 bg-rose-600 text-white text-xs font-bold rounded-xl hover:bg-rose-700 transition-colors disabled:opacity-50 flex items-center justify-center gap-1.5 cursor-pointer"
                  >
                    <Ban size={14} /> Suspender empresa
                  </button>
                </div>
              )}
            </>
          ) : (
            <>
              <p className="text-sm font-bold text-rose-700 mb-1">La empresa no puede iniciar sesión.</p>
              {detail.suspension_reason && <p className="text-xs text-rose-700 mb-3">Motivo: {detail.suspension_reason}</p>}
              {canManage && (
                <div className="space-y-2">
                  <input type="text" maxLength={255} value={reactivateReason} onChange={(e) => setReactivateReason(e.target.value)} className={inputClass} placeholder="Motivo. Ej. Ya regularizó su pago" aria-label="Motivo de la reactivación" data-reactivate-reason />
                  <button
                    type="button"
                    disabled={busy || reactivateReason.trim().length < 5}
                    onClick={() => run(() => api.post<TenantDetailData>(`/tenants/${detail.id}/reactivate`, { reason: reactivateReason.trim() }), 'Empresa reactivada.')}
                    className={`${primaryButton} w-full flex items-center justify-center gap-1.5 py-2.5`}
                  >
                    <RotateCcw size={14} /> Reactivar empresa
                  </button>
                </div>
              )}
            </>
          )}
        </section>

        <section className={`xl:col-span-12 ${card}`}>
          <CardTitle
            icon={<Users size={16} />}
            title={`Personal (${detail.users.length})`}
            aside={<span className="text-xs font-medium text-slate-500">{detail.customer_accounts} {detail.customer_accounts === 1 ? 'cuenta' : 'cuentas'} de clientes en su portal</span>}
          />
          {detail.users.length > 0 ? (
            <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">
              {detail.users.map((member) => {
                const fullName = `${member.first_name || ''} ${member.last_name || ''}`.trim();
                return (
                  <div key={member.id} className="flex flex-wrap items-center justify-between gap-3 p-3.5 bg-slate-50 border border-slate-100 rounded-2xl">
                    <div className="flex items-center gap-3 min-w-0">
                      <div className="w-9 h-9 rounded-full bg-brand/10 text-brand-ink font-bold text-sm flex items-center justify-center shrink-0">
                        {(fullName || 'U').charAt(0).toUpperCase()}
                      </div>
                      <div className="min-w-0">
                        <p className="text-sm font-semibold text-slate-900 truncate">{fullName || 'Sin nombre'}</p>
                        <p className="text-xs text-slate-500 flex items-center gap-1 truncate"><Mail size={12} className="shrink-0" /> {member.email}</p>
                      </div>
                    </div>
                    <div className="flex items-center gap-1.5 shrink-0">
                      {member.status !== 'active' && <span className="px-2 py-0.5 bg-rose-50 text-rose-600 text-xs rounded-md font-medium">Desactivada</span>}
                      {member.role && <span className="px-2 py-0.5 bg-white border border-slate-200 text-slate-700 text-xs rounded-md font-medium">{member.role}</span>}
                    </div>
                    {canManage && (
                      <div className="basis-full flex flex-wrap items-center gap-2 text-xs" data-member-security={member.email}>
                        {member.security?.locked_minutes ? <span className="px-2 py-0.5 rounded-md font-semibold bg-rose-50 text-rose-700">Bloqueada</span> : null}
                        {member.security?.mfa_mode === 'off' ? <span className="px-2 py-0.5 rounded-md font-semibold bg-amber-50 text-amber-800">Sin código</span> : member.security?.mfa_active ? <span className="px-2 py-0.5 rounded-md font-semibold bg-emerald-50 text-emerald-700">Código al entrar</span> : null}
                        <button type="button" data-member-access-open={member.email} onClick={() => setAccessFor(member)} className="ml-auto px-2.5 py-1 rounded-md font-semibold bg-white border border-slate-200 text-slate-700 hover:bg-slate-100">Acceso</button>
                      </div>
                    )}
                  </div>
                );
              })}
            </div>
          ) : (
            <p className="text-xs text-slate-500">No hay usuarios vinculados a esta empresa.</p>
          )}
        </section>

        {canManage && <TenantAuditCard tenantId={detail.id} className={`xl:col-span-12 ${card}`} refreshKey={detail} />}

        {canManage && accessFor && (
          <MemberAccessDrawer
            tenantId={detail.id}
            member={detail.users.find((member) => member.id === accessFor.id) ?? accessFor}
            onClose={() => setAccessFor(null)}
            onChanged={(fresh) => apply(fresh)}
          />
        )}

        <CourtesyDrawer tenant={{ id: detail.id, name: detail.name }} module={courtesy} days={detail.courtesy_days} onClose={() => setCourtesy(null)} onDone={courtesyDone} />
        <WriteOwnerDrawer tenant={writing ? { id: detail.id, name: detail.name } : null} onClose={() => setWriting(false)} />
        <TenantWalletDrawer tenant={gifting ? { id: detail.id, name: detail.name } : null} onClose={() => setGifting(false)} onChanged={() => undefined} />
        <ImpersonateDrawer isOpen={entering} onClose={() => setEntering(false)} tenant={{ id: detail.id, name: detail.name }} />
        <DeleteTenantDrawer
          isOpen={drawer === 'delete'}
          onClose={() => setDrawer('')}
          tenant={{ id: detail.id, name: detail.name }}
          onSubmit={async (values) => {
            const res = await api.delete<EmpresasConsolaSchemas['TenantDetailWithMessage']>(`/tenants/${detail.id}`, { data: values });
            apply(res.data);
            setNotice({ type: 'ok', text: res.data?.message ?? 'Borrado programado.' });
          }}
        />
        <CancelDeletionDrawer
          isOpen={drawer === 'undelete'}
          onClose={() => setDrawer('')}
          tenant={{ id: detail.id, name: detail.name }}
          onSubmit={async (values) => {
            const res = await api.post<EmpresasConsolaSchemas['TenantDetailWithMessage']>(`/tenants/${detail.id}/deletion/cancel`, values);
            apply(res.data);
            setNotice({ type: 'ok', text: res.data?.message ?? 'Se anuló el borrado.' });
          }}
        />
        <CancelSubscriptionDrawer
          isOpen={drawer === 'cancel-plan'}
          onClose={() => setDrawer('')}
          tenant={{ id: detail.id, name: detail.name }}
          onSubmit={async (values) => {
            const res = await api.post<TenantDetailData>(`/tenants/${detail.id}/subscription/cancel`, values);
            apply(res.data);
            setNotice({ type: 'ok', text: 'Suscripción cancelada. El motivo quedó en la bitácora.' });
          }}
        />
        <MarkPastDueDrawer
          isOpen={drawer === 'past-due'}
          onClose={() => setDrawer('')}
          tenant={{ id: detail.id, name: detail.name }}
          onSubmit={async (values) => {
            const res = await api.post<TenantDetailData>(`/tenants/${detail.id}/subscription/past-due`, values);
            apply(res.data);
            setNotice({ type: 'ok', text: 'Pago marcado como vencido. La empresa ya ve el aviso para pagar.' });
          }}
        />
        <VoidPaymentDrawer
          isOpen={voiding !== null}
          onClose={() => setVoiding(null)}
          tenant={{ id: detail.id, name: detail.name }}
          payment={voiding ? `${voiding.currency} ${Number(voiding.amount).toFixed(2)} del ${formatDate(voiding.invoice_date)}` : ''}
          onSubmit={async (values) => {
            if (!voiding) return;
            const res = await api.post<TenantDetailData>(`/tenants/${detail.id}/subscription/payments/${voiding.id}/void`, values);
            apply(res.data);
            setNotice({ type: 'ok', text: 'Pago anulado. El vencimiento volvió a la fecha anterior y el motivo quedó en la bitácora.' });
          }}
        />
        <ReactivatePlanDrawer
          isOpen={drawer === 'reactivate'}
          onClose={() => setDrawer('')}
          tenant={{ id: detail.id, name: detail.name }}
          planName={selectedPlan?.name ?? 'elegido'}
          onSubmit={async (values) => {
            const res = await api.put<TenantDetailData>(`/tenants/${detail.id}/plan`, { plan_id: planId, reactivate: true, reason: values.reason });
            apply(res.data);
            setNotice({ type: 'ok', text: `Reactivada sin cobrar con el plan ${selectedPlan?.name ?? 'elegido'}. Quedó en la bitácora.` });
          }}
        />
      </div>
    </div>
  );
}
