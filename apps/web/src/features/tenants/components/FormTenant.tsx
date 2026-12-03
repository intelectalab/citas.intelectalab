'use client';

import Button from '@/app/components/common/Button';
import { labelClass } from '@/app/components/ui/forms/styles';
import { useState, useEffect } from 'react';
import Select from '@/app/components/common/Select';
import { Building2 } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { api } from '@/lib/axios';

interface Tenant {
  id?: string;
  name: string;
  slug?: string;
  timezone: string;
  status: string;
  reason?: string;
}

export interface TenantFormData extends Tenant {
  business_type_id: string;
  plan_id: string;
  start_trial: boolean;
  billing_cycle: string;
  payment_method: 'card' | 'manual';
  legal_name: string;
  tax_id: string;
  phone: string;
  address: string;
  district: string;
  department: string;
  branch_name: string;
  admin_first_name: string;
  admin_last_name: string;
  admin_email: string;
  load_sample?: boolean;
  confirm_duplicates?: boolean;
  hours?: { days: number[]; opens: string; closes: string };
  setup?: { cash: boolean; warehouse: boolean; series: boolean; booking: boolean };
}

interface FormTenantProps {
  isOpen: boolean;
  onClose: () => void;
  onSubmit: (data: TenantFormData) => Promise<void>;
  initialData?: Tenant | null;
}

const EMPTY_FORM: TenantFormData = {
  name: '',
  slug: '',
  timezone: 'America/Lima',
  status: 'active',
  business_type_id: '',
  plan_id: '',
  start_trial: true,
  billing_cycle: 'monthly',
  payment_method: 'manual',
  legal_name: '',
  tax_id: '',
  phone: '',
  address: '',
  district: '',
  department: 'Lima',
  branch_name: 'Sede Principal',
  admin_first_name: '',
  admin_last_name: '',
  admin_email: '',
  load_sample: false,
  confirm_duplicates: false,
  hours: { days: [1, 2, 3, 4, 5, 6], opens: '09:00', closes: '19:00' },
  setup: { cash: true, warehouse: true, series: true, booking: true },
};

const WEEK = [
  { day: 1, label: 'Lun' }, { day: 2, label: 'Mar' }, { day: 3, label: 'Mié' }, { day: 4, label: 'Jue' },
  { day: 5, label: 'Vie' }, { day: 6, label: 'Sáb' }, { day: 0, label: 'Dom' },
];

const SETUP_ITEMS: { key: 'cash' | 'warehouse' | 'series' | 'booking'; label: string; hint: string }[] = [
  { key: 'cash', label: 'Crear la caja de la sede', hint: 'Para cobrar desde el primer día.' },
  { key: 'warehouse', label: 'Crear el almacén de la sede', hint: 'Para registrar productos y stock si usa Inventario.' },
  { key: 'series', label: 'Crear las series de comprobantes', hint: 'Boleta B001, factura F001 y sus notas de crédito BC01 y FC01.' },
  { key: 'booking', label: 'Dejar encendida la reserva en línea', hint: 'Sus clientes podrán reservar desde su página apenas tenga servicios y horarios.' },
];

interface CreationPreview {
  company: { name: string; legal_name: string; tax_id: string };
  business_type: { name: string | null; services: number; rooms: number; packages: number; memberships: number };
  plan: { name: string | null; price: string; start: string };
  branch: { name: string; address: string | null; hours: { days: string[]; opens: string; closes: string } | null };
  setup: string[];
  owner: { name: string; email: string };
  duplicates: string[];
}

export const rucCheck = (ruc: string) => {
  if (!/^\d{11}$/.test(ruc)) return false;
  const weights = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
  const sum = weights.reduce((total, weight, index) => total + weight * Number(ruc[index]), 0);
  return (11 - (sum % 11)) % 10 === Number(ruc[10]);
};

const inputClass =
  'w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800';
const sectionClass = 'text-[11px] font-bold uppercase tracking-wider text-slate-500 pt-5 mt-2 border-t border-slate-100';

