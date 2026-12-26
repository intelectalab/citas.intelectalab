import { formatMoney } from '@/lib/currency';
import type { SaldoSchemas } from '@/types/panel';

export type Wallet = SaldoSchemas['Wallet'];

export type WalletMove = SaldoSchemas['WalletMove'];

export type WalletAccount = SaldoSchemas['WalletAccount'];

export type MessageRate = SaldoSchemas['MessageRate'];

export const MOVE_KINDS: { value: WalletMove['kind']; label: string }[] = [
  { value: 'topup', label: 'Recargas' },
  { value: 'charge', label: 'Envíos cobrados' },
  { value: 'refund', label: 'Devoluciones' },
  { value: 'bonus', label: 'Saldo de cortesía' },
  { value: 'adjust', label: 'Ajustes' },
];

export const unitMoney = (value: number | string | null | undefined, currency?: string | null): string => {
  const [, decimals = ''] = String(value ?? '0').split('.');
  return formatMoney(value, currency, Math.max(2, decimals.replace(/0+$/, '').length));
};

export const signedMoney = (value: string, currency?: string | null): string => `${Number(value) > 0 ? '+' : ''}${unitMoney(value, currency)}`;

export const cleanDecimal = (text: string, decimals = 2): string => {
  const [whole, ...rest] = text.replace(',', '.').replace(/[^\d.]/g, '').split('.');
  return rest.length ? `${whole.slice(0, 7)}.${rest.join('').slice(0, decimals)}` : whole.slice(0, 7);
};

export const emailsFor = (amount: string | number, price: string | null): number | null => {
  const unit = Number(price ?? 0);
  return unit > 0 ? Math.floor(Math.round((Number(amount) / unit) * 1e6) / 1e6) : null;
};

export const topupError = (amount: string, options: { min: number; max: number }, currency?: string | null): string => {
  if (amount === '') return '';
  const value = Number(amount);
  return value < options.min || value > options.max ? `La recarga va de ${formatMoney(options.min, currency)} a ${formatMoney(options.max, currency)}.` : '';
};

export const losesMoney = (price: string, cost: string, tax: number): boolean => price !== '' && cost !== '' && Number(price) / (1 + tax / 100) < Number(cost);

export const newKey = (): string =>
  typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`;
