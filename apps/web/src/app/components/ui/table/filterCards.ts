import type { ReactNode } from 'react';
import type { MetricCardItem } from './DataTable';

export interface CardTone {
  color: string;
  active: string;
  hover: string;
}

export const CARD_TONES = {
  emerald: { color: 'text-emerald-600', active: 'border-emerald-500 ring-2 ring-emerald-500/20', hover: 'hover:border-emerald-300' },
  sky: { color: 'text-sky-600', active: 'border-sky-500 ring-2 ring-sky-500/20', hover: 'hover:border-sky-300' },
  violet: { color: 'text-violet-600', active: 'border-violet-500 ring-2 ring-violet-500/20', hover: 'hover:border-violet-300' },
  teal: { color: 'text-teal-600', active: 'border-teal-500 ring-2 ring-teal-500/20', hover: 'hover:border-teal-300' },
  amber: { color: 'text-amber-600', active: 'border-amber-500 ring-2 ring-amber-500/20', hover: 'hover:border-amber-300' },
  rose: { color: 'text-rose-700', active: 'border-rose-500 ring-2 ring-rose-500/20', hover: 'hover:border-rose-300' },
  slate: { color: 'text-slate-500', active: 'border-slate-500 ring-2 ring-slate-500/20', hover: 'hover:border-slate-300' },
} satisfies Record<string, CardTone>;

export interface FilterCard extends CardTone {
  id: string;
  title: string;
  icon: ReactNode;
}

export const allCard = ({ title, value, icon, selected, onClick }: { title: string; value: string | number; icon: ReactNode; selected: boolean; onClick: () => void }): MetricCardItem => ({
  title,
  value,
  icon,
  iconColorClass: 'text-slate-500',
  borderColorClass: selected ? 'border-slate-400 ring-2 ring-slate-400/20' : 'hover:border-slate-300',
  onClick,
});

export const filterCards = <C extends FilterCard>(cards: C[], activeCard: string, value: (card: C) => string | number, onToggle: (id: string) => void): MetricCardItem[] =>
  cards.map((card) => ({
    title: card.title,
    value: value(card),
    icon: card.icon,
    iconColorClass: card.color,
    borderColorClass: activeCard === card.id ? card.active : card.hover,
    onClick: () => onToggle(card.id),
  }));

export const toggleCard = (set: (update: (current: string) => string) => void) => (id: string) => set((current) => (current === id ? '' : id));
