'use client';

import Link from 'next/link';
import { CalendarPlus, ExternalLink, UserPlus } from 'lucide-react';
import CustomerPicker, { type PickedCustomer } from '@/features/customers/components/CustomerPicker';
import { momentOf } from '@/features/sales/sales';
import { inkOn } from '@/lib/brand';
import { formatMoney } from '@/lib/currency';
import { formatPhone } from '@/lib/phone';
import { useVocabulary } from '@/hooks/useVocabulary';
import type { ConversationCategory, WhatsAppThread } from '../messages';
import { agoOf, originText } from '../inbox';

interface InboxSidePanelProps {
  thread: WhatsAppThread;
  categories: ConversationCategory[];
  busy: boolean;
  canLink: boolean;
  canRegister: boolean;
  canSchedule: boolean;
  onCategory: (id: string | null) => void;
  onLink: (customer: PickedCustomer) => void;
  onRegister: () => void;
  onSchedule: () => void;
}

const heading = 'text-sm font-bold text-brand-ink';

export default function InboxSidePanel({ thread, categories, busy, canLink, canRegister, canSchedule, onCategory, onLink, onRegister, onSchedule }: InboxSidePanelProps) {
  const vocab = useVocabulary();
  const { conversation: c, profile } = thread;
  const client = vocab.client.toLowerCase();
  const options = c.category && !categories.some((category) => category.id === c.category_id) ? [...categories, c.category] : categories;
  const facts: [string, string][] = profile ? [
    ...(profile.phone ? [['Celular', formatPhone(profile.phone)] as [string, string]] : []),
    ['Visitas', String(profile.visits)],
    ...(profile.spent !== null ? [['Gastó', formatMoney(profile.spent, profile.currency)] as [string, string]] : []),
    ['Última visita', profile.last_visit ? agoOf(profile.last_visit) : 'Aún no viene'],
    ...(profile.next_visit ? [['Próxima cita', momentOf(profile.next_visit)] as [string, string]] : []),
  ] : [];

  return (
    <aside aria-label="Datos de la conversación" className="space-y-5 border-t border-slate-200 p-4 xl:min-h-0 xl:overflow-y-auto xl:border-l xl:border-t-0" data-inbox-side>
      <section className="space-y-2">
        <h2 className={heading}>Categoría</h2>
        {c.category_suggested && c.category && <p className="text-xs text-slate-600" data-suggested>La sugirió la IA. {thread.can.reply ? 'Tócala para confirmarla o elige otra.' : ''}</p>}
        <div className="flex flex-wrap gap-1.5" role="group" aria-label="Categoría de la conversación">
          {options.map((category) => {
            const on = category.id === c.category_id;
            return (
              <button
                key={category.id}
                type="button"
                data-set-category={category.name}
                aria-pressed={on}
                disabled={busy || !thread.can.reply}
                onClick={() => onCategory(on && !c.category_suggested ? null : category.id)}
                style={on ? { backgroundColor: category.color, color: inkOn(category.color) } : undefined}
                className={`rounded-lg border px-3 py-2 text-sm transition-colors ${on ? `font-semibold ${c.category_suggested ? 'border-dashed border-slate-500' : 'border-slate-700'}` : 'border-slate-200 text-slate-700 enabled:hover:bg-slate-50'}`}
              >
                {category.name}
              </button>
            );
          })}
          {options.length === 0 && <p className="text-sm text-slate-500">Aún no hay categorías.</p>}
        </div>
      </section>

      <section className="space-y-1" data-origin={c.source}>
        <h2 className={heading}>De dónde viene</h2>
        <p className="text-sm font-semibold text-slate-800">{c.source_label}</p>
        {(c.source_detail?.headline || originText(c)) && <p className="text-sm text-slate-600">{c.source_detail?.headline ?? originText(c)}</p>}
        {c.source_detail?.source_url && /^https:\/\//.test(c.source_detail.source_url) && <a href={c.source_detail.source_url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-xs font-semibold text-brand-accent underline underline-offset-2"><ExternalLink size={12} /> Ver el anuncio</a>}
      </section>

      <section className="space-y-3">
        <h2 className={heading}>{vocab.client}</h2>
        {profile ? (
          <dl className="divide-y divide-slate-100 text-sm" data-profile>
            {facts.map(([label, value]) => (
              <div key={label} className="flex items-baseline justify-between gap-3 py-2"><dt className="text-slate-600">{label}</dt><dd className="text-right font-semibold text-slate-800">{value}</dd></div>
            ))}
          </dl>
        ) : c.customer ? (
          <p className="text-sm text-slate-600">{c.customer.name}</p>
        ) : (
          <div className="space-y-3" data-unknown>
            <p className="text-sm text-slate-600">Todavía no tiene ficha.</p>
            {canRegister && <button type="button" data-register onClick={onRegister} disabled={busy} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50"><UserPlus size={15} /> Registrar {client}</button>}
            {canLink && <CustomerPicker value={null} required={false} onCreate={canRegister ? onRegister : undefined} onChange={(picked) => { if (picked) onLink(picked); }} />}
          </div>
        )}
        <div className="flex flex-wrap gap-2">
          {canSchedule && profile && <button type="button" data-schedule onClick={onSchedule} disabled={busy} className="inline-flex items-center gap-1.5 rounded-xl bg-brand px-4 py-2.5 text-sm font-bold text-white hover:bg-brand-hover disabled:opacity-50"><CalendarPlus size={15} /> Agendar cita</button>}
          {profile && <Link href={`/customers/${profile.id}`} data-open-profile className="rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-semibold text-brand-ink hover:bg-slate-50">Ver ficha</Link>}
        </div>
      </section>
    </aside>
  );
}
