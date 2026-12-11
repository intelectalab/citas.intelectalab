'use client';

import { useEffect, useState } from 'react';
import { useRouter } from 'next/navigation';
import { Mail } from 'lucide-react';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Button from '@/app/components/common/Button';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import CustomerPicker, { type PickedCustomer } from '@/features/customers/components/CustomerPicker';
import type { WhatsAppThread } from '../messages';

export default function NewEmailDrawer({ isOpen, onClose }: { isOpen: boolean; onClose: () => void }) {
  const router = useRouter();
  const [customer, setCustomer] = useState<PickedCustomer | null>(null);
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!isOpen) return;
    setCustomer(null);
    setSubject('');
    setBody('');
    setError('');
  }, [isOpen]);

  const send = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!customer) { setError('Elige a quién le escribes.'); return; }
    try {
      setSaving(true);
      setError('');
      const res = await api.post<WhatsAppThread>('/whatsapp/email', { customer_id: customer.id, subject, body });
      onClose();
      router.push(`/messages/whatsapp/${res.data.conversation.id}`);
    } catch (err) {
      setError(apiError(err, 'No se pudo enviar el correo.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <FormDrawer isOpen={isOpen} onClose={onClose} title="Escribir un correo" subtitle="Sale desde el correo de tu empresa" icon={<Mail size={18} />}>
      <form onSubmit={send} className="space-y-5" data-new-email>
        {error && <ErrorAlert message={error} />}
        <div>
          <span className={labelClass}>Para</span>
          <CustomerPicker value={customer} onChange={setCustomer} />
        </div>
        <div>
          <label className={labelClass} htmlFor="new-email-subject">Asunto</label>
          <input id="new-email-subject" type="text" maxLength={200} className={inputClass} value={subject} onChange={(e) => setSubject(e.target.value)} placeholder="Ej.: Tu próxima cita" />
        </div>
        <div>
          <label className={labelClass} htmlFor="new-email-body">Mensaje</label>
          <textarea id="new-email-body" rows={7} maxLength={4000} className={inputClass} value={body} onChange={(e) => setBody(e.target.value)} />
        </div>
        <div className="flex justify-end gap-2 pt-2">
          <Button type="button" variant="secondary" onClick={onClose}>Cancelar</Button>
          <Button type="submit" variant="primary" disabled={saving || !subject.trim() || !body.trim()}>{saving ? 'Enviando...' : 'Enviar correo'}</Button>
        </div>
      </form>
    </FormDrawer>
  );
}
