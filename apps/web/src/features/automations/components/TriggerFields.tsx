'use client';

import { Check } from 'lucide-react';
import OptionCard from '@/app/components/common/OptionCard';
import Select from '@/app/components/common/Select';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { defaultConfig, type FlowConfig, type FlowOptions } from '../flows';

interface TriggerFieldsProps {
  options: FlowOptions;
  trigger: string;
  config: FlowConfig;
  onTrigger: (key: string, config: FlowConfig) => void;
  onConfig: (config: FlowConfig) => void;
  columns?: string;
}

export default function TriggerFields({ options, trigger, config, onTrigger, onConfig, columns = 'sm:grid-cols-2' }: TriggerFieldsProps) {
  const current = options.triggers.find((t) => t.key === trigger);
  const services = config.service_ids ?? [];
  const field = current?.field;

  return (
    <div className="space-y-5">
      <div role="radiogroup" aria-label="Empieza cuando" className={`grid grid-cols-1 gap-3 ${columns}`}>
        {options.triggers.map((t) => (
          <OptionCard key={t.key} type="button" role="radio" aria-checked={t.key === trigger} selected={t.key === trigger} data-trigger={t.key} onClick={() => t.key !== trigger && onTrigger(t.key, defaultConfig(t))}
            className="rounded-2xl border p-4 text-left transition-colors">
            <span className="block text-sm font-bold text-slate-800">{t.label}</span>
            <span className="mt-1 block text-xs text-slate-600">{t.when}</span>
          </OptionCard>
        ))}
      </div>

      {field && (
        <div>
          <label className={labelClass} htmlFor="flow-trigger-value">{field.label}</label>
          <div className="flex items-center gap-2">
            <input id="flow-trigger-value" inputMode="numeric" className={`${inputClass} w-24`} value={config[field.key] ?? ''}
              onChange={(e) => { const text = e.target.value.replace(/\D/g, '').slice(0, 4); onConfig({ ...config, [field.key]: text === '' ? undefined : Number(text) }); }} />
            {field.unit && (
              <div className="w-36">
                <Select ariaLabel="Unidad" clearable={false} value={config.unit ?? 'days'} options={[{ value: 'hours', label: 'horas' }, { value: 'days', label: 'días' }]}
                  onChange={(e) => onConfig({ ...config, unit: e.target.value === 'hours' ? 'hours' : 'days' })} />
              </div>
            )}
          </div>
          <p className="mt-1 text-xs text-slate-500">De {field.min} a {field.max}.</p>
        </div>
      )}

      {current?.needs === 'services' && (
        <div>
          <span className={labelClass}>Servicios</span>
          <div className="flex flex-wrap gap-2">
            {options.services.map((s) => {
              const on = services.includes(s.id);
              return (
                <button key={s.id} type="button" aria-pressed={on} onClick={() => onConfig({ ...config, service_ids: on ? services.filter((id) => id !== s.id) : [...services, s.id] })}
                  className={`inline-flex items-center gap-1.5 rounded-xl border px-3 py-2 text-xs font-semibold transition-colors ${on ? 'border-brand bg-brand-soft/15 text-brand-ink' : 'border-slate-200 text-slate-600 hover:bg-slate-50'}`}>
                  {on && <Check size={14} />} {s.name}
                </button>
              );
            })}
          </div>
          {options.services.length === 0 && <p className="text-xs text-slate-500">Aún no tienes servicios registrados.</p>}
        </div>
      )}

      {current?.needs === 'tag' && (
        <div>
          <span className={labelClass}>Etiqueta</span>
          <Select ariaLabel="Etiqueta" placeholder="Elige la etiqueta" clearable={false} value={config.tag_id ?? ''} options={options.tags.map((t) => ({ value: t.id, label: t.name }))} onChange={(e) => onConfig({ ...config, tag_id: String(e.target.value) })} />
          {options.tags.length === 0 && <p className="mt-1 text-xs text-slate-500">Aún no tienes etiquetas. Se crean desde la lista de clientes.</p>}
        </div>
      )}
    </div>
  );
}
