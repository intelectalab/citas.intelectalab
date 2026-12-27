'use client';

import { useEffect, useRef, useState } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ErrorAlert } from '@/app/components/common/Alert';
import BackLink from '@/app/components/common/BackLink';
import Button from '@/app/components/common/Button';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import TriggerFields from './TriggerFields';
import type { Flow, FlowConfig, FlowOptions } from '../flows';

export default function FlowStart() {
  const router = useRouter();
  const from = useSearchParams().get('aviso');
  const { data: options, error: loadError, loading, reload } = useLoad<FlowOptions>(() => api.get<FlowOptions>('/automations/options').then((res) => res.data), [], (err) => apiError(err, 'No se pudieron cargar las opciones.'));
  const [name, setName] = useState('');
  const [trigger, setTrigger] = useState('');
  const [config, setConfig] = useState<FlowConfig>({});
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const asked = useRef(false);

  const create = async (data: Record<string, unknown>) => {
    try {
      setSaving(true);
      setError('');
      const res = await api.post<Flow>('/automations', data);
      router.replace(`/automations/${res.data.id}`);
    } catch (err) {
      setError(apiError(err, 'No se pudo crear la automatización.'));
      setSaving(false);
    }
  };

  useEffect(() => {
    if (!from || asked.current) return;
    asked.current = true;
    create({ from_notice: from });
  });

  if (from && !error) return <p className="py-10 text-center text-sm text-slate-500" role="status">Armando los pasos a partir del aviso…</p>;
  if (!options) return loading ? <p className="py-10 text-center text-sm text-slate-500" role="status">Cargando…</p> : (
    <div className="space-y-4">
      <BackLink href="/automations">Automatizaciones</BackLink>
      <ErrorAlert message={loadError || 'No se pudieron cargar las opciones.'} />
      <Button type="button" variant="secondary" onClick={() => reload()}>Reintentar</Button>
    </div>
  );

  return (
    <form className="mb-8 space-y-6" data-flow-new onSubmit={(e) => { e.preventDefault(); create({ name, trigger_event: trigger, conditions: config }); }}>
      <BackLink href="/automations">Automatizaciones</BackLink>
      <div>
        <h1 className="text-xl font-extrabold text-brand-ink">Nueva automatización</h1>
        <p className="text-sm text-slate-600">Elige qué tiene que pasar para que empiece. Después armas los pasos. Se crea apagada.</p>
      </div>
      <div className="max-w-xl">
        <label className={labelClass} htmlFor="flow-new-name">Nombre</label>
        <input id="flow-new-name" maxLength={120} className={inputClass} placeholder={options.triggers.find((t) => t.key === trigger)?.label ?? 'Ej. Cuidados después de la visita'} value={name} onChange={(e) => setName(e.target.value)} />
      </div>
      <section className="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5">
        <h2 className="mb-3 text-sm font-extrabold text-brand-ink">Empieza cuando</h2>
        <TriggerFields options={options} trigger={trigger} config={config} columns="sm:grid-cols-2 lg:grid-cols-3" onTrigger={(key, next) => { setTrigger(key); setConfig(next); }} onConfig={setConfig} />
      </section>
      <ErrorAlert message={error} />
      <div className="flex justify-end">
        <Button type="submit" variant="primary" disabled={saving || trigger === ''} data-create-flow>{saving ? 'Creando...' : 'Armar los pasos'}</Button>
      </div>
    </form>
  );
}
