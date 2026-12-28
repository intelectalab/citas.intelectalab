'use client';

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { Loader2, ShoppingBag, Tag } from 'lucide-react';
import Switch from '@/app/components/common/Switch';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import { api } from '@/lib/axios';
import { money } from '@/features/sales/sales';
import { portalError } from '../portal';

import type { PortalSchemas } from '@/types/panel';
export type ShopPackage = PortalSchemas['ShopPackage'];

export type ShopData = PortalSchemas['ShopData'];

type ShopCoupon = PortalSchemas['ShopCoupon'];

export const shopPointsOff = (price: number, points: ShopData['points'] | null | undefined) =>
  points && points.can_redeem ? Math.round(Math.min(points.value, price) * 100) / 100 : 0;

export default function PortalShop({ data, chosen = null, onPaid }: { data: ShopData; chosen?: string | null; onPaid?: (name: string) => void }) {
  const router = useRouter();
  const [branchId, setBranchId] = useState(data.branches.length === 1 ? data.branches[0].id : '');
  const [buying, setBuying] = useState<string | null>(null);
  const [terms, setTerms] = useState<string | null>(null);
  const [error, setError] = useState('');
  const [code, setCode] = useState('');
  const [coupons, setCoupons] = useState<Record<string, ShopCoupon>>({});
  const [checking, setChecking] = useState(false);
  const [usePoints, setUsePoints] = useState(false);
  const packages = chosen ? [...data.packages].sort((a, b) => Number(b.id === chosen) - Number(a.id === chosen)) : data.packages;
  const applied = Object.keys(coupons).length > 0;

  const checkCoupon = async () => {
    if (!code.trim()) return setError('Escribe el código del cupón.');
    if (!branchId) return setError('Elige primero la sede donde lo usarás.');
    setChecking(true);
    setError('');
    const results = await Promise.allSettled(data.packages.map((pkg) => api.post<ShopCoupon>(`/portal/shop/packages/${pkg.id}/coupon`, { branch_id: branchId, coupon_code: code.trim() }).then((res) => [pkg.id, res.data] as const)));
    const found: Record<string, ShopCoupon> = {};
    results.forEach((result) => { if (result.status === 'fulfilled') found[result.value[0]] = result.value[1]; });
    setCoupons(found);
    if (Object.keys(found).length === 0) {
      const failed = results.find((result) => result.status === 'rejected') as PromiseRejectedResult | undefined;
      setError(portalError(failed?.reason, 'Ese cupón no sirve para estos paquetes.'));
    }
    setChecking(false);
  };

  const buy = async (pkg: ShopPackage) => {
    if (!branchId) {
      setError('Elige primero la sede donde lo usarás.');
      return;
    }
    try {
      setBuying(pkg.id);
      setError('');
      const res = await api.post<PortalSchemas['ShopPurchase']>(`/portal/shop/packages/${pkg.id}`, { branch_id: branchId, coupon_code: coupons[pkg.id] ? code.trim() : null, use_points: usePoints });
      if (res.data.token) {
        router.push(`/pay/${res.data.token}`);
        return;
      }
      setBuying(null);
      onPaid?.(pkg.name);
    } catch (err) {
      setError(portalError(err, 'No se pudo iniciar la compra.'));
      setBuying(null);
    }
  };

  return (
    <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden" data-card="portal-shop">
      <div className="px-5 pt-5 pb-3 space-y-3">
        <div>
          <SectionTitle><ShoppingBag size={16} className="text-brand-accent" /> Comprar un paquete</SectionTitle>
          <p className="text-xs text-slate-500 mt-1">Paga en línea y el paquete queda a tu nombre al instante. Luego reservas cada sesión sin pagar nada más.</p>
        </div>
        {data.branches.length > 1 && (
          <div className="max-w-xs" data-field="shop-branch">
            <Select
              label="¿En qué sede lo usarás?"
              placeholder="Elige la sede"
              value={branchId}
              options={data.branches.map((b) => ({ label: b.name, value: b.id }))}
              onChange={(e) => { setBranchId(String(e.target.value)); setError(''); }}
            />
          </div>
        )}
        {(data.coupons || data.points) && (
          <div className="flex flex-wrap items-end gap-3" data-shop-extras>
            {data.coupons && (
              <div className="flex items-end gap-2" data-field="shop-coupon">
                <label className="block">
                  <span className="block text-xs font-semibold text-slate-600 mb-1">¿Tienes un cupón?</span>
                  <input
                    type="text"
                    maxLength={40}
                    value={code}
                    onChange={(e) => { setCode(e.target.value.toUpperCase()); setCoupons({}); }}
                    placeholder="Código"
                    className="w-36 text-sm border border-slate-200 rounded-xl px-3.5 py-2 uppercase focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand"
                  />
                </label>
                <button type="button" data-action="check-coupon" disabled={checking} onClick={checkCoupon} className="inline-flex items-center gap-1.5 px-3 py-2 text-xs font-bold text-brand-ink border border-slate-200 rounded-xl hover:border-brand-accent disabled:opacity-50">
                  {checking ? <Loader2 size={13} className="animate-spin" /> : <Tag size={13} />} Aplicar
                </button>
              </div>
            )}
            {data.points && data.points.balance > 0 && (
              <label className="flex items-center gap-3 px-3 py-2 border border-slate-200 rounded-xl" data-field="shop-points">
                <span>
                  <span className="block text-xs font-semibold text-slate-700">Usar mis {data.points.balance} puntos</span>
                  <span className="block text-[11px] text-slate-500">
                    {data.points.can_redeem ? `Descuentan hasta ${money(data.points.value, data.packages[0]?.currency)}; el resto lo pagas en línea.` : `Puedes usarlos desde ${data.points.min} puntos.`}
                  </span>
                </span>
                <Switch checked={usePoints} disabled={!data.points.can_redeem} onChange={setUsePoints} label="Usar mis puntos en la compra" />
              </label>
            )}
          </div>
        )}
        {error && <p role="alert" className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-xl px-4 py-3">{error}</p>}
      </div>
      <ul className="border-t border-slate-100 divide-y divide-slate-100">
        {packages.map((pkg) => {
          const base = coupons[pkg.id] ? coupons[pkg.id].total : pkg.price;
          const pointsOff = shopPointsOff(base, usePoints ? data.points : null);
          const toPay = Math.round((base - pointsOff) * 100) / 100;

          return (
          <li key={pkg.id} className={`px-5 py-4 space-y-2 ${pkg.id === chosen ? 'bg-brand-tint' : ''}`} data-shop-package={pkg.name} data-chosen={pkg.id === chosen || undefined}>
            {pkg.id === chosen && <p role="status" className="text-xs font-bold text-brand-ink">Este es el paquete que elegiste</p>}
            <div className="flex items-start justify-between gap-3 max-sm:flex-col max-sm:gap-1">
              <div className="min-w-0">
                <span className="block text-sm font-bold text-slate-800">{pkg.name}</span>
                <span className="block text-xs text-slate-500">{pkg.items.map((i) => `${i.sessions} × ${i.name}`).join(' · ')}</span>
                <span className="block text-xs text-slate-500">Válido {pkg.validity_days} {pkg.validity_days === 1 ? 'día' : 'días'} desde la compra</span>
              </div>
              <div className="text-right shrink-0 max-sm:text-left">
                {coupons[pkg.id] || pointsOff > 0 ? (
                  <>
                    <span className="block text-xs text-slate-500 line-through tabular-nums">{money(pkg.price, pkg.currency)}</span>
                    <span className="block text-base font-black text-brand-ink tabular-nums" data-coupon-price>{money(toPay, pkg.currency)}</span>
                    {coupons[pkg.id] && <span className="block text-xs font-semibold text-emerald-700">Con tu cupón: {money(coupons[pkg.id].discount, pkg.currency)} menos</span>}
                    {pointsOff > 0 && <span className="block text-xs font-semibold text-emerald-700" data-points-off>{toPay === 0 ? 'Lo pagas todo con tus puntos' : `Con tus puntos: ${money(pointsOff, pkg.currency)} menos`}</span>}
                  </>
                ) : (
                  <span className="block text-base font-black text-brand-ink tabular-nums">{money(pkg.price, pkg.currency)}</span>
                )}
                {pkg.savings > 0 && <span className="block text-xs font-semibold text-emerald-700">{coupons[pkg.id] || pointsOff > 0 ? 'Además, el paquete ya te ahorra' : 'Ahorras'} {money(pkg.savings, pkg.currency)} ({pkg.savings_percent} %)</span>}
              </div>
            </div>
            {pkg.description && <p className="text-xs text-slate-600">{pkg.description}</p>}
            {terms === pkg.id && <p className="text-xs text-slate-600 bg-slate-50 border border-slate-100 rounded-lg px-3 py-2 leading-relaxed">{pkg.terms_text}</p>}
            <div className="flex flex-wrap items-center gap-2">
              <button type="button" onClick={() => setTerms(terms === pkg.id ? null : pkg.id)} className="text-xs font-bold text-brand-accent underline underline-offset-2">
                {terms === pkg.id ? 'Ocultar condiciones' : 'Ver condiciones'}
              </button>
              <button
                type="button"
                data-action="buy-package"
                disabled={buying !== null}
                onClick={() => buy(pkg)}
                className="ml-auto inline-flex items-center gap-1.5 px-4 py-2 text-xs font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50"
              >
                {buying === pkg.id ? <Loader2 size={14} className="animate-spin" /> : <ShoppingBag size={14} />} Comprar
              </button>
            </div>
          </li>
          );
        })}
      </ul>
      <p className="px-5 py-3 text-[11px] text-slate-500 border-t border-slate-100">Al comprar aceptas las condiciones del paquete. Para devoluciones, comunícate con nosotros.</p>
    </section>
  );
}
