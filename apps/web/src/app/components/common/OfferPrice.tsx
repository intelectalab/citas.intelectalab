import { formatMoney } from '@/lib/currency';

interface OfferPriceProps {
  price: number | string;
  listPrice?: number | string | null;
  percent?: number | null;
  currency?: string;
  className?: string;
}

export default function OfferPrice({ price, listPrice, percent, currency, className = '' }: OfferPriceProps) {
  const lower = listPrice !== null && listPrice !== undefined && Number(listPrice) > Number(price);

  return (
    <span className={className} data-offer-price>
      {lower && <><span className="sr-only">Antes </span><s className="font-normal text-slate-500 whitespace-nowrap" data-list-price>{formatMoney(listPrice!, currency)}</s>{' '}<span className="sr-only">ahora </span></>}
      <span className="whitespace-nowrap">{formatMoney(price, currency)}</span>
      {lower && percent ? <span className="ml-1.5 px-1.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 text-[11px] font-bold" data-off-percent>−{percent}%</span> : null}
    </span>
  );
}
