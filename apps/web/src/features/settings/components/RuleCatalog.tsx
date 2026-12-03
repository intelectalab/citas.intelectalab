'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import { Pencil, Plus, RotateCcw, Search, SlidersHorizontal, X } from 'lucide-react';
import BackLink from '@/app/components/common/BackLink';
import Button from '@/app/components/common/Button';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { apiError } from '@/features/appointments/appointments';

type RuleValue = boolean | number | string | string[];

interface Rule {
  key: string;
  group: string;
  group_label: string;
  type: 'bool' | 'number' | 'select' | 'list';
  label: string;
  desc: string;
  value: RuleValue;
  factory: RuleValue;
  changed: boolean;
  stored_as: string | null;
  managed_in: string | null;
  admin_only?: boolean;
  decimal: boolean;
  min: number | null;
  max: number | null;
  options: { value: string | number; label: string }[] | null;
}

const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs';

const normalize = (text: string) => text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

const showRule = (rule: Rule, value: RuleValue) => {
  if (rule.type === 'bool') return value ? 'Sí' : 'No';
  if (rule.type === 'list') return Array.isArray(value) ? value.join(', ') : String(value);
  if (rule.type === 'select') return rule.options?.find((o) => String(o.value) === String(value))?.label ?? String(value);
  return String(value);
};

