'use client';

import Link from 'next/link';
import { ExternalLink, UserPlus } from 'lucide-react';
import Switch from '@/app/components/common/Switch';
import { originText } from '@/features/messages/inbox';
import { inkOn } from '@/lib/brand';
import type { PlatformInboxSettings, PlatformThread } from '../platformInbox';

type Conversation = PlatformThread['conversation'];

interface PlatformSidePanelProps {
  conversation: Conversation;
  categories: PlatformInboxSettings['categories'];
  busy: boolean;
  aiOn: boolean;
  onCategory: (id: string | null) => void;
  onAi: (on: boolean) => void;
  onLink: (match: Conversation['contact']['matches'][number]) => void;
  onLead: () => void;
}

const heading = 'text-sm font-bold text-brand-ink';
const primary = 'inline-flex items-center gap-1.5 rounded-xl bg-brand px-4 py-2.5 text-sm font-bold text-white hover:bg-brand-hover disabled:opacity-50';
const quiet = 'inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50';

export default function PlatformSidePanel({ conversation: c, categories, busy, aiOn, onCategory, onAi, onLink, onLead }: PlatformSidePanelProps) {
  const { lead, tenant, matches } = c.contact;
  const options = c.category && !categories.some((category) => category.id === c.category!.id) ? [...categories, c.category] : categories;
  const facts: [string, string][] = [
    ...(lead?.business_type_name ? [['Rubro', lead.business_type_name] as [string, string]] : []),
    ...(lead?.interest_label ? [['Interés', lead.interest_label] as [string, string]] : []),
    ...(lead ? [['Etapa', lead.stage_label] as [string, string]] : []),
    ...(lead?.owner_name ? [['Responsable', lead.owner_name] as [string, string]] : []),
    ...(tenant ? [['Plan', tenant.plan ?? 'Sin plan'] as [string, string]] : []),
  ];

  return (
    <aside aria-label="Datos de la conversación" className="space-y-5 border-t border-slate-200 p-4 xl:min-h-0 xl:overflow-y-auto xl:border-l xl:border-t-0" data-inbox-side>
      <section className="space-y-2">
        <h2 className={heading}>Categoría</h2>
        {c.category_suggested && c.category && <p className="text-xs text-slate-600" data-suggested>La sugirió la IA. Tócala para confirmarla o elige otra.</p>}
        <div className="flex flex-wrap gap-1.5" role="group" aria-label="Categoría de la conversación">
          {options.map((category) => {
            const on = category.id === c.category?.id;
            return (
              <button
                key={category.id}
                type="button"
                data-set-category={category.name}
                aria-pressed={on}
                disabled={busy}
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

      <section className="space-y-3" data-contact={tenant ? 'tenant' : lead ? 'lead' : 'unknown'}>
        <h2 className={heading}>Negocio</h2>
        {(lead || tenant) && <p className="text-sm font-semibold text-slate-800">{tenant?.name ?? lead?.business ?? lead?.name}</p>}
        {facts.length > 0 && (
          <dl className="divide-y divide-slate-100 text-sm">
            {facts.map(([label, value]) => <div key={label} className="flex items-baseline justify-between gap-3 py-2"><dt className="text-slate-600">{label}</dt><dd className="text-right font-semibold text-slate-800">{value}</dd></div>)}
          </dl>
        )}
        {!lead && !tenant && (
          <>
            <p className="text-sm text-slate-600">{matches.length > 0 ? 'Puede ser una de estas fichas:' : 'Todavía no está en Interesados.'}</p>
            {matches.length > 0 && (
              <ul className="space-y-2">
                {matches.map((match) => (
                  <li key={`${match.kind}-${match.id}`} className="space-y-1.5 rounded-xl border border-slate-200 p-3" data-match={match.id}>
                    <p className="text-sm font-semibold text-slate-800">{match.name}</p>
                    <p className="text-xs text-slate-600">{match.detail}</p>
                    <button type="button" disabled={busy} onClick={() => onLink(match)} className="text-sm font-semibold text-brand-accent underline underline-offset-2 disabled:opacity-50">Unir a esta ficha</button>
                  </li>
                ))}
              </ul>
            )}
          </>
        )}
        <div className="flex flex-wrap gap-2">
          {lead && <Link href={`/admin/funnel/${lead.id}`} data-open-crm className={primary}>Abrir en el CRM</Link>}
          {!lead && !tenant && <button type="button" data-to-crm disabled={busy} onClick={onLead} className={primary}><UserPlus size={15} /> Pasar al CRM</button>}
          {tenant && <Link href={`/admin/tenants/${tenant.id}`} data-open-tenant className={quiet}>Ver la empresa</Link>}
        </div>
      </section>

      {aiOn && !c.category?.is_complaint && (
        <section className="flex items-center justify-between gap-3" data-thread-ai>
          <span className="text-sm text-slate-700">La IA puede proponer respuestas aquí</span>
          <Switch checked={c.ai_enabled} disabled={busy} onChange={onAi} label="La IA puede proponer respuestas en esta conversación" />
        </section>
      )}
    </aside>
  );
}
