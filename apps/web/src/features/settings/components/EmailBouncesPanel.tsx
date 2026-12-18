'use client';

import Badge from '@/app/components/common/Badge';
import { ErrorAlert } from '@/app/components/common/Alert';
import { PagedList } from '@/app/components/common/Pager';
import { inputClass } from '@/app/components/ui/forms/styles';
import { useEffect, useState } from 'react';
import { Copy, MailX } from 'lucide-react';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';

import type { CanalesSchemas } from '@/types/panel';
type Suppression = CanalesSchemas['Suppression'];

type BouncesPayload = CanalesSchemas['EmailBounces'];

export default function EmailBouncesPanel({ canSave, noNotices = false, endpoint = '/messaging/email/bounces', platform = false }: { canSave: boolean; noNotices?: boolean; endpoint?: string; platform?: boolean }) {
  const [data, setData] = useState<BouncesPayload | null>(null);
  const [copied, setCopied] = useState(false);
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');

  useEffect(() => {
    api.get<CanalesSchemas['EmailBounces']>(endpoint).then((res) => setData(res.data)).catch(() => setData(null));
  }, [endpoint]);

  if (!data) return null;

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(data.url);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    } catch {
      setCopied(false);
    }
  };

  const forgive = async (id: string) => {
    try {
      setBusy(id);
      setError('');
      const res = await api.delete<CanalesSchemas['EmailBounces']>(`${endpoint}/${id}`);
      setData(res.data);
    } catch (err) {
      setError(apiError(err, 'No se pudo quitar de la lista.'));
    } finally {
      setBusy('');
    }
  };

  return (
    <div className="space-y-3 pt-4 border-t border-slate-100" data-email-bounces>
      <div>
        <span className="flex items-center gap-1.5 text-[11px] font-bold text-slate-600 uppercase tracking-wider"><MailX size={13} /> Correos que rebotan</span>
        {noNotices && <p className="text-xs text-slate-600 mt-1 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2" data-bounce-no-notices>Gmail y Outlook no avisan cuando un correo rebota, así que esta lista no se llena sola con ellos. Si quieres que el sistema deje de escribir a los correos que no existen, usa Brevo, Resend, Elastic Email o Amazon SES (en «Otro (correo de mi dominio)» u «Opciones avanzadas»).</p>}
        {platform && <p className="text-xs text-slate-500 mt-1" data-bounce-platform>Si el correo de una empresa no existe o alguien marca como spam un correo de la plataforma (códigos para entrar, avisos del plan, recuperar la contraseña), el servicio de correo nos avisa y la plataforma deja de escribir a esa dirección. Para que avise, pega esta dirección en el panel del servicio: en Resend, Webhooks → Add endpoint (eventos email.bounced y email.complained); en Brevo, Transaccional → Configuración → Webhooks (rebote definitivo y spam); en Amazon SES, crea un tema de SNS con una suscripción HTTPS a esta dirección y elígelo en la identidad para rebotes y quejas (la suscripción se confirma sola). En Elastic Email, Settings → Notifications (o Webhooks): pega esta dirección y marca rebotes (Bounce/Error) y quejas (AbuseReport).</p>}
        <p className={`text-xs text-slate-500 mt-1 ${noNotices || platform ? 'hidden' : ''}`}>Si un correo no existe o el cliente lo marca como spam, tu servicio de correo nos avisa y ya no se le vuelve a escribir a esa dirección (el aviso sale por SMS si está conectado). Para que avise, pega esta dirección en el panel de tu servicio: en Resend, Webhooks → Add endpoint (eventos email.bounced y email.complained); en Brevo, Transaccional → Configuración → Webhooks (rebote definitivo y spam); en Amazon SES, crea un tema de SNS con una suscripción HTTPS a esta dirección y elígelo en tu identidad para rebotes y quejas (la suscripción se confirma sola). En Elastic Email, Settings → Notifications (o Webhooks): pega esta dirección y marca rebotes (Bounce/Error) y quejas (AbuseReport).</p>
      </div>
      <div className={`flex flex-col sm:flex-row gap-2 ${noNotices ? 'hidden' : ''}`}>
        <input readOnly aria-label="Dirección de avisos de rebotes" value={data.url} onFocus={(e) => e.target.select()} className={`${inputClass} font-mono text-xs flex-1`} />
        <button type="button" data-bounce-copy onClick={copy} className="flex items-center justify-center gap-1.5 px-3 py-2 text-sm font-semibold border border-slate-200 bg-white rounded-lg text-slate-700 hover:bg-slate-50 transition-colors">
          <Copy size={14} /> {copied ? '¡Copiada!' : 'Copiar'}
        </button>
      </div>
      {!data.ready ? (
        <p className="text-sm text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2">Falta actualizar la base de datos para guardar los rebotes: ejecuta php artisan migrate.</p>
      ) : (
        <div className="rounded-xl border border-slate-200 overflow-hidden flex flex-col">
          <PagedList<Suppression>
            items={data.items}
            empty="Ningún correo ha rebotado."
            renderRow={(row) => (
              <li key={row.id} className="flex flex-wrap items-center gap-3 px-5 py-3">
                <Badge tone={row.reason === 'complaint' ? 'bg-amber-50 text-amber-800' : 'bg-rose-50 text-rose-700'} bold className="shrink-0">{row.reason_label}</Badge>
                <span className="flex-1 min-w-0">
                  <span className="block text-sm font-semibold text-slate-800 truncate">{row.email}</span>
                  <span className="block text-xs text-slate-500">{momentOf(row.at)}{row.hits > 1 ? ` · ${row.hits} avisos` : ''}</span>
                </span>
                {canSave && (
                  <button type="button" data-bounce-forgive={row.id} disabled={busy === row.id} onClick={() => forgive(row.id)} className="px-3 py-1.5 text-xs font-semibold border border-slate-200 rounded-lg text-slate-700 hover:bg-slate-50 disabled:opacity-50">
                    Volver a escribirle
                  </button>
                )}
              </li>
            )}
          />
        </div>
      )}
      <ErrorAlert message={error} />
    </div>
  );
}
