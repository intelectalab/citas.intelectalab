'use client';

import { useState } from 'react';
import { History } from 'lucide-react';
import Button from '@/app/components/common/Button';
import { ErrorAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { restoreBackup, stampOf, type BackupOptions, type BackupRow } from '../backups';

interface Props {
  backup: BackupRow | null;
  base: string;
  expectedName: string;
  nameLabel: string;
  options?: BackupOptions;
  subject?: string;
  warning?: (stamp: string) => string;
  onClose: () => void;
  onRestoring: (backup: BackupRow) => void;
}

export default function RestorePanel({ backup, base, expectedName, nameLabel, options, subject = 'Tu empresa', warning, onClose, onRestoring }: Props) {
  const [name, setName] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const close = () => {
    setName('');
    setPassword('');
    setError('');
    onClose();
  };

  const matches = expectedName !== '' && name.trim() === expectedName;

  const submit = async () => {
    if (!backup || busy) return;
    try {
      setBusy(true);
      setError('');
      const row = await restoreBackup(base, backup.id, name.trim(), password, options);
      setName('');
      setPassword('');
      onRestoring(row);
    } catch (err) {
      setError(apiError(err, 'No se pudo empezar la restauración.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <FormDrawer isOpen={!!backup} onClose={close} title="Restaurar este respaldo" subtitle={backup ? stampOf(backup.created_at) : ''} icon={<History size={18} />}>
      {backup && (
        <form
          className="space-y-5"
          data-restore-panel
          onSubmit={(event) => {
            event.preventDefault();
            void submit();
          }}
        >
          <p className="text-sm text-slate-700 bg-amber-50 border border-amber-100 rounded-lg px-3 py-2.5" data-restore-warning>
            {warning ? warning(stampOf(backup.created_at)) : `${subject} volverá a como estaba el ${stampOf(backup.created_at)}. Se perderá lo que se hizo después: citas, ventas, clientes y cambios. Antes guardaremos un respaldo de cómo está ahora. Las ventas con boleta o pago se conservan.`}
          </p>

          <ErrorAlert message={error} />

          <div>
            <label htmlFor="restore-name" className={labelClass}>{nameLabel}</label>
            <input id="restore-name" value={name} onChange={(e) => setName(e.target.value)} autoComplete="off" placeholder={expectedName} className={inputClass} data-restore-name />
            <p className="text-xs text-slate-500 mt-1">Escríbelo igual que aparece: {expectedName}</p>
          </div>

          <div>
            <label htmlFor="restore-password" className={labelClass}>Tu contraseña</label>
            <input id="restore-password" type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="current-password" className={inputClass} data-restore-password />
          </div>

          <div className="flex justify-end gap-3 pt-2">
            <Button type="button" variant="secondary" onClick={close}>Cancelar</Button>
            <Button type="submit" variant="primary" disabled={!matches || password === '' || busy} data-restore-confirm>
              {busy ? 'Restaurando…' : 'Restaurar'}
            </Button>
          </div>
        </form>
      )}
    </FormDrawer>
  );
}
