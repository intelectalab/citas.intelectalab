'use client';

import { useEffect, useState } from 'react';
import { Loader2, SlidersHorizontal } from 'lucide-react';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import type { PlataformaSchemas } from '@/types/panel';
import { apiError } from '@/features/appointments/appointments';

type Rules = PlataformaSchemas['PlatformRules'];
type Rule = PlataformaSchemas['PlatformRule'];
type Value = PlataformaSchemas['PlatformRuleValue'];

const show = (rule: Rule, value: Value) => (rule.type === 'bool' ? (value ? 'Sí' : 'No') : rule.options?.find((option) => option.value === value)?.label ?? String(value));

export default function PlatformRules() {
  const [data, setData] = useState<Rules | null>(null);
  const [draft, setDraft] = useState<Record<string, Value>>({});
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api.get<Rules>('/admin/platform-rules').then((res) => setData(res.data)).catch((err) => setError(apiError(err, 'No se pudieron cargar las reglas.')));
  }, []);

  const valueOf = (rule: Rule) => draft[rule.key] ?? rule.value;
  const change = (rule: Rule, value: Value) => { setNotice(''); setDraft((current) => ({ ...current, [rule.key]: value })); };
  const changed = (data?.rules ?? []).filter((rule) => rule.key in draft && String(draft[rule.key]) !== String(rule.value));

  const save = async () => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = await api.put<Rules>('/admin/platform-rules', Object.fromEntries(changed.map((rule) => [rule.key, draft[rule.key]])));
      setData(res.data);
      setDraft({});
      setNotice('Listo: las reglas ya valen.');
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-6 space-y-5" data-platform-rules>
      <div>
        <SectionTitle><SlidersHorizontal size={16} className="text-brand-accent" /> Reglas de la plataforma</SectionTitle>
        <p className="text-sm text-slate-500 mt-1">Cómo se comporta el sistema para todos los negocios. Lo que cambia cada negocio está en su propia configuración.</p>
      </div>
      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />
      {data && Object.entries(data.groups).map(([group, title]) => (
        <div key={group} className="space-y-1">
          <h3 className="text-sm font-bold text-slate-800">{title}</h3>
          <ul className="divide-y divide-slate-100">
            {data.rules.filter((rule) => rule.group === group).map((rule) => (
              <li key={rule.key} className="py-3.5 flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-6" data-platform-rule={rule.key}>
                <div className="flex-1 min-w-0">
                  <span className="block text-sm font-semibold text-slate-800">{rule.label}</span>
                  <span className="block text-xs text-slate-500">{rule.desc}</span>
                  {String(valueOf(rule)) !== String(rule.factory) && <span className="block text-xs text-slate-500 mt-0.5">De fábrica: {show(rule, rule.factory)}</span>}
                </div>
                <div className={rule.type === 'select' ? 'sm:w-64 shrink-0' : 'sm:w-28 shrink-0 flex sm:justify-end'}>
                  {rule.type === 'bool' ? <Switch checked={Boolean(valueOf(rule))} onChange={(on) => change(rule, on)} label={rule.label} />
                    : rule.type === 'select' ? <Select ariaLabel={rule.label} clearable={false} value={String(valueOf(rule))} options={rule.options ?? []} onChange={(e) => change(rule, String(e.target.value))} />
                    : <input aria-label={rule.label} inputMode="numeric" value={String(valueOf(rule))} onChange={(e) => change(rule, e.target.value.replace(/\D/g, '').slice(0, 5))} className={`${inputClass} text-right`} />}
                </div>
              </li>
            ))}
          </ul>
        </div>
      ))}
      {data && (
        <button type="button" data-platform-rules-save disabled={busy || changed.length === 0} onClick={save} className="inline-flex items-center gap-2 px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">
          {busy && <Loader2 size={15} className="animate-spin" />} Guardar
        </button>
      )}
    </section>
  );
}
