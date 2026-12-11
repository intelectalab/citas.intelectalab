import type { ReportesSchemas } from '@/types/panel';
export type ReportTab = ReportesSchemas['ReportTab'];

export type CashSummary = ReportesSchemas['CashSummary'];

export type CashRegisterRow = ReportesSchemas['CashRegisterRow'];

export type CashDifferenceRow = ReportesSchemas['CashDifferenceRow'];

export type InventorySummary = ReportesSchemas['InventorySummary'];

export type MovedProduct = ReportesSchemas['MovedProduct'];

export type LowStockRow = ReportesSchemas['LowStockRow'];

export type Serie = ReportesSchemas['ReportSerie'];

export type SalesSummary = ReportesSchemas['SalesSummary'];

export type AppointmentsSummary = ReportesSchemas['AppointmentsSummary'];

export type CustomersSummary = ReportesSchemas['CustomersSummary'];

export type ProRow = ReportesSchemas['ReportProRow'];

export type CatalogRow = ReportesSchemas['ReportCatalogRow'];

export type MineSummary = ReportesSchemas['MineSummary'];

export type MyCustomer = ReportesSchemas['ReportMyCustomer'];

export type TopCustomer = ReportesSchemas['ReportTopCustomer'];

export type ReportPayload = ReportesSchemas['ReportData'];

export const WEEKDAYS = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];

export const delta = (current: number | null | undefined, previous: number | null | undefined): number | null => {
  if (current === null || current === undefined || previous === null || previous === undefined) return null;
  if (previous === 0) return current === 0 ? 0 : null;
  return Math.round(((current - previous) / Math.abs(previous)) * 100);
};
