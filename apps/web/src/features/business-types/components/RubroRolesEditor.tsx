'use client';

import { useEffect, useState } from 'react';
import { ChevronDown, RotateCcw } from 'lucide-react';
import { api } from '@/lib/axios';
import Select from '@/app/components/common/Select';
import type { RubrosSchemas } from '@/types/panel';

type TemplateRole = RubrosSchemas['TemplateRole'];
type Catalog = RubrosSchemas['RubroRoleCatalog'];

interface RubroRolesEditorProps {
  value: Record<string, TemplateRole> | undefined;
  onChange: (roles: Record<string, TemplateRole>) => void;
}

const inputClass =
  'w-full text-sm border border-slate-200 rounded-lg px-3 py-2 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none bg-white';
const labelClass = 'block text-[11px] font-semibold uppercase tracking-wider text-slate-600 mb-1';

export default function RubroRolesEditor({ value, onChange }: RubroRolesEditorProps) {
  const [catalog, setCatalog] = useState<Catalog | null>(null);
  const [open, setOpen] = useState<string | null>(null);
  const [error, setError] = useState('');
  const roles = value ?? {};

  useEffect(() => {
    api.get<Catalog>('/admin/business-type-roles')
      .then((res) => setCatalog(res.data))
      .catch(() => setError('No se pudo cargar la lista de roles.'));
  }, []);

  if (error) return <p className="text-xs text-red-600">{error}</p>;
  if (!catalog) return <p className="text-xs text-slate-500">Cargando roles…</p>;

  const set = (slug: string, patch: Partial<TemplateRole> | null) => {
    const next = { ...roles };
    if (patch === null) delete next[slug];
    else next[slug] = { ...(next[slug] ?? {}), ...patch };
    onChange(next);
  };

  return (
    <div className="space-y-2" data-rubro-roles>
      <p className="text-xs text-slate-500">
        Con qué roles nace cada empresa de este rubro. Lo que no cambies queda como viene de fábrica. Las empresas que ya existen lo reciben solo si usan «Volver a como nació» en el rol.
      </p>

      {catalog.roles.map((base) => {
        const own = roles[base.slug];
        const permissions = own?.permissions ?? base.permissions;
        const changed = Boolean(own);
        const isOpen = open === base.slug;

        const toggle = (name: string) => {
          const list = permissions.includes(name) ? permissions.filter((item) => item !== name) : [...permissions, name];
          set(base.slug, { permissions: list });
        };

        return (
          <div key={base.slug} className={`border rounded-lg bg-white ${isOpen ? 'border-brand-accent/50 shadow-sm' : 'border-slate-200'}`} data-rubro-role={base.slug}>
            <button type="button" onClick={() => setOpen(isOpen ? null : base.slug)} className="w-full flex items-center gap-2 px-3 py-2 text-left">
              <span className="flex-1 min-w-0 text-sm font-semibold text-slate-800 truncate">{own?.name || base.name}</span>
              {changed && <span className="px-2 py-0.5 text-[11px] font-medium bg-amber-50 text-amber-700 rounded-md shrink-0">Cambiado en este rubro</span>}
              <span className="text-[11px] text-slate-500 shrink-0">{permissions.length} permisos</span>
              <ChevronDown size={14} className={`text-slate-500 transition-transform ${isOpen ? 'rotate-180' : ''}`} />
            </button>

            {isOpen && (
              <div className="px-3 pb-3 pt-2 space-y-3 border-t border-slate-100">
                <div className="grid grid-cols-2 gap-2">
                  <div>
                    <label className={labelClass}>Nombre</label>
                    <input type="text" maxLength={60} value={own?.name ?? ''} placeholder={base.name} onChange={(e) => set(base.slug, { name: e.target.value || undefined })} className={inputClass} />
                  </div>
                  <div>
                    <label className={labelClass}>Qué ve</label>
                    <Select
                      ariaLabel={`Qué ve ${base.name}`}
                      clearable={false}
                      value={own?.scope ?? base.scope}
                      onChange={(e) => set(base.slug, { scope: String(e.target.value) as TemplateRole['scope'] })}
                      options={Object.entries(catalog.scopes).map(([scope, label]) => ({ value: scope, label }))}
                    />
                  </div>
                </div>

                <div className="max-h-72 overflow-y-auto space-y-2 pr-1">
                  {catalog.modules.map((module) => (
                    <div key={module.key}>
                      <span className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 mb-1">{module.label}</span>
                      <div className="space-y-1">
                        {module.actions.map((action) => (
                          <label key={action.name} className="flex items-start gap-2 text-xs text-slate-700 cursor-pointer">
                            <input type="checkbox" checked={permissions.includes(action.name)} onChange={() => toggle(action.name)} className="mt-0.5 rounded border-slate-300 text-brand-ink focus:ring-brand" />
                            {action.label}
                          </label>
                        ))}
                      </div>
                    </div>
                  ))}
                </div>

                {changed && (
                  <button type="button" onClick={() => set(base.slug, null)} className="inline-flex items-center gap-1 text-xs font-bold text-brand-accent hover:text-brand-ink transition-colors">
                    <RotateCcw size={13} /> Dejarlo como viene de fábrica
                  </button>
                )}
              </div>
            )}
          </div>
        );
      })}
    </div>
  );
}
