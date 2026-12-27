'use client';

import Badge from '@/app/components/common/Badge';
import Select from '@/app/components/common/Select';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { PagedList } from '@/app/components/common/Pager';
import { labelClass } from '@/app/components/ui/forms/styles';
import { StarterTemplateForm } from '@/features/settings/components/WhatsAppStarterTemplates';
import { TEMPLATE_TONES } from '@/features/settings/components/WhatsAppTemplatesCatalog';
import { useCallback, useEffect, useState } from 'react';
import { ArrowLeft, Sparkles } from 'lucide-react';
import Link from 'next/link';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import type { CanalesSchemas } from '@/types/panel';

type Recipes = CanalesSchemas['AutomationRecipes'];
type Recipe = CanalesSchemas['AutomationRecipe'];

const GROUPS: Record<Recipe['group'], string> = { citas: 'Citas', volver: 'Para que vuelvan', fidelizar: 'Fidelizar', cobros: 'Cobros', opiniones: 'Opiniones' };

export default function AutomationRecipes({ isOpen, onClose, onCreated, canEdit, canTemplates = true }: {
  isOpen: boolean;
  onClose: () => void;
  onCreated: (id: string) => void;
  canEdit: boolean;
  canTemplates?: boolean;
}) {
  const [data, setData] = useState<Recipes | null>(null);
  const [chosen, setChosen] = useState('');
  const [starter, setStarter] = useState('');
  const [coupon, setCoupon] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(() => api.get<Recipes>('/automations/recipes').then((res) => setData(res.data)).catch((err) => setError(apiError(err, 'No se pudieron cargar las automatizaciones listas.'))), []);

  useEffect(() => { if (isOpen) load(); }, [isOpen, load]);

  const recipe = data?.items.find((item) => item.key === chosen) ?? null;
  const template = recipe?.templates.find((item) => item.key === starter) ?? null;

  const back = () => { setChosen(''); setStarter(''); setCoupon(''); setError(''); setNotice(''); };
  const close = () => { back(); onClose(); };

  const use = async () => {
    if (!recipe) return;
    try {
      setBusy(true);
      setError('');
      const res = await api.post<{ id: string }>(`/automations/recipes/${recipe.key}`, { coupon_id: recipe.needs_coupon ? coupon || null : null });
      close();
      onCreated(res.data.id);
    } catch (err) {
      setError(apiError(err, 'No se pudo crear la automatización.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <FormDrawer isOpen={isOpen} onClose={close} title={template?.label ?? recipe?.name ?? 'Listas para usar'} subtitle={template ? 'Revísala antes de enviarla a Meta' : recipe ? GROUPS[recipe.group] : 'Pensadas para tu tipo de negocio'} icon={<Sparkles size={18} />}>
      {!data && !error && <p className="text-sm text-slate-500">Cargando...</p>}

      {data && !recipe && (
        <div className="space-y-3">
          <p className="text-sm text-slate-600">Elige una, revisa sus textos y enciéndela cuando quieras. Todas empiezan apagadas.</p>
          <div className="rounded-xl border border-slate-200 overflow-hidden">
            <PagedList items={data.items} empty="No hay automatizaciones listas para tu negocio." renderRow={(item) => (
              <li key={item.key}>
                <button type="button" data-recipe={item.key} onClick={() => { setChosen(item.key); setNotice(''); }} className="w-full text-left px-4 py-3 hover:bg-slate-50">
                  <span className="flex flex-wrap items-center gap-2 text-sm font-bold text-brand-ink">{item.name}
                    <span className="text-xs font-medium text-slate-500">{GROUPS[item.group]}</span>
                    {item.created && <Badge tone={item.created.active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'} nowrap>{item.created.active ? 'Encendida' : 'Ya la tienes'}</Badge>}
                  </span>
                  <span className="block text-xs text-slate-500 mt-0.5">{item.about}</span>
                </button>
              </li>
            )} />
          </div>
        </div>
      )}

      {recipe && template && (
        <StarterTemplateForm key={template.key} item={template} onCancel={() => setStarter('')} onSent={(result) => { setStarter(''); setNotice(result.message); load(); }} />
      )}

      {data && recipe && !template && (
        <div className="space-y-4">
          <button type="button" data-recipe-back onClick={back} className="flex items-center gap-1.5 text-sm font-semibold text-brand-ink hover:underline"><ArrowLeft size={14} /> Ver todas</button>
          <p className="text-sm text-slate-600">{recipe.about}</p>
          <div>
            <span className={labelClass}>Qué hace, en orden</span>
            <ol className="rounded-xl border border-slate-200 divide-y divide-slate-100" data-recipe-steps>
              {recipe.steps.map((step, i) => <li key={i} className="flex gap-3 px-4 py-2.5 text-sm text-slate-700"><span className="font-bold text-brand-ink tabular-nums">{i + 1}</span>{step.text}</li>)}
            </ol>
          </div>
          <div>
            <span className={labelClass}>Sus mensajes</span>
            <ul className="rounded-xl border border-slate-200 divide-y divide-slate-100">
              {recipe.templates.map((item) => {
                const sent = item.template && item.template.status !== 'REJECTED';
                return (
                  <li key={item.key} className="px-4 py-3 space-y-1.5" data-recipe-template={item.key}>
                    <span className="flex flex-wrap items-center gap-2 text-sm font-bold text-slate-800">{item.label}
                      {data.whatsapp && item.template && <Badge tone={TEMPLATE_TONES[item.template.status]} nowrap>{item.template.status_label}</Badge>}
                    </span>
                    <span className="block text-xs text-slate-600">{item.body}</span>
                    {item.template?.reason_label && <span className="block text-xs text-rose-700">Motivo de Meta: {item.template.reason_label}</span>}
                    {data.whatsapp && canTemplates && !sent && <button type="button" data-recipe-review onClick={() => { setStarter(item.key); setNotice(''); }} className="px-3 py-1.5 text-xs font-semibold border border-slate-200 rounded-lg text-slate-700 hover:bg-slate-50">Revisar y enviar a Meta</button>}
                  </li>
                );
              })}
            </ul>
            <p className="text-xs text-slate-500 mt-1.5">{data.whatsapp ? 'Podrás encenderla cuando Meta apruebe sus mensajes.' : 'Saldrán por correo. Si conectas WhatsApp, podrás cambiarlos.'} {recipe.notes}</p>
          </div>
          {recipe.needs_coupon && !recipe.created && (
            <div className="space-y-1">
              <span className={labelClass}>Cupón que vas a regalar</span>
              {data.coupons.length > 0
                ? <Select ariaLabel="Cupón que vas a regalar" value={coupon} placeholder="Elige un cupón" options={data.coupons.map((c) => ({ value: c.id, label: c.code }))} onChange={(e) => setCoupon(String(e.target.value))} />
                : <p className="text-sm text-slate-600">Primero <Link href="/coupons" className="font-semibold text-brand-ink underline underline-offset-2">crea un cupón</Link>.</p>}
            </div>
          )}
          <SuccessAlert message={notice} />
          <ErrorAlert message={error} />
          <div className="flex justify-end gap-2 pt-2">
            {recipe.created
              ? <button type="button" data-recipe-open onClick={() => { const id = recipe.created?.id; close(); if (id) onCreated(id); }} className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover">Abrir la que ya tienes</button>
              : canEdit && <button type="button" data-recipe-use disabled={busy || (recipe.needs_coupon && !coupon)} onClick={use} className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">{busy ? 'Creando...' : 'Usar esta, apagada'}</button>}
          </div>
        </div>
      )}
      {!recipe && <ErrorAlert message={error} />}
    </FormDrawer>
  );
}
