'use client';

import { useEffect, useState } from 'react';
import { Loader2, Palette, Pencil } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import Button from '@/app/components/common/Button';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import SectionTitle from '@/app/components/common/SectionTitle';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { apiError } from '@/features/appointments/appointments';
import ColorPair, { type Pair } from '@/features/personalization/components/ColorPair';
import { usePlatform, type PlatformConfig } from '@/hooks/usePlatform';
import { api } from '@/lib/axios';
import { checkPrimary, previewStyle } from '@/lib/brand';
import type { SitioSchemas } from '@/types/panel';
import SiteTabs from './SiteTabs';

type Data = SitioSchemas['SiteColorsData'];
type Rubro = SitioSchemas['SiteColorsRubro'];

const pairOf = (tones: Pair): Pair => ({ dark: tones.dark, accent: tones.accent });
const same = (a: Pair, b: Pair) => a.dark === b.dark && a.accent === b.accent;

export function PairPreview({ pair, title, action = 'Reservar una cita' }: { pair: Pair; title: string; action?: string }) {
  const primary = checkPrimary(pair.dark).suggestion;
  return (
    <div style={previewStyle({ primary, accent: pair.accent, menu: primary, pair: true }, false)} className="rounded-3xl border border-slate-200 overflow-hidden bg-white" data-pair-preview>
      <div className="bg-brand-menu text-pure px-4 py-3 text-sm font-semibold">{title}</div>
      <div className="p-4 space-y-3">
        <p className="text-lg font-semibold text-brand-ink">Elige tu horario</p>
        <p className="text-sm text-brand-soft-ink bg-brand-tint rounded-lg px-3 py-2">Mañana hay 3 horarios libres.</p>
        <div className="flex flex-wrap items-center gap-3">
          <span className="px-4 py-2.5 rounded-lg text-sm font-semibold" style={{ backgroundColor: 'var(--brand-accent-solid)', color: 'var(--brand-accent-on)' }}>{action}</span>
          <span className="text-sm font-semibold underline text-brand-accent">Ver servicios</span>
        </div>
      </div>
    </div>
  );
}

function Chips({ pair, soft }: { pair: Pair; soft: string }) {
  return (
    <span className="flex h-8 w-24 rounded-lg overflow-hidden border border-slate-200 shrink-0" aria-hidden="true">
      {[pair.dark, pair.accent, soft].map((color, index) => <span key={index} className="flex-1" style={{ backgroundColor: color }} />)}
    </span>
  );
}

