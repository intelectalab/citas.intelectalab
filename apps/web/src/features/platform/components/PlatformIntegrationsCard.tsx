'use client';

import SectionTitle from '@/app/components/common/SectionTitle';
import OptionCard from '@/app/components/common/OptionCard';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { useEffect, useState } from 'react';
import { Bot, CheckCircle2, DatabaseBackup, Plug, ReceiptText, ShieldCheck } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import IntegrationLogList from '@/features/settings/components/IntegrationLogList';
import type { PlataformaSchemas } from '@/types/panel';
import GatewayWebhookList from '@/features/settings/components/GatewayWebhookList';

type Payload = PlataformaSchemas['PlatformIntegrations'];

const card = 'bg-white rounded-3xl border border-slate-200/80 shadow-xs p-6 space-y-4';
const labelClass = 'block text-[11px] font-bold text-slate-600 uppercase tracking-wider mb-1.5';
const inputClass = 'w-full text-sm border border-slate-200 rounded-xl px-3.5 py-2.5 bg-white text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none font-mono';

export default function PlatformIntegrationsCard() {
  const [data, setData] = useState<Payload | null>(null);
  const [ai, setAi] = useState({ provider: 'openai', api_key: '', model: '' });
  const [captcha, setCaptcha] = useState({ site_key: '', secret_key: '', places: [] as string[] });
  const [offsite, setOffsite] = useState({ bucket: '', region: '', endpoint: '', key: '', secret: '', path_style: false });
  const [ruc, setRuc] = useState({ provider: 'apiperu', token: '' });
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [where, setWhere] = useState('');

  const apply = (payload: Payload) => {
    setData(payload);
    setAi({ provider: payload.ai.own?.provider ?? 'openai', api_key: '', model: payload.ai.own?.model ?? '' });
    setCaptcha({ site_key: payload.captcha.source === 'platform' ? payload.captcha.site_key ?? '' : '', secret_key: '', places: payload.captcha.source === 'platform' ? payload.captcha.places : payload.captcha.all_places.filter((p) => p.default !== false).map((p) => p.key) });
    setRuc({ provider: payload.ruc.provider ?? 'apiperu', token: '' });
    setOffsite({ bucket: payload.backup_storage.bucket ?? '', region: payload.backup_storage.region ?? '', endpoint: payload.backup_storage.endpoint ?? '', key: '', secret: '', path_style: payload.backup_storage.path_style });
  };

  useEffect(() => {
    api.get<Payload>('/admin/integrations').then((res) => apply(res.data)).catch((err) => setError(apiError(err, 'No se pudieron cargar las integraciones.')));
  }, []);

  const loaded = data !== null;

  useEffect(() => {
    if (loaded && window.location.hash === '#integraciones') document.getElementById('integraciones')?.scrollIntoView({ block: 'start' });
  }, [loaded]);

  if (!data) return error ? <section className={card}><ErrorAlert message={error} /></section> : null;

  const run = async (key: string, call: () => Promise<{ data: Payload & { ok?: boolean; message?: string } }>, done: (res: { ok?: boolean; message?: string }) => void) => {
    try {
      setBusy(key);
      setError('');
      setNotice('');
      setWhere(key.startsWith('ai') ? 'ai' : key.startsWith('backup') ? 'backup' : key.startsWith('ruc') ? 'ruc' : 'captcha');
      const res = await call();
      if (res.data.ai) apply(res.data);
      else api.get<Payload>('/admin/integrations').then((fresh) => apply(fresh.data)).catch(() => undefined);
      done(res.data);
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy('');
    }
  };

  const chosen = data.ai.providers.find((p) => p.key === ai.provider);
  const togglePlace = (key: string, on: boolean) => setCaptcha((prev) => ({ ...prev, places: on ? [...prev.places, key] : prev.places.filter((p) => p !== key) }));

  return (
    <section id="integraciones" className={`${card} scroll-mt-6`} data-card="platform-integrations">
      <div>
        <SectionTitle><span className="text-brand-accent"><Plug size={16} /></span> Integraciones de la plataforma</SectionTitle>
        <p className="text-xs text-slate-500 font-medium mt-1">Servicios que usa la plataforma para todas las empresas. Las claves se guardan cifradas y nunca se muestran completas. Sin claves, cada integración queda apagada.</p>
      </div>

      <div className="rounded-2xl border border-slate-200 p-4 space-y-3" data-platform-ai>
        <span className="flex items-center gap-2 text-sm font-bold text-brand-ink"><Bot size={15} /> Inteligencia artificial del asistente de WhatsApp</span>
        <p className="text-xs text-slate-500">Esta clave la usan las empresas que encienden su asistente y no pegaron una propia. El consumo lo paga la cuenta de esta clave. {data.ai.own ? `Hoy: ${data.ai.own.label}${data.ai.own.saved_at ? `, guardada el ${momentOf(data.ai.own.saved_at)}` : ''}.` : 'Hoy no hay clave: el asistente no responde por su cuenta.'}</p>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2" role="radiogroup" aria-label="Proveedor de inteligencia artificial">
          {data.ai.providers.map((p) => (
            <OptionCard key={p.key} type="button" role="radio" aria-checked={ai.provider === p.key} data-platform-ai-provider={p.key} selected={ai.provider === p.key} onClick={() => setAi({ ...ai, provider: p.key })} className="text-left rounded-xl border px-3.5 py-2.5">
              <span className="block text-sm font-bold text-brand-ink">{p.label}</span>
              <span className="block text-xs text-slate-500">Modelo por defecto: {p.default_model}</span>
            </OptionCard>
          ))}
        </div>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label className={labelClass} htmlFor="pi-ai-key">Clave (API key)</label>
            <input id="pi-ai-key" type="password" autoComplete="new-password" maxLength={400} value={ai.api_key} onChange={(e) => setAi({ ...ai, api_key: e.target.value.trim() })} placeholder={data.ai.own?.provider === ai.provider ? data.ai.own.key_saved ?? '' : ''} className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="pi-ai-model">Modelo (opcional)</label>
            <input id="pi-ai-model" maxLength={80} value={ai.model} onChange={(e) => setAi({ ...ai, model: e.target.value.trim() })} placeholder={chosen?.default_model ?? ''} className={inputClass} />
          </div>
        </div>
        <div className="flex flex-wrap gap-2">
          <button type="button" data-platform-ai-save disabled={busy !== '' || (!ai.api_key && data.ai.own?.provider !== ai.provider)} onClick={() => run('ai', () => api.put('/admin/integrations/ai', { provider: ai.provider, api_key: ai.api_key || null, model: ai.model || null }), (res) => setNotice(res.message ?? 'Clave guardada.'))} className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">
            {busy === 'ai' ? 'Probando...' : 'Probar y guardar'}
          </button>
          <button type="button" data-platform-ai-test disabled={busy !== '' || !data.ai.own} onClick={() => run('ai-test', () => api.post('/admin/integrations/ai/test'), (res) => (res.ok ? setNotice(res.message ?? 'Conexión correcta.') : setError(res.message ?? 'Falló la prueba.')))} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-semibold border border-slate-200 rounded-xl text-slate-700 hover:bg-slate-50 disabled:opacity-50">
            <CheckCircle2 size={14} /> Probar conexión
          </button>
          {data.ai.own && (
            <button type="button" data-platform-ai-remove disabled={busy !== ''} onClick={() => run('ai-remove', () => api.delete('/admin/integrations/ai'), () => setNotice('Se quitó la clave de la plataforma.'))} className="ml-auto px-4 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 rounded-xl">
              Quitar la clave
            </button>
          )}
        </div>
        {where === 'ai' && <SuccessAlert message={notice} />}
        {where === 'ai' && <ErrorAlert message={error} />}
      </div>

      <div className="rounded-2xl border border-slate-200 p-4 space-y-3" data-platform-captcha>
        <span className="flex items-center gap-2 text-sm font-bold text-brand-ink"><ShieldCheck size={15} /> Verificación anti-robots (Cloudflare Turnstile)</span>
        <p className="text-xs text-slate-500">Pide una verificación rápida antes de enviar formularios públicos para frenar a los robots. Crea un widget en Cloudflare → Turnstile con el dominio de la plataforma y pega sus dos claves. {data.captcha.on ? 'Hoy está encendida.' : 'Hoy está apagada.'}</p>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label className={labelClass} htmlFor="pi-site">Clave del sitio (site key)</label>
            <input id="pi-site" maxLength={120} value={captcha.site_key} onChange={(e) => setCaptcha({ ...captcha, site_key: e.target.value.trim() })} placeholder="0x4AAAAAA..." className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="pi-secret">Clave secreta (secret key)</label>
            <input id="pi-secret" type="password" autoComplete="new-password" maxLength={200} value={captcha.secret_key} onChange={(e) => setCaptcha({ ...captcha, secret_key: e.target.value.trim() })} placeholder={data.captcha.source === 'platform' ? data.captcha.secret_saved ?? '' : ''} className={inputClass} />
          </div>
        </div>
        <div className="rounded-xl border border-slate-200 divide-y divide-slate-100">
          {data.captcha.all_places.map((place) => (
            <div key={place.key} className="flex items-center justify-between gap-4 px-4 py-3" data-captcha-place={place.key}>
              <span className="text-sm font-semibold text-slate-800">{place.label}</span>
              <Switch checked={captcha.places.includes(place.key)} onChange={(on) => togglePlace(place.key, on)} label={`Pedir verificación en ${place.label}`} />
            </div>
          ))}
        </div>
        <div className="flex flex-wrap gap-2">
          <button type="button" data-platform-captcha-save disabled={busy !== '' || !captcha.site_key} onClick={() => run('captcha', () => api.put('/admin/integrations/captcha', captcha), () => setNotice('Verificación guardada: Cloudflare reconoce la clave secreta.'))} className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">
            {busy === 'captcha' ? 'Comprobando...' : 'Probar y guardar'}
          </button>
          {data.captcha.source === 'platform' && (
            <button type="button" data-platform-captcha-remove disabled={busy !== ''} onClick={() => run('captcha-remove', () => api.delete('/admin/integrations/captcha'), () => setNotice('Se quitó la verificación anti-robots.'))} className="ml-auto px-4 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 rounded-xl">
              Apagar y quitar claves
            </button>
          )}
        </div>
      </div>

      <div className="rounded-2xl border border-slate-200 p-4 space-y-3" data-platform-ruc>
        <span className="flex items-center gap-2 text-sm font-bold text-brand-ink"><ReceiptText size={15} /> Consulta de RUC (SUNAT)</span>
        <p className="text-xs text-slate-500">Antes de emitir una factura revisa que el RUC exista, y al cobrar completa la razón social y la dirección. Sirve para todas las empresas. Crea una cuenta en uno de estos servicios y pega su token. {data.ruc.on ? 'Hoy está encendida.' : 'Hoy está apagada: solo se revisa que el número esté bien escrito.'}</p>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2" role="radiogroup" aria-label="Servicio de consulta de RUC">
          {data.ruc.providers.map((p) => (
            <OptionCard key={p.key} type="button" role="radio" aria-checked={ruc.provider === p.key} data-platform-ruc-provider={p.key} selected={ruc.provider === p.key} onClick={() => setRuc({ ...ruc, provider: p.key })} className="text-left rounded-xl border px-3.5 py-2.5">
              <span className="block text-sm font-bold text-brand-ink">{p.label}</span>
            </OptionCard>
          ))}
        </div>
        <div>
          <label className={labelClass} htmlFor="pi-ruc-token">Token</label>
          <input id="pi-ruc-token" type="password" autoComplete="new-password" maxLength={400} value={ruc.token} onChange={(e) => setRuc({ ...ruc, token: e.target.value.trim() })} placeholder={data.ruc.provider === ruc.provider ? data.ruc.token_saved ?? '' : ''} className={inputClass} />
        </div>
        <div className="flex flex-wrap gap-2">
          <button type="button" data-platform-ruc-save disabled={busy !== '' || (!ruc.token && data.ruc.provider !== ruc.provider)} onClick={() => run('ruc', () => api.put('/admin/integrations/ruc', { provider: ruc.provider, token: ruc.token || null }), (res) => setNotice(res.message ?? 'Token guardado.'))} className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">
            {busy === 'ruc' ? 'Probando...' : 'Probar y guardar'}
          </button>
          <button type="button" data-platform-ruc-test disabled={busy !== '' || !data.ruc.on} onClick={() => run('ruc-test', () => api.post('/admin/integrations/ruc/test'), (res) => (res.ok ? setNotice(res.message ?? 'Conexión correcta.') : setError(res.message ?? 'Falló la prueba.')))} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-semibold border border-slate-200 rounded-xl text-slate-700 hover:bg-slate-50 disabled:opacity-50">
            <CheckCircle2 size={14} /> Probar conexión
          </button>
          {data.ruc.on && (
            <button type="button" data-platform-ruc-remove disabled={busy !== ''} onClick={() => run('ruc-remove', () => api.delete('/admin/integrations/ruc'), () => setNotice('Se quitó la consulta de RUC.'))} className="ml-auto px-4 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 rounded-xl">
              Quitar el token
            </button>
          )}
        </div>
        {where === 'ruc' && <SuccessAlert message={notice} />}
        {where === 'ruc' && <ErrorAlert message={error} />}
      </div>

      <div className="rounded-2xl border border-slate-200 p-4 space-y-3" data-platform-backup-storage>
        <span className="flex items-center gap-2 text-sm font-bold text-brand-ink"><DatabaseBackup size={15} /> Copia de los respaldos fuera del servidor</span>
        <p className="text-xs text-slate-500">Cada noche se manda una copia cifrada de todos los respaldos a un almacenamiento externo (Amazon S3 o uno parecido), para no perderlos si el servidor se daña. {data.backup_storage.on ? 'Hoy está encendida.' : 'Hoy está apagada: los respaldos solo están en este servidor.'}</p>
        {data.backup_storage.key_warning && <p role="alert" className="text-xs font-semibold text-rose-900 bg-rose-50 border border-rose-200 rounded-xl px-3 py-2" data-backup-key-warning>{data.backup_storage.key_warning}</p>}
        {data.backup_storage.key_notice && <p className="text-xs font-semibold text-amber-900 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2" data-backup-key-notice>{data.backup_storage.key_notice}</p>}
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label className={labelClass} htmlFor="pi-bs-bucket">Bucket</label>
            <input id="pi-bs-bucket" maxLength={120} value={offsite.bucket} onChange={(e) => setOffsite({ ...offsite, bucket: e.target.value.trim() })} placeholder="mis-respaldos" className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="pi-bs-region">Región</label>
            <input id="pi-bs-region" maxLength={40} value={offsite.region} onChange={(e) => setOffsite({ ...offsite, region: e.target.value.trim() })} placeholder="us-east-1" className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="pi-bs-key">Clave de acceso (access key)</label>
            <input id="pi-bs-key" type="password" autoComplete="new-password" maxLength={200} value={offsite.key} onChange={(e) => setOffsite({ ...offsite, key: e.target.value.trim() })} placeholder={data.backup_storage.key_saved ?? ''} className={inputClass} />
          </div>
          <div>
            <label className={labelClass} htmlFor="pi-bs-secret">Clave secreta (secret key)</label>
            <input id="pi-bs-secret" type="password" autoComplete="new-password" maxLength={300} value={offsite.secret} onChange={(e) => setOffsite({ ...offsite, secret: e.target.value.trim() })} placeholder={data.backup_storage.secret_saved ?? ''} className={inputClass} />
          </div>
          <div className="md:col-span-2 flex items-center justify-between gap-4 rounded-xl border border-slate-200 px-4 py-3" data-backup-path-style>
            <span className="text-sm font-semibold text-slate-800">Direcciones con ruta (para servicios que no son Amazon, como MinIO)</span>
            <Switch checked={offsite.path_style} onChange={(on) => setOffsite({ ...offsite, path_style: on })} label="Direcciones con ruta" />
          </div>
          <div className="md:col-span-2">
            <label className={labelClass} htmlFor="pi-bs-endpoint">Dirección del servicio (opcional, solo si no es Amazon)</label>
            <input id="pi-bs-endpoint" maxLength={200} value={offsite.endpoint} onChange={(e) => setOffsite({ ...offsite, endpoint: e.target.value.trim() })} placeholder="https://" className={inputClass} />
          </div>
        </div>
        <p className="text-xs text-slate-600">La copia va cifrada con la clave de la aplicación. Guarda esa clave fuera del servidor (en un gestor de contraseñas o en papel): sin ella, la copia no sirve.</p>
        <div className="flex flex-wrap gap-2">
          <button type="button" data-platform-backup-save disabled={busy !== '' || !offsite.bucket || (!data.backup_storage.on && (!offsite.key || !offsite.secret))} onClick={() => run('backup', () => api.put('/admin/integrations/backup-storage', { bucket: offsite.bucket, region: offsite.region || null, endpoint: offsite.endpoint || null, key: offsite.key || null, secret: offsite.secret || null, path_style: offsite.path_style }), () => setNotice('Copia fuera del servidor guardada. Pulsa «Probar conexión» para comprobarla.'))} className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50">
            {busy === 'backup' ? 'Guardando...' : 'Guardar'}
          </button>
          <button type="button" data-platform-backup-test disabled={busy !== '' || !data.backup_storage.on} onClick={() => run('backup-test', () => api.post('/admin/integrations/backup-storage/test'), (res) => (res.ok ? setNotice(res.message ?? 'Conexión correcta.') : setError(res.message ?? 'Falló la prueba.')))} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-semibold border border-slate-200 rounded-xl text-slate-700 hover:bg-slate-50 disabled:opacity-50">
            <CheckCircle2 size={14} /> Probar conexión
          </button>
          {data.backup_storage.on && (
            <button type="button" data-platform-backup-remove disabled={busy !== ''} onClick={() => run('backup-remove', () => api.delete('/admin/integrations/backup-storage'), () => setNotice('Se quitó la copia fuera del servidor.'))} className="ml-auto px-4 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 rounded-xl">
              Quitar la copia
            </button>
          )}
        </div>
        {where === 'backup' && <SuccessAlert message={notice} />}
        {where === 'backup' && <ErrorAlert message={error} />}
      </div>

      {where === 'captcha' && <SuccessAlert message={notice} />}
      {where === 'captcha' && <ErrorAlert message={error} />}
      <IntegrationLogList entries={data.log} showKind />
      <GatewayWebhookList endpoint="/admin/payment-webhooks" canRetry hint="Avisos de Culqi y Mercado Pago sobre los cobros de los planes. Un aviso repetido no cobra dos veces; si uno falla, se reintenta solo y también lo puedes reintentar aquí." />
    </section>
  );
}
