'use client';

import { useState } from 'react';
import { UserPlus } from 'lucide-react';
import { ErrorAlert } from '@/app/components/common/Alert';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import Select from '@/app/components/common/Select';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { api } from '@/lib/axios';
import type { PlatformConversation, PlatformInboxOptions, PlatformThread } from '../platformInbox';

interface LeadDrawerProps {
  conversation: PlatformConversation;
  types: PlatformInboxOptions['business_types'];
  onClose: () => void;
  onSaved: (thread: PlatformThread) => void;
}

export default function LeadDrawer({ conversation: c, types, onClose, onSaved }: LeadDrawerProps) {
  const [values, setValues] = useState({ name: c.contact_name ?? '', phone: c.phone, email: c.email ?? '', business: '', business_type: '' });
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const set = (changes: Partial<typeof values>) => setValues((current) => ({ ...current, ...changes }));

  const save = async (event: React.FormEvent) => {
    event.preventDefault();
    try {
      setSaving(true);
      setError('');
      const filled = Object.fromEntries(Object.entries(values).map(([key, value]) => [key, value.trim() || null]));
      onSaved((await api.post<PlatformThread>(`/admin/inbox/${c.id}/lead`, filled)).data);
    } catch (err) {
      setError(apiError(err, 'No se pudo pasar al CRM.'));
      setSaving(false);
    }
  };

  return (
    <FormDrawer isOpen onClose={onClose} title="Pasar al CRM" subtitle="Crea su ficha en Interesados con esta conversación" icon={<UserPlus size={18} />}>
      <form onSubmit={save} className="space-y-4" data-lead-form>
        <div>
          <label className={labelClass} htmlFor="lead-name">Nombre *</label>
          <input id="lead-name" required minLength={2} maxLength={150} className={inputClass} value={values.name} onChange={(e) => set({ name: e.target.value })} />
        </div>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div>
            <label className={labelClass} htmlFor="lead-phone">WhatsApp</label>
            <input id="lead-phone" inputMode="tel" maxLength={30} disabled={Boolean(c.phone)} className={inputClass} value={values.phone} onChange={(e) => set({ phone: e.target.value })} />
          </div>
          <div>
            <label className={labelClass} htmlFor="lead-email">Correo</label>
            <input id="lead-email" type="email" maxLength={190} className={inputClass} value={values.email} onChange={(e) => set({ email: e.target.value })} />
          </div>
        </div>
        <div>
          <label className={labelClass} htmlFor="lead-business">Negocio</label>
          <input id="lead-business" maxLength={150} className={inputClass} value={values.business} onChange={(e) => set({ business: e.target.value })} />
        </div>
        <Select label="Rubro" placeholder="Sin elegir" value={values.business_type} options={types} onChange={(e) => set({ business_type: String(e.target.value) })} />
        <ErrorAlert message={error} />
        <DrawerFooter look="modern" onCancel={onClose} saving={saving} submitLabel="Pasar al CRM" submitData={{ 'data-save-lead': true }} />
      </form>
    </FormDrawer>
  );
}
