'use client';

import { useEffect, useState } from 'react';
import { Check, Copy, MessagesSquare } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import Button from '@/app/components/common/Button';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import { ErrorAlert, LoadError, SuccessAlert } from '@/app/components/common/Alert';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import type { MetaInboxStatus } from '@/features/messages/messages';

const EMPTY = { page_id: '', instagram_id: '', token: '', app_secret: '' };

function CopyRow({ label, value }: { label: string; value: string }) {
  const [copied, setCopied] = useState(false);
  const copy = () => navigator.clipboard.writeText(value).then(() => { setCopied(true); setTimeout(() => setCopied(false), 2000); }).catch(() => undefined);
  return (
    <div className="flex items-end justify-between gap-3">
      <div className="min-w-0"><span className="block text-xs font-semibold text-slate-600">{label}</span><span className="block break-all font-mono text-xs text-slate-800">{value}</span></div>
      <button type="button" aria-label={`Copiar: ${label}`} onClick={copy} className="shrink-0 rounded-lg border border-slate-200 p-2 text-slate-600 hover:bg-slate-50">{copied ? <Check size={14} /> : <Copy size={14} />}</button>
    </div>
  );
}

export default function MetaInboxSettings() {
  const [data, setData] = useState<MetaInboxStatus | null>(null);
  const [form, setForm] = useState(EMPTY);
  const [open, setOpen] = useState(false);
  const [removing, setRemoving] = useState(false);
  const [busy, setBusy] = useState(false);
  const [loadError, setLoadError] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = () => {
    api.get<MetaInboxStatus>('/messaging/meta')
      .then((res) => { setData(res.data); setLoadError(''); })
      .catch((err) => setLoadError(apiError(err, 'No se pudo cargar la conexión de Instagram y Messenger.')));
  };

  useEffect(load, []);

  const edit = () => {
    setForm({ ...EMPTY, page_id: data?.page_id ?? '', instagram_id: data?.instagram_id ?? '' });
    setError('');
    setNotice('');
    setOpen(true);
  };

  const run = async (action: () => Promise<void>, fallback: string) => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      await action();
    } catch (err) {
      setError(apiError(err, fallback));
    } finally {
      setBusy(false);
    }
  };

  const save = (event: React.FormEvent) => {
    event.preventDefault();
    run(async () => {
      const res = await api.put<MetaInboxStatus>('/messaging/meta', { page_id: form.page_id.trim(), instagram_id: form.instagram_id.trim() || null, token: form.token.trim() || null, app_secret: form.app_secret.trim() || null });
      setData(res.data);
      setOpen(false);
      setNotice('Datos guardados. Ahora pega la dirección y la palabra de verificación en tu app de Meta y prueba la conexión.');
    }, 'No se pudo guardar.');
  };

  const test = () => run(async () => { setData((await api.post<MetaInboxStatus>('/messaging/meta/test')).data); }, 'No se pudo probar la conexión.');

  const remove = () => run(async () => {
    await api.delete('/messaging/meta');
    setRemoving(false);
    setNotice('Instagram y Messenger quedaron desconectados. Las conversaciones que ya tenías siguen en tu bandeja.');
    load();
  }, 'No se pudo desconectar.');

  const label = !data?.connected ? 'Sin conectar' : data.test_ok ? 'Conectado' : data.test_ok === false ? 'Con un problema' : 'Falta probar';
  const tone = !data?.connected ? 'bg-slate-100 text-slate-700' : data.test_ok ? 'bg-emerald-50 text-emerald-800' : data.test_ok === false ? 'bg-rose-50 text-rose-800' : 'bg-amber-50 text-amber-800';

  return (
    <section className="space-y-4 rounded-2xl border border-slate-200/80 bg-white p-6" data-meta-inbox>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 flex-1 basis-64">
          <h2 className="flex items-center gap-2 text-base font-bold text-brand-ink"><MessagesSquare size={18} aria-hidden="true" /> Instagram y Messenger</h2>
          <p className="mt-1 text-sm text-slate-600">Los mensajes que te escriben a tu página de Facebook y a tu Instagram llegan a la misma bandeja que tu WhatsApp.</p>
        </div>
        {data && <Badge tone={tone} bold nowrap data-meta-state={label}>{label}</Badge>}
      </div>
      <LoadError message={loadError} onRetry={load} />
      <SuccessAlert message={notice} />
      {!open && !removing && <ErrorAlert message={error} />}
      {data?.connected && (
        <>
          <p className="text-sm text-slate-700">{data.page_name ?? `Página ${data.page_id}`}{data.instagram_id ? ' y su cuenta de Instagram' : ', sin cuenta de Instagram'}.</p>
          {data.test_message && <p className={`text-sm ${data.test_ok ? 'text-emerald-800' : 'text-rose-700'}`}>{data.test_message}{data.tested_at ? ` (${momentOf(data.tested_at)})` : ''}</p>}
          {data.can_edit && data.verify_token && (
            <div className="space-y-3 rounded-xl border border-slate-200 p-4">
              <p className="text-sm text-slate-600">En tu app de Meta, abre Webhooks y pega estos dos datos. Activa los avisos de mensajes de la página y de Instagram.</p>
              <CopyRow label="Dirección" value={data.webhook_url} />
              <CopyRow label="Palabra de verificación" value={data.verify_token} />
            </div>
          )}
        </>
      )}
      {data?.can_edit && (
        <div className="flex flex-wrap gap-2">
          <Button type="button" variant={data.connected ? 'secondary' : 'primary'} data-connect-meta onClick={edit}>{data.connected ? 'Cambiar los datos' : 'Conectar'}</Button>
          {data.connected && <Button type="button" variant="secondary" data-test-meta disabled={busy} onClick={test}>{busy ? 'Probando...' : 'Probar la conexión'}</Button>}
          {data.connected && <Button type="button" variant="secondary" data-remove-meta disabled={busy} onClick={() => { setError(''); setRemoving(true); }}>Desconectar</Button>}
        </div>
      )}

      <FormDrawer isOpen={open} onClose={() => setOpen(false)} title="Conectar Instagram y Messenger" subtitle="Los datos están en tu cuenta de Meta para desarrolladores" icon={<MessagesSquare size={18} />}>
        <form onSubmit={save} className="space-y-5" data-meta-form>
          <ErrorAlert message={error} />
          <div>
            <label className={labelClass} htmlFor="meta-page">Identificador de tu página de Facebook *</label>
            <input id="meta-page" type="text" inputMode="numeric" required maxLength={40} className={inputClass} value={form.page_id} onChange={(e) => setForm({ ...form, page_id: e.target.value.replace(/\D/g, '') })} />
          </div>
          <div>
            <label className={labelClass} htmlFor="meta-instagram">Identificador de tu cuenta de Instagram</label>
            <input id="meta-instagram" type="text" inputMode="numeric" maxLength={40} className={inputClass} value={form.instagram_id} onChange={(e) => setForm({ ...form, instagram_id: e.target.value.replace(/\D/g, '') })} />
            <p className="mt-1 text-xs text-slate-600">Déjalo vacío si solo usas Messenger. Tiene que ser una cuenta de empresa unida a tu página.</p>
          </div>
          <div>
            <label className={labelClass} htmlFor="meta-token">Token de la página{data?.token_saved ? '' : ' *'}</label>
            <input id="meta-token" type="password" autoComplete="off" required={!data?.token_saved} maxLength={1000} placeholder={data?.token_saved ?? ''} className={inputClass} value={form.token} onChange={(e) => setForm({ ...form, token: e.target.value })} />
          </div>
          <div>
            <label className={labelClass} htmlFor="meta-secret">Clave secreta de la app{data?.app_secret_saved ? '' : ' *'}</label>
            <input id="meta-secret" type="password" autoComplete="off" required={!data?.app_secret_saved} maxLength={200} placeholder={data?.app_secret_saved ?? ''} className={inputClass} value={form.app_secret} onChange={(e) => setForm({ ...form, app_secret: e.target.value })} />
            <p className="mt-1 text-xs text-slate-600">Con ella se comprueba que cada aviso viene de Meta.{data?.connected ? ' Deja vacío lo que no quieras cambiar.' : ''}</p>
          </div>
          <DrawerFooter look="modern" onCancel={() => setOpen(false)} saving={busy} submitLabel="Guardar" />
        </form>
      </FormDrawer>

      <AppModal
        isOpen={removing}
        variant="danger"
        title="¿Desconectar Instagram y Messenger?"
        message={error || 'Dejarás de recibir esos mensajes aquí y se borrarán los datos de la conexión. Las conversaciones que ya tienes no se borran.'}
        confirmText="Desconectar"
        isLoading={busy}
        onConfirm={remove}
        onClose={() => setRemoving(false)}
      />
    </section>
  );
}
