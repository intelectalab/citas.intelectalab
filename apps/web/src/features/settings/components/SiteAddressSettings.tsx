'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { Check, CircleAlert, Copy, ExternalLink, Link2, Loader2, RefreshCw, Star, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import Button from '@/app/components/common/Button';
import Badge from '@/app/components/common/Badge';
import SectionTitle from '@/app/components/common/SectionTitle';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';

import type { CanalesSchemas } from '@/types/panel';
type Address = CanalesSchemas['SiteAddress'];
type Domain = CanalesSchemas['SiteDomain'];

const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-6 space-y-4';
const linkButton = 'inline-flex items-center gap-1.5 px-4 py-2.5 text-sm font-semibold text-slate-600 border border-slate-200 rounded-xl hover:bg-slate-50 transition-colors';

const dateOf = (iso: string | null) => (iso ? new Date(iso).toLocaleString('es-PE', { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'America/Lima' }) : '');

function CopyButton({ text, label }: { text: string; label: string }) {
  const [done, setDone] = useState(false);
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(text);
      setDone(true);
      setTimeout(() => setDone(false), 2000);
    } catch {}
  };

  return (
    <button type="button" onClick={copy} title={label} aria-label={label} className="shrink-0 p-2 text-slate-500 hover:text-brand-ink rounded-lg hover:bg-slate-100 transition-colors">
      {done ? <Check size={15} className="text-emerald-600" /> : <Copy size={15} />}
    </button>
  );
}

function DomainCard({ domain, canEdit, busy, onCheck, onPrimary, onRemove }: { domain: Domain; canEdit: boolean; busy: string; onCheck: () => void; onPrimary: () => void; onRemove: () => void }) {
  const [confirming, setConfirming] = useState(false);
  const records = [
    { type: 'TXT', name: domain.txt_name, value: domain.txt_value, help: 'Prueba que el dominio es tuyo' },
    { type: 'CNAME', name: domain.cname_name, value: domain.cname_value, help: 'Hace que el dominio abra tu página' },
  ];

  return (
    <div className="rounded-2xl border border-slate-200 p-4 space-y-3" data-domain={domain.host}>
      <div className="flex flex-wrap items-center gap-2">
        <a href={domain.url} target="_blank" rel="noopener noreferrer" className="text-sm font-bold text-brand-ink break-all hover:underline">{domain.host}</a>
        {domain.is_primary && <Badge tone="bg-brand-tint text-brand-soft-ink" bold>Principal</Badge>}
        {domain.active
          ? <Badge tone="bg-emerald-50 text-emerald-700" bold data-domain-state="active">Funcionando</Badge>
          : domain.verified
            ? <Badge tone="bg-sky-50 text-sky-700" bold data-domain-state="verified">Verificado, falta apuntar</Badge>
            : <Badge tone="bg-amber-50 text-amber-800" bold data-domain-state="pending">Por verificar</Badge>}
      </div>

      {!domain.active && (
        <div className="space-y-2">
          <p className="text-xs text-slate-600">Crea estos dos registros en el lugar donde compraste el dominio (por ejemplo Punto.pe, GoDaddy o Cloudflare) y luego pulsa «Comprobar».</p>
          <div className="rounded-xl border border-slate-200 divide-y divide-slate-100 overflow-hidden" data-domain-records>
            {records.map((record) => (
              <div key={record.type} className="grid grid-cols-1 xl:grid-cols-[5rem_1fr_1fr] gap-1 xl:gap-3 px-3 py-2.5 text-xs">
                <div>
                  <span className="font-bold text-brand-ink">{record.type}</span>
                  <span className="block text-slate-500 xl:hidden">{record.help}</span>
                </div>
                <div className="min-w-0">
                  <span className="block text-slate-500">Nombre</span>
                  <div className="flex items-center gap-1"><code className="break-all text-slate-700">{record.name}</code><CopyButton text={record.name} label={`Copiar el nombre del registro ${record.type}`} /></div>
                </div>
                <div className="min-w-0">
                  <span className="block text-slate-500">Valor</span>
                  <div className="flex items-center gap-1"><code className="break-all text-slate-700">{record.value}</code><CopyButton text={record.value} label={`Copiar el valor del registro ${record.type}`} /></div>
                </div>
              </div>
            ))}
          </div>
        </div>
      )}

      {domain.steps.length > 0 && (
        <ul className="space-y-1.5" data-domain-steps>
          {domain.steps.map((step) => (
            <li key={step.key} className={`flex items-start gap-2 text-xs ${step.ok ? 'text-emerald-700' : 'text-amber-800'}`}>
              {step.ok ? <Check size={14} className="shrink-0 mt-0.5" /> : <CircleAlert size={14} className="shrink-0 mt-0.5" />}
              <span>{step.text}</span>
            </li>
          ))}
        </ul>
      )}
      {domain.checked_at && <p className="text-xs text-slate-500">Última comprobación: {dateOf(domain.checked_at)}</p>}

      {canEdit && (
        <div className="flex flex-wrap items-center gap-2">
          <Button variant="secondary" type="button" disabled={busy !== ''} onClick={onCheck} data-action="check-domain" className="inline-flex items-center gap-1.5">
            {busy === `check:${domain.id}` ? <Loader2 size={15} className="animate-spin" /> : <RefreshCw size={15} />} Comprobar
          </Button>
          {!domain.is_primary && (
            <Button variant="secondary" type="button" disabled={busy !== ''} onClick={onPrimary} data-action="primary-domain" className="inline-flex items-center gap-1.5">
              <Star size={15} /> Hacer principal
            </Button>
          )}
          {confirming ? (
            <span className="inline-flex flex-wrap items-center gap-2 text-xs text-slate-700">
              ¿Quitar {domain.host}? Dejará de abrir tu página.
              <button type="button" disabled={busy !== ''} onClick={onRemove} data-action="confirm-remove-domain" className="px-3 py-2 font-bold text-white bg-rose-600 rounded-lg hover:bg-rose-700">Sí, quitar</button>
              <button type="button" onClick={() => setConfirming(false)} className="px-3 py-2 font-semibold text-slate-600 rounded-lg hover:bg-slate-100">No</button>
            </span>
          ) : (
            <button type="button" disabled={busy !== ''} onClick={() => setConfirming(true)} data-action="remove-domain" className="inline-flex items-center gap-1 px-3 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50 rounded-lg transition-colors">
              <Trash2 size={14} /> Quitar
            </button>
          )}
        </div>
      )}
    </div>
  );
}

