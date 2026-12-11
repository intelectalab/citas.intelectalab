import type { InventarioSchemas } from '@/types/panel';

export type InventoryRules = InventarioSchemas['InventoryRules'];

export type WarehouseInfo = InventarioSchemas['WarehouseInfo'];

export type ProductStockEntry = InventarioSchemas['ProductStockEntry'];

export type InventoryProduct = InventarioSchemas['InventoryProduct'];

export type MovementType = InventarioSchemas['MovementType'];

export type InventoryMovement = InventarioSchemas['InventoryMovement'];

export type TransferItem = InventarioSchemas['TransferItem'];

export type StockTransfer = InventarioSchemas['StockTransfer'];

export type Supplier = InventarioSchemas['Supplier'];

export type PurchaseOrderItem = InventarioSchemas['PurchaseOrderItem'];

export type PurchaseOrder = InventarioSchemas['PurchaseOrder'];

export type InventoryBoardData = InventarioSchemas['InventoryBoard'];

export const MOVEMENT_TONES: Record<MovementType, string> = {
  initial: 'bg-brand-soft/20 text-brand-ink',
  purchase: 'bg-emerald-50 text-emerald-700',
  sale: 'bg-blue-50 text-blue-700',
  service_consumption: 'bg-violet-50 text-violet-700',
  adjustment: 'bg-amber-50 text-amber-700',
  transfer_out: 'bg-orange-50 text-orange-700',
  transfer_in: 'bg-teal-50 text-teal-700',
  return: 'bg-indigo-50 text-indigo-700',
};

export const TRANSFER_TONES: Record<StockTransfer['status'], string> = {
  draft: 'bg-slate-100 text-slate-600',
  in_transit: 'bg-amber-50 text-amber-700',
  received: 'bg-emerald-50 text-emerald-700',
  cancelled: 'bg-slate-100 text-slate-600',
};

export const PURCHASE_TONES: Record<PurchaseOrder['status'], string> = {
  draft: 'bg-slate-100 text-slate-600',
  sent: 'bg-amber-50 text-amber-700',
  ordered: 'bg-amber-50 text-amber-700',
  partial: 'bg-blue-50 text-blue-700',
  received: 'bg-emerald-50 text-emerald-700',
  cancelled: 'bg-slate-100 text-slate-600',
};

export function formatUnits(n: number): string {
  const rounded = Math.round(n * 100) / 100;
  return Number.isInteger(rounded) ? String(rounded) : rounded.toFixed(2).replace(/\.?0+$/, '');
}
