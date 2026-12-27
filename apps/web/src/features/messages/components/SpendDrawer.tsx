'use client';

import { useEffect, useState } from 'react';
import { Coins } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import Select from '@/app/components/common/Select';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { currencySymbol } from '@/lib/currency';
import { apiError } from '@/features/appointments/appointments';
import { cleanAmount } from '@/features/sales/sales';
import type { InboxSources } from '../messages';

export const monthName = (month: string) => {
  const text = new Date(`${month}-15T12:00:00`).toLocaleDateString('es-PE', { month: 'long', year: 'numeric' });
  return text.charAt(0).toUpperCase() + text.slice(1);
};

export default function SpendDrawer({ isOpen, report, onClose, onSaved }: { isOpen: boolean; report: InboxSources; onClose: () => void; onSaved: () => void }) {
  const [month, setMonth] = useState('');
  const [amounts, setAmounts] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!isOpen) return;
    setMonth(report.months.at(-1) ?? '');
    setError('');
  }, [isOpen, report.months]);

  useEffect(() => { if (isOpen) setAmounts({ ...(report.spend[month] ?? {}) }); }, [isOpen, month, report.spend]);

  const save = async (event: React.FormEvent) => {
    event.preventDefault();
    const before = report.spend[month] ?? {};
    const changed = report.sources.filter((s) => (amounts[s.source] ?? '').trim() !== (before[s.source] ?? ''));
    try {
      setSaving(true);
      setError('');
      for (const { source } of changed) {
        await api.put('/inbox/spend', { source, month, amount: (amounts[source] ?? '').trim().replace(/\.$/, '') || null });
      }
      onSaved();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar lo invertido.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <FormDrawer isOpen={isOpen} onClose={onClose} title="Lo que invertiste" subtitle="Sirve para saber cuánto te cuesta cada visita" icon={<Coins size={18} />}>
      <form onSubmit={save} className="space-y-5" data-spend-form>
        <ErrorAlert message={error} />
        <Select label="Mes" clearable={false} value={month} options={report.months.map((value) => ({ value, label: monthName(value) }))} onChange={(e) => setMonth(String(e.target.value))} />
        {report.sources.map((source) => (
          <div key={source.source}>
            <label className={labelClass} htmlFor={`spend-${source.source}`}>{source.label} ({currencySymbol(report.currency)})</label>
            <input id={`spend-${source.source}`} type="text" inputMode="decimal" placeholder="Sin inversión" className={inputClass} value={amounts[source.source] ?? ''} onChange={(e) => setAmounts({ ...amounts, [source.source]: cleanAmount(e.target.value) })} />
          </div>
        ))}
        <DrawerFooter look="modern" onCancel={onClose} saving={saving} submitLabel="Guardar" />
      </form>
    </FormDrawer>
  );
}
