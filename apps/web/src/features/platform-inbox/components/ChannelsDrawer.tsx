'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { Plug } from 'lucide-react';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import Badge from '@/app/components/common/Badge';
import Button from '@/app/components/common/Button';
import Switch from '@/app/components/common/Switch';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import { api } from '@/lib/axios';
import type { PlatformChannels, PlatformInboxSettings } from '../platformInbox';

interface ChannelsDrawerProps {
  isOpen: boolean;
  settings: PlatformInboxSettings;
  onClose: () => void;
  onSettings: (settings: PlatformInboxSettings) => void;
}

const title = 'text-base font-bold text-brand-ink';
const EMPTY = { page_id: '', instagram_id: '', token: '', app_secret: '' };

const State = ({ on, yes, no }: { on: boolean; yes: string; no: string }) => <Badge tone={on ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'} nowrap>{on ? yes : no}</Badge>;

export default function ChannelsDrawer({ isOpen, settings, onClose, onSettings }: ChannelsDrawerProps) {
  const [channels, setChannels] = useState<PlatformChannels | null>(null);
  const [form, setForm] = useState(EMPTY);
  const [busy, setBusy] = useState(false);
  const [asking, setAsking] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const show = (data: PlatformChannels) => {
    setChannels(data);
    setForm({ page_id: data.meta.page_id, instagram_id: data.meta.instagram_id ?? '', token: '', app_secret: '' });
  };

  useEffect(() => {
    if (!isOpen) return;
    let current = true;
    setError('');
    setNotice('');
    setAsking(false);
    api.get<PlatformChannels>('/admin/inbox/channels').then((res) => { if (current) show(res.data); }).catch((err) => { if (current) setError(apiError(err, 'No se pudieron cargar los canales.')); });
    return () => { current = false; };
  }, [isOpen]);

  const run = async (action: () => Promise<string>, fallback: string) => {
    try {
      setBusy(true);
      setError('');
      setNotice('');
      setNotice(await action());
    } catch (err) {
      setError(apiError(err, fallback));
    } finally {
      setBusy(false);
    }
  };

  const toggle = (changes: { ai?: boolean; sending?: boolean }) => run(async () => {
    onSettings((await api.put<PlatformInboxSettings>('/admin/inbox/switches', changes)).data);
    return 'Guardado.';
  }, 'No se pudo cambiar.');

  const save = (event: React.FormEvent) => {
    event.preventDefault();
    run(async () => {
      show((await api.put<PlatformChannels>('/admin/inbox/channels/meta', { page_id: form.page_id.trim(), instagram_id: form.instagram_id.trim() || null, ...(form.token.trim() ? { token: form.token.trim() } : {}), ...(form.app_secret.trim() ? { app_secret: form.app_secret.trim() } : {}) })).data);
      return 'Página guardada. Pruébala para confirmar que Meta la reconoce.';
    }, 'No se pudo guardar la página.');
  };

  const test = () => run(async () => {
    const { data } = await api.post<PlatformChannels>('/admin/inbox/channels/meta/test');
    show(data);
    if (data.meta.test_ok === false) throw { response: { data: { message: data.meta.test_message ?? 'Meta no reconoció la página.' } } };
    return data.meta.test_message ?? 'Meta reconoce la página.';
  }, 'No se pudo probar.');

  const remove = () => run(async () => {
    show((await api.delete<PlatformChannels>('/admin/inbox/channels/meta')).data);
    setAsking(false);
    return 'Página quitada. Las conversaciones que ya llegaron se conservan.';
  }, 'No se pudo quitar.');

  const meta = channels?.meta;

  return (
    <FormDrawer isOpen={isOpen} onClose={onClose} title="Canales e IA" subtitle="Por dónde le escriben a la plataforma y qué puede hacer sola" icon={<Plug size={18} />}>
      <div className="space-y-8" data-channels-drawer>
        <section className="space-y-3">
          <h2 className={title}>Qué está encendido</h2>
          <div className="flex items-start justify-between gap-3" data-switch="ai">
            <div><p className="text-sm font-semibold text-slate-800">La IA propone respuestas</p><p className="text-xs text-slate-600">Usa solo lo que está publicado en la página. Nunca envía: siempre envía una persona.{settings.ai_ready ? '' : ' Primero conecta la inteligencia artificial en Configuración.'}</p></div>
            <Switch checked={settings.ai} disabled={busy || (!settings.ai && !settings.ai_ready)} onChange={(ai) => toggle({ ai })} label="La IA propone respuestas" />
          </div>
          <div className="flex items-start justify-between gap-3" data-switch="sending">
            <div><p className="text-sm font-semibold text-slate-800">Enviar campañas y automatizaciones</p><p className="text-xs text-slate-600">Apagado, nada sale solo hacia los interesados ni hacia los negocios. Responder una conversación siempre funciona.</p></div>
            <Switch checked={settings.sending} disabled={busy} onChange={(sending) => toggle({ sending })} label="Enviar campañas y automatizaciones" />
          </div>
        </section>

        {channels && (
          <section className="space-y-3">
            <h2 className={title}>Por dónde llegan</h2>
            <ul className="divide-y divide-slate-200">
              <li className="space-y-1 py-3" data-channel="whatsapp">
                <div className="flex items-center justify-between gap-3"><span className="text-sm font-semibold text-slate-800">WhatsApp{channels.whatsapp.phone ? ` · ${channels.whatsapp.phone}` : ''}</span><State on={channels.whatsapp.receives} yes="Recibe mensajes" no="No recibe" /></div>
                {!channels.whatsapp.receives && <p className="text-xs text-slate-600">{channels.whatsapp.enabled ? 'Envía, pero para recibir necesita estar conectado directo con Meta y con la clave de la aplicación guardada.' : 'El WhatsApp de la plataforma no está encendido.'} <Link href="/admin/configuration" className="font-semibold text-brand-accent underline underline-offset-2">Abrir Configuración</Link></p>}
              </li>
              <li className="flex items-center justify-between gap-3 py-3" data-channel="web"><span className="text-sm font-semibold text-slate-800">Chat de la página</span><State on={channels.web.enabled} yes="Encendido" no="Apagado" /></li>
              <li className="flex items-center justify-between gap-3 py-3" data-channel="meta"><span className="text-sm font-semibold text-slate-800">Instagram y Messenger{meta?.page_name ? ` · ${meta.page_name}` : ''}</span><State on={Boolean(meta?.connected)} yes="Conectado" no="Sin conectar" /></li>
            </ul>
          </section>
        )}

        {meta && (
          <form onSubmit={save} className="space-y-4" data-meta-form>
            <h2 className={title}>Página de Facebook e Instagram</h2>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div>
                <label className={labelClass} htmlFor="meta-page">Número de la página *</label>
                <input id="meta-page" required inputMode="numeric" maxLength={40} className={inputClass} value={form.page_id} onChange={(e) => setForm({ ...form, page_id: e.target.value.replace(/\D/g, '') })} />
              </div>
              <div>
                <label className={labelClass} htmlFor="meta-instagram">Número de Instagram</label>
                <input id="meta-instagram" inputMode="numeric" maxLength={40} className={inputClass} value={form.instagram_id} onChange={(e) => setForm({ ...form, instagram_id: e.target.value.replace(/\D/g, '') })} />
              </div>
            </div>
            <div>
              <label className={labelClass} htmlFor="meta-token">Token de la página{meta.token_saved ? '' : ' *'}</label>
              <input id="meta-token" type="password" autoComplete="off" maxLength={1000} placeholder={meta.token_saved ? `Guardado: ${meta.token_saved}` : ''} className={inputClass} value={form.token} onChange={(e) => setForm({ ...form, token: e.target.value })} />
            </div>
            <div>
              <label className={labelClass} htmlFor="meta-secret">Clave secreta de la aplicación</label>
              <input id="meta-secret" type="password" autoComplete="off" maxLength={255} placeholder={meta.app_secret_saved ? `Guardada: ${meta.app_secret_saved}` : ''} className={inputClass} value={form.app_secret} onChange={(e) => setForm({ ...form, app_secret: e.target.value })} />
              {meta.shared_secret && <p className="mt-1 text-xs text-slate-600">Déjala vacía para usar la de la aplicación de Meta que ya está guardada.</p>}
            </div>
            {meta.connected && (
              <dl className="space-y-2 rounded-xl border border-slate-200 p-3 text-xs">
                <div><dt className="font-semibold text-slate-700">Dirección para avisos de Meta</dt><dd className="select-all break-all text-slate-600">{meta.webhook_url}</dd></div>
                {meta.verify_token && <div><dt className="font-semibold text-slate-700">Token de verificación</dt><dd className="select-all break-all text-slate-600">{meta.verify_token}</dd></div>}
                {meta.tested_at && <div><dt className="font-semibold text-slate-700">Última prueba</dt><dd className="text-slate-600">{momentOf(meta.tested_at)}{meta.test_message ? ` · ${meta.test_message}` : ''}</dd></div>}
              </dl>
            )}
            <div className="flex flex-wrap gap-2">
              <Button type="submit" variant="primary" disabled={busy} data-save-meta>{busy ? 'Un momento...' : 'Guardar página'}</Button>
              {meta.connected && <Button type="button" variant="secondary" disabled={busy} data-test-meta onClick={test}>Probar</Button>}
              {meta.connected && !asking && <Button type="button" variant="secondary" disabled={busy} onClick={() => setAsking(true)}>Quitar</Button>}
              {asking && <Button type="button" variant="secondary" disabled={busy} data-remove-meta onClick={remove}>Sí, quitar la página</Button>}
            </div>
          </form>
        )}

        <ErrorAlert message={error} />
        <SuccessAlert message={notice} />
      </div>
    </FormDrawer>
  );
}
