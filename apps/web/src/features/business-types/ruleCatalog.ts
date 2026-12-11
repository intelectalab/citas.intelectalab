import { useEffect, useState } from 'react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import type { RubrosSchemas } from '@/types/panel';

export type RuleValue = RubrosSchemas['RuleValue'];

export type RuleDefinition = RubrosSchemas['RuleDefinition'];

export interface RuleGroup {
  key: string;
  title: string;
  rules: RuleDefinition[];
}

type CatalogResponse = RubrosSchemas['RuleCatalogResponse'];

let cached: Promise<RuleGroup[]> | null = null;

export function loadRuleGroups(): Promise<RuleGroup[]> {
  cached ??= api.get<CatalogResponse>('/admin/business-type-rules')
    .then((res) => Object.entries(res.data.groups)
      .map(([key, title]) => ({ key, title, rules: res.data.rules.filter((rule) => rule.group === key) }))
      .filter((group) => group.rules.length > 0))
    .catch((err) => {
      cached = null;
      throw err;
    });

  return cached;
}

export function ruleValueLabel(rule: RuleDefinition, value: RuleValue | undefined): string {
  if (rule.type === 'bool') return value === true ? 'Sí' : 'No';
  if (rule.type === 'select') return rule.options?.find((option) => String(option.value) === String(value))?.label ?? String(value);
  return String(value);
}

export function useRuleGroups() {
  const [groups, setGroups] = useState<RuleGroup[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  useEffect(() => {
    let alive = true;
    loadRuleGroups()
      .then((data) => { if (alive) setGroups(data); })
      .catch((err) => { if (alive) setError(apiError(err, 'No se pudo cargar el catálogo de reglas.')); })
      .finally(() => { if (alive) setLoading(false); });
    return () => { alive = false; };
  }, []);

  return { groups, loading, error };
}
