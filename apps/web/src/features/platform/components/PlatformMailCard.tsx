'use client';

import SectionTitle from '@/app/components/common/SectionTitle';
import OptionCard from '@/app/components/common/OptionCard';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { useEffect, useState } from 'react';
import { Mail, Send } from 'lucide-react';
import { api } from '@/lib/axios';
import type { PlataformaSchemas } from '@/types/panel';
import { useAuth } from '@/hooks/useAuth';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import Switch from '@/app/components/common/Switch';
import EmailBouncesPanel from '@/features/settings/components/EmailBouncesPanel';

type PlatformMailData = PlataformaSchemas['PlatformMail'];
type ProfileKey = PlataformaSchemas['PlatformMailProfileKey'];

const card = 'bg-white rounded-3xl border border-slate-200/80 shadow-xs p-6 space-y-4';
const labelClass = 'block text-xs font-bold text-slate-600 mb-1.5';
const inputClass = 'w-full text-sm border border-slate-200 rounded-xl px-3.5 py-2.5 bg-white text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none';

export default function PlatformMailCard() {
  const { user } = useAuth();
  const [data, setData] = useState<PlatformMailData | null>(null);
  const [form, setForm] = useState({ transport: 'smtp' as 'smtp' | 'api', service: '', region: '', host: '', port: 465, security: 'ssl' as 'ssl' | 'tls', username: '', password: '', from_address: '', from_name: '' });
  const [testTo, setTestTo] = useState('');
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [codes, setCodes] = useState<{ mfa_tenant_admins: boolean; mfa_platform: boolean } | null>(null);
  const [tab, setTab] = useState<ProfileKey>('elasticemail');

  const fill = (payload: PlatformMailData, key: ProfileKey) => {
    const one = payload.profiles.find((p) => p.key === key);
    setTab(key);
    setForm({
      transport: one?.transport ?? 'smtp',
      service: one?.service ?? '',
      region: one?.region ?? '',
      host: one?.host ?? '',
      port: one?.port ?? 465,
      security: one?.security ?? 'ssl',
      username: one?.username ?? '',
      password: '',
      from_address: one?.from_address ?? '',
      from_name: one?.from_name ?? '',
    });
  };

  const apply = (payload: PlatformMailData, key?: ProfileKey) => {
    setData(payload);
    fill(payload, key ?? payload.profile);
  };

  useEffect(() => {
    api.get<PlatformMailData>('/admin/platform-mail')
      .then((res) => apply(res.data, res.data.profile === 'elasticemail' || !res.data.profiles.find((p) => p.key === 'elasticemail')?.saved ? 'elasticemail' : res.data.profile))
      .catch((err) => setError(apiError(err, 'No se pudo cargar el correo de la plataforma.')));
    api.get<PlataformaSchemas['PlatformSettingsData']>('/admin/platform-settings')
      .then((res) => setCodes({ mfa_tenant_admins: Boolean(res.data.values.mfa_tenant_admins), mfa_platform: Boolean(res.data.values.mfa_platform) }))
      .catch(() => setCodes(null));
  }, []);

  const saveCodes = async (key: 'mfa_tenant_admins' | 'mfa_platform', on: boolean) => {
    try {
      setBusy(key);
      setError('');
      setNotice('');
      const res = await api.put<PlataformaSchemas['PlatformSettingsData']>('/admin/platform-settings', { [key]: on });
      setCodes({ mfa_tenant_admins: Boolean(res.data.values.mfa_tenant_admins), mfa_platform: Boolean(res.data.values.mfa_platform) });
      setNotice(key === 'mfa_platform'
        ? (on ? 'Desde ahora las cuentas de la plataforma entran con código.' : 'Las cuentas de la plataforma entran sin código.')
        : (on ? 'Las empresas que no lo cambiaron piden código a sus administradores.' : 'Las empresas que no lo cambiaron dejan de pedir código a sus administradores.'));
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy('');
    }
  };

  const [testPrefilled, setTestPrefilled] = useState(false);

  useEffect(() => {
    if (user?.email && !testPrefilled) {
      setTestTo(user.email);
      setTestPrefilled(true);
    }
  }, [user?.email, testPrefilled]);

  if (!data) {
    return error ? <section className={card}><ErrorAlert message={error} /></section> : null;
  }

  const set = <K extends keyof typeof form>(key: K, value: (typeof form)[K]) => {
    setNotice('');
    setForm((prev) => ({ ...prev, [key]: value }));
  };

  const run = async <T,>(action: string, call: () => Promise<{ data: T }>): Promise<T | null> => {
    try {
      setBusy(action);
      setError('');
      setNotice('');
      const res = await call();
      return res.data;
    } catch (err) {
      setError(apiError(err, 'No se pudo completar.'));
      return null;
    } finally {
      setBusy('');
    }
  };

  const save = async () => {
    const payload = await run('save', () => api.put<PlatformMailData>('/admin/platform-mail', { ...form, profile: tab, service: form.transport === 'api' ? form.service : null, region: form.service === 'ses' ? (form.region || 'us-east-1') : null, username: form.username || null, password: form.password || null, from_name: form.from_name || null }));
    if (payload) {
      apply(payload);
      setNotice(payload.ready ? `Cambios guardados: el correo sale por ${tabLabel}.` : `Guardado: el correo sale por ${tabLabel}. Ahora envía un correo de prueba: hasta que llegue, no se piden códigos al entrar.`);
    }
  };

  const test = async () => {
    const payload = await run('test', () => api.post<PlataformaSchemas['PlatformMailTest']>('/admin/platform-mail/test', { to: testTo }));
    if (payload) {
      apply(payload.mail);
      if (payload.ok) setNotice(payload.message);
      else setError(payload.message);
    }
  };

  const remove = async () => {
    const payload = await run('remove', () => api.delete<PlatformMailData>('/admin/platform-mail', { params: { profile: tab } }));
    if (payload) {
      apply(payload);
      setNotice(payload.configured ? `Se quitaron los datos de ${tabLabel}. El correo sale por ${payload.profiles.find((p) => p.key === payload.profile)?.label}.` : 'Se quitó el correo de la plataforma. Ya no se envían enlaces ni códigos.');
    }
  };

  const tabLabel = data.profiles.find((p) => p.key === tab)?.label ?? '';
  const tabSaved = Boolean(data.profiles.find((p) => p.key === tab)?.saved);
  const inUse = data.configured && tab === data.profile;
  const elastic = tab === 'elasticemail';
  const state = data.ready && data.failed_at ? ['Falló el último envío', 'bg-rose-50 text-rose-700'] : data.ready ? ['Funcionando', 'bg-emerald-50 text-emerald-700'] : data.configured && data.failed_at ? ['Dejó de funcionar', 'bg-rose-50 text-rose-700'] : data.configured ? ['Falta la prueba', 'bg-amber-50 text-amber-800'] : ['Sin configurar', 'bg-slate-100 text-slate-600'];

  return (
    <section className={card} data-card="platform-mail">
      <div className="flex items-start justify-between gap-3">
        <div>
          <SectionTitle><span className="text-brand-accent"><Mail size={16} /></span> Correo de la plataforma</SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">
            Desde este correo salen los enlaces para recuperar la contraseña, los códigos para entrar y los avisos de bloqueo.{!elastic && ' Los datos están en el panel de tu hosting (en cPanel: Cuentas de correo → Conectar dispositivos).'}
          </p>
        </div>
        <span className={`shrink-0 px-2.5 py-1 rounded-lg text-xs font-bold ${state[1]}`} data-mail-state>{state[0]}</span>
      </div>

      {data.configured && data.failed_at && (
        <p data-mail-failed className="text-xs text-rose-700 bg-rose-50 border border-rose-100 rounded-xl px-3 py-2.5">
          {data.test_message} {data.ready
            ? 'El sistema sigue intentando con cada pedido y este aviso se quita solo cuando un correo sale bien. Si un código de ingreso no sale, la persona entra solo con su contraseña. Si el aviso continúa, revisa los datos y envía una prueba.'
            : 'Mientras tanto nadie recibe código al entrar (entran solo con su contraseña) y no funciona recuperar la contraseña. Corrige los datos y envía una prueba para activarlo.'}
        </p>
      )}

      <div className="space-y-2">
        <span className={labelClass}>¿Con qué servicio sale el correo?</span>
        <div className="grid grid-cols-2 gap-1 p-1 rounded-2xl bg-slate-100" role="radiogroup" aria-label="Servicio del correo" data-mail-profiles>
          {data.profiles.map((p) => (
            <button key={p.key} type="button" role="radio" aria-checked={tab === p.key} data-mail-profile={p.key} disabled={busy !== ''} onClick={() => { setNotice(''); setError(''); fill(data, p.key); }}
              className={`flex items-center justify-center gap-2 px-3 py-2.5 text-sm font-bold rounded-xl transition-colors ${tab === p.key ? 'bg-brand text-white shadow-sm' : 'text-slate-600 hover:bg-white/70'}`}>
              {p.label}
              {data.configured && data.profile === p.key && <span className={`px-1.5 py-0.5 text-xs font-bold rounded-md ${tab === p.key ? 'bg-white/20 text-white' : 'bg-emerald-100 text-emerald-800'}`} data-mail-in-use>En uso</span>}
            </button>
          ))}
        </div>
        {data.configured && !inUse && (
          <p className="text-xs text-slate-500" data-mail-not-in-use>Ahora el correo sale por {data.profiles.find((p) => p.key === data.profile)?.label}. {tabSaved ? `Los datos de ${tabLabel} están guardados: pulsa «Guardar y usar» para cambiar.` : `Escribe los datos de ${tabLabel} y pulsa «Guardar y usar» para cambiar.`} Los datos del otro servicio no se borran.</p>
        )}
      </div>

      {elastic && (
        <div className="space-y-2" data-mail-elastic>
          <p className="text-xs text-slate-600 bg-slate-50 border border-slate-200 rounded-xl px-4 py-3">
            <strong className="text-slate-800">Elastic Email.</strong> En Elastic Email entra a Comenzar › Conéctese vía SMTP API y crea una credencial: copia el usuario y la contraseña que muestra, porque la contraseña solo se ve una vez. El remitente debe ser de un dominio verificado en Comenzar › Verificar un dominio.
          </p>
          <p className="flex items-center justify-between gap-2 text-xs text-slate-500"><span className="font-mono">smtp.elasticemail.com:2525 · STARTTLS</span><span>ya configurado</span></p>
        </div>
      )}

      {!elastic && (
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-2" role="radiogroup" aria-label="Cómo se envía">
        {([['smtp', 'Servidor de correo (SMTP)', 'El buzón de tu hosting, Gmail u otro.'], ['api', 'Servicio de envíos por API', 'Resend, Brevo o Amazon SES: más rápido y con mejor entrega.']] as const).map(([key, label, hint]) => (
          <OptionCard key={key} type="button" role="radio" aria-checked={form.transport === key} data-mail-transport={key} selected={form.transport === key} onClick={() => set('transport', key)} className="text-left rounded-xl border px-3.5 py-2.5">
            <span className="block text-sm font-bold text-brand-ink">{label}</span>
            <span className="block text-xs text-slate-500">{hint}</span>
          </OptionCard>
        ))}
      </div>
      )}

      {!elastic && form.transport === 'api' && (
        <div className="space-y-3" data-mail-api>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-2" role="radiogroup" aria-label="Servicio de envíos">
            {(data.services ?? []).map((svc) => (
              <OptionCard key={svc.key} type="button" role="radio" aria-checked={form.service === svc.key} data-mail-service={svc.key} selected={form.service === svc.key} onClick={() => set('service', svc.key)} className="text-left rounded-xl border px-3.5 py-2.5">
                <span className="block text-sm font-bold text-brand-ink">{svc.label}</span>
              </OptionCard>
            ))}
          </div>
          <p className="text-xs text-slate-500">
            {form.service === 'ses' ? 'En AWS crea un usuario con permiso para enviar correos (ses:SendRawEmail) y copia su Access key ID y su Secret access key. El remitente debe estar verificado en SES.' : form.service === 'brevo' ? 'En Brevo entra a SMTP y API → Claves API y crea una. El remitente debe estar verificado en Brevo.' : 'En Resend entra a API Keys y crea una con permiso para enviar. El dominio del remitente debe estar verificado en Resend.'}
          </p>
          <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
            {form.service === 'ses' && (
              <>
                <div>
                  <label className={labelClass} htmlFor="pm-key-id">Access key ID</label>
                  <input id="pm-key-id" maxLength={190} value={form.username} onChange={(e) => set('username', e.target.value.trim())} className={inputClass + ' font-mono'} />
                </div>
                <div>
                  <label className={labelClass} htmlFor="pm-region">Región</label>
                  <input id="pm-region" maxLength={30} value={form.region} onChange={(e) => set('region', e.target.value.trim())} placeholder="us-east-1" className={inputClass + ' font-mono'} />
                </div>
              </>
            )}
            <div>
              <label className={labelClass} htmlFor="pm-api-key">{form.service === 'ses' ? 'Secret access key' : 'Clave (API key)'}</label>
              <input id="pm-api-key" type="password" autoComplete="new-password" maxLength={255} value={form.password} onChange={(e) => set('password', e.target.value)} placeholder={data.has_password && data.transport === 'api' ? '•••••••• (guardada)' : ''} className={inputClass + ' font-mono'} />
            </div>
          </div>
        </div>
      )}

      {!elastic && form.transport === 'smtp' && (
      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div className="md:col-span-2">
          <label className={labelClass} htmlFor="pm-host">Servidor de salida (SMTP)</label>
          <input id="pm-host" maxLength={190} value={form.host} onChange={(e) => set('host', e.target.value)} placeholder="mail.tudominio.com" className={inputClass} />
        </div>
        <div>
          <label className={labelClass} htmlFor="pm-port">Puerto</label>
          <input id="pm-port" type="number" min={1} max={65535} value={form.port} onChange={(e) => set('port', Number(e.target.value))} className={inputClass} />
        </div>
      </div>
      )}

      {!elastic && form.transport === 'smtp' && (
      <div className="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Seguridad">
        {([['ssl', 'SSL', 'Normalmente con el puerto 465'], ['tls', 'TLS', 'Normalmente con el puerto 587']] as const).map(([key, label, hint]) => (
          <OptionCard key={key} type="button" role="radio" aria-checked={form.security === key} data-security={key} selected={form.security === key} onClick={() => setForm((prev) => ({ ...prev, security: key, port: key === 'ssl' ? 465 : 587 }))} className="text-left rounded-xl border px-3.5 py-2.5">
            <span className="block text-sm font-bold text-brand-ink">{label}</span>
            <span className="block text-xs text-slate-500">{hint}</span>
          </OptionCard>
        ))}
      </div>
      )}

      <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
        {form.transport === 'smtp' && (
        <>
        <div>
          <label className={labelClass} htmlFor="pm-user">Usuario</label>
          <input id="pm-user" autoComplete="off" maxLength={190} value={form.username} onChange={(e) => set('username', e.target.value)} placeholder={elastic ? 'El que muestra Elastic Email al crear la credencial' : 'Casi siempre, el mismo correo'} className={inputClass} />
        </div>
        <div>
          <label className={labelClass} htmlFor="pm-pass">Contraseña</label>
          <input id="pm-pass" type="password" autoComplete="new-password" maxLength={255} value={form.password} onChange={(e) => set('password', e.target.value)} placeholder={data.profiles.find((p) => p.key === tab)?.has_password ? '•••••••• (guardada)' : elastic ? 'La que muestra al crear la credencial' : 'La del buzón'} className={inputClass} />
        </div>
        </>
        )}
        <div>
          <label className={labelClass} htmlFor="pm-from">Correo remitente</label>
          <input id="pm-from" type="email" maxLength={190} value={form.from_address} onChange={(e) => set('from_address', e.target.value)} placeholder="no-responder@tudominio.com" className={inputClass} />
        </div>
        <div>
          <label className={labelClass} htmlFor="pm-name">Nombre que verá quien lo recibe</label>
          <input id="pm-name" maxLength={100} value={form.from_name} onChange={(e) => set('from_name', e.target.value)} placeholder="Por ejemplo, el nombre del producto" className={inputClass} />
        </div>
      </div>

      <div className="rounded-2xl bg-slate-50 border border-slate-200 p-4 space-y-2">
        <label className={labelClass} htmlFor="pm-test">Enviar un correo de prueba a</label>
        <div className="flex flex-col sm:flex-row gap-2">
          <input id="pm-test" type="email" autoComplete="off" value={testTo} onChange={(e) => setTestTo(e.target.value)} className={`${inputClass} flex-1`} />
          <button type="button" data-mail-test disabled={busy !== '' || !inUse || !testTo} onClick={test} className="flex items-center justify-center gap-1.5 px-4 py-2.5 text-sm font-semibold border border-slate-200 bg-white rounded-xl text-slate-700 hover:bg-slate-50 transition-colors disabled:opacity-50">
            <Send size={14} /> {busy === 'test' ? 'Enviando...' : 'Enviar prueba'}
          </button>
        </div>
        <p className="text-xs text-slate-500">
          {!inUse ? `La prueba sale por el servicio en uso: guarda ${tabLabel} para probarlo.` : data.tested_at ? (data.test_ok ? `Última prueba que salió bien: ${momentOf(data.tested_at)}.` : `Última prueba ${momentOf(data.tested_at)}: falló.`) : 'El correo empieza a usarse cuando una prueba sale bien.'}
        </p>
      </div>

      {codes && (
        <div className="rounded-2xl border border-slate-200 divide-y divide-slate-100" data-code-switches>
          {([
            ['mfa_tenant_admins', 'Pedir código al entrar a los administradores de las empresas', 'Es el valor inicial. Cada empresa lo enciende o lo apaga en su propio panel (Configuración → Cierre de sesión), y eso solo cambia esa empresa.'],
            ['mfa_platform', 'Pedir código al entrar a las cuentas de la plataforma', 'Para el superadmin y soporte. Enciéndelo solo si sus correos existen y los revisan.'],
          ] as const).map(([key, title, hint]) => (
            <div key={key} className="flex items-center justify-between gap-4 px-4 py-3.5" data-code-switch={key}>
              <span>
                <span className="block text-sm font-semibold text-slate-800">{title}</span>
                <span className="block text-xs text-slate-500 mt-0.5">{hint}</span>
              </span>
              <Switch checked={codes[key]} disabled={busy !== ''} onChange={(on) => saveCodes(key, on)} label={title} />
            </div>
          ))}
          {!data.ready && <p className="px-4 py-2.5 text-xs text-amber-800 bg-amber-50 rounded-b-2xl">Aunque estén encendidos, no se pide código mientras el correo no esté funcionando.</p>}
        </div>
      )}

      {data.configured && <EmailBouncesPanel canSave endpoint="/admin/platform-mail/bounces" platform />}

      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />

      <div className="flex flex-wrap gap-2">
        <button type="button" data-mail-save disabled={busy !== '' || !form.from_address || (form.transport === 'smtp' ? !form.host : !form.service)} onClick={save} className="px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors disabled:opacity-50">
          {busy === 'save' ? 'Guardando...' : inUse || !data.configured ? 'Guardar correo' : `Guardar y usar ${tabLabel}`}
        </button>
        {tabSaved && (
          <button type="button" data-mail-remove disabled={busy !== ''} onClick={remove} className="ml-auto px-4 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 rounded-xl transition-colors">
            {data.profiles.filter((p) => p.saved).length > 1 ? `Quitar los datos de ${tabLabel}` : 'Quitar correo'}
          </button>
        )}
      </div>
    </section>
  );
}
