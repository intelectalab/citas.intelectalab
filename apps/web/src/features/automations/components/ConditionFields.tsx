'use client';

import { X } from 'lucide-react';
import Select from '@/app/components/common/Select';
import { inputClass } from '@/app/components/ui/forms/styles';
import { cleanDecimal } from '@/features/wallet/wallet';
import { conditionFor, type ConditionField, type CustomerCondition } from '../flows';

interface ConditionFieldsProps {
  index?: number;
  condition: CustomerCondition;
  fields: ConditionField[];
  onChange: (condition: CustomerCondition) => void;
  onRemove?: () => void;
}

export default function ConditionFields({ index = 0, condition, fields, onChange, onRemove }: ConditionFieldsProps) {
  const field = fields.find((f) => f.key === condition.field);
  const n = index + 1;

  return (
    <div className="flex items-start gap-2" data-condition={n}>
      <div className="grid flex-1 grid-cols-1 gap-2 sm:grid-cols-3">
        <Select ariaLabel={`Condición ${n}`} clearable={false} value={condition.field} options={fields.map((f) => ({ value: f.key, label: f.label }))}
          onChange={(e) => onChange(conditionFor(fields.find((f) => f.key === String(e.target.value))))} />
        {field?.kind !== 'boolean' && (
          <Select ariaLabel={`Comparación de la condición ${n}`} clearable={false} value={condition.op} options={(field?.ops ?? []).map((o) => ({ value: o.key, label: o.label }))}
            onChange={(e) => onChange({ ...condition, op: String(e.target.value) })} />
        )}
        {field?.kind === 'boolean' ? (
          <Select ariaLabel={`Valor de la condición ${n}`} clearable={false} value={condition.value ? 'yes' : 'no'} options={[{ value: 'yes', label: 'Sí' }, { value: 'no', label: 'No' }]}
            onChange={(e) => onChange({ ...condition, value: e.target.value === 'yes' })} />
        ) : field && field.kind !== 'number' && field.kind !== 'money' ? (
          <Select ariaLabel={`Valor de la condición ${n}`} placeholder="Elige" clearable={false} value={String(condition.value)} options={field.options.map((o) => ({ value: o.key, label: o.label }))}
            onChange={(e) => onChange({ ...condition, value: String(e.target.value) })} />
        ) : (
          <input aria-label={`Valor de la condición ${n}`} inputMode={field?.kind === 'money' ? 'decimal' : 'numeric'} placeholder="Ej. 60" className={inputClass} value={String(condition.value)}
            onChange={(e) => onChange({ ...condition, value: field?.kind === 'money' ? cleanDecimal(e.target.value) : e.target.value.replace(/\D/g, '').slice(0, 5) })} />
        )}
      </div>
      {onRemove && (
        <button type="button" aria-label={`Quitar la condición ${n}`} title="Quitar" onClick={onRemove} className="p-2 text-slate-500 rounded-lg transition-colors hover:text-rose-600 hover:bg-slate-100">
          <X size={16} />
        </button>
      )}
    </div>
  );
}