export default function FormTenant({
  isOpen,
  onClose,
  onSubmit,
  initialData,
}: FormTenantProps) {
  const [formData, setFormData] = useState<TenantFormData>(EMPTY_FORM);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [errorKey, setErrorKey] = useState<string | null>(null);
  const [businessTypes, setBusinessTypes] = useState<any[]>([]);
  const [plans, setPlans] = useState<any[]>([]);
  const [duplicates, setDuplicates] = useState<string[]>([]);
  const [preview, setPreview] = useState<CreationPreview | null>(null);

  const isEditing = Boolean(initialData);

  useEffect(() => {
    setError(null);
    setDuplicates([]);
    setPreview(null);

    if (initialData) {
      setFormData({
        ...EMPTY_FORM,
        name: initialData.name || '',
        slug: initialData.slug || '',
        timezone: initialData.timezone || 'America/Lima',
        status: initialData.status || 'active',
      });
    } else {
      setFormData(EMPTY_FORM);
    }
  }, [initialData, isOpen]);

  useEffect(() => {
    if (!isOpen || isEditing) return;

    api.get('/admin/business-types')
      .then((res) => setBusinessTypes((res.data ?? []).filter((type: any) => type.status === 'active')))
      .catch(() => setBusinessTypes([]));
    api.get('/saas-plans')
      .then((res) => setPlans((res.data?.data ?? res.data ?? []).filter((plan: any) => plan.status === 'active')))
      .catch(() => setPlans([]));
  }, [isOpen, isEditing]);

  const set = <K extends keyof TenantFormData>(key: K, value: TenantFormData[K]) => {
    setFormData((prev) => ({ ...prev, [key]: value }));
    if (key !== 'confirm_duplicates') setPreview(null);
  };

  const selectedType = businessTypes.find((type) => type.id === formData.business_type_id);
  const selectedPlan = plans.find((plan) => plan.id === formData.plan_id);
  const trialDays = selectedPlan?.trial_config?.trial_days ?? 14;

  const needsReason = isEditing && formData.status !== 'active' && formData.status !== (initialData?.status || 'active');
  const reasonMissing = needsReason && (formData.reason ?? '').trim().length < 5;

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (reasonMissing) {
      setError(formData.status === 'suspended' ? 'Escribe por qué suspendes la empresa (al menos 5 letras).' : 'Escribe por qué la dejas inactiva (al menos 5 letras).');
      return;
    }
    if (!isEditing && !preview && /^(10|20)\d{9}$/.test(formData.tax_id) && !rucCheck(formData.tax_id)) {
      setErrorKey('tax_id');
      setError('Revisa el RUC: el último número no coincide con los demás. Puede que se haya escrito mal un número.');
      return;
    }
    try {
      setLoading(true);
      setError(null);
      setErrorKey(null);
      if (!isEditing && !preview) {
        const res = await api.post('/tenants', { ...formData, preview: true });
        setPreview(res.data.preview);
        setDuplicates(res.data.preview?.duplicates ?? []);
        return;
      }
      await onSubmit(formData);
    } catch (err: any) {
      if (err.response?.data?.code === 'DUPLICATES') setDuplicates(err.response.data.duplicates ?? []);
      const errors = err.response?.data?.errors;
      const first = errors ? (Object.values(errors)[0] as string[])[0] : null;
      setErrorKey(errors ? Object.keys(errors)[0] : null);
      setError(first || err.response?.data?.message || 'No se pudo guardar la empresa.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title={isEditing ? `Editar empresa: ${initialData?.name ?? ''}` : 'Nueva empresa'}
      subtitle={isEditing ? 'Modifica los datos de la empresa' : 'Registra una empresa lista para operar: rubro, plan, sede y administrador'}
      icon={<Building2 size={20} />}
    >
      <form onSubmit={handleSubmit} className="space-y-4">
        <div>
          <label className={labelClass}>
            Nombre de la empresa *
          </label>
          <input
            type="text"
            required
            value={formData.name}
            onChange={(e) => set('name', e.target.value)}
            className={inputClass}
            placeholder="Ej. Mi Empresa SaaS"
          />
        </div>

        {isEditing && (
          <div>
            <label className={labelClass}>
              Slug (Identificador URL opcional)
            </label>
            <input
              type="text"
              value={formData.slug || ''}
              onChange={(e) => set('slug', e.target.value)}
              className={inputClass}
              placeholder="mi-empresa (se genera automático si se deja vacío)"
            />
          </div>
        )}

        {!isEditing && (
          <>
            <div>
              <label className={labelClass}>Rubro *</label>
              <Select
                ariaLabel="Rubro"
                clearable={false}
                placeholder="Selecciona el rubro"
                value={formData.business_type_id}
                onChange={(e) => set('business_type_id', String(e.target.value))}
                options={businessTypes.map((type) => ({ value: type.id, label: type.name }))}
              />
              {selectedType && (
                <p className="text-[11px] text-slate-500 mt-1.5">
                  Empieza con {(selectedType.template?.categories ?? []).reduce((total: number, category: any) => total + (category.services?.length ?? 0), 0)} servicios
                  {selectedType.template?.record_template?.name ? ` y la ficha "${selectedType.template.record_template.name}"` : ''}
                  {(selectedType.template?.rooms ?? []).length ? `, ${(selectedType.template.rooms ?? []).length} salas o equipos` : ''}
                  {(selectedType.template?.packages ?? []).length ? `, ${(selectedType.template.packages ?? []).length} ${(selectedType.template.packages ?? []).length === 1 ? 'paquete' : 'paquetes'}` : ''}
                  {(selectedType.template?.memberships ?? []).length ? ` y ${(selectedType.template.memberships ?? []).length} ${(selectedType.template.memberships ?? []).length === 1 ? 'membresía' : 'membresías'}` : ''}.
                  Nombra a sus clientes "{selectedType.vocabulary?.clients ?? 'Clientes'}".
                </p>
              )}
            </div>

            <div>
              <label className={labelClass}>Plan *</label>
              <Select
                ariaLabel="Plan"
                clearable={false}
                placeholder="Selecciona el plan"
                value={formData.plan_id}
                onChange={(e) => set('plan_id', String(e.target.value))}
                options={plans.map((plan) => ({ value: plan.id, label: `${plan.name} · ${plan.currency || 'PEN'} ${plan.price_monthly}/mes${plan.is_public_catalog ? '' : ' (a medida)'}` }))}
              />
            </div>

            <label className="flex items-start gap-2.5 cursor-pointer">
              <input
                type="checkbox"
                checked={formData.start_trial}
                onChange={(e) => set('start_trial', e.target.checked)}
                className="mt-0.5 rounded border-slate-300 text-brand-ink focus:ring-brand"
              />
              <span>
                <span className="block text-sm font-medium text-slate-800">Empezar en periodo de prueba</span>
                <span className="block text-xs text-slate-500">
                  {formData.start_trial
                    ? `${trialDays} ${trialDays === 1 ? 'día' : 'días'} de prueba según su plan.`
                    : 'Empieza con la suscripción activa desde hoy.'}
                </span>
              </span>
            </label>

            {!formData.start_trial && (
              <div>
                <label className={labelClass}>Ciclo de cobro</label>
                <Select
                  ariaLabel="Ciclo de pago"
                  clearable={false}
                  value={formData.billing_cycle}
                  onChange={(e) => set('billing_cycle', String(e.target.value))}
                  options={[{ value: 'monthly', label: 'Mensual' }, { value: 'yearly', label: 'Anual' }]}
                />
              </div>
            )}

            <p className={sectionClass}>Datos de la empresa</p>

            <div>
              <label className={labelClass}>Razón social *</label>
              <input type="text" required maxLength={200} value={formData.legal_name} onChange={(e) => set('legal_name', e.target.value)} className={inputClass} placeholder="Empresa Ejemplo S.A.C." />
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className={labelClass}>RUC *</label>
                <input type="text" required inputMode="numeric" maxLength={11} value={formData.tax_id} onChange={(e) => set('tax_id', e.target.value.replace(/\D/g, ''))} className={`${inputClass} font-mono`} placeholder="20123456786" />
              </div>
              <div>
                <label className={labelClass}>Teléfono</label>
                <input type="text" maxLength={30} value={formData.phone} onChange={(e) => set('phone', e.target.value)} className={inputClass} placeholder="+51 999 999 999" />
              </div>
            </div>

            <p className={sectionClass}>Sede principal</p>

            <div>
              <label className={labelClass}>Nombre de la sede *</label>
              <input type="text" required maxLength={150} value={formData.branch_name} onChange={(e) => set('branch_name', e.target.value)} className={inputClass} placeholder="Sede Principal" />
            </div>

            <div>
              <label className={labelClass}>Dirección</label>
              <input type="text" maxLength={255} value={formData.address} onChange={(e) => set('address', e.target.value)} className={inputClass} placeholder="Av. Principal 123" />
            </div>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className={labelClass}>Distrito</label>
                <input type="text" maxLength={100} value={formData.district} onChange={(e) => set('district', e.target.value)} className={inputClass} placeholder="Miraflores" />
              </div>
              <div>
                <label className={labelClass}>Departamento</label>
                <input type="text" maxLength={100} value={formData.department} onChange={(e) => set('department', e.target.value)} className={inputClass} placeholder="Lima" />
              </div>
            </div>

            <div data-tenant-hours>
              <label className={labelClass}>Horario de atención de la sede</label>
              <div className="flex flex-wrap gap-1.5">
                {WEEK.map(({ day, label }) => {
                  const on = formData.hours?.days.includes(day) ?? false;
                  return (
                    <button key={day} type="button" aria-pressed={on} data-hours-day={day}
                      onClick={() => set('hours', { ...(formData.hours ?? EMPTY_FORM.hours!), days: on ? (formData.hours?.days ?? []).filter((d) => d !== day) : [...(formData.hours?.days ?? []), day] })}
                      className={`px-3 py-1.5 rounded-lg text-xs font-semibold border transition-colors ${on ? 'bg-brand text-white border-brand' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'}`}>
                      {label}
                    </button>
                  );
                })}
              </div>
              <div className="grid grid-cols-2 gap-3 mt-3">
                <div>
                  <label className={labelClass}>Abre</label>
                  <input type="time" aria-label="Hora de apertura" value={formData.hours?.opens ?? '09:00'} onChange={(e) => set('hours', { ...(formData.hours ?? EMPTY_FORM.hours!), opens: e.target.value })} className={inputClass} />
                </div>
                <div>
                  <label className={labelClass}>Cierra</label>
                  <input type="time" aria-label="Hora de cierre" value={formData.hours?.closes ?? '19:00'} onChange={(e) => set('hours', { ...(formData.hours ?? EMPTY_FORM.hours!), closes: e.target.value })} className={inputClass} />
                </div>
              </div>
              <span className="text-[10px] text-slate-500 mt-1 block">La empresa lo puede cambiar después en Sucursales.</span>
              {error && errorKey?.startsWith('hours') && <p className="mt-1 text-xs font-medium text-rose-600" data-field-error={errorKey}>{error}</p>}
            </div>

            <div className="space-y-2" data-tenant-setup>
              {SETUP_ITEMS.map((item) => (
                <label key={item.key} className="flex items-start gap-2.5 cursor-pointer">
                  <input type="checkbox" data-setup={item.key} checked={Boolean(formData.setup?.[item.key])} onChange={(e) => set('setup', { ...(formData.setup ?? EMPTY_FORM.setup!), [item.key]: e.target.checked })} className="mt-0.5 rounded border-slate-300 text-brand-ink focus:ring-brand" />
                  <span className="text-sm text-slate-700">
                    {item.label}
                    <span className="block text-xs text-slate-500">{item.hint}</span>
                  </span>
                </label>
              ))}
            </div>

            <p className={sectionClass}>Administrador de la empresa</p>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className={labelClass}>Nombres *</label>
                <input type="text" required maxLength={100} value={formData.admin_first_name} onChange={(e) => set('admin_first_name', e.target.value)} className={inputClass} placeholder="Carlos" />
              </div>
              <div>
                <label className={labelClass}>Apellidos *</label>
                <input type="text" required maxLength={100} value={formData.admin_last_name} onChange={(e) => set('admin_last_name', e.target.value)} className={inputClass} placeholder="Pérez Gómez" />
              </div>
            </div>

            <div>
              <label className={labelClass}>Correo del administrador *</label>
              <input type="email" required maxLength={190} value={formData.admin_email} onChange={(e) => set('admin_email', e.target.value)} className={inputClass} placeholder="admin@empresa.com" />
              <span className="text-[10px] text-slate-500 mt-1 block">Será el dueño de la cuenta. Le llegará un correo para crear su contraseña (si el correo de la plataforma no funciona, verás una contraseña temporal al crear).</span>
            </div>

            <label className="flex items-start gap-2.5 cursor-pointer pt-2">
              <input type="checkbox" checked={Boolean(formData.load_sample)} onChange={(e) => set('load_sample', e.target.checked)} className="mt-0.5 rounded border-slate-300 text-brand-ink focus:ring-brand" />
              <span className="text-sm text-slate-700">
                Cargar datos de ejemplo
                <span className="block text-xs text-slate-500">Clientes, {selectedType?.vocabulary?.pros?.toLowerCase() ?? 'profesionales'} y citas de muestra para que la empresa vea cómo funciona. Se borran desde sus Primeros pasos.</span>
              </span>
            </label>

            {duplicates.length > 0 && (
              <label className="flex items-start gap-2.5 cursor-pointer rounded-lg border border-amber-200 bg-amber-50 p-3" data-tenant-duplicates>
                <input type="checkbox" checked={Boolean(formData.confirm_duplicates)} onChange={(e) => set('confirm_duplicates', e.target.checked)} className="mt-0.5 rounded border-slate-300 text-brand-ink focus:ring-brand" />
                <span className="text-sm text-amber-900">
                  Crear igual
                  <span className="block text-xs">{duplicates.join(' ')}</span>
                </span>
              </label>
            )}

            <p className={sectionClass}>Sistema</p>
          </>
        )}

        <div>
          <label className={labelClass}>
            Zona horaria *
          </label>
          <input
            type="text"
            required
            value={formData.timezone}
            onChange={(e) => set('timezone', e.target.value)}
            className={inputClass}
            placeholder="Ej. America/Lima"
          />
        </div>

        <div>
          <label className={labelClass}>
            Estado
          </label>
          <Select
            ariaLabel="Estado"
            clearable={false}
            value={formData.status}
            onChange={(e) => set('status', String(e.target.value))}
            options={[
              { value: 'active', label: 'Activo' },
              ...(initialData?.status === 'suspended' ? [{ value: 'suspended', label: 'Suspendido' }] : []),
              { value: 'inactive', label: 'Inactivo' },
            ]}
          />
        </div>

        {needsReason && (
          <div>
            <label className={labelClass} htmlFor="tenant-status-reason">
              {formData.status === 'suspended' ? 'Motivo de la suspensión' : 'Motivo'} <span className="text-red-500">*</span>
            </label>
            <textarea
              id="tenant-status-reason"
              rows={3}
              maxLength={255}
              value={formData.reason ?? ''}
              onChange={(e) => set('reason', e.target.value)}
              className={inputClass}
              placeholder="Ej. Lleva dos meses sin pagar su plan"
            />
            <p className="text-xs text-slate-500 mt-1">La empresa verá este motivo. Sin él no se puede guardar.</p>
          </div>
        )}

        {preview && !isEditing && (
          <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-3 text-sm" data-tenant-preview>
            <p className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Así quedará la empresa</p>
            <div>
              <p className="font-semibold text-slate-800">{preview.company.name}</p>
              <p className="text-xs text-slate-500">{preview.company.legal_name} · RUC {preview.company.tax_id}</p>
            </div>
            <dl className="grid grid-cols-[110px_1fr] gap-x-3 gap-y-1.5 text-xs">
              <dt className="text-slate-500">Rubro</dt>
              <dd className="text-slate-700">
                {preview.business_type.name}
                {preview.business_type.services > 0 && ` · ${preview.business_type.services} servicios`}
                {preview.business_type.rooms > 0 && ` · ${preview.business_type.rooms} salas o equipos`}
                {preview.business_type.packages > 0 && ` · ${preview.business_type.packages} paquetes`}
                {preview.business_type.memberships > 0 && ` · ${preview.business_type.memberships} membresías`}
              </dd>
              <dt className="text-slate-500">Plan</dt>
              <dd className="text-slate-700">{preview.plan.name} · {preview.plan.price} · {preview.plan.start}</dd>
              <dt className="text-slate-500">Sede</dt>
              <dd className="text-slate-700">{preview.branch.name}{preview.branch.address ? ` · ${preview.branch.address}` : ''}</dd>
              <dt className="text-slate-500">Horario</dt>
              <dd className="text-slate-700" data-preview-hours>
                {preview.branch.hours ? `${preview.branch.hours.days.join(', ')} de ${preview.branch.hours.opens} a ${preview.branch.hours.closes}` : 'Sin horario: la empresa lo pone en Sucursales'}
              </dd>
              <dt className="text-slate-500">Administrador</dt>
              <dd className="text-slate-700">{preview.owner.name} · {preview.owner.email}</dd>
            </dl>
            {preview.setup.length > 0 && (
              <ul className="text-xs text-slate-700 space-y-0.5" data-preview-setup>
                {preview.setup.map((item) => <li key={item}>✓ {item}</li>)}
              </ul>
            )}
            {preview.duplicates.length === 0 && <p className="text-xs text-emerald-700">No hay otra empresa con este RUC, correo o nombre.</p>}
          </div>
        )}

        {error && (
          <p className="text-xs font-medium text-red-600 bg-red-50 border border-red-200 rounded-lg p-3">{error}</p>
        )}

        <div className="pt-6 border-t border-slate-100 flex items-center justify-end gap-3 mt-8">
          <button
            type="button"
            onClick={preview && !isEditing ? () => setPreview(null) : onClose}
            disabled={loading}
            data-action={preview && !isEditing ? 'back-to-edit' : 'cancel'}
            className="px-4 py-2.5 text-sm font-medium border border-slate-200 rounded-lg text-slate-600 hover:bg-slate-50 transition-colors"
          >
            {preview && !isEditing ? 'Volver a editar' : 'Cancelar'}
          </button>
          <Button
            type="submit"
            disabled={loading || Boolean(preview && duplicates.length > 0 && !formData.confirm_duplicates)} variant="classic"
          >
            {loading ? (isEditing || preview ? 'Guardando...' : 'Revisando...') : (isEditing ? 'Guardar cambios' : (preview ? 'Crear empresa' : 'Revisar antes de crear'))}
          </Button>
        </div>
      </form>
    </FormDrawer>
  );
}
