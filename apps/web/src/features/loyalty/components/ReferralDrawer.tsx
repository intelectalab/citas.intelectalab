'use client';

import { useEffect, useState } from 'react';
import { UserPlus } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import Select from '@/app/components/common/Select';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { money } from '@/features/sales/sales';
import { useVocabulary } from '@/hooks/useVocabulary';
import type { LoyaltyBoardData, LoyaltyCustomerRow, LoyaltyRules } from '../loyalty';

interface Props {
  isOpen: boolean;
  onClose: () => void;
  customers: LoyaltyCustomerRow[];
  rules: LoyaltyRules;
  currency: string;
  onSaved: (data: LoyaltyBoardData, notice: string) => void;
}

export default function ReferralDrawer({ isOpen, onClose, customers, rules, currency, onSaved }: Props) {
  const vocab = useVocabulary();
  const one = vocab.client.toLowerCase();
  const many = vocab.clients.toLowerCase();
  const theOne = `${vocab.pick('client', 'el', 'la')} ${one}`;
  const [referrerId, setReferrerId] = useState('');
  const [referredId, setReferredId] = useState('');
  const [bonus, setBonus] = useState('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!isOpen) return;
    setReferrerId('');
    setReferredId('');
    setBonus(String(rules.referral_bonus));
    setError('');
  }, [isOpen, rules.referral_bonus]);

  const options = customers.map((c) => ({
    value: c.id,
    label: `${c.name}${c.document_number ? ` · ${c.document_number}` : ''}`,
  }));
  const bonusPoints = Math.max(0, Number(bonus || 0));

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (referrerId && referrerId === referredId) {
      setError(`Elige dos ${many} ${vocab.pick('client', 'distintos', 'distintas')}.`);
      return;
    }
    try {
      setSaving(true);
      setError('');
      const res = await api.post<LoyaltyBoardData>('/loyalty/referrals', {
        referrer_id: referrerId,
        referred_id: referredId,
        bonus_points: bonusPoints,
      });
      const credited = String(res.headers?.['x-referral-credited'] ?? '0') === '1';
      onSaved(
        res.data,
        credited
          ? 'Referido registrado. El bono ya se sumó a los puntos de quien lo recomendó.'
          : 'Referido registrado. El bono se sumará cuando complete su primera atención.',
      );
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudo registrar el referido.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title="Registrar referido"
      subtitle={`Quien recomienda recibe puntos de bono cuando ${theOne} ${vocab.pick('client', 'nuevo', 'nueva')} completa su primera atención.`}
      icon={<UserPlus size={20} />}
    >
      <form id="referral-form" onSubmit={handleSubmit} className="space-y-4">
        <ErrorAlert message={error} />

        <Select
          label={`${vocab.client} que recomendó *`}
          value={referrerId}
          onChange={(e) => setReferrerId(String(e.target.value))}
          options={options}
          placeholder={`Elige ${vocab.pick('client', 'al', 'a la')} ${one}`}
        />

        <Select
          label={`${vocab.client} que llegó ${vocab.pick('client', 'recomendado', 'recomendada')} *`}
          value={referredId}
          onChange={(e) => setReferredId(String(e.target.value))}
          options={options.filter((o) => o.value !== referrerId)}
          placeholder={`Elige ${vocab.pick('client', 'al', 'a la')} ${one}`}
        />

        <div className="grid grid-cols-2 gap-3">
          <div>
            <label className={labelClass} htmlFor="referral-bonus">Puntos de bono *</label>
            <input
              id="referral-bonus"
              inputMode="numeric"
              required
              value={bonus}
              onChange={(e) => setBonus(e.target.value.replace(/\D/g, '').slice(0, 6))}
              className={inputClass}
            />
          </div>
          <div className="rounded-xl bg-slate-50 border border-slate-200/80 px-3.5 py-2.5 flex flex-col justify-center">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Equivale a</span>
            <span className="text-sm font-black text-brand-ink mt-0.5">{money(bonusPoints * rules.point_value, currency)}</span>
          </div>
        </div>

        <p className="text-xs text-slate-500">
          Si {theOne} {vocab.pick('client', 'recomendado', 'recomendada')} ya fue {vocab.pick('client', 'atendido', 'atendida')}, el bono se suma al guardar. Cada {one} solo puede tener a una persona que {vocab.pick('client', 'lo', 'la')} recomendó.
        </p>

        <DrawerFooter look="modern" onCancel={onClose} saving={saving} disabled={!referrerId || !referredId} submitLabel="Registrar referido" />
      </form>
    </FormDrawer>
  );
}
