import { api } from '@/lib/axios';
import { momentOf } from '@/features/sales/sales';
import type { RespaldosSchemas } from '@/types/panel';

export type BackupRow = RespaldosSchemas['BackupRow'];

export interface KeptPayment {
  id: string;
  company: string;
  date: string | null;
  amount: number;
  currency: string | null;
  reference: string;
}

export interface BackupOptions {
  params?: Record<string, string>;
  body?: Record<string, string>;
  confirmField?: 'confirm_name' | 'confirm';
}

export interface RestoreResult {
  kept_payments?: KeptPayment[];
  kept_subscriptions?: number;
  kept_sales?: number;
  kept_codes?: string[];
  cash_note?: string;
}

export const BUSY = ['queued', 'running', 'restoring'];

export const isBusy = (backup: BackupRow): boolean => BUSY.includes(backup.status);

export const resultOf = (backup: BackupRow): RestoreResult | null => (backup.result as RestoreResult | null) ?? null;

export const listBackups = async (base: string, options?: BackupOptions): Promise<BackupRow[]> => (await api.get(base, { params: options?.params })).data;

export const createBackup = async (base: string, options?: BackupOptions): Promise<BackupRow> => (await api.post(base, options?.body)).data;

export const restoreBackup = async (base: string, id: string, confirmName: string, password: string, options?: BackupOptions): Promise<BackupRow> =>
  (await api.post(`${base}/${id}/restore`, { [options?.confirmField ?? 'confirm_name']: confirmName, password })).data;

export const deleteBackup = async (base: string, id: string): Promise<void> => {
  await api.delete(`${base}/${id}`);
};

export const stampOf = (iso: string): string => momentOf(iso);

export const outcomeOf = (before: BackupRow[], after: BackupRow[]): { ok: boolean; row: BackupRow } | null => {
  const row = after.find((item) => item.status !== 'restoring' && before.some((old) => old.id === item.id && old.status === 'restoring'));
  if (!row) return null;
  if (row.error) return { ok: false, row };
  return resultOf(row) ? { ok: true, row } : null;
};

export const STATUS_TONE: Record<string, string> = {
  queued: 'bg-amber-50 text-amber-800',
  running: 'bg-amber-50 text-amber-800',
  restoring: 'bg-amber-50 text-amber-800',
  ready: 'bg-emerald-50 text-emerald-700',
  failed: 'bg-red-50 text-red-700',
  incompatible: 'bg-slate-100 text-slate-700',
};
