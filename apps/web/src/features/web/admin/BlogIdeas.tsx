'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { Loader2, Plus, Trash2 } from 'lucide-react';
import type { SitioSchemas } from '@/types/panel';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { plainButton, primaryButton } from './siteForm';

type Data = SitioSchemas['BlogIdeasData'];

export default function BlogIdeas({ onClose }: { onClose: () => void }) {
  const [data, setData] = useState<Data | null>(null);
  const [editing, setEditing] = useState(false);
  const [rubro, setRubro] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    api.get<Data>('/admin/web/blog-ideas').then((res) => setData(res.data)).catch((err) => setError(apiError(err, 'No se pudieron cargar las ideas.')));
  }, []);

  const save = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!data) return;
    try {
      setBusy(true);
      setError('');
      setData((await api.put<Data>('/admin/web/blog-ideas', { items: data.items.filter((item) => item.topic.trim()).map(({ id, business_type, topic, keyword }) => ({ id: id || null, business_type, topic, keyword })) })).data);
      setEditing(false);
    } catch (err) {
      setError(apiError(err, 'No se pudieron guardar las ideas.'));
    } finally {
      setBusy(false);
    }
  };

  const change = (index: number, part: Partial<Data['items'][number]>) => data && setData({ ...data, items: data.items.map((item, at) => (at === index ? { ...item, ...part } : item)) });
  const name = (slug: string | null) => data?.business_types.find((type) => type.value === slug)?.label ?? 'Todos los rubros';
  const shown = (data?.items ?? []).map((item, index) => ({ item, index })).filter(({ item }) => editing || !rubro || item.business_type === rubro);

  return (
    <FormDrawer isOpen onClose={onClose} title="Ideas de temas" subtitle="Elige una para empezar el artículo" maxWidth="max-w-2xl">
      <ErrorAlert message={error} />
      {!data ? !error && <Loader2 className="animate-spin text-slate-500" /> : (
        <form onSubmit={save} className="space-y-4" data-blog-ideas>
          {!editing && <div className="flex gap-2"><div className="flex-1"><Select ariaLabel="Rubro de las ideas" value={rubro} onChange={(e) => setRubro(String(e.target.value ?? ''))} options={data.business_types} placeholder="Todos los rubros" /></div><button type="button" onClick={() => setEditing(true)} className={plainButton}>Editar la lista</button></div>}
          <ul className="divide-y divide-slate-200">
            {shown.map(({ item, index }) => editing ? (
              <li key={item.id || index} className="space-y-2 py-3">
                <div className="flex gap-2"><input aria-label={`Tema ${index + 1}`} maxLength={160} value={item.topic} onChange={(e) => change(index, { topic: e.target.value })} className={inputClass} /><button type="button" aria-label={`Quitar tema ${index + 1}`} onClick={() => setData({ ...data, items: data.items.filter((_, at) => at !== index) })} className="grid h-11 w-11 shrink-0 place-items-center rounded-lg text-slate-600 hover:bg-rose-50 hover:text-rose-700 cursor-pointer"><Trash2 size={16} /></button></div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2"><Select ariaLabel={`Rubro del tema ${index + 1}`} value={item.business_type ?? ''} onChange={(e) => change(index, { business_type: String(e.target.value ?? '') || null })} options={data.business_types} placeholder="Todos los rubros" /><input aria-label={`Palabra clave del tema ${index + 1}`} placeholder="Palabra clave" maxLength={80} value={item.keyword ?? ''} onChange={(e) => change(index, { keyword: e.target.value })} className={inputClass} /></div>
              </li>
            ) : (
              <li key={item.id} className="flex items-center gap-3 py-3"><span className="min-w-0 flex-1"><b className="block text-sm font-semibold text-brand-ink">{item.topic}</b><span className="block text-[13px] text-slate-600">{name(item.business_type)}{item.used && ' · ya tiene artículo'}</span></span><Link href={`/admin/blog/nuevo?idea=${encodeURIComponent(item.id)}`} className={plainButton}>Escribir</Link></li>
            ))}
          </ul>
          {!shown.length && <p className="text-sm text-slate-600">No hay ideas para este rubro. Puedes agregarlas en «Editar la lista».</p>}
          {editing && <div className="flex flex-wrap gap-2"><button type="button" onClick={() => setData({ ...data, items: [...data.items, { id: '', business_type: null, topic: '', keyword: null, used: false }] })} className={plainButton}><Plus size={15} /> Agregar tema</button><button type="submit" disabled={busy} className={`${primaryButton} flex-1`}>{busy && <Loader2 size={16} className="animate-spin" />} Guardar ideas</button></div>}
        </form>
      )}
    </FormDrawer>
  );
}
