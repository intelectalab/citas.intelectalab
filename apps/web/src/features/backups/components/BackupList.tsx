'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import { Download, History, Loader2, Plus, Trash2, DatabaseBackup } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import Button from '@/app/components/common/Button';
import { Pager } from '@/app/components/common/Pager';
import Select from '@/app/components/common/Select';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { apiError } from '@/features/appointments/appointments';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { money } from '@/features/sales/sales';
import { createBackup, deleteBackup, isBusy, listBackups, outcomeOf, resultOf, stampOf, STATUS_TONE, type BackupOptions, type BackupRow } from '../backups';
import RestorePanel from './RestorePanel';

interface Props {
  base: string;
  expectedName: string;
  nameLabel: string;
  title?: string;
  intro?: string;
  options?: BackupOptions;
  subject?: string;
  restoreWarning?: (stamp: string) => string;
  withHeading?: boolean;
}

const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs';
const linkClass = 'inline-flex items-center gap-1 text-xs font-semibold text-brand-accent hover:text-brand-ink disabled:opacity-40 disabled:cursor-not-allowed';
const SIZES = [6, 10, 25];

export default function BackupList({ base, expectedName, nameLabel, title = 'Respaldos', intro = 'Se guarda uno automático cada noche. Puedes volver a cualquiera de estos.', options, subject = 'tu empresa', restoreWarning, withHeading = true }: Props) {
  const [rows, setRows] = useState<BackupRow[] | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState<{ ok: boolean; row: BackupRow } | null>(null);
  const [making, setMaking] = useState(false);
  const [restoring, setRestoring] = useState<BackupRow | null>(null);
  const [removing, setRemoving] = useState<BackupRow | null>(null);
  const [removeBusy, setRemoveBusy] = useState(false);
  const [page, setPage] = useState(1);
  const [size, setSize] = useState(6);
  const previous = useRef<BackupRow[]>([]);
  const isPhone = useMediaQuery('(max-width: 639px)', false);

  const load = useCallback(async () => {
    try {
      const next = await listBackups(base, options);
      const outcome = outcomeOf(previous.current, next);
      if (outcome) setNotice(outcome);
      previous.current = next;
      setRows(next);
    } catch (err) {
      setError(apiError(err, 'No se pudo cargar la lista de respaldos.'));
      setRows((current) => current ?? []);
    }
  }, [base, options]);

  useEffect(() => {
    void load();
  }, [load]);

  const waiting = (rows ?? []).some(isBusy);

  useEffect(() => {
    if (!waiting) return;
    const timer = setInterval(() => void load(), 5000);
    return () => clearInterval(timer);
  }, [waiting, load]);

  const make = async () => {
    try {
      setMaking(true);
      setError('');
      setNotice(null);
      await createBackup(base, options);
      await load();
    } catch (err) {
      setError(apiError(err, 'No se pudo hacer el respaldo.'));
    } finally {
      setMaking(false);
    }
  };

  const download = async (row: BackupRow) => {
    try {
      setError('');
      const fresh = (await listBackups(base, options)).find((item) => item.id === row.id);
      if (!fresh?.download_url) {
        setError('Este respaldo ya no está disponible para descargar.');
        return;
      }
      const link = document.createElement('a');
      link.href = fresh.download_url;
      link.rel = 'noopener';
      document.body.appendChild(link);
      link.click();
      link.remove();
    } catch (err) {
      setError(apiError(err, 'No se pudo descargar el respaldo.'));
    }
  };

  const remove = async () => {
    if (!removing) return;
    try {
      setRemoveBusy(true);
      setError('');
      await deleteBackup(base, removing.id);
      setRemoving(null);
      await load();
    } catch (err) {
      setRemoving(null);
      setError(apiError(err, 'No se pudo borrar el respaldo.'));
    } finally {
      setRemoveBusy(false);
    }
  };

  const started = async (row: BackupRow) => {
    setRestoring(null);
    setError('');
    setNotice(null);
    previous.current = previous.current.map((old) => (old.id === row.id ? { ...old, status: 'restoring' } : old));
    await load();
  };

  const all = rows ?? [];
  const pages = Math.max(1, Math.ceil(all.length / size));
  const current = Math.min(page, pages);
  const shown = all.slice((current - 1) * size, current * size);
  const anyRestoring = all.some((row) => row.status === 'restoring');
  const result = notice?.ok ? resultOf(notice.row) : null;

  const actions = (row: BackupRow) => (
    <span className="inline-flex flex-wrap items-center gap-x-4 gap-y-1">
      <button type="button" className={linkClass} disabled={!row.download_url} onClick={() => void download(row)} data-backup-download>
        <Download size={13} /> Descargar
      </button>
      <button type="button" className={linkClass} disabled={!row.can_restore} title={row.reason ?? undefined} onClick={() => setRestoring(row)} data-backup-restore>
        <History size={13} /> Restaurar
      </button>
      {row.can_delete && (
        <button type="button" className="inline-flex items-center gap-1 text-xs font-semibold text-red-700 hover:text-red-800" onClick={() => setRemoving(row)} data-backup-delete>
          <Trash2 size={13} /> Borrar
        </button>
      )}
    </span>
  );

  const status = (row: BackupRow) => (
    <span className="inline-flex flex-col items-start gap-1">
      <Badge tone={STATUS_TONE[row.status] ?? 'bg-slate-100 text-slate-700'} nowrap data-backup-status={row.status}>
        {isBusy(row) && <Loader2 size={11} className="inline animate-spin mr-1" />}
        {row.status_label}
      </Badge>
      {row.error && <span className="text-xs text-red-700">{row.error}</span>}
    </span>
  );

  return (
    <div className="space-y-5" data-backups>
      <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
        <div className="flex flex-col gap-1">
          {withHeading ? <h1 className="text-2xl font-bold text-slate-900 flex items-center gap-2"><DatabaseBackup size={22} className="text-brand-accent" /> {title}</h1> : <h2 className="text-lg font-bold text-slate-900">{title}</h2>}
          <p className="text-sm text-slate-500">{intro}</p>
        </div>
        <Button variant="primary" onClick={() => void make()} disabled={making || waiting} className="inline-flex items-center justify-center gap-2 shrink-0" data-backup-make>
          {making ? <Loader2 size={16} className="animate-spin" /> : <Plus size={16} />} Hacer respaldo
        </Button>
      </div>

      {anyRestoring && (
        <div role="status" data-restoring-banner className="bg-amber-100 text-amber-900 text-sm font-semibold rounded-xl px-4 py-2.5 flex items-center gap-2">
          <Loader2 size={15} className="animate-spin shrink-0" /> Estamos restaurando un respaldo…
        </div>
      )}

      <ErrorAlert message={error} />

      {notice && !notice.ok && <div data-restore-failed><ErrorAlert message={notice.row.error} /></div>}

      {notice?.ok && (
        <div data-restore-done>
          <SuccessAlert message={`Listo: ${subject} volvió al ${stampOf(notice.row.created_at)}. ${result?.kept_payments ? (result.kept_payments.length ? `Se conservaron ${result.kept_payments.length} ${result.kept_payments.length === 1 ? 'pago' : 'pagos'}.` : 'No hubo pagos que conservar.') : result?.kept_sales ? `Se conservaron ${result.kept_sales} ${result.kept_sales === 1 ? 'venta con boleta o pago' : 'ventas con boleta o pago'}.` : 'No hubo ventas con boleta o pago que conservar.'}`} />
          {!!(result?.kept_codes?.length || result?.cash_note || result?.kept_payments?.length) && (
            <div className="mt-2 text-xs text-slate-600 space-y-1 px-1">
              {!!result?.kept_payments?.length && (
                <div data-kept-payments className="overflow-x-auto">
                  <p className="font-semibold text-slate-700 mb-1">Pagos conservados:</p>
                  <ul className="space-y-0.5">
                    {result.kept_payments.map((pay) => (
                      <li key={pay.id}>{pay.company} · {pay.date ? stampOf(pay.date) : 'sin fecha'} · {money(pay.amount, pay.currency ?? 'PEN')}{pay.reference ? ` · ${pay.reference}` : ''}</li>
                    ))}
                  </ul>
                </div>
              )}
              {!!result?.kept_codes?.length && <p data-kept-codes>Ventas conservadas: {result.kept_codes.join(', ')}</p>}
              {result?.cash_note && <p>{result.cash_note}</p>}
            </div>
          )}
        </div>
      )}

      <section className={`${cardClass} overflow-hidden`} data-backup-table>
        {rows === null ? (
          <p className="px-5 py-4 text-sm text-slate-500">Cargando…</p>
        ) : all.length === 0 ? (
          <p className="px-5 py-4 text-sm text-slate-500">Todavía no hay respaldos. Pulsa «Hacer respaldo» para guardar el primero.</p>
        ) : isPhone ? (
          <ul className="divide-y divide-slate-100">
            {shown.map((row) => (
              <li key={row.id} className="px-4 py-3.5 space-y-2" data-backup-row={row.id}>
                <div className="flex items-start justify-between gap-2">
                  <span className="text-sm font-semibold text-slate-800">{stampOf(row.created_at)}</span>
                  {status(row)}
                </div>
                <p className="text-xs text-slate-600">{row.kind_label} · {row.by} · {row.size}</p>
                {row.reason && !row.can_restore && <p className="text-xs text-slate-500">{row.reason}</p>}
                {actions(row)}
              </li>
            ))}
          </ul>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-xs font-semibold uppercase tracking-wider text-slate-600 bg-slate-50/80">
                  <th className="px-5 py-3">Fecha</th>
                  <th className="px-3 py-3">Tipo</th>
                  <th className="px-3 py-3">Hecho por</th>
                  <th className="px-3 py-3">Tamaño</th>
                  <th className="px-3 py-3">Estado</th>
                  <th className="px-5 py-3 text-right">Acciones</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {shown.map((row) => (
                  <tr key={row.id} data-backup-row={row.id}>
                    <td className="px-5 py-3 font-semibold text-slate-800 whitespace-nowrap">{stampOf(row.created_at)}</td>
                    <td className="px-3 py-3 text-slate-700">{row.kind_label}</td>
                    <td className="px-3 py-3 text-slate-700">{row.by}</td>
                    <td className="px-3 py-3 text-slate-700 whitespace-nowrap">{row.size}</td>
                    <td className="px-3 py-3">{status(row)}</td>
                    <td className="px-5 py-3 text-right">{actions(row)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {all.length > 0 && (
          <div className="flex flex-wrap items-center justify-between gap-3 px-5 py-2.5 border-t border-slate-100">
            <div className="flex items-center gap-2 text-xs font-medium text-slate-500">
              Filas por página
              <div className="w-20">
                <Select variant="chip" ariaLabel="Filas por página" clearable={false} value={size} onChange={(e) => { setSize(Number(e.target.value)); setPage(1); }} options={SIZES.map((n) => ({ value: n, label: String(n) }))} />
              </div>
            </div>
            <Pager page={current} pages={pages} onChange={setPage} />
          </div>
        )}
      </section>

      <RestorePanel backup={restoring} base={base} expectedName={expectedName} nameLabel={nameLabel} options={options} subject={subject.charAt(0).toUpperCase() + subject.slice(1)} warning={restoreWarning} onClose={() => setRestoring(null)} onRestoring={(row) => void started(row)} />

      <FormDrawer isOpen={!!removing} onClose={() => setRemoving(null)} title="Borrar este respaldo" subtitle={removing ? stampOf(removing.created_at) : ''} icon={<Trash2 size={18} />}>
        <div className="space-y-5" data-delete-panel>
          <p className="text-sm text-slate-700">Se borra este respaldo y ya no se podrá descargar ni restaurar. Los demás respaldos no se tocan.</p>
          <div className="flex justify-end gap-3">
            <Button type="button" variant="secondary" onClick={() => setRemoving(null)}>Cancelar</Button>
            <Button type="button" variant="primary" disabled={removeBusy} onClick={() => void remove()} data-delete-confirm>{removeBusy ? 'Borrando…' : 'Borrar respaldo'}</Button>
          </div>
        </div>
      </FormDrawer>
    </div>
  );
}