export default function RuleCatalog() {
  const { can, user } = useAuth();
  const canEdit = can('settings.edit');
  const isAdmin = Boolean(user?.is_tenant_admin);
  const [rules, setRules] = useState<Rule[] | null>(null);
  const [groups, setGroups] = useState<Record<string, string>>({});
  const [group, setGroup] = useState('all');
  const [onlyChanged, setOnlyChanged] = useState(false);
  const [term, setTerm] = useState('');
  const [editing, setEditing] = useState<Rule | null>(null);
  const [draft, setDraft] = useState<RuleValue>('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [formError, setFormError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(() => {
    api.get('/settings/rules')
      .then((res) => { setRules(res.data.rules); setGroups(res.data.groups); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar las reglas.')));
  }, []);

  useEffect(() => { load(); }, [load]);

  const replace = (rule: Rule) => setRules((list) => (list ?? []).map((r) => (r.key === rule.key ? rule : r)));

  const open = (rule: Rule) => {
    setEditing(rule);
    setDraft(rule.value);
    setFormError('');
  };

  const save = async () => {
    if (!editing) return;
    setBusy(true);
    setFormError('');
    try {
      const res = await api.put(`/settings/rules/${editing.key}`, { value: draft });
      replace(res.data.rule);
      setNotice(`Se guardó «${editing.label}».`);
      setEditing(null);
    } catch (err) {
      setFormError(apiError(err, 'No se pudo guardar la regla.'));
    } finally {
      setBusy(false);
    }
  };

  const reset = async (rule: Rule) => {
    setBusy(true);
    try {
      const res = await api.post(`/settings/rules/${rule.key}/reset`);
      replace(res.data.rule);
      setNotice(`«${rule.label}» volvió al valor de fábrica.`);
      setEditing(null);
    } catch (err) {
      setError(apiError(err, 'No se pudo restablecer la regla.'));
    } finally {
      setBusy(false);
    }
  };

  const all = useMemo(() => rules ?? [], [rules]);
  const needle = normalize(term.trim());
  const visible = all.filter((rule) =>
    (group === 'all' || rule.group === group)
    && (!onlyChanged || rule.changed)
    && (!needle || normalize(`${rule.label} ${rule.desc} ${rule.key}`).includes(needle)),
  );
  const grouped = Object.keys(groups).map((id) => ({ id, label: groups[id], rules: visible.filter((r) => r.group === id) })).filter((g) => g.rules.length > 0);
  const changedCount = all.filter((r) => r.changed).length;

  return (
    <div className="space-y-6 mb-8" data-rule-catalog>
      <BackLink href="/settings">Configuración</BackLink>

      <div className="flex flex-col gap-1">
        <h1 className="text-2xl font-bold text-slate-900">Todas las reglas del negocio</h1>
        <p className="text-sm text-slate-500">Cada regla con su nombre, cómo viene de fábrica y cómo la tiene tu empresa. Los cambios quedan en la Auditoría.</p>
      </div>

      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      <div className={`${cardClass} p-4 flex flex-col sm:flex-row gap-3 sm:items-center`}>
        <div className="relative flex-1">
          <Search size={16} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-500" />
          <input value={term} onChange={(e) => setTerm(e.target.value)} placeholder="Buscar una regla" aria-label="Buscar una regla" className={`${inputClass} pl-9`} data-rule-search />
        </div>
        <div className="sm:w-64">
          <Select ariaLabel="Tema" value={group} clearable={false} onChange={(e) => setGroup(String(e.target.value))} options={[{ value: 'all', label: 'Todos los temas' }, ...Object.entries(groups).map(([value, label]) => ({ value, label }))]} />
        </div>
        <label className="flex items-center gap-2 text-sm text-slate-600">
          <Switch checked={onlyChanged} onChange={setOnlyChanged} label="Solo las cambiadas" />
          Solo las cambiadas ({changedCount})
        </label>
      </div>

      {rules && grouped.length === 0 && <p className="text-sm text-slate-500 px-1">Ninguna regla coincide con la búsqueda.</p>}

      {grouped.map((g) => (
        <section key={g.id} className={cardClass} data-rule-group={g.id}>
          <h2 className="px-5 py-3.5 border-b border-slate-100 text-sm font-bold text-slate-800">{g.label}</h2>
          <ul className="divide-y divide-slate-100">
            {g.rules.map((rule) => (
              <li key={rule.key} className="px-5 py-3.5 flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-4" data-rule={rule.key}>
                <div className="flex-1 min-w-0">
                  <p className="text-sm font-semibold text-slate-800">{rule.label}</p>
                  <p className="text-xs text-slate-500">{rule.desc}</p>
                  {rule.managed_in && <p className="text-xs text-slate-500 mt-0.5">Se cambia en {rule.managed_in}.</p>}
                  {rule.admin_only && !isAdmin && <p className="text-xs text-slate-500 mt-0.5" data-rule-admin-only>Solo el administrador de la empresa puede cambiarla.</p>}
                </div>
                <div className="flex items-center gap-3 sm:justify-end">
                  <div className="text-left sm:text-right">
                    <span className={`block text-sm font-bold ${rule.changed ? 'text-brand-ink' : 'text-slate-700'}`} data-rule-value>{showRule(rule, rule.value)}</span>
                    <span className="block text-xs text-slate-500">{rule.changed ? `De fábrica: ${showRule(rule, rule.factory)}` : 'Como viene de fábrica'}</span>
                  </div>
                  {canEdit && !rule.managed_in && (!rule.admin_only || isAdmin) && (
                    <button type="button" onClick={() => open(rule)} aria-label={`Cambiar ${rule.label}`} data-rule-edit={rule.key} className="p-2 text-slate-500 hover:text-brand-accent hover:bg-brand-soft/20 rounded-lg transition-colors">
                      <Pencil size={16} />
                    </button>
                  )}
                </div>
              </li>
            ))}
          </ul>
        </section>
      ))}

      <FormDrawer isOpen={!!editing} onClose={() => setEditing(null)} title={editing?.label ?? ''} subtitle={editing?.group_label} icon={<SlidersHorizontal size={18} />}>
        {editing && (
          <div className="space-y-5" data-rule-form={editing.key}>
            <p className="text-sm text-slate-600">{editing.desc}</p>
            <ErrorAlert message={formError} />

            {editing.type === 'bool' && (
              <label className="flex items-center gap-3 text-sm text-slate-700">
                <Switch checked={!!draft} onChange={(v) => setDraft(v)} label={editing.label} />
                {draft ? 'Sí' : 'No'}
              </label>
            )}

            {editing.type === 'select' && (
              <Select label="Valor" value={draft as string | number} clearable={false} onChange={(e) => setDraft(e.target.value)} options={editing.options ?? []} />
            )}

            {editing.type === 'list' && Array.isArray(draft) && (
              <div className="space-y-2" data-rule-list>
                {draft.map((item, index) => (
                  <div key={index} className="flex items-center gap-2">
                    <input
                      value={item}
                      maxLength={40}
                      aria-label={`Opción ${index + 1}`}
                      onChange={(e) => setDraft(draft.map((v, i) => (i === index ? e.target.value : v)))}
                      className={inputClass}
                      data-rule-list-item
                    />
                    <button type="button" onClick={() => setDraft(draft.filter((_, i) => i !== index))} aria-label={`Quitar ${item || 'opción'}`} disabled={draft.length <= 1} className="p-2 text-slate-500 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors disabled:opacity-40" data-rule-list-remove>
                      <X size={16} />
                    </button>
                  </div>
                ))}
                {draft.length < 20 && (
                  <button type="button" onClick={() => setDraft([...draft, ''])} className="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-accent hover:text-brand-ink" data-rule-list-add>
                    <Plus size={15} /> Agregar opción
                  </button>
                )}
              </div>
            )}

            {editing.type === 'number' && (
              <div>
                <label className={labelClass} htmlFor="rule-value">Valor</label>
                <input id="rule-value" type="number" inputMode="decimal" step={editing.decimal ? '0.01' : '1'} min={editing.min ?? undefined} max={editing.max ?? undefined} value={String(draft)} onChange={(e) => setDraft(e.target.value)} className={inputClass} data-rule-input />
                {editing.min !== null && editing.max !== null && <p className="text-xs text-slate-500 mt-1">Entre {editing.min} y {editing.max}.</p>}
              </div>
            )}

            <p className="text-xs text-slate-500">De fábrica: <span className="font-semibold">{showRule(editing, editing.factory)}</span></p>

            <div className="flex flex-wrap gap-2 justify-end pt-2">
              {editing.changed && (
                <Button variant="secondary" type="button" disabled={busy} onClick={() => reset(editing)} className="inline-flex items-center gap-1.5" data-rule-reset>
                  <RotateCcw size={14} /> Volver al de fábrica
                </Button>
              )}
              <Button variant="primary" type="button" disabled={busy} onClick={save} data-rule-save>Guardar</Button>
            </div>
          </div>
        )}
      </FormDrawer>
    </div>
  );
}
