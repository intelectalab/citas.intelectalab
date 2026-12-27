'use client';

import { useState } from 'react';
import { Loader2 } from 'lucide-react';
import type { SitioSchemas } from '@/types/panel';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { ErrorAlert } from '@/app/components/common/Alert';
import { apiError } from '@/features/appointments/appointments';
import { TextInput, primaryButton } from './siteForm';

type Row = SitioSchemas['RubroPageRow'];

export default function RubroSignDrawer({ row, onClose, onSaved }: { row: Row; onClose: () => void; onSaved: (row: Row) => void }) {
  const [tagline, setTagline] = useState(row.tagline ?? '');
  const [own, setOwn] = useState(row.own_name ?? '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const save = async (event: React.FormEvent) => {
    event.preventDefault();
    try {
      setBusy(true);
      setError('');
      onSaved((await api.put<SitioSchemas['RubroSignSaved']>(`/admin/web/rubros/${row.slug}/sign`, { tagline, own_name: own })).data.rubro);
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar el letrero.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <FormDrawer isOpen onClose={onClose} title={`Letrero de ${row.name}`} subtitle="Lo que se lee sobre la foto en la portada y en Rubros">
      <form onSubmit={save} className="space-y-4" data-rubro-sign-form>
        <TextInput label="Frase corta" value={tagline} onChange={setTagline} max={45} hint="Lo que más le duele a ese negocio" />
        <TextInput label="Cómo se nombra su negocio" value={own} onChange={setOwn} max={80} hint="Ej. tu barbería. Sirve para «Elige el plan para tu barbería»" />
        <ErrorAlert message={error} />
        <button type="submit" disabled={busy} className={`${primaryButton} w-full`}>{busy && <Loader2 size={16} className="animate-spin" />} Guardar letrero</button>
      </form>
    </FormDrawer>
  );
}
