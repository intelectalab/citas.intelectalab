'use client';

import Badge from '@/app/components/common/Badge';
import SectionTitle from '@/app/components/common/SectionTitle';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { PagedList } from '@/app/components/common/Pager';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useEffect, useState } from 'react';
import { CheckCircle2, Copy, KeyRound, MessageCircle } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import type { PlataformaSchemas } from '@/types/panel';

type MetaApp = PlataformaSchemas['PlatformMetaApp'];
type Connections = PlataformaSchemas['WhatsAppConnections'];
type Item = Connections['items'][number];

const TONES: Record<Item['state'], string> = {
  disconnected: 'bg-slate-100 text-slate-600',
  connected: 'bg-emerald-50 text-emerald-700',
  needs_card: 'bg-amber-50 text-amber-800',
  ready: 'bg-emerald-50 text-emerald-700',
  error: 'bg-rose-50 text-rose-700',
};

const secondary = 'flex items-center gap-1.5 px-4 py-2.5 text-sm font-semibold border border-slate-200 rounded-xl text-slate-700 hover:bg-slate-50 disabled:opacity-50';

export default function PlatformMetaAppCard() {
  const [data, setData] = useState<MetaApp | null>(null);
  const [connections, setConnections] = useState<Connections | null>(null);
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState({ app_id: '', config_id: '', app_secret: '', active: false, coexistence: false, weekly_limit: 10 });
  const [verify, setVerify] = useState('');
  const [copied, setCopied] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  useEffect(() => {
    api.get<MetaApp>('/admin/integrations/meta-app').then((res) => setData(res.data)).catch((err) => setError(apiError(err, 'No se pudo cargar la conexión con Meta.')));
    api.get<Connections>('/admin/whatsapp-connections').then((res) => setConnections(res.data)).catch(() => undefined);
  }, []);

  if (!data) return error ? <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-6"><ErrorAlert message={error} /></section> : null;

  const edit = () => {
    setForm({ app_id: data.app_id ?? '', config_id: data.config_id ?? '', app_secret: '', active: data.active, coexistence: data.coexistence, weekly_limit: data.weekly_limit });
    setError('');
    setNotice('');
    setOpen(true);
  };

  const run = async (call: () => Promise<{ data: Partial<MetaApp> & { ok?: boolean; message?: string } }>, fallback: string, done: string) => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      const res = await call();
      if (res.data.webhook_url) {
        setData(res.data as MetaApp);
        setVerify(res.data.verify_token ?? '');
      }
      if (res.data.ok === false) setError(res.data.message ?? fallback);
      else setNotice(res.data.message ?? done);
      setOpen(false);
      setForm((prev) => ({ ...prev, app_secret: '' }));
    } catch (err) {
      setError(apiError(err, fallback));
    } finally {
      setBusy(false);
    }
  };

  const copy = async (what: string, value: string) => {
    try {
      await navigator.clipboard.writeText(value);
      setCopied(what);
      setTimeout(() => setCopied(''), 2000);
    } catch {
      setCopied('');
    }
  };

  const near = connections ? connections.week_used >= connections.week_limit * 0.8 : false;
  const count = (test: (item: Item) => boolean) => connections?.items.filter(test).length ?? 0;

  return (
    <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-6 space-y-4 mb-6" data-card="platform-meta-app">
      <div>
        <SectionTitle><span className="text-brand-accent"><MessageCircle size={16} /></span> Conectar WhatsApp con Meta</SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">Con la aplicación de Meta de la plataforma, cada negocio conecta su número desde su configuración, sin copiar claves. Meta le cobra los mensajes directo a cada negocio.</p>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <Badge tone={data.configured && data.active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'} bold data-meta-state>{data.configured ? (data.active ? 'Encendida' : 'Apagada') : 'Sin configurar'}</Badge>
        {data.app_id && <span className="text-xs text-slate-500">Aplicación {data.app_id}{data.saved_at ? `, guardada el ${momentOf(data.saved_at)}` : ''}</span>}
      </div>

      <div className="flex flex-wrap gap-2">
        <button type="button" data-meta-edit onClick={edit} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover"><KeyRound size={14} /> {data.configured ? 'Cambiar' : 'Configurar'}</button>
        {data.configured && <button type="button" data-meta-test disabled={busy} onClick={() => run(() => api.post('/admin/integrations/meta-app/test'), 'Falló la prueba.', 'Conexión correcta.')} className={secondary}><CheckCircle2 size={14} /> Probar conexión</button>}
        {data.configured && <button type="button" data-meta-remove disabled={busy} onClick={() => run(() => api.delete('/admin/integrations/meta-app'), 'No se pudieron quitar las claves.', 'Se quitaron las claves de Meta.')} className="sm:ml-auto px-4 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 rounded-xl">Quitar las claves</button>}
      </div>

      {data.configured && (
        <div className="rounded-xl bg-slate-50 border border-slate-200 p-4 space-y-2" data-meta-webhook>
          <span className="block text-xs font-bold text-slate-700">Avisos de Meta</span>
          <p className="text-xs text-slate-600">En tu aplicación de Meta → WhatsApp → Configuración → Webhook, pega esta dirección y la clave de verificación. Suscríbete a messages, account_update, message_template_status_update y template_category_update.</p>
          <div className="flex flex-col sm:flex-row gap-2">
            <input readOnly aria-label="Dirección de avisos de Meta" value={data.webhook_url} onFocus={(e) => e.target.select()} className={`${inputClass} font-mono text-xs flex-1`} />
            <button type="button" onClick={() => copy('url', data.webhook_url)} className={secondary}><Copy size={14} /> {copied === 'url' ? '¡Copiada!' : 'Copiar'}</button>
          </div>
          {verify ? (
            <>
              <div className="flex flex-col sm:flex-row gap-2">
                <input readOnly aria-label="Clave de verificación de Meta" value={verify} onFocus={(e) => e.target.select()} className={`${inputClass} font-mono text-xs flex-1`} />
                <button type="button" onClick={() => copy('verify', verify)} className={secondary}><Copy size={14} /> {copied === 'verify' ? '¡Copiada!' : 'Copiar'}</button>
              </div>
              <p className="text-xs font-semibold text-amber-800">Cópiala ahora: no se vuelve a mostrar.</p>
            </>
          ) : (
            <button type="button" data-meta-verify disabled={busy} onClick={() => run(() => api.post('/admin/integrations/meta-app/verify-token'), 'No se pudo crear la clave.', 'Clave de verificación creada.')} className={secondary}><KeyRound size={14} /> Crear una clave de verificación</button>
          )}
        </div>
      )}

      <SuccessAlert message={notice} />
      {!open && <ErrorAlert message={error} />}

      {connections && (
        <div className="space-y-2" data-meta-connections>
          <div className="flex flex-wrap items-center justify-between gap-2">
            <span className="text-sm font-bold text-brand-ink">Negocios con WhatsApp</span>
            <span className={`text-xs font-semibold ${near ? 'text-amber-800' : 'text-slate-500'}`} data-meta-week>{connections.week_used} de {connections.week_limit} conexiones nuevas en 7 días</span>
          </div>
          {near && <p className="text-xs text-amber-900 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2">Queda poco del límite semanal de Meta. Al llegar al tope, los negocios nuevos tendrán que esperar. Para subirlo a 200, verifica tu negocio y completa la revisión de la aplicación en Meta.</p>}
          <p className="text-xs text-slate-500">{count((i) => i.state === 'ready' || i.state === 'connected')} funcionando · {count((i) => i.state === 'needs_card')} sin tarjeta confirmada · {count((i) => i.state === 'error' || i.state === 'disconnected')} con problemas</p>
          <div className="rounded-xl border border-slate-200 overflow-hidden">
            <PagedList items={connections.items} empty="Todavía ningún negocio conectó su WhatsApp." renderRow={(item) => (
              <li key={item.tenant_id} className="flex flex-wrap items-center gap-2 px-4 py-3" data-meta-connection={item.state}>
                <span className="flex-1 min-w-[12rem]">
                  <span className="block text-sm font-semibold text-slate-800">{item.company}</span>
                  <span className="block text-xs text-slate-500">{[item.display_phone, item.connection === 'embedded' ? 'Conectado con Meta' : 'Conectado con claves', item.reason].filter(Boolean).join(' · ')}</span>
                </span>
                <Badge tone={TONES[item.state]} nowrap>{item.label}</Badge>
              </li>
            )} />
          </div>
        </div>
      )}

      <FormDrawer isOpen={open} onClose={() => { setOpen(false); setForm((prev) => ({ ...prev, app_secret: '' })); }} title="Aplicación de Meta" subtitle="Las claves se guardan cifradas y no se vuelven a mostrar" icon={<KeyRound size={18} />}>
        <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); run(() => api.put('/admin/integrations/meta-app', { ...form, app_secret: form.app_secret || null }), 'No se pudo guardar.', 'Guardado.'); }}>
          <label className="block space-y-1">
            <span className={labelClass}>Identificador de la aplicación (App ID)</span>
            <input aria-label="Identificador de la aplicación" inputMode="numeric" maxLength={40} className={`${inputClass} font-mono`} value={form.app_id} onChange={(e) => setForm({ ...form, app_id: e.target.value.replace(/\D/g, '') })} />
            <span className="block text-xs text-slate-500">En Meta: Configuración de la app → Básica.</span>
          </label>
          <label className="block space-y-1">
            <span className={labelClass}>Clave secreta (App Secret)</span>
            <input aria-label="Clave secreta de la aplicación" type="password" autoComplete="new-password" maxLength={255} className={`${inputClass} font-mono`} value={form.app_secret} onChange={(e) => setForm({ ...form, app_secret: e.target.value.trim() })} />
            {data.secret_saved && <span className="block text-xs text-slate-500">Ya hay una guardada. Déjala vacía para no cambiarla.</span>}
          </label>
          <label className="block space-y-1">
            <span className={labelClass}>Identificador de la configuración</span>
            <input aria-label="Identificador de la configuración" inputMode="numeric" maxLength={40} className={`${inputClass} font-mono`} value={form.config_id} onChange={(e) => setForm({ ...form, config_id: e.target.value.replace(/\D/g, '') })} />
            <span className="block text-xs text-slate-500">En Meta: Inicio de sesión con Facebook para empresas → Configuraciones → registro de WhatsApp.</span>
          </label>
          <div className="space-y-1">
            <span className={labelClass}>Límite de Meta por semana</span>
            <Select ariaLabel="Límite de conexiones por semana" value={String(form.weekly_limit)} options={data.limits.map((n) => ({ value: String(n), label: `${n} negocios nuevos cada 7 días` }))} onChange={(e) => setForm({ ...form, weekly_limit: Number(e.target.value) })} />
          </div>
          <div className="flex items-center justify-between gap-4 rounded-xl border border-slate-200 px-4 py-3">
            <span><span className="block text-sm font-bold text-brand-ink">Seguir usando la app del celular</span><span className="block text-xs text-slate-500 mt-0.5">Deja conectar números que ya están en WhatsApp Business. Enciéndelo cuando tu aplicación de Meta tenga ese permiso.</span></span>
            <Switch checked={form.coexistence} onChange={(on) => setForm({ ...form, coexistence: on })} label="Seguir usando la app del celular" />
          </div>
          <div className="flex items-center justify-between gap-4 rounded-xl border border-slate-200 px-4 py-3">
            <span><span className="block text-sm font-bold text-brand-ink">Encender para los negocios</span><span className="block text-xs text-slate-500 mt-0.5">Apagada, nadie nuevo puede conectar. Los que ya conectaron siguen igual.</span></span>
            <Switch checked={form.active} onChange={(on) => setForm({ ...form, active: on })} label="Encender para los negocios" />
          </div>
          <ErrorAlert message={error} />
          <div className="flex justify-end"><button type="submit" data-meta-save disabled={busy || !form.app_id || !form.config_id || (!form.app_secret && !data.secret_saved)} className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">{busy ? 'Comprobando...' : 'Probar y guardar'}</button></div>
        </form>
      </FormDrawer>
    </section>
  );
}
