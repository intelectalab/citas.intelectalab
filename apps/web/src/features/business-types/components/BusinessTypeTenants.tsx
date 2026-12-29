'use client';

import { useEffect, useState } from 'react';
import { ArrowRight, Building2, Check, RefreshCw, ShieldCheck } from 'lucide-react';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { api } from '@/lib/axios';
import type { RubrosSchemas } from '@/types/panel';

type TypeTenant = RubrosSchemas['TypeTenant'];
type TenantChange = RubrosSchemas['TypeTenantChange'];

interface BusinessTypeTenantsProps {
  businessTypeId: string;
  businessTypeName: string;
  refreshKey: number;
  onApplied: () => void;
}

const PART_LABELS: Record<string, string> = {
  vocabulary: 'Vocabulario',
  default_rules: 'Reglas',
  dependents: 'Dependientes',
};

const CHANGES_AT_FIRST = 4;

function TenantChanges({ changes }: { changes: TenantChange[] }) {
  const [open, setOpen] = useState(false);
  const real = changes.filter((change) => change.effect === 'changes');
  const quiet = changes.filter((change) => change.effect !== 'changes');
  const shown = open ? real : real.slice(0, CHANGES_AT_FIRST);
  const hidden = real.length - shown.length;

  return (
    <div className="basis-full pl-8 sm:pl-[4.5rem] space-y-1.5 text-xs" data-tenant-changes>
      <ul className="space-y-1.5">
        {shown.map((change) => (
          <li key={`${change.part}.${change.key}`} className="text-slate-600">
            {change.label}: <span className="text-slate-500">{change.before}</span>
            <ArrowRight size={12} className="inline mx-1.5 text-slate-500" aria-label="pasa a" />
            <span className="font-bold text-brand-ink">{change.after}</span>
          </li>
        ))}
      </ul>
      {real.length > CHANGES_AT_FIRST && (
        <button type="button" onClick={() => setOpen(!open)} aria-expanded={open} className="font-semibold text-brand-ink hover:underline cursor-pointer">
          {open ? 'Ver menos' : `Ver ${hidden} más`}
        </button>
      )}
      {quiet.length > 0 && (
        <ul className="space-y-1 text-slate-500">
          {quiet.map((change) => (
            <li key={`${change.part}.${change.key}`}>
              {change.label}: {change.effect === 'own'
                ? `conserva lo que eligió la empresa (${change.before}); el rubro trae ${change.after}`
                : `sigue en ${change.after}`}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

export default function BusinessTypeTenants({ businessTypeId, businessTypeName, refreshKey, onApplied }: BusinessTypeTenantsProps) {
  const [tenants, setTenants] = useState<TypeTenant[]>([]);
  const [selected, setSelected] = useState<string[]>([]);
  const [confirming, setConfirming] = useState(false);
  const [parts, setParts] = useState<string[]>(Object.keys(PART_LABELS));
  const [applying, setApplying] = useState(false);
  const [notice, setNotice] = useState<{ type: 'ok' | 'error'; text: string } | null>(null);

  const load = () => {
    api.get<RubrosSchemas['TypeTenant'][]>(`/admin/business-types/${businessTypeId}/tenants`)
      .then((res) => {
        const rows: TypeTenant[] = res.data ?? [];
        setTenants(rows);
        setSelected(rows.filter((row) => row.outdated.length > 0).map((row) => row.id));
      })
      .catch(() => setNotice({ type: 'error', text: 'No se pudo cargar las empresas de este rubro.' }));
  };

  useEffect(() => {
    load();
  }, [businessTypeId, refreshKey]);

  const outdated = tenants.filter((tenant) => tenant.outdated.length > 0);
  const pendingParts = Object.keys(PART_LABELS).filter((part) => tenants.some((tenant) => selected.includes(tenant.id) && tenant.outdated.includes(part)));
  const chosenParts = parts.filter((part) => pendingParts.includes(part));
  const openConfirm = () => {
    setParts(Object.keys(PART_LABELS));
    setConfirming(true);
  };

  const apply = async () => {
    if (chosenParts.length === 0) return;
    try {
      setApplying(true);
      const res = await api.post<RubrosSchemas['BusinessTypeApplied']>(`/admin/business-types/${businessTypeId}/apply`, { tenant_ids: selected, parts: chosenParts });
      setNotice({ type: 'ok', text: res.data.message });
      setConfirming(false);
      load();
      onApplied();
    } catch (err: any) {
      const errors = err.response?.data?.errors;
      const first = errors ? (Object.values(errors)[0] as string[])[0] : null;
      setNotice({ type: 'error', text: first || err.response?.data?.message || 'No se pudo aplicar el rubro.' });
      setConfirming(false);
    } finally {
      setApplying(false);
    }
  };

  if (tenants.length === 0) return null;

  return (
    <section className="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
      <div className={`px-6 py-4 flex flex-wrap items-center justify-between gap-4 ${outdated.length > 0 ? 'bg-amber-50 border-b border-amber-200' : 'bg-emerald-50/60 border-b border-emerald-100'}`}>
        <div className="flex items-start gap-3 min-w-0">
          <span className={`p-2 rounded-xl shrink-0 ${outdated.length > 0 ? 'bg-amber-100 text-amber-700' : 'bg-emerald-100 text-emerald-700'}`}>
            {outdated.length > 0 ? <RefreshCw size={18} /> : <ShieldCheck size={18} />}
          </span>
          <div className="min-w-0">
            <h2 className="text-sm font-extrabold text-brand-ink">
              {outdated.length > 0
                ? `${outdated.length} de ${tenants.length} ${tenants.length === 1 ? 'empresa tiene' : 'empresas tienen'} cambios del rubro sin aplicar`
                : `${tenants.length === 1 ? 'La empresa de este rubro está' : `Las ${tenants.length} empresas de este rubro están`} al día`}
            </h2>
            <p className="text-xs text-slate-600">
              Editar el rubro no cambia a las empresas que ya lo usan: cada una conserva lo que recibió. Los cambios llegan solo cuando los aplicas aquí.
              El catálogo inicial nunca se vuelve a copiar.
            </p>
          </div>
        </div>
        {outdated.length > 0 && (
          <button
            type="button"
            disabled={selected.length === 0}
            onClick={openConfirm}
            className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors disabled:opacity-50 flex items-center gap-2 cursor-pointer shrink-0"
          >
            Aplicar a {selected.length} {selected.length === 1 ? 'empresa' : 'empresas'} <ArrowRight size={15} />
          </button>
        )}
      </div>

      {notice && (
        <div className={`mx-6 mt-4 p-3 rounded-xl border text-xs font-medium ${notice.type === 'ok' ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-red-50 border-red-200 text-red-600'}`}>
          {notice.text}
        </div>
      )}

      <ul className="divide-y divide-slate-100">
        {tenants.map((tenant) => {
          const isOutdated = tenant.outdated.length > 0;
          const isSelected = selected.includes(tenant.id);

          return (
            <li key={tenant.id} className="px-6 py-3.5 flex flex-wrap items-center gap-x-4 gap-y-2">
              {isOutdated ? (
                <input
                  type="checkbox"
                  checked={isSelected}
                  onChange={() => setSelected((prev) => (isSelected ? prev.filter((id) => id !== tenant.id) : [...prev, tenant.id]))}
                  aria-label={`Aplicar el rubro a ${tenant.name}`}
                  className="rounded border-slate-300 text-brand-ink focus:ring-brand"
                />
              ) : (
                <Check size={16} className="text-emerald-500" />
              )}

              <div className="flex items-center gap-2.5 min-w-[14rem] flex-1">
                <span className="p-1.5 rounded-lg bg-slate-100 text-slate-600"><Building2 size={14} /></span>
                <div className="min-w-0">
                  <span className="block text-sm font-semibold text-slate-800 truncate">{tenant.name}</span>
                  <span className="block text-xs text-slate-500">
                    {tenant.synced_at ? `Recibió el rubro el ${new Date(tenant.synced_at).toLocaleDateString()}` : 'Sin copia propia: lee el rubro directamente'}
                    {tenant.status !== 'active' ? ' · suspendida' : ''}
                  </span>
                </div>
              </div>

              {isOutdated ? (
                <div className="flex flex-wrap items-center gap-1.5">
                  {tenant.outdated.map((part) => (
                    <span key={part} className="px-2 py-0.5 rounded-md bg-amber-50 border border-amber-200 text-xs font-semibold text-amber-700">
                      {PART_LABELS[part] ?? part}
                    </span>
                  ))}
                </div>
              ) : (
                <span className="text-xs font-medium text-emerald-600">Al día</span>
              )}

              {isOutdated && <TenantChanges changes={tenant.changes} />}
            </li>
          );
        })}
      </ul>

      <AppModal
        isOpen={confirming}
        type="confirm"
        title={`¿Aplicar "${businessTypeName}" a ${selected.length} ${selected.length === 1 ? 'empresa' : 'empresas'}?`}
        message={
          <span className="block space-y-2 text-sm text-slate-600">
            <span className="block">
              Elige qué reciben del rubro tal como está ahora. Sus módulos no cambian: los que empiezan apagados valen solo para las empresas nuevas.
            </span>
            <span className="flex flex-wrap gap-2" data-apply-parts>
              {pendingParts.map((part) => {
                const on = parts.includes(part);
                return (
                  <button
                    key={part}
                    type="button"
                    data-apply-part={part}
                    aria-pressed={on}
                    onClick={() => setParts((prev) => (on ? prev.filter((p) => p !== part) : [...prev, part]))}
                    className={`px-3 py-1.5 text-xs font-semibold rounded-lg border transition-colors flex items-center gap-1.5 ${on ? 'border-brand bg-brand-soft/15 text-brand-ink' : 'border-slate-200 text-slate-600 hover:bg-slate-50'}`}
                  >
                    {on && <Check size={13} />} {PART_LABELS[part]}
                  </button>
                );
              })}
            </span>
            {chosenParts.length === 0 && <span className="block text-xs font-semibold text-red-600">Elige al menos una parte.</span>}
            <span className="block text-xs text-slate-500">
              Lo que cada empresa cambió por su cuenta (su vocabulario propio, los módulos que encendió o apagó) se conserva. Queda registrado en la bitácora.
            </span>
          </span>
        }
        confirmText={chosenParts.length === pendingParts.length ? 'Sí, aplicar todo' : 'Sí, aplicar lo elegido'}
        cancelText="Cancelar"
        isLoading={applying}
        maxWidth="max-w-lg"
        onConfirm={apply}
        onClose={() => setConfirming(false)}
      />
    </section>
  );
}
