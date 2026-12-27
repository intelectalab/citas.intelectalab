'use client';

import { Loader2, Plus, Users } from 'lucide-react';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { labelClass } from '@/app/components/ui/forms/styles';
import ConditionFields from '@/features/automations/components/ConditionFields';
import { emptyCondition } from '@/features/automations/flows';
import { useVocabulary } from '@/hooks/useVocabulary';
import type { Audience, CampaignOptions } from '../campaigns';
import { excludedRows, type WizardDraft } from '../wizard';

interface WizardAudienceProps {
  draft: WizardDraft;
  options: CampaignOptions;
  audience: Audience | null;
  counting: boolean;
  onChange: (changes: Partial<WizardDraft>) => void;
}

const RECENT = [3, 7, 14, 30];

export default function WizardAudience({ draft, options, audience, counting, onChange }: WizardAudienceProps) {
  const vocab = useVocabulary();
  const clients = vocab.clients.toLowerCase();
  const group = options.groups.find((g) => g.key === draft.group);
  const scope = options.branch_scope;
  const picker = {
    service: { label: 'Servicio', value: draft.serviceId, set: (serviceId: string) => onChange({ serviceId }), list: options.services.map((s) => ({ value: s.id, label: s.name })) },
    branch: { label: 'Sede', value: draft.branchId, set: (branchId: string) => onChange({ branchId }), list: options.branches.map((b) => ({ value: b.id, label: b.name })) },
    tag: { label: 'Etiqueta', value: draft.tagId, set: (tagId: string) => onChange({ tagId }), list: options.tags.map((t) => ({ value: t.id, label: `${t.name} (${t.customers})` })) },
  };
  const need = group?.needs ? picker[group.needs] : null;

  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
      <div className="space-y-6 lg:col-span-2">
        <section className="space-y-3">
          <SectionTitle>A quién le llega</SectionTitle>
          <div>
            <span className={labelClass}>Grupo</span>
            <Select ariaLabel="Grupo de clientes" clearable={false} value={draft.group} options={options.groups.map((g) => ({ value: g.key, label: g.label }))} onChange={(e) => onChange({ group: String(e.target.value) })} />
            {group && <p className="mt-1 text-xs text-slate-500">{group.hint}</p>}
          </div>
          {need && (
            <div>
              <span className={labelClass}>{need.label}</span>
              <Select ariaLabel={need.label} placeholder="Elige" clearable={false} value={need.value} options={need.list} onChange={(e) => need.set(String(e.target.value))} />
            </div>
          )}
          {scope && (
            <div className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 px-3 py-2.5" data-branch-scope>
              <span className="text-sm text-slate-700">Solo {clients} de mi sede ({scope.branch_name}): quienes tuvieron una cita ahí en los últimos 12 meses.</span>
              {scope.can_choose && <Switch checked={draft.onlyBranch} onChange={(onlyBranch) => onChange({ onlyBranch })} label={`Solo ${clients} de mi sede`} />}
            </div>
          )}
        </section>

        <section className="space-y-3" data-conditions>
          <SectionTitle>Condiciones</SectionTitle>
          <p className="text-xs text-slate-500">Opcional. Deben cumplirse todas. Puedes poner hasta {options.max_conditions}.</p>
          {draft.conditions.map((condition, index) => (
            <ConditionFields key={index} index={index} condition={condition} fields={options.conditions}
              onChange={(next) => onChange({ conditions: draft.conditions.map((c, i) => (i === index ? next : c)) })}
              onRemove={() => onChange({ conditions: draft.conditions.filter((_, i) => i !== index) })} />
          ))}
          {draft.conditions.length < options.max_conditions && (
            <button type="button" data-add-condition onClick={() => onChange({ conditions: [...draft.conditions, emptyCondition(options.conditions)] })} className="inline-flex items-center gap-1.5 text-xs font-bold text-brand-accent hover:text-brand-ink"><Plus size={14} /> Agregar una condición</button>
          )}
        </section>

        <section className="space-y-3" data-exclusions>
          <SectionTitle>A quién no le llega</SectionTitle>
          <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 px-3 py-2.5">
            <span className="text-sm text-slate-700">Quienes recibieron otra promoción hace poco</span>
            <span className="flex items-center gap-3">
              {draft.recentDays > 0 && <span className="w-32"><Select ariaLabel="Días desde la última promoción" clearable={false} value={draft.recentDays} options={[...new Set([...RECENT, draft.recentDays])].sort((a, b) => a - b).map((d) => ({ value: d, label: `${d} ${d === 1 ? 'día' : 'días'}` }))} onChange={(e) => onChange({ recentDays: Number(e.target.value) })} /></span>}
              <Switch checked={draft.recentDays > 0} onChange={(on) => onChange({ recentDays: on ? options.exclusions.recent_days || 7 : 0 })} label="No enviar a quienes recibieron otra promoción hace poco" />
            </span>
          </div>
          <div className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 px-3 py-2.5">
            <span className="text-sm text-slate-700">Quienes ya tienen una próxima cita</span>
            <Switch checked={draft.hasNext} onChange={(hasNext) => onChange({ hasNext })} label="No enviar a quienes ya tienen una próxima cita" />
          </div>
          <p className="text-xs text-slate-500">Quienes no aceptaron promociones nunca la reciben. Eso no se puede cambiar.</p>
        </section>
      </div>

      <AudienceCount audience={audience} counting={counting} options={options} recentDays={draft.recentDays} />
    </div>
  );
}

export function AudienceCount({ audience, counting, options, recentDays }: { audience: Audience | null; counting: boolean; options: CampaignOptions; recentDays: number }) {
  const vocab = useVocabulary();
  const rows = audience ? excludedRows(audience, options, recentDays) : [];

  return (
    <aside className="h-fit space-y-3 rounded-2xl border border-slate-200 bg-brand-tint p-4" aria-live="polite" data-audience-count>
      <span className="flex items-center gap-2 text-xs font-semibold text-slate-600">{counting ? <Loader2 size={16} className="animate-spin" /> : <Users size={16} />} La recibirán</span>
      {audience ? (
        <>
          <p className="text-3xl font-extrabold text-brand-ink" data-eligible={audience.eligible}>{audience.eligible}</p>
          <p className="text-xs text-slate-600">de {audience.total} {audience.total === 1 ? vocab.client.toLowerCase() : vocab.clients.toLowerCase()} del grupo</p>
          {audience.channel === 'both' && <p className="text-xs text-slate-600">{audience.channels.whatsapp?.eligible ?? 0} por WhatsApp y {audience.channels.email?.eligible ?? 0} por correo</p>}
          {rows.length > 0 && (
            <ul className="space-y-1.5 border-t border-slate-200 pt-3">
              {rows.map((row) => <li key={row.key} data-excluded={row.key} className="flex justify-between gap-3 text-xs text-slate-600"><span>{row.label}</span><span className="font-bold">{row.count}</span></li>)}
            </ul>
          )}
        </>
      ) : <p className="text-sm text-slate-600">{counting ? 'Contando…' : 'Completa el grupo para ver a cuántas personas les llega.'}</p>}
    </aside>
  );
}
