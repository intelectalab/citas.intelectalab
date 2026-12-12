import type { ReactNode } from 'react';
import { Banknote, CreditCard, Gift, Landmark, Link2, Smartphone, Sparkles, Wallet } from 'lucide-react';

export const sectionTitle = 'text-[11px] font-bold text-slate-500 uppercase tracking-wider';

export const METHOD_ICONS: Record<string, ReactNode> = {
  cash: <Banknote size={16} />,
  card: <CreditCard size={16} />,
  transfer: <Landmark size={16} />,
  yape: <Smartphone size={16} />,
  plin: <Smartphone size={16} />,
  gift_card: <Gift size={16} />,
  points: <Sparkles size={16} />,
  credit: <Wallet size={16} />,
  link: <Link2 size={16} />,
  deposit: <Link2 size={16} />,
  gateway: <Link2 size={16} />,
};

export const STATUS_BADGES: Record<string, string> = {
  pending: 'bg-amber-50 text-amber-700',
  partial: 'bg-sky-50 text-sky-700',
  paid: 'bg-emerald-50 text-emerald-700',
};

export const chip = (active: boolean) =>
  `flex items-center gap-1.5 px-3.5 py-2 text-sm font-medium rounded-lg border transition-colors ${
    active ? 'bg-brand text-white border-brand' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'
  }`;

export const newKey = () => (typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `${Date.now()}-${Math.random()}`);
