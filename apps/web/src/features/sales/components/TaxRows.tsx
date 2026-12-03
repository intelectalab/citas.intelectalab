import { money, type TaxDetail } from '../sales';

interface TaxRowsProps {
  total: number;
  tip?: number;
  tax: number;
  taxRate: number;
  included?: boolean;
  detail?: TaxDetail | null;
  currency?: string;
  rowClass?: string;
  as?: 'div' | 'dl';
  showIncluded?: boolean;
}

export const taxBreakdown = ({ total, tip = 0, tax, taxRate, detail }: Pick<TaxRowsProps, 'total' | 'tip' | 'tax' | 'taxRate' | 'detail'>) => {
  const exonerated = detail?.exonerated ?? 0;
  const unaffected = detail?.unaffected ?? 0;
  const rates = detail?.rates ?? [];
  const label = rates.length > 1 ? 'IGV' : `IGV ${rates[0]?.rate ?? taxRate}%`;

  return {
    taxed: Math.max(0, Math.round((total - tip - tax - exonerated - unaffected) * 100) / 100),
    exonerated,
    unaffected,
    label,
  };
};

export default function TaxRows({ total, tip = 0, tax, taxRate, included, detail, currency, rowClass = 'flex justify-between', as = 'div', showIncluded = true }: TaxRowsProps) {
  const parts = taxBreakdown({ total, tip, tax, taxRate, detail });
  const rows: [string, number, string][] = [['Op. gravada', parts.taxed, 'taxed']];

  if (parts.exonerated > 0) rows.push(['Op. exonerada', parts.exonerated, 'exonerated']);
  if (parts.unaffected > 0) rows.push(['Op. inafecta', parts.unaffected, 'unaffected']);
  rows.push([`${parts.label}${showIncluded && included ? ' (incluido en el precio)' : ''}`, tax, 'tax']);

  if (as === 'dl') {
    return (
      <>
        {rows.map(([label, amount, key]) => (
          <div key={key} className={rowClass} data-tax-row={key}><dt>{label}</dt><dd className="tabular-nums" {...(key === 'tax' ? { 'data-tax': true } : {})}>{money(amount, currency)}</dd></div>
        ))}
      </>
    );
  }

  return (
    <>
      {rows.map(([label, amount, key]) => (
        <div key={key} className={rowClass} data-tax-row={key}><span>{label}</span><span className="tabular-nums" {...(key === 'tax' ? { 'data-tax': true } : {})}>{money(amount, currency)}</span></div>
      ))}
    </>
  );
}
