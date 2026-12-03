'use client';

import { useEffect, useState, type ReactNode } from 'react';
import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { AlertTriangle, CreditCard, Lock, X } from 'lucide-react';
import { useAuth } from '@/hooks/useAuth';
import type { BillingBannerItem } from '../billing';

export default function BillingBanner() {
  const { user } = useAuth();
  const pathname = usePathname();
  const billing = user?.tenant?.billing;
  const [blocked, setBlocked] = useState('');

  useEffect(() => {
    const show = (event: Event) => setBlocked(String((event as CustomEvent).detail ?? ''));
    window.addEventListener('plan-locked', show);
    return () => window.removeEventListener('plan-locked', show);
  }, []);

  useEffect(() => {
    if (!blocked) return;
    const timer = setTimeout(() => setBlocked(''), 9000);
    return () => clearTimeout(timer);
  }, [blocked]);

  const toast = blocked ? (
    <div role="alert" data-plan-locked-toast className="fixed bottom-4 left-4 right-4 sm:left-auto sm:right-6 sm:max-w-md z-[60] flex items-start gap-3 bg-rose-600 text-white text-sm font-semibold rounded-2xl shadow-2xl px-4 py-3">
      <Lock size={16} className="shrink-0 mt-0.5" />
      <span className="flex-1">No se guardó. {blocked}</span>
      <button type="button" aria-label="Cerrar" onClick={() => setBlocked('')} className="shrink-0 opacity-80 hover:opacity-100"><X size={16} /></button>
    </div>
  ) : null;

  if (!billing || user?.impersonator || pathname === '/companies') return toast;

  const goPlan = (label: string) => <Link href="/companies?tab=plan" data-banner-action className="shrink-0 px-3 py-1 rounded-lg bg-brand text-white font-bold hover:bg-brand-hover transition-colors">{label}</Link>;
  const tones: Record<BillingBannerItem['tone'], string> = {
    danger: 'bg-rose-600 text-white',
    warning: 'bg-amber-400 text-[#0B1B2B]',
    info: 'bg-sky-100 text-sky-900',
    'danger-soft': 'bg-rose-100 text-rose-900',
    'warning-soft': 'bg-amber-100 text-amber-900',
    neutral: 'bg-slate-200 text-slate-800',
  };
  const icons: Record<BillingBannerItem['icon'], ReactNode> = {
    lock: <Lock size={15} className="shrink-0" />,
    card: <CreditCard size={15} className="shrink-0" />,
    alert: <AlertTriangle size={15} className="shrink-0" />,
  };

  const rows = (billing.banners ?? []).map((banner) => ({
    key: banner.kind,
    tone: tones[banner.tone] ?? tones.neutral,
    icon: icons[banner.icon] ?? icons.alert,
    text: banner.text,
    action: banner.action ? goPlan(banner.action) : banner.note ? <span className="shrink-0 opacity-90">{banner.note}</span> : null,
  }));

  if (!rows.length) return toast;

  return (
    <>
    {toast}
    {rows.map((row) => (
      <div key={row.key} className={`${row.tone} px-3 sm:px-6 py-2 flex flex-wrap sm:flex-nowrap items-center justify-between gap-2 sm:gap-4 text-xs font-semibold`} data-billing-banner={row.key.startsWith('usage') ? 'usage' : row.key.split('-')[0]} role="status">
        <span className="flex items-center gap-2">{row.icon} {row.text}</span>
        {row.action}
      </div>
    ))}
    </>
  );
}
