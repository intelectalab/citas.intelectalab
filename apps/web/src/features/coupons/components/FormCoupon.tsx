'use client';

import OptionCard from '@/app/components/common/OptionCard';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useEffect, useState } from 'react';
import { TicketPercent, X } from 'lucide-react';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import DateField from '@/app/components/common/DateField';
import Switch from '@/app/components/common/Switch';
import Select from '@/app/components/common/Select';
import { apiError } from '@/features/appointments/appointments';
import { cleanAmount } from '@/features/sales/sales';
import type { CuponesSchemas } from '@/types/panel';

type Coupon = CuponesSchemas['Coupon'];
import { currencySymbol } from '@/lib/currency';
import { useVocabulary } from '@/hooks/useVocabulary';

interface FormCouponProps {
  isOpen: boolean;
  onClose: () => void;
  initialData: Coupon | null;
  onSaved: () => void;
  services?: CuponesSchemas['CouponOption'][];
  branches?: CuponesSchemas['CouponOption'][];
}


const empty = { code: '', description: '', type: 'percent' as Coupon['discount_type'], value: '', min: '', uses: '', startsOn: '', endsOn: '', active: true, perCustomer: '', newOnly: false, serviceIds: [] as string[], branchIds: [] as string[] };

const TYPES: { id: Coupon['discount_type']; title: string; hint: string }[] = [
  { id: 'percent', title: 'Un porcentaje', hint: 'Ej. 10 % de lo que se cobra' },
  { id: 'amount', title: 'Un monto fijo', hint: 'Ej. 20 menos' },
];

