'use client';

import { useEffect, useMemo, useState } from 'react';
import { ClipboardList, PenLine, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { type RecordField, type RecordTemplate } from '../records';
import { useVocabulary } from '@/hooks/useVocabulary';
import { inkOn } from '@/lib/brand';
import SheetFields from './SheetFields';

export interface SheetDraft {
  name: string;
  fields: RecordField[];
  consent_text: string;
  require_consent: boolean;
}

interface RecordSheetEditorProps {
  template: RecordTemplate;
  color: string;
  companyName: string;
  onSaved: (template: RecordTemplate) => void;
  onDirtyChange?: (dirty: boolean) => void;
  isNew?: boolean;
  onCancel?: () => void;
  onSave?: (draft: SheetDraft) => Promise<RecordTemplate>;
  hint?: string;
}

type Draft = SheetDraft;

const toDraft = (template: RecordTemplate): Draft => ({
  name: template.name,
  fields: template.fields.map((field) => ({ ...field, options: field.options ? [...field.options] : undefined })),
  consent_text: template.consent_text ?? '',
  require_consent: template.require_consent,
});

const inlineText =
  'bg-transparent rounded-md border border-transparent hover:border-slate-200 focus:border-brand-accent focus:bg-white focus:outline-none focus:ring-2 focus:ring-brand-accent/15 transition-colors';

const tool = 'p-1 rounded-md text-slate-500 hover:text-brand-ink hover:bg-slate-100 transition-colors disabled:opacity-30 disabled:hover:bg-transparent';

export default function RecordSheetEditor({ template, color, companyName, onSaved, onDirtyChange, isNew = false, onCancel, onSave, hint }: RecordSheetEditorProps) {
  const vocab = useVocabulary();
  const [draft, setDraft] = useState<Draft>(() => toDraft(template));
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    setDraft(toDraft(template));
    setError('');
  }, [template]);

  const dirty = useMemo(() => JSON.stringify(draft) !== JSON.stringify(toDraft(template)), [draft, template]);

  useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);

  const save = async () => {
    if (!draft.name.trim()) { setError('La ficha necesita un nombre.'); return; }
    if (draft.fields.some((field) => !field.label.trim())) { setError('Hay un campo sin nombre: escríbele uno o quítalo.'); return; }

    try {
      setSaving(true);
      setError('');
      if (onSave) {
        onSaved(await onSave({ ...draft, name: draft.name.trim(), consent_text: draft.consent_text.trim(), require_consent: draft.require_consent && draft.consent_text.trim() !== '' }));
        return;
      }
      const payload = {
        name: draft.name.trim(),
        description: template.description,
        fields: draft.fields,
        consent_text: draft.consent_text.trim() || null,
        require_consent: draft.require_consent && draft.consent_text.trim() !== '',
        service_ids: template.service_ids,
        is_confidential: Boolean(template.is_confidential),
        active: template.active ?? true,
      };
      const res = isNew
        ? await api.post('/record-templates', payload)
        : await api.put(`/record-templates/${template.id}`, payload);
      onSaved(res.data);
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar la ficha.'));
    } finally {
      setSaving(false);
    }
  };

  const hasConsent = draft.consent_text !== '' || draft.require_consent;

  return (
    <div className="bg-white rounded-2xl border border-slate-200 shadow-lg" data-sheet-editor data-dirty={dirty}>
      <div className="px-6 py-5 text-white rounded-t-2xl" style={{ backgroundColor: color, color: inkOn(color) }}>
        <div className="flex items-center justify-between gap-3">
          <div className="flex items-center gap-2 text-[11px] font-semibold uppercase tracking-widest opacity-80">
            <ClipboardList size={14} /> Ficha de atención
          </div>
          <span className="px-2 py-0.5 rounded-md bg-white/15 text-[10px] font-semibold">Edítala aquí mismo</span>
        </div>
        <input
          type="text"
          data-sheet-name
          aria-label="Nombre de la ficha"
          maxLength={150}
          value={draft.name}
          onChange={(e) => setDraft((current) => ({ ...current, name: e.target.value }))}
          className="w-full mt-1 -mx-1.5 px-1.5 py-0.5 text-lg font-black tracking-tight bg-transparent rounded-md border border-transparent hover:border-white/30 focus:border-white/60 focus:bg-white/10 focus:outline-none placeholder:text-white/50"
          placeholder="Nombre de la ficha"
        />
        <p className="text-xs opacity-80 mt-0.5">{companyName}</p>
      </div>

      <div className="grid grid-cols-3 gap-3 px-6 py-4 bg-slate-50 border-b border-slate-200">
        {[vocab.client, 'Servicio', 'Fecha'].map((label) => (
          <div key={label}>
            <span className="block text-[10px] font-bold uppercase tracking-wider text-slate-500">{label}</span>
            <span className="block h-5 border-b border-dashed border-slate-300" />
          </div>
        ))}
      </div>

      <div className="px-6 py-5">
        <SheetFields fields={draft.fields} onChange={(fields) => setDraft((current) => ({ ...current, fields }))} />
      </div>

      {hasConsent ? (
        <div className="mx-6 mb-6 rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-3" data-consent>
          <div className="flex items-center justify-between gap-2">
            <span className="text-[10px] font-bold uppercase tracking-wider text-slate-500">Consentimiento informado</span>
            <div className="flex items-center gap-1.5">
              <button
                type="button"
                data-consent-required
                aria-pressed={draft.require_consent}
                onClick={() => setDraft((current) => ({ ...current, require_consent: !current.require_consent }))}
                className={`px-2 py-0.5 rounded-md text-[10px] font-semibold transition-colors ${draft.require_consent ? 'bg-rose-50 text-rose-600' : 'bg-slate-200 text-slate-600 hover:bg-slate-300'}`}
              >
                {draft.require_consent ? 'Obligatorio' : 'Opcional'}
              </button>
              <button type="button" data-consent-remove title="Quitar el consentimiento" onClick={() => setDraft((current) => ({ ...current, consent_text: '', require_consent: false }))} className={`${tool} hover:text-red-600 hover:bg-red-50`}>
                <Trash2 size={13} />
              </button>
            </div>
          </div>
          <textarea
            rows={3}
            data-consent-text
            aria-label="Texto del consentimiento"
            maxLength={5000}
            value={draft.consent_text}
            onChange={(e) => setDraft((current) => ({ ...current, consent_text: e.target.value }))}
            placeholder="Escribe lo que el cliente acepta antes de la atención."
            className={`${inlineText} w-full px-2 py-1.5 -mx-2 text-xs text-slate-600 leading-relaxed resize-y`}
          />
          <div className="flex items-end gap-2 pt-1">
            <PenLine size={14} className="text-slate-500 mb-0.5" />
            <span className="flex-1 border-b border-slate-400" />
            <span className="text-[10px] text-slate-500">Firma del cliente</span>
          </div>
        </div>
      ) : (
        <div className="mx-6 mb-6">
          <button type="button" data-action="add-consent" onClick={() => setDraft((current) => ({ ...current, require_consent: true }))} className="w-full flex items-center justify-center gap-1.5 py-2.5 rounded-xl border border-dashed border-slate-300 text-xs font-semibold text-slate-500 hover:border-brand-accent hover:text-brand-accent transition-colors">
            <PenLine size={13} /> Agregar consentimiento informado
          </button>
        </div>
      )}

      <div className={`px-6 py-3 border-t rounded-b-2xl flex flex-wrap items-center justify-between gap-3 sticky bottom-0 transition-colors ${dirty ? 'bg-amber-50 border-amber-200' : 'bg-white border-slate-100'}`} data-sheet-bar>
        <span role={error ? 'alert' : undefined} className={`text-xs font-medium ${error ? 'text-red-600' : dirty ? 'text-amber-800' : 'text-slate-500'}`} data-sheet-status>
          {error || (isNew
            ? 'Ficha nueva: ponle nombre, agrega sus campos y créala. Luego elige qué servicios la usan con el lápiz.'
            : dirty
            ? (hint ?? 'Tienes cambios sin guardar. Las fichas ya llenadas no cambian.')
            : `${draft.fields.length} campos · ${draft.fields.filter((field) => field.required).length} obligatorios · Haz clic en cualquier texto para cambiarlo`)}
        </span>
        {(dirty || isNew) && (
          <div className="flex items-center gap-2 shrink-0">
            <button type="button" data-action="discard" disabled={saving} onClick={() => { if (isNew) { onCancel?.(); return; } setDraft(toDraft(template)); setError(''); }} className="px-3 py-2 text-xs font-medium border border-slate-200 bg-white rounded-lg text-slate-600 hover:bg-slate-50 transition-colors disabled:opacity-50">
              {isNew ? 'Cancelar' : 'Descartar'}
            </button>
            <button type="button" data-action="save-sheet" disabled={saving} onClick={save} className="px-4 py-2 text-xs font-bold bg-brand text-white rounded-lg hover:bg-brand-hover shadow-sm transition-colors disabled:opacity-50">
              {saving ? 'Guardando...' : isNew ? 'Crear ficha' : 'Guardar ficha'}
            </button>
          </div>
        )}
      </div>
    </div>
  );
}
