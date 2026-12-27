'use client';

import { useState, type FormEvent } from 'react';
import { Target } from 'lucide-react';
import { api } from '@/lib/axios';
import { currencySymbol, formatMoney } from '@/lib/currency';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import type { HomeGrowth } from './shared';

export default function GoalDrawer({ goal, currency, onClose, onSaved }: { goal: NonNullable<HomeGrowth['goal']>; currency: string; onClose: () => void; onSaved: () => void }) {
  const [amount, setAmount] = useState(goal.amount ? String(Number(goal.amount)) : '');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const save = async (event: FormEvent) => {
    event.preventDefault();
    setSaving(true);
    setError('');
    try {
      await api.put('/home/goal', { month: goal.month, amount: amount.trim().replace(',', '.') });
      onSaved();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar la meta.'));
      setSaving(false);
    }
  };

  return (
    <FormDrawer isOpen onClose={onClose} title="Meta del mes" subtitle="Lo que quieres vender este mes. La puedes cambiar cuando quieras." icon={<Target size={18} />}>
      <form onSubmit={save} className="space-y-5" data-goal-form>
        {error && <ErrorAlert message={error} />}
        <div>
          <label htmlFor="home-goal" className={labelClass}>¿Cuánto quieres vender? ({currencySymbol(currency)})</label>
          <input id="home-goal" name="amount" inputMode="decimal" required autoFocus value={amount} onChange={(event) => setAmount(event.target.value.replace(/[^\d.,]/g, ''))} className={inputClass} placeholder="Ej. 12000" />
          {goal.last_amount && (
            <button type="button" onClick={() => setAmount(String(Number(goal.last_amount)))} className="mt-2 text-sm font-semibold text-brand-accent hover:text-brand-ink cursor-pointer">
              Usar la del mes pasado: {formatMoney(goal.last_amount, currency)}
            </button>
          )}
        </div>
        <p className="text-sm text-slate-600">Se compara con lo que cobraste este mes, ya sin las devoluciones.</p>
        <DrawerFooter onCancel={onClose} saving={saving} submitLabel="Guardar la meta" />
      </form>
    </FormDrawer>
  );
}
