'use client';

import Badge from '@/app/components/common/Badge';
import SectionTitle from '@/app/components/common/SectionTitle';
import { useEffect, useState } from 'react';
import { Activity } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';

type State = 'on' | 'simulated' | 'error' | 'off';

interface PlatformItem {
  key: string;
  name: string;
  purpose: string;
  where: string;
  state: State;
  state_label: string;
  provider: string | null;
  detail: string | null;
}

interface TenantKind {
  kind: string;
  name: string;
  on: number;
  simulated: number;
  error: number;
  off: number;
  providers: { provider: string; count: number }[];
}

const TONES: Record<State, string> = {
  on: 'bg-emerald-50 text-emerald-700',
  simulated: 'bg-amber-50 text-amber-800',
  error: 'bg-rose-50 text-rose-700',
  off: 'bg-slate-100 text-slate-600',
};

const card = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-6 space-y-4';

export default function PlatformIntegrationStatus() {
  const [data, setData] = useState<{ platform: PlatformItem[]; tenants: TenantKind[] } | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    api.get('/admin/integrations/status').then((res) => setData(res.data)).catch((err) => setError(apiError(err, 'No se pudo leer el estado de las integraciones.')));
  }, []);

  return (
    <section className={card} data-integration-status>
      <div>
        <SectionTitle><span className="text-brand-accent"><Activity size={16} /></span> Estado de integraciones</SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">Cada servicio externo y si está encendido con sus claves, simulado, con error (la última conexión de la semana falló) o sin claves. Las claves no se muestran.</p>
      </div>
      {error && <p className="text-sm text-slate-600">{error}</p>}
      {data && (
        <>
          <div className="space-y-2">
            <span className="block text-[11px] font-bold text-slate-600 uppercase tracking-wider">De la plataforma</span>
            <ul className="rounded-xl border border-slate-200 divide-y divide-slate-100">
              {data.platform.map((item) => (
                <li key={item.key} data-status-item={item.key} className="flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-4 px-4 py-3">
                  <span className="flex-1 min-w-0">
                    <span className="block text-sm font-bold text-brand-ink">{item.name}{item.provider ? <span className="font-medium text-slate-500"> · {item.provider}</span> : null}</span>
                    <span className="block text-xs text-slate-500">{item.purpose}</span>
                    <span className="block text-xs text-slate-400 mt-0.5">Dónde: {item.where}</span>
                    {item.detail && <span className={`block text-xs mt-0.5 ${item.state === 'error' ? 'text-rose-700' : 'text-slate-600'}`}>{item.detail}</span>}
                  </span>
                  <Badge tone={TONES[item.state]} bold nowrap className="self-start sm:self-center shrink-0">{item.state_label}</Badge>
                </li>
              ))}
            </ul>
          </div>
          <div className="space-y-2">
            <span className="block text-[11px] font-bold text-slate-600 uppercase tracking-wider">De las empresas (resumen)</span>
            <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-2">
              {data.tenants.map((kind) => (
                <div key={kind.kind} data-tenant-kind={kind.kind} className="rounded-xl border border-slate-200 px-4 py-3 space-y-1.5">
                  <span className="block text-sm font-bold text-brand-ink">{kind.name}</span>
                  <div className="flex flex-wrap gap-1.5">
                    <Badge tone={TONES.on} bold>{kind.on} encendidas</Badge>
                    {kind.simulated > 0 && <Badge tone={TONES.simulated} bold>{kind.simulated} simuladas</Badge>}
                    {kind.error > 0 && <Badge tone={TONES.error} bold>{kind.error} con error</Badge>}
                    <Badge tone={TONES.off}>{kind.off} sin claves</Badge>
                  </div>
                  {kind.providers.length > 0 && <span className="block text-xs text-slate-500">{kind.providers.map((p) => `${p.provider}: ${p.count}`).join(' · ')}</span>}
                </div>
              ))}
            </div>
          </div>
        </>
      )}
    </section>
  );
}
