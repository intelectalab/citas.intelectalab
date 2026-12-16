'use client';

import { useState } from 'react';
import Link from 'next/link';
import { MapPin } from 'lucide-react';
import { api } from '@/lib/axios';
import Button from '@/app/components/common/Button';
import SectionTitle from '@/app/components/common/SectionTitle';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { apiError } from '@/features/appointments/appointments';
import TileMap, { DISTRICT_CENTERS, LIMA_CENTER, districtSlug, type MapPoint } from '@/features/marketplace/TileMap';
import type { MarketplaceBranch, MarketplaceData } from './types';

const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-6 space-y-4';

function BranchMap({ branch, canEdit, onChange }: { branch: MarketplaceBranch; canEdit: boolean; onChange: (payload: MarketplaceData) => void }) {
  const saved = branch.latitude !== null && branch.longitude !== null ? { latitude: branch.latitude, longitude: branch.longitude } : null;
  const [draft, setDraft] = useState<MapPoint | null>(saved);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const center = saved ?? DISTRICT_CENTERS[districtSlug(branch.district)] ?? LIMA_CENTER;
  const changed = (draft?.latitude ?? null) !== (saved?.latitude ?? null) || (draft?.longitude ?? null) !== (saved?.longitude ?? null);

  const send = async (point: MapPoint | null) => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = await api.put<MarketplaceData>(`/marketplace/branches/${branch.id}/location`, { latitude: point?.latitude ?? null, longitude: point?.longitude ?? null });
      onChange(res.data);
      setDraft(point);
      setNotice(res.data.message ?? '');
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar la ubicación.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="rounded-2xl border border-slate-200 p-4 space-y-3" data-marketplace-branch={branch.id}>
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="text-sm font-bold text-brand-ink">{branch.name}</p>
          <p className="text-xs text-slate-500">{[branch.address, branch.district].filter(Boolean).join(', ') || 'Sin dirección'}</p>
        </div>
        <span className={`text-xs font-semibold px-2.5 py-1 rounded-full ${saved ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800'}`} data-marketplace-branch-state>
          {saved ? 'Marcado en el mapa' : 'Sin marcar'}
        </span>
      </div>
      <TileMap
        points={draft ? [{ ...draft, label: branch.name, id: branch.id }] : []}
        center={center}
        zoom={saved ? 16 : 15}
        height={260}
        onPick={canEdit ? (point) => { setNotice(''); setDraft(point); } : undefined}
        label={`Mapa de ${branch.name}`}
      />
      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />
      {canEdit && (
        <div className="flex flex-wrap items-center justify-end gap-2">
          {changed && <span className="text-xs text-amber-700 mr-auto" data-marketplace-map-unsaved>Tienes un punto sin guardar.</span>}
          {saved && (
            <Button variant="secondary" type="button" disabled={busy} onClick={() => send(null)} data-marketplace-map-clear={branch.id}>Quitar</Button>
          )}
          <Button variant="primary" type="button" disabled={busy || !draft || !changed} onClick={() => send(draft)} data-marketplace-map-save={branch.id}>
            {busy ? 'Guardando...' : 'Guardar'}
          </Button>
        </div>
      )}
    </div>
  );
}

export default function MarketplaceLocations({ data, canEdit, onChange }: { data: MarketplaceData; canEdit: boolean; onChange: (payload: MarketplaceData) => void }) {
  return (
    <section className={cardClass} id="marketplace-map" data-card="marketplace-map">
      <div>
        <SectionTitle><MapPin className="w-4 h-4 text-brand-accent" /> Ubicación en el mapa</SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">
          Toca el mapa donde está tu local y guarda. Así quien busca ve qué tan cerca le queda y puede abrir «Cómo llegar» en su celular. Puedes mover el mapa arrastrándolo y acercarlo con los botones.
        </p>
      </div>
      {data.branches.length === 0 ? (
        <p className="text-sm text-slate-500">No tienes sedes activas. <Link href="/branches" className="font-semibold text-brand-accent hover:text-brand-ink">Ir a Sucursales</Link></p>
      ) : (
        <div className="space-y-4">
          {data.branches.map((branch) => <BranchMap key={branch.id} branch={branch} canEdit={canEdit} onChange={onChange} />)}
        </div>
      )}
    </section>
  );
}
