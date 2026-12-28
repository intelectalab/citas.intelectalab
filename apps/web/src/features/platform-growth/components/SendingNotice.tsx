'use client';

import { useState } from 'react';
import { ErrorAlert } from '@/app/components/common/Alert';
import { apiError } from '@/features/appointments/appointments';
import { api } from '@/lib/axios';

export default function SendingNotice({ sending, onChanged }: { sending: boolean; onChanged: () => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  if (sending) return null;

  const turnOn = async () => {
    try {
      setBusy(true);
      setError('');
      await api.put('/admin/inbox/switches', { sending: true });
      onChanged();
    } catch (err) {
      setError(apiError(err, 'No se pudo encender.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3" data-sending-off>
        <p className="text-sm text-amber-900">Los envíos de la plataforma están apagados: puedes preparar todo, pero no sale ningún mensaje.</p>
        <button type="button" data-turn-on-sending disabled={busy} onClick={turnOn} className="rounded-xl border border-amber-300 bg-white px-3.5 py-2 text-sm font-semibold text-amber-900 hover:bg-amber-100 disabled:opacity-50">{busy ? 'Un momento...' : 'Encender los envíos'}</button>
      </div>
      <ErrorAlert message={error} />
    </div>
  );
}
