'use client';

import { useState } from 'react';
import { ArrowDown, ArrowUp, GripVertical, Plus, Trash2, X } from 'lucide-react';
import Select from '@/app/components/common/Select';
import { FieldPreview } from '@/features/business-types/components/RecordPreview';
import { FIELD_TYPES, NEW_FIELD, type RecordField } from '../records';

interface SheetFieldsProps {
  fields: RecordField[];
  onChange: (fields: RecordField[]) => void;
}

const inlineText =
  'bg-transparent rounded-md border border-transparent hover:border-slate-200 focus:border-brand-accent focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-accent/15 transition-colors';
const DECIMALS = [
  { value: '', label: 'Decimales libres' },
  { value: '1', label: 'Sin decimales' },
  { value: '0.1', label: '1 decimal' },
  { value: '0.01', label: '2 decimales' },
];

const tool = 'p-1 rounded-md text-slate-500 hover:text-brand-ink hover:bg-slate-100 transition-colors disabled:opacity-30 disabled:hover:bg-transparent';

export default function SheetFields({ fields, onChange }: SheetFieldsProps) {
  const [adding, setAdding] = useState(false);
  const [dragFrom, setDragFrom] = useState<number | null>(null);
  const [dragOver, setDragOver] = useState<number | null>(null);

  const setField = (index: number, patch: Partial<RecordField>) =>
    onChange(fields.map((field, i) => (i === index ? { ...field, ...patch } : field)));

  const moveField = (index: number, direction: -1 | 1) => {
    const target = index + direction;
    if (target < 0 || target >= fields.length) return;
    const next = [...fields];
    [next[index], next[target]] = [next[target], next[index]];
    onChange(next);
  };

  const dropField = (target: number) => {
    if (dragFrom !== null && dragFrom !== target) {
      const next = [...fields];
      const [moved] = next.splice(dragFrom, 1);
      next.splice(target, 0, moved);
      onChange(next);
    }
    setDragFrom(null);
    setDragOver(null);
  };

  const removeField = (index: number) => onChange(fields.filter((_, i) => i !== index));

  const addField = (type: string) => {
    onChange([...fields, { ...NEW_FIELD, type, ...(['select', 'multiselect'].includes(type) ? { options: ['Opción 1', 'Opción 2'] } : {}) }]);
    setAdding(false);
  };

  const setOption = (index: number, option: number, value: string) =>
    setField(index, { options: (fields[index].options ?? []).map((item, i) => (i === option ? value : item)) });

  return (
    <div className="space-y-3" data-sheet-fields>
      {fields.length === 0 && <p className="text-xs text-slate-500 italic">La ficha aún no tiene campos. Agrega el primero abajo.</p>}

      {fields.map((field, index) => {
        const hasOptions = ['select', 'multiselect'].includes(field.type);

        return (
          <div
            key={field.key || `nuevo-${index}`}
            data-sheet-field={index}
            data-drag-over={dragOver === index && dragFrom !== index ? 'true' : undefined}
            onDragOver={(e) => { if (dragFrom === null) return; e.preventDefault(); if (dragOver !== index) setDragOver(index); }}
            onDrop={(e) => { e.preventDefault(); dropField(index); }}
            className={`group/field rounded-xl border ${dragOver === index && dragFrom !== null && dragFrom !== index ? 'border-brand-accent bg-slate-50' : 'border-transparent hover:border-slate-200'} ${dragFrom === index ? 'opacity-50' : ''} focus-within:border-brand-accent/40 focus-within:bg-slate-50/50 px-3 py-2.5 -mx-3 space-y-2 transition-colors`}
          >
            <div className="flex items-center gap-1.5">
              <span
                draggable
                data-field-drag
                title="Arrastra para cambiar el orden"
                onDragStart={(e) => {
                  setDragFrom(index);
                  e.dataTransfer.effectAllowed = 'move';
                  e.dataTransfer.setData('text/plain', String(index));
                  const row = e.currentTarget.closest('[data-sheet-field]');
                  if (row) e.dataTransfer.setDragImage(row, 16, 16);
                }}
                onDragEnd={() => { setDragFrom(null); setDragOver(null); }}
                className="shrink-0 -ml-1 cursor-grab active:cursor-grabbing text-slate-500 hover:text-brand-ink"
              >
                <GripVertical size={13} />
              </span>
              <span className="text-[10px] font-mono text-slate-500 shrink-0">{String(index + 1).padStart(2, '0')}</span>
              <input
                type="text"
                data-field-label
                aria-label={`Nombre del campo ${index + 1}`}
                maxLength={150}
                value={field.label}
                onChange={(e) => setField(index, { label: e.target.value })}
                placeholder="Nombre del campo"
                className={`${inlineText} flex-1 min-w-0 px-1.5 py-0.5 text-xs font-semibold text-slate-700 placeholder:font-normal placeholder:italic placeholder:text-slate-400`}
              />
              <button
                type="button"
                data-field-required
                aria-pressed={Boolean(field.required)}
                title={field.required ? 'Obligatorio: clic para hacerlo opcional' : 'Opcional: clic para hacerlo obligatorio'}
                onClick={() => setField(index, { required: !field.required })}
                className={`px-2 py-0.5 rounded-md text-[10px] font-semibold border transition-colors shrink-0 ${
                  field.required ? 'bg-rose-50 border-rose-100 text-rose-600' : 'bg-white border-slate-200 text-slate-500 hover:text-slate-600'
                }`}
              >
                {field.required ? 'Obligatorio' : 'Opcional'}
              </button>
              <button
                type="button"
                data-field-customer
                aria-pressed={Boolean(field.for_customer)}
                title={field.for_customer ? 'El cliente lo ve en su portal cuando se firma la ficha: clic para que no lo vea' : 'Solo lo ve el equipo: clic para que el cliente lo vea en su portal, como unas indicaciones'}
                onClick={() => setField(index, { for_customer: !field.for_customer })}
                className={`px-2 py-0.5 rounded-md text-[10px] font-semibold border transition-colors shrink-0 ${
                  field.for_customer ? 'bg-emerald-50 border-emerald-100 text-emerald-700' : 'bg-white border-slate-200 text-slate-500 hover:text-slate-600'
                }`}
              >
                {field.for_customer ? 'Lo ve el cliente' : 'Solo el equipo'}
              </button>
              <div data-field-type={field.type} className="shrink-0 bg-slate-100 rounded-md">
                <Select
                  variant="chip"
                  align="right"
                  ariaLabel={`Tipo del campo ${index + 1}`}
                  clearable={false}
                  value={field.type}
                  onChange={(e) => {
                    const type = String(e.target.value);
                    setField(index, { type, ...(['select', 'multiselect'].includes(type) && !(field.options ?? []).length ? { options: ['Opción 1', 'Opción 2'] } : {}) });
                  }}
                  options={FIELD_TYPES}
                />
              </div>
              <div className="flex items-center shrink-0 opacity-40 group-hover/field:opacity-100 group-focus-within/field:opacity-100 transition-opacity">
                <button type="button" data-field-up title="Subir" disabled={index === 0} onClick={() => moveField(index, -1)} className={tool}><ArrowUp size={13} /></button>
                <button type="button" data-field-down title="Bajar" disabled={index === fields.length - 1} onClick={() => moveField(index, 1)} className={tool}><ArrowDown size={13} /></button>
                <button type="button" data-field-remove title="Quitar este campo" onClick={() => removeField(index)} className={`${tool} hover:text-red-600 hover:bg-red-50`}><Trash2 size={13} /></button>
              </div>
            </div>

            {hasOptions ? (
              <div className="flex flex-wrap items-center gap-1.5 pl-5" data-field-options>
                {(field.options ?? []).map((option, optionIndex) => (
                  <span key={optionIndex} className="inline-flex items-center gap-1 pl-2 pr-1 py-0.5 rounded-lg border border-slate-200 bg-white">
                    <span className={`w-3 h-3 border border-slate-300 bg-white shrink-0 ${field.type === 'select' ? 'rounded-full' : 'rounded-sm'}`} />
                    <input
                      type="text"
                      aria-label={`Opción ${optionIndex + 1}`}
                      value={option}
                      size={Math.max(4, option.length)}
                      onChange={(e) => setOption(index, optionIndex, e.target.value)}
                      className="bg-transparent text-xs text-slate-600 focus:outline-none focus:text-slate-900 min-w-0"
                    />
                    <button type="button" title="Quitar opción" onClick={() => setField(index, { options: (field.options ?? []).filter((_, i) => i !== optionIndex) })} className="p-0.5 rounded text-slate-300 hover:text-red-600">
                      <X size={11} />
                    </button>
                  </span>
                ))}
                <button type="button" data-option-add onClick={() => setField(index, { options: [...(field.options ?? []), `Opción ${(field.options ?? []).length + 1}`] })} className="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-dashed border-slate-300 text-[11px] font-semibold text-brand-accent hover:border-brand-accent transition-colors">
                  <Plus size={11} /> opción
                </button>
              </div>
            ) : (
              <div className="pl-5 pointer-events-none select-none"><FieldPreview field={field} /></div>
            )}

            {['text', 'textarea'].includes(field.type) && (
              <label className="flex items-center gap-2 pl-5 text-[11px] text-slate-500">
                Texto de ayuda
                <input
                  type="text"
                  maxLength={150}
                  data-field-placeholder
                  value={field.placeholder ?? ''}
                  onChange={(e) => setField(index, { placeholder: e.target.value })}
                  placeholder="Ej.: 120/80"
                  className="flex-1 min-w-0 text-xs text-slate-700 border border-slate-200 rounded-md px-2 py-0.5 focus:outline-none focus:border-brand-accent"
                />
              </label>
            )}

            {field.type === 'number' && (
              <div className="flex items-center gap-2 pl-5 text-[11px] text-slate-500" data-field-decimals={field.step ?? ''}>
                Decimales
                <div className="bg-slate-100 rounded-md">
                  <Select
                    variant="chip"
                    ariaLabel={`Decimales del campo ${index + 1}`}
                    clearable={false}
                    value={field.step === undefined || field.step === null ? '' : String(field.step)}
                    onChange={(e) => setField(index, { step: e.target.value === '' ? undefined : Number(e.target.value) })}
                    options={DECIMALS}
                  />
                </div>
              </div>
            )}

            {field.type === 'next_control' && (
              <label className="flex items-center gap-2 pl-5 text-[11px] text-slate-500">
                Sugerir el control en
                <input
                  type="number"
                  min={1}
                  max={3650}
                  data-field-days
                  value={field.days ?? ''}
                  onChange={(e) => setField(index, { days: e.target.value === '' ? '' : Number(e.target.value) })}
                  className="w-16 text-xs text-slate-700 border border-slate-200 rounded-md px-2 py-0.5 focus:outline-none focus:border-brand-accent"
                />
                días
              </label>
            )}
          </div>
        );
      })}

      {adding ? (
        <div className="rounded-xl border border-dashed border-brand-accent/50 bg-slate-50/60 p-3 space-y-2" data-add-types>
          <div className="flex items-center justify-between">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">¿Qué tipo de campo?</span>
            <button type="button" onClick={() => setAdding(false)} className={tool} title="Cancelar"><X size={13} /></button>
          </div>
          <div className="flex flex-wrap gap-1.5">
            {FIELD_TYPES.map((type) => (
              <button key={type.value} type="button" data-add-type={type.value} onClick={() => addField(type.value)} className="px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-xs font-medium text-slate-700 hover:border-brand-accent hover:text-brand-ink transition-colors">
                {type.label}
              </button>
            ))}
          </div>
        </div>
      ) : (
        <button type="button" data-action="add-field" onClick={() => setAdding(true)} className="w-full flex items-center justify-center gap-1.5 py-2.5 rounded-xl border border-dashed border-slate-300 text-xs font-semibold text-brand-accent hover:border-brand-accent hover:bg-slate-50 transition-colors">
          <Plus size={14} /> Agregar campo
        </button>
      )}
    </div>
  );
}
