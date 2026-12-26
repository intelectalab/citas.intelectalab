'use client';

import { useState } from 'react';
import Link from 'next/link';
import { CalendarClock, MessageCircle, UserRound } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import Select from '@/app/components/common/Select';
import { STAGE_LABEL, STAGE_TONE, daysText, isLate, money, shortWhen, type Lead, type LeadColumn, type Stage } from '../leads';
import { InterestBadge } from './ui';

const AUTOMATIC: Partial<Record<Stage, string>> = { trial: 'Pasa solo cuando se registra', paid: 'Pasa solo cuando paga' };

interface LeadBoardProps {
  columns: LeadColumn[];
  symbol: string;
  moving: string;
  loadingStage: string;
  onMove: (lead: Lead, stage: Stage) => void;
  onMore: (column: LeadColumn) => void;
}

function Card({ lead, moving, onMove, onDrag, dragged }: { lead: Lead; moving: boolean; onMove: LeadBoardProps['onMove']; onDrag: (id: string) => void; dragged: boolean }) {
  const movable = lead.moves.length > 0;
  return (
    <article
      data-lead-card={lead.id}
      draggable={movable}
      onDragStart={(e) => { e.dataTransfer.setData('text/plain', lead.id); e.dataTransfer.effectAllowed = 'move'; onDrag(lead.id); }}
      onDragEnd={() => onDrag('')}
      className={`bg-white border border-slate-200 rounded-xl p-3 space-y-2 shadow-xs transition-opacity ${movable ? 'cursor-grab active:cursor-grabbing hover:border-brand-accent' : ''} ${dragged || moving ? 'opacity-50' : ''}`}
    >
      <div className="flex items-start justify-between gap-2">
        <Link href={`/admin/funnel/${lead.id}`} className="min-w-0 flex-1">
          <span className="block text-sm font-bold text-brand-ink truncate hover:text-brand-accent">{lead.business || lead.name}</span>
          <span className="block text-xs text-slate-500 truncate">{[lead.business ? lead.name : null, lead.business_type_name].filter(Boolean).join(' · ') || 'Sin rubro'}</span>
        </Link>
        <InterestBadge lead={lead} />
      </div>
      <div className="space-y-1 text-xs text-slate-600">
        <p className="flex justify-between gap-2"><span className="truncate">{lead.channel_label}</span>{lead.monthly_value && <span className="font-bold text-brand-ink whitespace-nowrap">{money(lead.currency_symbol, lead.monthly_value)} al mes</span>}</p>
        {lead.demo_preferred_text && lead.stage !== 'paid' && lead.stage !== 'lost' && !lead.demo_at && <p>Prefiere: {lead.demo_preferred_text}</p>}
        <p className="flex items-center gap-1.5"><UserRound size={12} className="shrink-0" /><span className="truncate">{lead.owner_name ?? 'Sin responsable'}</span></p>
        {lead.next_task ? (
          <p className={`flex items-start gap-1.5 ${isLate(lead.next_task.due_at) ? 'font-semibold text-rose-700' : ''}`}><CalendarClock size={12} className="mt-0.5 shrink-0" /><span>{lead.next_task.title}<span className="block font-normal">{shortWhen(lead.next_task.due_at)}{isLate(lead.next_task.due_at) ? ' (vencida)' : ''}</span></span></p>
        ) : lead.interest ? <p className="flex items-center gap-1.5 font-semibold text-amber-800"><CalendarClock size={12} className="shrink-0" />Sin próxima tarea</p> : null}
        {lead.stage === 'lost' && lead.lost_reason && <p>Motivo: {lead.lost_reason}</p>}
        <p className="text-slate-500">{daysText(lead.days_in_stage)}</p>
      </div>
      {(movable || lead.phone) && (
        <div className="flex items-center gap-2 pt-2 border-t border-slate-100">
          {movable && (
            <div className="flex-1 min-w-0">
              <Select variant="chip" ariaLabel={`Mover a ${lead.name} a otra etapa`} placeholder="Mover a…" clearable={false} disabled={moving} value="" onChange={(e) => { if (e.target.value) onMove(lead, e.target.value as Stage); }} options={lead.moves.map((stage) => ({ value: stage, label: STAGE_LABEL[stage as Stage] }))} />
            </div>
          )}
          {lead.phone && <Link href={`/admin/funnel/${lead.id}?escribir=whatsapp`} aria-label={`Escribir por WhatsApp a ${lead.name}`} title="Escribir por WhatsApp" className="p-2 rounded-lg text-emerald-700 border border-emerald-200 hover:bg-emerald-50"><MessageCircle size={14} /></Link>}
        </div>
      )}
    </article>
  );
}

export default function LeadBoard({ columns, symbol, moving, loadingStage, onMove, onMore }: LeadBoardProps) {
  const [dragging, setDragging] = useState('');
  const [over, setOver] = useState('');
  const dragged = columns.flatMap((column) => column.items).find((lead) => lead.id === dragging);

  return (
    <div className="overflow-x-auto select-scroll pb-2" data-lead-board tabIndex={0} role="region" aria-label="Tablero de interesados por etapa">
      <div className="flex gap-3 w-max min-h-[380px]">
        {columns.map((column) => {
          const accepts = Boolean(dragged?.moves.includes(column.stage));
          const left = column.count - column.items.length;
          return (
            <section
              key={column.stage}
              data-lead-column={column.stage}
              aria-label={`${column.label}: ${column.count}`}
              onDragOver={(e) => { if (!accepts) return; e.preventDefault(); e.dataTransfer.dropEffect = 'move'; if (over !== column.stage) setOver(column.stage); }}
              onDragLeave={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setOver(''); }}
              onDrop={(e) => { e.preventDefault(); setOver(''); setDragging(''); if (dragged && accepts) onMove(dragged, column.stage); }}
              className={`w-[min(17rem,calc(100vw-4.5rem))] shrink-0 flex flex-col rounded-2xl border p-3 transition-colors ${over === column.stage ? 'bg-brand-soft/15 border-brand-accent' : 'bg-slate-50 border-slate-200/80'} ${dragging && !accepts && dragged?.stage !== column.stage ? 'opacity-60' : ''}`}
            >
              <header className="mb-3 space-y-1">
                <div className="flex items-center justify-between gap-2"><Badge tone={STAGE_TONE[column.stage]} bold>{column.label}</Badge><span className="text-sm font-black text-brand-ink" data-column-count>{column.count}</span></div>
                <p className="text-xs text-slate-600">{money(symbol, column.value)} al mes</p>
                {AUTOMATIC[column.stage] && <p className="text-xs text-slate-500">{AUTOMATIC[column.stage]}</p>}
              </header>
              <div className="flex flex-col gap-2.5 flex-1">
                {column.items.length === 0 && <p className="text-xs text-slate-500 text-center py-6 border border-dashed border-slate-200 rounded-xl">Nadie en esta etapa.</p>}
                {column.items.map((lead) => <Card key={lead.id} lead={lead} moving={moving === lead.id} onMove={onMove} onDrag={setDragging} dragged={dragging === lead.id} />)}
                {column.next_cursor && left > 0 && <button type="button" data-column-more disabled={loadingStage === column.stage} onClick={() => onMore(column)} className="py-2 text-xs font-bold text-brand-accent hover:text-brand-ink disabled:opacity-60 cursor-pointer">{loadingStage === column.stage ? 'Cargando…' : `Ver más (quedan ${left})`}</button>}
              </div>
            </section>
          );
        })}
      </div>
    </div>
  );
}
