'use client';

import { useEffect, useState } from 'react';
import { ChevronDown, LifeBuoy } from 'lucide-react';
import { api } from '@/lib/axios';
import LoadFailed from '@/app/components/common/LoadFailed';
import RichTextView from '@/app/components/common/RichTextView';

import type { PortalSchemas } from '@/types/panel';
type PortalArticle = PortalSchemas['PortalArticle'];

export default function PortalHelp() {
  const [items, setItems] = useState<PortalArticle[]>([]);
  const [open, setOpen] = useState<string | null>(null);

  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    api.get<{ items: PortalArticle[] }>('/portal/help')
      .then((res) => { setItems(res.data.items ?? []); setFailed(false); })
      .catch((err) => setFailed(![403, 404].includes(err?.response?.status)));
  }, [attempt]);

  if (failed) return <LoadFailed what="la ayuda" onRetry={() => { setFailed(false); setAttempt((n) => n + 1); }} />;

  if (items.length === 0) return null;

  return (
    <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 space-y-2" data-portal-help>
      <h2 className="flex items-center gap-2 text-sm font-bold text-brand-ink"><LifeBuoy className="w-4 h-4 text-brand-accent" /> Ayuda</h2>
      {items.map((item) => (
        <div key={item.id} className="border-t border-slate-100 first:border-t-0 pt-2 first:pt-0">
          <button type="button" aria-expanded={open === item.id} onClick={() => setOpen(open === item.id ? null : item.id)} className="w-full flex items-center justify-between gap-3 text-left py-1.5" data-portal-help-item={item.id}>
            <span>
              <span className="block text-sm font-semibold text-slate-800">{item.title}</span>
              {item.summary && <span className="block text-xs text-slate-500">{item.summary}</span>}
            </span>
            <ChevronDown size={16} className={`shrink-0 text-slate-500 transition-transform ${open === item.id ? 'rotate-180' : ''}`} />
          </button>
          {open === item.id && <div className="pb-2"><RichTextView body={item.body} className="text-sm text-slate-600 leading-relaxed" /></div>}
        </div>
      ))}
    </section>
  );
}