export default function FormCoupon({ isOpen, onClose, initialData, onSaved, services = [], branches = [] }: FormCouponProps) {
  const [form, setForm] = useState(empty);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const vocab = useVocabulary();
  const clientLower = vocab.client.toLowerCase();
  const clientsLower = vocab.clients.toLowerCase();
  const theClient = `${vocab.pick('client', 'el', 'la')} ${clientLower}`;
  const newOnlyLabel = `Solo para ${clientsLower} ${vocab.pick('client', 'nuevos', 'nuevas')}`;

  useEffect(() => {
    if (!isOpen) return;

    setError('');
    setForm(initialData ? {
      code: initialData.code,
      description: initialData.description ?? '',
      type: initialData.discount_type,
      value: String(initialData.discount_value),
      min: initialData.min_purchase ? String(initialData.min_purchase) : '',
      uses: initialData.max_uses ? String(initialData.max_uses) : '',
      startsOn: initialData.starts_on ?? '',
      endsOn: initialData.ends_on ?? '',
      active: initialData.status === 'active',
      perCustomer: initialData.per_customer_limit ? String(initialData.per_customer_limit) : '',
      newOnly: Boolean(initialData.new_customers_only),
      serviceIds: initialData.service_ids ?? [],
      branchIds: initialData.branch_ids ?? [],
    } : empty);
  }, [isOpen, initialData]);

  const set = (changes: Partial<typeof empty>) => setForm((current) => ({ ...current, ...changes }));

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();

    const payload = {
      code: form.code.trim(),
      description: form.description.trim() || null,
      discount_type: form.type,
      discount_value: Number(form.value || 0),
      min_purchase: Number(form.min || 0),
      max_uses: form.uses ? Number(form.uses) : null,
      starts_on: form.startsOn || null,
      ends_on: form.endsOn || null,
      status: form.active ? 'active' : 'inactive',
      per_customer_limit: form.perCustomer ? Number(form.perCustomer) : null,
      new_customers_only: form.newOnly,
      service_ids: form.serviceIds,
      branch_ids: form.branchIds,
    };

    try {
      setSaving(true);
      setError('');
      if (initialData) {
        await api.put<CuponesSchemas['Coupon']>(`/coupons/${initialData.id}`, payload);
      } else {
        await api.post<CuponesSchemas['Coupon']>('/coupons', payload);
      }
      onSaved();
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar el cupón.'));
    } finally {
      setSaving(false);
    }
  };

  const formId = 'coupon-form';

  return (
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title={initialData ? `Editar: ${initialData.code}` : 'Nuevo cupón'}
      subtitle={initialData ? `Usado ${initialData.used_count} ${initialData.used_count === 1 ? 'vez' : 'veces'}` : `Un código que ${theClient} dice al pagar para recibir un descuento`}
      icon={<TicketPercent size={20} />}
    >
      <div className="flex flex-col h-full justify-between">
        <form id={formId} onSubmit={handleSubmit} className="space-y-5 overflow-y-auto flex-1 pr-1 pb-4">
          <div>
            <label className={labelClass} htmlFor="coupon-code">Código *</label>
            <input
              id="coupon-code"
              required
              maxLength={40}
              placeholder="Ej. BIENVENIDA10"
              className={`${inputClass} uppercase placeholder:normal-case font-semibold tracking-wide`}
              value={form.code}
              onChange={(e) => set({ code: e.target.value.toUpperCase().replace(/[^A-Z0-9_-]/g, '') })}
            />
            <p className="text-xs text-slate-500 mt-1.5">Letras, números y guiones, sin espacios. Es lo que {theClient} dice o muestra al pagar.</p>
          </div>

          <div>
            <label className={labelClass} htmlFor="coupon-description">Para qué es</label>
            <input id="coupon-description" maxLength={255} placeholder="Ej. Bienvenida: 10 % en la primera visita" className={inputClass} value={form.description} onChange={(e) => set({ description: e.target.value })} />
          </div>

          <div>
            <span className={labelClass}>¿Qué descuenta?</span>
            <div className="grid grid-cols-2 gap-3" role="radiogroup" aria-label="Tipo de descuento">
              {TYPES.map((option) => {
                const chosen = form.type === option.id;
                return (
                  <OptionCard
                    key={option.id}
                    type="button"
                    role="radio"
                    aria-checked={chosen}
                    data-coupon-type={option.id}
                    onClick={() => set({ type: option.id })} selected={chosen} className="text-left rounded-xl border px-4 py-3 transition-colors"
                  >
                    <span className="block text-sm font-bold text-brand-ink">{option.title}</span>
                    <span className="block text-xs text-slate-500 mt-0.5">{option.hint}</span>
                  </OptionCard>
                );
              })}
            </div>
          </div>

          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className={labelClass} htmlFor="coupon-value">{form.type === 'percent' ? 'Porcentaje (%) *' : `Monto (${currencySymbol()}) *`}</label>
              <input id="coupon-value" inputMode="decimal" required placeholder={form.type === 'percent' ? '10' : '20.00'} className={inputClass} value={form.value} onChange={(e) => set({ value: cleanAmount(e.target.value) })} />
            </div>
            <div>
              <label className={labelClass} htmlFor="coupon-min">Compra mínima ({currencySymbol()})</label>
              <input id="coupon-min" inputMode="decimal" placeholder="Sin mínimo" className={inputClass} value={form.min} onChange={(e) => set({ min: cleanAmount(e.target.value) })} />
            </div>
          </div>

          <div>
            <span className={labelClass}>Vigencia</span>
            <div className="grid grid-cols-2 gap-3">
              <DateField ariaLabel="Desde" placeholder="Desde hoy" value={form.startsOn} onChange={(value) => set({ startsOn: value, endsOn: form.endsOn && value && form.endsOn < value ? value : form.endsOn })} />
              <DateField ariaLabel="Hasta" placeholder="Sin fecha final" align="right" min={form.startsOn || undefined} value={form.endsOn} onChange={(value) => set({ endsOn: value })} />
            </div>
            <p className="text-xs text-slate-500 mt-1.5">Vale desde el inicio del primer día hasta el final del último. Sin fechas, vale siempre.</p>
          </div>

          <div>
            <label className={labelClass} htmlFor="coupon-uses">Cuántas veces se puede usar</label>
            <input id="coupon-uses" inputMode="numeric" placeholder="Sin límite" className={inputClass} value={form.uses} onChange={(e) => set({ uses: e.target.value.replace(/\D/g, '').slice(0, 7) })} />
            <p className="text-xs text-slate-500 mt-1.5">En total, entre {vocab.pick('client', 'todos los', 'todas las')} {clientsLower}. Al llegar a ese número el cupón queda agotado.</p>
          </div>

          <div>
            <label className={labelClass} htmlFor="coupon-per-customer">Veces por {clientLower}</label>
            <input id="coupon-per-customer" inputMode="numeric" placeholder="Sin límite" className={inputClass} value={form.perCustomer} onChange={(e) => set({ perCustomer: e.target.value.replace(/\D/g, '').slice(0, 4) })} />
            <p className="text-xs text-slate-500 mt-1.5">Con 1, cada {clientLower} lo usa una sola vez. Pide elegir {vocab.pick('client', 'al', 'a la')} {clientLower} al cobrar.</p>
          </div>

          <div className="flex items-center justify-between gap-3 border border-slate-200 rounded-xl px-4 py-3">
            <div>
              <span className="block text-sm font-semibold text-slate-800">{newOnlyLabel}</span>
              <span className="block text-xs text-slate-500">Vale para quien todavía no ha comprado nada.</span>
            </div>
            <Switch checked={form.newOnly} onChange={(newOnly) => set({ newOnly })} label={newOnlyLabel} />
          </div>

          {services.length > 0 && (
            <div data-coupon-services>
              <span className={labelClass}>Solo para estos servicios</span>
              <Select
                ariaLabel="Agregar un servicio"
                placeholder={form.serviceIds.length ? 'Agregar otro servicio' : 'Todos los servicios'}
                options={services.filter((s) => !form.serviceIds.includes(s.id)).map((s) => ({ value: s.id, label: s.name }))}
                value=""
                onChange={(e) => e.target.value && set({ serviceIds: [...form.serviceIds, String(e.target.value)] })}
              />
              {form.serviceIds.length > 0 && (
                <div className="flex flex-wrap gap-2 mt-2">
                  {form.serviceIds.map((id) => (
                    <span key={id} className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-700">
                      {services.find((s) => s.id === id)?.name ?? 'Servicio'}
                      <button type="button" aria-label="Quitar servicio" onClick={() => set({ serviceIds: form.serviceIds.filter((x) => x !== id) })} className="text-slate-500 hover:text-rose-600"><X size={12} /></button>
                    </span>
                  ))}
                </div>
              )}
              <p className="text-xs text-slate-500 mt-1.5">Descuenta solo esas líneas de la venta. Vacío, vale para todo.</p>
            </div>
          )}

          {branches.length > 1 && (
            <div data-coupon-branches>
              <span className={labelClass}>Solo en estas sedes</span>
              <div className="flex flex-wrap gap-2">
                {branches.map((b) => (
                  <OptionCard key={b.id} type="button" selected={form.branchIds.includes(b.id)} onClick={() => set({ branchIds: form.branchIds.includes(b.id) ? form.branchIds.filter((x) => x !== b.id) : [...form.branchIds, b.id] })} className="px-3 py-2 rounded-xl border text-sm font-semibold">
                    {b.name}
                  </OptionCard>
                ))}
              </div>
              <p className="text-xs text-slate-500 mt-1.5">Sin elegir ninguna, vale en todas.</p>
            </div>
          )}

          <div className="flex items-center justify-between gap-3 border border-slate-200 rounded-xl px-4 py-3">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Activo</span>
              <span className="block text-xs text-slate-500">Apágalo para que deje de aceptarse sin borrarlo.</span>
            </div>
            <Switch checked={form.active} onChange={(active) => set({ active })} label="Cupón activo" />
          </div>

          <ErrorAlert message={error} />
        </form>

        <DrawerFooter look="modern" onCancel={onClose} form={formId} saving={saving} submitData={{ 'data-submit': true }} submitLabel={initialData ? 'Guardar cambios' : 'Crear cupón'} />
      </div>
    </FormDrawer>
  );
}