export default function SiteAddressSettings() {
  const { can } = useAuth();
  const canEdit = can('settings.edit');
  const [data, setData] = useState<Address | null>(null);
  const [editing, setEditing] = useState(false);
  const [label, setLabel] = useState('');
  const [host, setHost] = useState('');
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');
  const [fieldError, setFieldError] = useState('');
  const [domainError, setDomainError] = useState('');
  const [message, setMessage] = useState('');

  useEffect(() => {
    api.get<Address>('/site-address')
      .then((res) => { setData(res.data); setLabel(res.data.subdomain ?? ''); })
      .catch((err) => setError(apiError(err, 'No se pudo cargar la dirección de tu página.')));
  }, []);

  const run = async (key: string, call: () => Promise<{ data: Address }>, onError: (text: string) => void) => {
    try {
      setBusy(key);
      setError('');
      setMessage('');
      const res = await call();
      setData(res.data);
      setLabel(res.data.subdomain ?? '');
      setMessage(res.data.message ?? '');
      return true;
    } catch (err) {
      onError(apiError(err, 'No se pudo guardar.'));
      return false;
    } finally {
      setBusy('');
    }
  };

  const saveSubdomain = async () => {
    setFieldError('');
    if (await run('subdomain', () => api.put<Address>('/site-address/subdomain', { subdomain: label }), setFieldError)) setEditing(false);
  };

  const addDomain = async () => {
    setDomainError('');
    if (await run('add', () => api.post<Address>('/site-address/domains', { host }), setDomainError)) setHost('');
  };

  if (!data) {
    return (
      <section className={cardClass} data-card="site-address">
        <SectionTitle><Link2 className="w-4 h-4 text-brand-accent" /> Dirección de tu página</SectionTitle>
        {error ? <ErrorAlert message={error} /> : <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={15} className="animate-spin" /> Cargando...</p>}
      </section>
    );
  }

  const canonicalIsDomain = data.canonical_url !== data.route_url;

  return (
    <section className={cardClass} data-card="site-address">
      <SectionTitle><Link2 className="w-4 h-4 text-brand-accent" /> Dirección de tu página</SectionTitle>
      <p className="text-sm text-slate-600">
        Tu página de reservas tiene una dirección corta con el nombre de tu empresa. Es la más fácil de dictar por teléfono o poner en un afiche.
      </p>

      {data.subdomain_url && (
        <div className="space-y-2" data-site-subdomain>
          <span className={labelClass}>Tu subdominio</span>
          <div className="flex flex-wrap gap-2">
            <input readOnly value={data.subdomain_url} aria-label="Subdominio de la empresa" className={`${inputClass} flex-1 min-w-[14rem]`} onFocus={(e) => e.target.select()} />
            <a href={data.subdomain_url} target="_blank" rel="noopener noreferrer" className={linkButton}><ExternalLink size={15} /> Abrir</a>
          </div>
        </div>
      )}

      {canEdit && data.subdomain_editable && (
        <div className="space-y-2" data-site-subdomain-edit>
          {editing ? (
            <>
              <div className="flex flex-wrap items-center gap-2">
                <input aria-label="Nuevo subdominio" maxLength={40} value={label} onChange={(e) => setLabel(e.target.value.toLowerCase().replace(/\s+/g, '-'))} className={`${inputClass} flex-1 min-w-[10rem]`} />
                <span className="text-sm text-slate-500 break-all">.{data.root_domain}</span>
              </div>
              <p className="text-xs text-amber-800">Solo puedes cambiarlo una vez. La dirección anterior deja de abrir tu página, así que revisa bien cómo se escribe.</p>
              {fieldError && <ErrorAlert message={fieldError} />}
              <div className="flex flex-wrap gap-2">
                <Button variant="primary" type="button" disabled={busy !== '' || label.trim().length < 3 || label === data.subdomain} onClick={saveSubdomain} data-action="save-subdomain">
                  {busy === 'subdomain' ? 'Guardando...' : 'Guardar subdominio'}
                </Button>
                <Button variant="secondary" type="button" onClick={() => { setEditing(false); setLabel(data.subdomain ?? ''); setFieldError(''); }}>Cancelar</Button>
              </div>
            </>
          ) : (
            <button type="button" onClick={() => setEditing(true)} data-action="edit-subdomain" className="text-sm font-semibold text-brand-accent hover:text-brand-ink">Cambiar el subdominio (solo una vez)</button>
          )}
        </div>
      )}
      {!data.subdomain_editable && data.subdomain_changed_at && (
        <p className="text-xs text-slate-500">Cambiaste el subdominio el {dateOf(data.subdomain_changed_at)}; si necesitas otro, escríbenos por soporte.</p>
      )}

      <p className="text-xs text-slate-500" data-site-canonical>
        Para Google, tu dirección principal es <span className="font-semibold text-slate-700 break-all">{data.canonical_url}</span>.{' '}
        {canonicalIsDomain ? 'Las otras direcciones llevan a la misma página.' : 'Así tu página suma a la plataforma y aparece mejor en las búsquedas; el subdominio lleva a la misma página.'}
      </p>

      <div className="border-t border-slate-100 pt-4 space-y-3" data-site-domains>
        <div>
          <span className="block text-sm font-bold text-brand-ink">Dominio propio</span>
          <p className="text-xs text-slate-500">Tu página en una dirección tuya, por ejemplo reservas.tuempresa.pe. El certificado de seguridad (el candado) se crea solo.</p>
        </div>

        {!data.domains_enabled ? (
          <div className="rounded-2xl bg-slate-50 border border-slate-200 p-4 space-y-2" data-site-domains-off>
            <p className="text-xs text-slate-600">
              {data.domains_offered ? 'Tu plan no lo incluye. Puedes sumarlo como complemento.' : 'Pronto estará disponible como complemento del plan Empresarial.'}
            </p>
            {data.domains_offered && can('admin.plan') && (
              <Link href="/companies?tab=plan" className="inline-flex items-center gap-1.5 px-3.5 py-2 text-xs font-bold bg-brand text-white rounded-xl hover:bg-brand-hover">Ver mi plan</Link>
            )}
          </div>
        ) : (
          <>
            {data.domains.map((domain) => (
              <DomainCard
                key={domain.id}
                domain={domain}
                canEdit={canEdit}
                busy={busy}
                onCheck={() => run(`check:${domain.id}`, () => api.post<Address>(`/site-address/domains/${domain.id}/check`), setError)}
                onPrimary={() => run(`primary:${domain.id}`, () => api.put<Address>(`/site-address/domains/${domain.id}/primary`), setError)}
                onRemove={() => run(`remove:${domain.id}`, () => api.delete<Address>(`/site-address/domains/${domain.id}`), setError)}
              />
            ))}
            {canEdit && data.domains.length < data.max_domains && (
              <div className="space-y-2">
                <span className={labelClass}>Agregar un dominio</span>
                <div className="flex flex-wrap gap-2">
                  <input aria-label="Dominio propio" placeholder="reservas.tuempresa.pe" maxLength={253} value={host} onChange={(e) => setHost(e.target.value.trim())} className={`${inputClass} flex-1 min-w-[14rem]`} />
                  <Button variant="primary" type="button" disabled={busy !== '' || host.length < 4} onClick={addDomain} data-action="add-domain">
                    {busy === 'add' ? 'Agregando...' : 'Agregar'}
                  </Button>
                </div>
                {domainError && <ErrorAlert message={domainError} />}
              </div>
            )}
          </>
        )}
      </div>

      {error && <ErrorAlert message={error} />}
      {message && <SuccessAlert message={message} />}
    </section>
  );
}