export default function SiteColorsPage() {
  const { applyPlatform } = usePlatform();
  const [data, setData] = useState<Data | null>(null);
  const [draft, setDraft] = useState<Pair | null>(null);
  const [editing, setEditing] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  useEffect(() => {
    api.get<Data>('/admin/site/colors')
      .then((res) => { setData(res.data); setDraft(pairOf(res.data.platform)); })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar los colores.')));
  }, []);

  const send = async (body: { platform?: Pair | null; rubros?: Record<string, Pair | null> }, done: string) => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = await api.put<Data>('/admin/site/colors', body);
      setData(res.data);
      if ('platform' in body) setDraft(pairOf(res.data.platform));
      const config = await api.get<PlatformConfig>('/platform').catch(() => null);
      if (config) applyPlatform(config.data);
      setNotice(`${done}${res.data.adjusted?.length ? ' Oscurecimos el color principal para que se lea bien.' : ''}`);
      return true;
    } catch (err) {
      setError(apiError(err, 'No se pudieron guardar los colores.'));
      return false;
    } finally {
      setBusy(false);
    }
  };

  const dirty = Boolean(data && draft && !same(draft, pairOf(data.platform)));
  const rubro = editing && data ? data.rubros[editing] : null;

  return (
    <div className="space-y-5 pb-10 font-sans text-ink" data-site-colors>
      <div>
        <h1 className="flex items-center gap-2.5 text-2xl font-semibold text-brand-ink tracking-tight"><Palette className="w-6 h-6 text-brand-accent" /> Colores</h1>
        <p className="text-sm text-slate-600">Elige dos colores y el resto se calcula solo. Los logos y los colores de estado de las citas no cambian.</p>
      </div>
      <SiteTabs current="colors" />
      <SuccessAlert message={notice} />
      {!editing && <ErrorAlert message={error} />}
      {!data && !error && <Loader2 className="animate-spin text-slate-500" aria-label="Cargando" />}

      {data && draft && (
        <>
          <section className="bg-white rounded-3xl border border-slate-200 p-5 sm:p-6 space-y-5" data-platform-colors>
            <div>
              <SectionTitle>Colores de la plataforma</SectionTitle>
              <p className="text-sm text-slate-600">Se usan en la página web, la consola, los correos y los negocios del rubro General sin color propio.</p>
            </div>
            <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_22rem] gap-6 items-start">
              <ColorPair value={draft} combos={data.combos} onChange={setDraft} isOriginal={!data.platform.custom && !dirty} disabled={busy} onReset={() => send({ platform: null }, 'La plataforma volvió a sus colores originales.')} />
              <PairPreview pair={draft} title="Así se verá" />
            </div>
            <div className="flex flex-wrap justify-end gap-2 pt-4 border-t border-slate-100">
              {dirty && <Button type="button" variant="secondary" onClick={() => setDraft(pairOf(data.platform))}>Deshacer cambios</Button>}
              <Button type="button" variant="primary" data-save-platform-colors disabled={busy || !dirty} onClick={() => send({ platform: draft }, 'Listo: cambiaste los colores de la plataforma.')}>{busy && !editing ? 'Guardando…' : 'Guardar'}</Button>
            </div>
          </section>

          <section className="bg-white rounded-3xl border border-slate-200 p-5 sm:p-6 space-y-4" data-rubro-colors>
            <div>
              <SectionTitle>Colores por rubro</SectionTitle>
              <p className="text-sm text-slate-600">Los usan los negocios que no eligieron un color propio. A los demás no les cambia nada.</p>
            </div>
            <ul className="divide-y divide-slate-100">
              {Object.entries(data.rubros).map(([slug, row]) => (
                <li key={slug} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3" data-rubro-row={slug}>
                  <Chips pair={row} soft={row.soft} />
                  <span className="flex-1 min-w-40">
                    <span className="flex items-center gap-2 text-sm font-semibold text-slate-800">{row.name}{row.custom && <Badge tone="bg-emerald-50 text-emerald-700">Cambiado</Badge>}</span>
                    <span className="block text-xs text-slate-600">{usedBy(row.tenants)}</span>
                  </span>
                  <button type="button" data-edit-rubro={slug} onClick={() => { setError(''); setNotice(''); setEditing(slug); }} className="inline-flex items-center gap-1.5 min-h-11 sm:min-h-0 px-3 py-2 text-xs font-semibold border border-slate-200 text-slate-700 rounded-lg hover:bg-slate-50 cursor-pointer"><Pencil size={14} /> Cambiar</button>
                </li>
              ))}
            </ul>
          </section>
        </>
      )}

      {editing && rubro && data && (
        <RubroDrawer key={editing} rubro={rubro} combos={data.combos} busy={busy} error={error} onClose={() => { setEditing(null); setError(''); }} onSave={async (pair) => {
          const saved = await send({ rubros: { [editing]: pair } }, pair ? `Listo: cambiaste los colores de ${rubro.name}.` : `${rubro.name} volvió a sus colores originales.`);
          if (saved) setEditing(null);
        }} />
      )}
    </div>
  );
}

const usedBy = (count: number) => (count === 0 ? 'Ningún negocio usa estos colores todavía' : count === 1 ? '1 negocio usa estos colores' : `${count} negocios usan estos colores`);

function RubroDrawer({ rubro, combos, busy, error, onClose, onSave }: { rubro: Rubro; combos: Data['combos']; busy: boolean; error: string; onClose: () => void; onSave: (pair: Pair | null) => void }) {
  const [pair, setPair] = useState<Pair>(pairOf(rubro));
  const original = rubro.original ? same(pair, rubro.original) : !rubro.custom;

  return (
    <FormDrawer isOpen onClose={onClose} title={`Colores de ${rubro.name}`} subtitle="Para los negocios sin color propio" icon={<Palette size={18} />}>
      <form className="space-y-5" data-rubro-drawer onSubmit={(e) => { e.preventDefault(); onSave(rubro.original && same(pair, rubro.original) ? null : pair); }}>
        <ErrorAlert message={error} />
        <ColorPair value={pair} combos={combos} onChange={setPair} isOriginal={original} onReset={rubro.original ? () => setPair(rubro.original!) : undefined} />
        <PairPreview pair={pair} title="Negocio de ejemplo" />
        <p className="text-sm text-slate-700 rounded-lg bg-slate-50 border border-slate-200 px-3 py-2" data-rubro-impact>
          {rubro.tenants === 0 ? 'Ningún negocio cambia ahora: todavía no hay uno de este rubro sin color propio.' : rubro.tenants === 1 ? 'Al guardar cambia 1 negocio que no tiene color propio.' : `Al guardar cambian ${rubro.tenants} negocios que no tienen color propio.`}
        </p>
        <DrawerFooter look="modern" onCancel={onClose} saving={busy} disabled={same(pair, pairOf(rubro))} submitLabel="Guardar" submitData={{ 'data-save-rubro': true }} />
      </form>
    </FormDrawer>
  );
}
