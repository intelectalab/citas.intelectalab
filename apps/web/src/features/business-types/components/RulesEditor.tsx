'use client';

import { useState } from 'react';
import { Loader2, Search } from 'lucide-react';
import Switch from '@/app/components/common/Switch';
import Select from '@/app/components/common/Select';
import { ErrorAlert } from '@/app/components/common/Alert';
import { ruleValueLabel, useRuleGroups, type RuleDefinition, type RuleValue } from '../ruleCatalog';

interface RulesEditorProps {
  value: Record<string, RuleValue>;
  onChange: (value: Record<string, RuleValue>) => void;
}

const plain = (text: string) => text.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');

export default function RulesEditor({ value, onChange }: RulesEditorProps) {
  const { groups, loading, error } = useRuleGroups();
  const [search, setSearch] = useState('');

  const setRule = (key: string, next: RuleValue | undefined) => {
    const updated = { ...value };
    if (next === undefined) {
      delete updated[key];
    } else {
      updated[key] = next;
    }
    onChange(updated);
  };

  const renderControl = (rule: RuleDefinition) => {
    const current = value[rule.key];

    if (rule.type === 'bool') {
      return <Switch checked={current === undefined ? rule.factory === true : current === true} onChange={(checked) => setRule(rule.key, checked)} label={rule.label} />;
    }

    if (rule.type === 'select') {
      const numeric = typeof rule.options?.[0]?.value === 'number';
      return (
        <div className="w-56 shrink-0">
          <Select
            ariaLabel={rule.label}
            placeholder="Como viene"
            value={current === undefined ? '' : String(current)}
            onChange={(e) => setRule(rule.key, e.target.value === '' ? undefined : numeric ? Number(e.target.value) : String(e.target.value))}
            options={(rule.options ?? []).map((option) => ({ value: String(option.value), label: option.label }))}
          />
        </div>
      );
    }

    return (
      <div className="flex items-stretch shrink-0 border border-slate-200 rounded-lg overflow-hidden bg-white focus-within:ring-2 focus-within:ring-brand/20 focus-within:border-brand">
        <input
          type="number"
          min={rule.min ?? 0}
          max={rule.max ?? undefined}
          step={rule.decimal ? 'any' : 1}
          aria-label={rule.label}
          data-rule={rule.key}
          value={current === undefined ? '' : String(current)}
          onChange={(e) => setRule(rule.key, e.target.value === '' ? undefined : Number(e.target.value))}
          className="w-20 text-sm text-right px-2 py-1.5 text-slate-800 outline-none bg-transparent placeholder:text-slate-500"
          placeholder={rule.factory === null || rule.factory === undefined ? '—' : String(rule.factory)}
        />
      </div>
    );
  };

  if (loading) {
    return (
      <div className="flex items-center gap-2 text-sm text-slate-500 py-6 justify-center">
        <Loader2 size={16} className="animate-spin" /> Cargando las reglas…
      </div>
    );
  }

  if (error) {
    return <ErrorAlert message={error} />;
  }

  const allRules = groups.flatMap((group) => group.rules);
  const activeRules = allRules.filter((rule) => (rule.type === 'bool' ? value[rule.key] === true : value[rule.key] !== undefined));
  const term = plain(search.trim());
  const shown = groups
    .map((group) => ({ ...group, rules: term ? group.rules.filter((rule) => plain(`${rule.label} ${rule.desc} ${group.title}`).includes(term)) : group.rules }))
    .filter((group) => group.rules.length > 0);

  return (
    <div className="space-y-5">
      <p className="text-xs text-slate-500">
        Cómo trabaja una empresa de este rubro desde el primer día: adelantos, cancelaciones, fichas, propinas.
        Son las mismas {allRules.length} reglas que cada empresa ve en su Configuración y puede cambiar después. Un número vacío deja el valor de fábrica (el que se ve en gris).
      </p>

      <div className="rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-3 space-y-2">
        <span className="block text-[11px] font-bold uppercase tracking-wider text-slate-500">
          {activeRules.length === 0 ? 'Este rubro no tiene reglas activas' : `Activas en este rubro (${activeRules.length})`}
        </span>
        {activeRules.length === 0 ? (
          <span className="block text-xs text-slate-500">Enciende un interruptor o escribe un número en las listas de abajo.</span>
        ) : (
          <div className="flex flex-wrap gap-1.5">
            {activeRules.map((rule) => (
              <span key={rule.key} className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white border border-emerald-200 text-xs font-medium text-slate-700">
                <span className="w-1.5 h-1.5 rounded-full bg-emerald-500" />
                {rule.label}
                {rule.type !== 'bool' && <span className="font-bold text-brand-ink">{ruleValueLabel(rule, value[rule.key])}</span>}
              </span>
            ))}
          </div>
        )}
      </div>

      <label className="flex items-center gap-2 border border-slate-200 rounded-lg px-3 py-2 bg-white focus-within:ring-2 focus-within:ring-brand/20 focus-within:border-brand">
        <Search size={15} className="text-slate-500 shrink-0" />
        <input
          type="search"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          placeholder="Buscar una regla, por ejemplo: adelanto"
          aria-label="Buscar una regla"
          className="w-full text-sm text-slate-800 outline-none bg-transparent placeholder:text-slate-500"
        />
      </label>

      {shown.length === 0 && <p className="text-xs text-slate-500">Ninguna regla coincide con «{search}».</p>}

      {shown.map((group) => (
        <div key={group.key} className="space-y-1">
          <span className="block text-[11px] font-bold uppercase tracking-wider text-slate-500 pb-1">{group.title}</span>
          <div className="border border-slate-200 rounded-xl divide-y divide-slate-100 bg-white">
            {group.rules.map((rule) => (
              <div key={rule.key} className="flex items-center justify-between gap-4 px-3.5 py-3">
                <div className="min-w-0">
                  <span className="block text-sm font-medium text-slate-800">{rule.label}</span>
                  {rule.desc && <span className="block text-xs text-slate-500">{rule.desc}</span>}
                </div>
                {renderControl(rule)}
              </div>
            ))}
          </div>
        </div>
      ))}
    </div>
  );
}
