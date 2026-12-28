'use client';

import { Plus, X } from 'lucide-react';
import Select from '@/app/components/common/Select';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';

export const templateNameValid = (name: string) => /^[a-z0-9_]+$/.test(name.trim());

interface WhatsAppTemplateFieldsProps {
  idPrefix: string;
  template: string;
  onTemplate: (value: string) => void;
  language: string;
  onLanguage: (value: string) => void;
  params: string[];
  onParams: (value: string[]) => void;
  variables: { key: string; label: string }[];
  maxParams?: number;
  approved?: { name: string; language: string; body: string }[];
  hint: string;
  optOut?: boolean;
}

export default function WhatsAppTemplateFields({ idPrefix, template, onTemplate, language, onLanguage, params, onParams, variables, maxParams = 10, approved = [], hint, optOut = true }: WhatsAppTemplateFieldsProps) {
  const keyOf = (t: { name: string; language: string }) => `${t.name}|${t.language}`;
  const chosen = approved.find((t) => t.name === template.trim() && t.language === language.trim());

  return (
    <div className="space-y-3 rounded-2xl border border-slate-200 p-4" data-whatsapp-template>
      <div>
        <span className="block text-sm font-bold text-slate-800">Plantilla de WhatsApp</span>
        <p className="text-xs text-slate-500">{hint}</p>
      </div>
      {approved.length > 0 && (
        <div data-approved-templates>
          <span className={labelClass}>Elegir una aprobada</span>
          <Select
            ariaLabel="Plantillas aprobadas"
            placeholder="Elige la plantilla"
            options={approved.map((t) => ({ value: keyOf(t), label: `${t.name} (${t.language})` }))}
            value={chosen ? keyOf(chosen) : ''}
            onChange={(e) => {
              const next = approved.find((t) => keyOf(t) === String(e.target.value));
              if (!next) return;
              onTemplate(next.name);
              onLanguage(next.language);
            }}
          />
          {chosen?.body && <p className="mt-1.5 text-xs text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 whitespace-pre-line" data-template-body>{chosen.body}</p>}
        </div>
      )}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div className="sm:col-span-2">
          <label className={labelClass} htmlFor={`${idPrefix}-wa-template`}>Nombre de la plantilla *</label>
          <input id={`${idPrefix}-wa-template`} maxLength={512} placeholder="Ej. promo_noviembre" className={inputClass} value={template} onChange={(e) => onTemplate(e.target.value)} />
        </div>
        <div>
          <label className={labelClass} htmlFor={`${idPrefix}-wa-language`}>Idioma</label>
          <input id={`${idPrefix}-wa-language`} maxLength={15} placeholder="es" className={inputClass} value={language} onChange={(e) => onLanguage(e.target.value)} />
        </div>
      </div>
      {template.trim() !== '' && !templateNameValid(template) && (
        <p className="text-xs text-amber-800" data-template-invalid>El nombre va como en Meta: minúsculas, números y guion bajo (ej. promo_noviembre).</p>
      )}
      <div className="space-y-2">
        <span className={labelClass}>Datos de la plantilla, en orden</span>
        {params.length === 0 && <p className="text-xs text-slate-500">La plantilla no lleva datos. Si tu plantilla tiene {'{{1}}'}, {'{{2}}'}…, agrégalos aquí en el mismo orden.</p>}
        {params.map((param, index) => (
          <div key={index} className="flex items-center gap-2" data-wa-param={index + 1}>
            <span className="w-12 shrink-0 text-xs font-mono font-bold text-slate-500">{`{{${index + 1}}}`}</span>
            <div className="flex-1 min-w-0">
              <Select ariaLabel={`Dato ${index + 1} de la plantilla`} options={variables.map((v) => ({ value: v.key, label: v.label }))} value={param}
                onChange={(e) => { const value = String(e.target.value); if (!value) return; onParams(params.map((p, i) => (i === index ? value : p))); }} />
            </div>
            <button type="button" title="Quitar este dato" aria-label={`Quitar el dato ${index + 1}`} onClick={() => onParams(params.filter((_, i) => i !== index))} className="p-2 text-slate-500 hover:text-rose-600 hover:bg-slate-100 rounded-lg transition-colors">
              <X size={15} />
            </button>
          </div>
        ))}
        {params.length < maxParams && (
          <button type="button" data-action="add-wa-param" onClick={() => onParams([...params, 'Nombre'])} className="flex items-center gap-1.5 text-xs font-semibold text-brand-ink hover:underline">
            <Plus size={14} /> Agregar dato {`{{${params.length + 1}}}`}
          </button>
        )}
        {optOut && !params.includes('Baja') && <p className="text-xs text-slate-500">Si tu plantilla tiene un espacio para el enlace de baja, elige el dato «Enlace para dejar de recibir promociones».</p>}
      </div>
    </div>
  );
}
