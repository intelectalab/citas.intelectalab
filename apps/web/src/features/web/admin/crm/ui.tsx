'use client';

import { useState, type ReactNode } from 'react';
import { Loader2 } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import DateField from '@/app/components/common/DateField';
import Select from '@/app/components/common/Select';
import TimeField from '@/app/components/common/TimeField';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { INTEREST_TONE, limaDay, type Lead, type LeadOptions } from '../leads';

export const ghost = 'inline-flex items-center justify-center gap-1.5 px-3 py-2 text-xs font-bold text-brand-ink bg-white border border-slate-200 rounded-lg hover:bg-slate-50 disabled:opacity-50 transition-colors cursor-pointer';

export function SaveButton({ busy, disabled, children, name }: { busy: boolean; disabled?: boolean; children: ReactNode; name?: string }) {
  return (
    <button type="submit" data-save={name} disabled={busy || disabled} className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50 cursor-pointer">
      {busy && <Loader2 size={16} className="animate-spin" />} {children}
    </button>
  );
}

export function InterestBadge({ lead }: { lead: Lead }) {
  if (!lead.interest) return null;
  return <Badge tone={INTEREST_TONE[lead.interest]} bold nowrap title={lead.score_reasons.join('. ')}>{lead.interest_label}</Badge>;
}

export function Labeled({ label, htmlFor, children }: { label: string; htmlFor?: string; children: ReactNode }) {
  return <div className="min-w-0"><label className={labelClass} htmlFor={htmlFor}>{label}</label>{children}</div>;
}

export function DateTimeFields({ day, time, onDay, onTime, min = limaDay(), name }: { day: string; time: string; onDay: (v: string) => void; onTime: (v: string) => void; min?: string; name: string }) {
  return (
    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
      <Labeled label="Día"><DateField ariaLabel={`Día de ${name}`} value={day} min={min} onChange={onDay} /></Labeled>
      <Labeled label="Hora"><TimeField ariaLabel={`Hora de ${name}`} value={time} onChange={onTime} /></Labeled>
    </div>
  );
}

export interface TaskValues { title: string; due_at: string; owner_id: string | null }

export function TaskForm({ owners, initial, busy, error, submit, onSave }: { owners: LeadOptions['owners']; initial: { title: string; day: string; time: string; owner_id: string }; busy: boolean; error: string; submit: string; onSave: (values: TaskValues) => void }) {
  const [form, setForm] = useState(initial);
  return (
    <form className="space-y-4" data-task-form onSubmit={(e) => { e.preventDefault(); onSave({ title: form.title.trim(), due_at: `${form.day}T${form.time}`, owner_id: form.owner_id || null }); }}>
      <Labeled label="Qué sigue" htmlFor="task-title"><input id="task-title" maxLength={80} value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} className={inputClass} placeholder="Ej. Llamar para confirmar la demostración" /></Labeled>
      <DateTimeFields name="la tarea" day={form.day} time={form.time} min={initial.day < limaDay() ? initial.day : limaDay()} onDay={(day) => setForm({ ...form, day })} onTime={(time) => setForm({ ...form, time })} />
      <Labeled label="Responsable"><Select ariaLabel="Responsable de la tarea" value={form.owner_id} onChange={(e) => setForm({ ...form, owner_id: String(e.target.value) })} options={owners} placeholder="Sin responsable" /></Labeled>
      <ErrorAlert message={error} />
      <SaveButton busy={busy} name="task" disabled={form.title.trim().length < 2 || !form.day || !form.time}>{submit}</SaveButton>
    </form>
  );
}

export interface LostValues { reason: string; detail: string; remind: boolean }

export function LostForm({ reasons, busy, error, onSave }: { reasons: string[]; busy: boolean; error: string; onSave: (values: LostValues) => void }) {
  const [form, setForm] = useState<LostValues>({ reason: '', detail: '', remind: false });
  return (
    <form className="space-y-4" data-lost-form onSubmit={(e) => { e.preventDefault(); onSave(form); }}>
      <Labeled label="¿Por qué se perdió?"><Select ariaLabel="Motivo" clearable={false} value={form.reason} onChange={(e) => setForm({ ...form, reason: String(e.target.value) })} options={reasons.map((reason) => ({ value: reason, label: reason }))} placeholder="Elige el motivo" /></Labeled>
      <Labeled label="Detalle (opcional)" htmlFor="lost-detail"><textarea id="lost-detail" rows={3} maxLength={500} value={form.detail} onChange={(e) => setForm({ ...form, detail: e.target.value })} className={inputClass} /></Labeled>
      <div className="flex items-center justify-between gap-3 text-sm font-semibold text-slate-700"><span>Recordarme volver a escribirle más adelante</span><Switch label="Recordarme volver a escribirle" checked={form.remind} onChange={(remind) => setForm({ ...form, remind })} /></div>
      <p className="text-xs text-slate-500">Sus tareas pendientes se cierran.</p>
      <ErrorAlert message={error} />
      <SaveButton busy={busy} name="lost" disabled={!form.reason}>Marcar como perdido</SaveButton>
    </form>
  );
}
