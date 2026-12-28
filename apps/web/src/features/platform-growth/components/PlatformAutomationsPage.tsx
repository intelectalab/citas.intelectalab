'use client';

import { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { Plus, Workflow } from 'lucide-react';
import { ErrorAlert, LoadError, SuccessAlert } from '@/app/components/common/Alert';
import Button from '@/app/components/common/Button';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { unitMoney } from '@/features/wallet/wallet';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import { AUTOMATIONS, people, type PlatformAutomation, type PlatformAutomationOptions, type PlatformAutomations } from '../growth';
import Figures from './Figures';
import SendingNotice from './SendingNotice';

const AREAS = [{ id: 'all', label: 'Todas' }, { id: 'sell', label: 'Vender' }, { id: 'collect', label: 'Cobrar' }, { id: 'keep', label: 'Conservar' }] as const;

export default function PlatformAutomationsPage() {
  const router = useRouter();
  const [area, setArea] = useState<(typeof AREAS)[number]['id']>('all');
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [creating, setCreating] = useState<{ name: string; trigger: string } | null>(null);
  const [options, setOptions] = useState<PlatformAutomationOptions | null>(null);
  const { data, error: loadError, reload } = useLoad(() => api.get<PlatformAutomations>('/admin/platform-automations').then((res) => res.data), [], (err) => apiError(err, 'No se pudieron cargar las automatizaciones.'));

  const toggle = async (item: PlatformAutomation, active: boolean) => {
    try {
      setBusy(item.id);
      setError('');
      setNotice('');
      await api.put(`/admin/platform-automations/${item.id}`, { active });
      setNotice(active ? `«${item.name}» quedó encendida.` : `«${item.name}» quedó apagada.${item.inside > 0 ? ` ${people(item.inside)} que estaban adentro ya no reciben lo que faltaba.` : ''}`);
      await reload();
    } catch (err) {
      setError(apiError(err, 'No se pudo cambiar la automatización.'));
    } finally {
      setBusy('');
    }
  };

  const create = async (body: Record<string, string>) => {
    try {
      setBusy('new');
      setError('');
      router.push(`${AUTOMATIONS}/${(await api.post<PlatformAutomation>('/admin/platform-automations', body)).data.id}`);
    } catch (err) {
      setError(apiError(err, 'No se pudo crear la automatización.'));
      setBusy('');
    }
  };

  const openNew = async () => {
    setError('');
    if (!options) {
      const loaded = await api.get<PlatformAutomationOptions>('/admin/platform-automations/options').then((res) => res.data).catch((err) => { setError(apiError(err, 'No se pudo abrir.')); return null; });
      if (!loaded) return;
      setOptions(loaded);
    }
    setCreating({ name: '', trigger: '' });
  };

  if (!data) return loadError ? <LoadError message={loadError} onRetry={reload} /> : <p className="py-10 text-center text-sm text-slate-500" role="status">Cargando...</p>;

  const shown = data.items.filter((item) => area === 'all' || item.area === area);
  const recipes = data.recipes.filter((recipe) => (area === 'all' || recipe.area === area) && !data.items.some((item) => item.trigger_event === recipe.trigger));

  return (
    <div className="mb-8 space-y-6" data-platform-automations>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-brand-ink">Automatizaciones</h1>
          <p className="text-sm text-slate-600">Mensajes y tareas que salen solos para vender, cobrar y conservar negocios.</p>
        </div>
        <Button type="button" variant="primary" data-new-automation disabled={busy === 'new'} onClick={openNew} className="inline-flex items-center gap-2"><Plus size={16} /> Nueva automatización</Button>
      </div>

      <SendingNotice sending={data.sending} onChanged={reload} />
      <ErrorAlert message={creating ? '' : error} />
      <SuccessAlert message={notice} />

      <Figures label="Automatizaciones" items={[
        { label: 'Encendidas', value: `${data.summary.active} de ${data.items.length}` },
        { label: 'Mensajes al mes', value: data.summary.sent, note: `En los últimos ${data.days} días` },
        { label: 'Dieron resultado', value: data.summary.good, note: 'Pagaron, volvieron o hicieron lo que se buscaba' },
        { label: 'Costo aproximado', value: unitMoney(data.month_cost, data.currency), note: 'Al mes. Lo paga la plataforma' },
      ]} />

      <div className="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1" role="group" aria-label="Qué automatizaciones ver">
        {AREAS.map((one) => <button key={one.id} type="button" data-area={one.id} aria-pressed={area === one.id} onClick={() => setArea(one.id)} className={`shrink-0 rounded-xl border px-3.5 py-2.5 text-sm font-semibold transition-colors ${area === one.id ? 'border-brand bg-brand text-white' : 'border-slate-200 bg-white text-brand-ink hover:bg-slate-50'}`}>{one.label}</button>)}
      </div>

      {shown.length > 0 ? (
        <ul className="divide-y divide-slate-100 rounded-2xl border border-slate-200 bg-white" data-automation-list>
          {shown.map((item) => (
            <li key={item.id} className="flex items-start justify-between gap-4 p-4" data-automation={item.id}>
              <div className="min-w-0 space-y-1">
                <Link href={`${AUTOMATIONS}/${item.id}`} className="block break-words text-sm font-bold text-slate-900 hover:text-brand-accent">{item.name}</Link>
                <p className="text-sm text-slate-600">{item.trigger_label}</p>
                <p className="text-xs text-slate-600">{[item.area_label, `${item.steps_count} ${item.steps_count === 1 ? 'paso' : 'pasos'}`, item.inside > 0 ? `${people(item.inside)} adentro` : '', `${item.month.sent} enviados`, `${item.month.good} con resultado`, `cerca de ${unitMoney(item.estimate.total, item.estimate.currency)} al mes`].filter(Boolean).join(' · ')}</p>
                {item.blocked && <p className="text-xs font-semibold text-amber-800" data-blocked>{item.blocked}</p>}
              </div>
              <Switch checked={item.active} disabled={busy !== ''} onChange={(active) => toggle(item, active)} label={`${item.active ? 'Apagar' : 'Encender'} ${item.name}`} />
            </li>
          ))}
        </ul>
      ) : <p className="rounded-2xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-600">Aún no hay automatizaciones aquí. Empieza con una de las plantillas.</p>}

      {recipes.length > 0 && (
        <section className="space-y-3" data-recipes>
          <SectionTitle>Plantillas listas para usar</SectionTitle>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
            {recipes.map((recipe) => (
              <article key={recipe.key} className="flex flex-col gap-2 rounded-2xl border border-slate-200 bg-white p-4" data-recipe={recipe.key}>
                <h3 className="text-sm font-bold text-slate-900">{recipe.name}</h3>
                <p className="flex-1 text-xs text-slate-600">{recipe.hint}</p>
                <div className="flex items-center justify-between gap-3">
                  <span className="text-xs font-semibold text-slate-600">{recipe.steps} {recipe.steps === 1 ? 'paso' : 'pasos'}</span>
                  <Button type="button" variant="secondary" disabled={busy !== ''} data-use-recipe={recipe.key} aria-label={`Usar ${recipe.name}`} onClick={() => create({ recipe: recipe.key })}>Usar</Button>
                </div>
              </article>
            ))}
          </div>
          <p className="text-xs text-slate-600">Se crean apagadas: revisa los mensajes y enciéndelas tú.</p>
        </section>
      )}

      <FormDrawer isOpen={creating !== null} onClose={() => setCreating(null)} title="Nueva automatización" subtitle="Elige cuándo empieza; los pasos se arman después" icon={<Workflow size={18} />}>
        {creating && (
          <form className="space-y-4" data-create-automation onSubmit={(event) => { event.preventDefault(); create({ name: creating.name.trim(), trigger_event: creating.trigger }); }}>
            <div>
              <label className={labelClass} htmlFor="automation-name">Nombre *</label>
              <input id="automation-name" required maxLength={150} className={inputClass} value={creating.name} onChange={(e) => setCreating({ ...creating, name: e.target.value })} />
            </div>
            <Select label="Empieza *" placeholder="Elige cuándo" clearable={false} value={creating.trigger} options={(options?.triggers ?? []).map((t) => ({ value: t.key, label: t.label }))} onChange={(e) => setCreating({ ...creating, trigger: String(e.target.value) })} />
            <ErrorAlert message={error} />
            <DrawerFooter look="modern" onCancel={() => setCreating(null)} saving={busy === 'new'} disabled={!creating.trigger || !creating.name.trim()} submitLabel="Crear" submitData={{ 'data-create': true }} />
          </form>
        )}
      </FormDrawer>
    </div>
  );
}
