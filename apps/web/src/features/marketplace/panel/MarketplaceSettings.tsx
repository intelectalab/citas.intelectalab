'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { BarChart3, Check, CircleAlert, ExternalLink, ListChecks, Loader2, NotebookPen, Store } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import Button from '@/app/components/common/Button';
import SectionTitle from '@/app/components/common/SectionTitle';
import Switch from '@/app/components/common/Switch';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import MarketplacePhotos from './MarketplacePhotos';
import MarketplaceLocations from './MarketplaceLocations';
import MarketplaceReviewsCard from './MarketplaceReviewsCard';
import { monthName, shortDate, type MarketplaceData, type MarketplaceStats } from './types';

const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-6 space-y-4';

const FIX: Record<string, { href?: string; target?: string; label: string }> = {
  booking: { href: '/settings#pagina', label: 'Ir a Página de reservas' },
  services: { href: '/services', label: 'Ir a Servicios' },
  district: { href: '/branches', label: 'Ir a Sucursales' },
  description: { target: 'marketplace-description', label: 'Escribirla' },
  cover: { href: '/settings#pagina', label: 'Subir portada' },
  photos: { target: 'marketplace-photos', label: 'Subir fotos' },
  map: { target: 'marketplace-map', label: 'Marcar en el mapa' },
};

const SHOWN = ['El nombre de tu negocio y tu rubro', 'Tus servicios con su precio «desde»', 'Tus horarios de atención', 'Tu equipo: nombre, foto y una breve reseña', 'Tus fotos y la portada de tu página de reservas', 'La ubicación de tus sedes', 'Las reseñas de tus clientes, con su nombre y la inicial del apellido'];

const NEVER = ['Los datos de tus clientes (teléfonos, correos, fichas)', 'Tus citas', 'Tus ventas ni lo que cobras'];

function StatsBlock({ title, stats }: { title: string; stats: MarketplaceStats }) {
  return (
    <div className="rounded-2xl border border-slate-200 p-4 space-y-3" data-marketplace-stats={stats.month}>
      <p className="text-xs font-bold text-slate-600 first-letter:uppercase">{title}</p>
      <div className="grid grid-cols-3 gap-3 text-center">
        {([['Reservas', stats.total, 'total'], ['Nuevos', stats.new, 'new'], ['De siempre', stats.known, 'known']] as const).map(([label, value, key]) => (
          <div key={key} data-stat={key}>
            <span className="block text-2xl font-extrabold text-brand-ink">{value}</span>
            <span className="block text-[11px] font-semibold text-slate-600">{label}</span>
          </div>
        ))}
      </div>
    </div>
  );
}

export default function MarketplaceSettings() {
  const { can } = useAuth();
  const canEdit = can('marketplace.edit');
  const [data, setData] = useState<MarketplaceData | null>(null);
  const [form, setForm] = useState({ description: '', show_phone: false });
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState('');
  const [terms, setTerms] = useState(false);
  const [accepted, setAccepted] = useState(false);
  const [termsError, setTermsError] = useState('');

  const fill = (payload: MarketplaceData) => {
    setData(payload);
    setForm({ description: payload.description ?? '', show_phone: payload.show_phone });
  };

  const update = (payload: MarketplaceData) => setData(payload);

  useEffect(() => {
    api.get<MarketplaceData>('/marketplace')
      .then((res) => fill(res.data))
      .catch((err) => setError(apiError(err, 'No se pudo cargar el marketplace.')));
  }, []);

  const publish = async (published: boolean) => {
    try {
      setBusy('publish');
      setError('');
      setNotice('');
      setTermsError('');
      const res = await api.put<MarketplaceData>('/marketplace/publish', { published, accept_terms: published ? accepted : undefined });
      update(res.data);
      setNotice(res.data.message ?? '');
      setTerms(false);
    } catch (err) {
      if (published) setTermsError(apiError(err, 'No se pudo publicar.'));
      else setError(apiError(err, 'No se pudo cambiar.'));
    } finally {
      setBusy('');
    }
  };

  const save = async () => {
    try {
      setBusy('save');
      setError('');
      setNotice('');
      const res = await api.put<MarketplaceData>('/marketplace', { description: form.description.trim() || null, show_phone: form.show_phone });
      fill(res.data);
      setNotice(res.data.message ?? 'Guardado.');
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setBusy('');
    }
  };

  if (!data) {
    return (
      <section className={cardClass} data-card="marketplace">
        <SectionTitle><Store className="w-4 h-4 text-brand-accent" /> Marketplace</SectionTitle>
        {error ? <ErrorAlert message={error} /> : <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={15} className="animate-spin" /> Cargando...</p>}
      </section>
    );
  }

  const missing = data.checklist.filter((item) => item.required && !item.done);
  const dirty = (form.description.trim() || null) !== (data.description ?? null) || form.show_phone !== data.show_phone;

  const fixLink = (key: string) => {
    const fix = FIX[key];
    if (!fix) return null;
    if (fix.href) return <a href={fix.href} className="text-xs font-semibold text-brand-accent hover:text-brand-ink whitespace-nowrap" data-checklist-fix={key}>{fix.label}</a>;
    return (
      <button type="button" onClick={() => document.getElementById(fix.target!)?.scrollIntoView({ behavior: 'smooth', block: 'start' })} className="text-xs font-semibold text-brand-accent hover:text-brand-ink whitespace-nowrap" data-checklist-fix={key}>
        {fix.label}
      </button>
    );
  };

  return (
    <div className="space-y-6" data-marketplace-settings>
      <section className={cardClass} data-card="marketplace">
        <div>
          <SectionTitle><Store className="w-4 h-4 text-brand-accent" /> Marketplace de CitasPro360</SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">
            Es una vitrina donde personas que no te conocen encuentran negocios como el tuyo y reservan. Por ejemplo, alguien que busca «barbería en Surco» ve tu ficha, elige un horario y la cita entra a tu agenda como cualquier otra.
          </p>
        </div>

        {data.suspended && (
          <div className="text-sm text-rose-800 bg-rose-50 border border-rose-200 rounded-xl px-4 py-3 space-y-1" data-marketplace-suspended>
            <p className="font-semibold flex items-center gap-1.5"><CircleAlert size={15} /> El equipo de CitasPro360 suspendió tu ficha el {shortDate(data.suspended.at)}</p>
            {data.suspended.reason && <p>Motivo: {data.suspended.reason}</p>}
            <p className="text-xs">Mientras esté suspendida no aparece para el público. Si ya lo corregiste o crees que es un error, escríbenos desde Soporte.</p>
          </div>
        )}

        <div className="flex items-start justify-between gap-3 rounded-2xl border border-slate-200 p-4" data-marketplace-state={data.visible ? 'visible' : data.published ? 'published' : 'off'}>
          <div className="min-w-0">
            <p className="text-sm font-bold text-brand-ink">Aparecer en el marketplace de CitasPro360</p>
            <p className="text-xs text-slate-500">
              {data.suspended
                ? 'Tu ficha está suspendida.'
                : data.visible
                  ? 'Tu ficha está publicada: cualquiera puede verla y reservar.'
                  : data.published
                    ? 'Encendido. Tu ficha se está preparando y aparece en unos minutos.'
                    : 'Apagado. Tu negocio no aparece en el marketplace.'}
            </p>
            {data.published && !data.search_open && (
              <p className="text-xs text-slate-500 mt-1" data-marketplace-search-closed>El buscador todavía no está abierto al público: por ahora tu ficha se encuentra en Google y por su enlace.</p>
            )}
            {data.visible && (
              <a href={data.url} target="_blank" rel="noopener noreferrer" className="mt-2 inline-flex items-center gap-1.5 text-sm font-semibold text-brand-accent hover:text-brand-ink" data-marketplace-view>
                <ExternalLink size={14} /> Ver mi ficha
              </a>
            )}
          </div>
          <span data-marketplace-switch>
            <Switch
              checked={data.published}
              disabled={!canEdit || busy !== '' || (!data.published && !data.ready)}
              onChange={(on) => {
                if (on) { setAccepted(false); setTermsError(''); setTerms(true); } else publish(false);
              }}
              label="Aparecer en el marketplace de CitasPro360"
            />
          </span>
        </div>

        {!data.published && missing.length > 0 && (
          <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3" data-marketplace-missing>
            Para encenderlo, completa lo marcado como obligatorio en la lista de abajo.
          </p>
        )}
        {!canEdit && <p className="text-xs text-slate-500">Tu cuenta puede ver el marketplace, pero no publicarlo ni cambiar la ficha.</p>}
        <ErrorAlert message={error} />
        <SuccessAlert message={notice} />
      </section>

      <section className={cardClass} data-card="marketplace-checklist">
        <div>
          <SectionTitle><ListChecks className="w-4 h-4 text-brand-accent" /> Para que tu ficha se vea bien</SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">Lo marcado como obligatorio hace falta para aparecer. Lo demás ayuda a que más personas te elijan.</p>
        </div>
        <ul className="space-y-2">
          {data.checklist.map((item) => (
            <li key={item.key} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-xl border border-slate-200 px-3 py-2.5" data-checklist={item.key} data-done={item.done}>
              <span className="flex items-start gap-2 min-w-0">
                <span className={`mt-0.5 w-5 h-5 rounded-full flex items-center justify-center shrink-0 ${item.done ? 'bg-emerald-500 text-white' : 'border-2 border-slate-300'}`}>
                  {item.done && <Check size={12} />}
                </span>
                <span className={`text-sm ${item.done ? 'text-slate-600' : 'text-slate-800 font-semibold'}`}>
                  {item.text}
                  {item.required && <span className="ml-2 text-[11px] font-bold text-rose-700 bg-rose-50 px-1.5 py-0.5 rounded-md">Obligatorio</span>}
                </span>
              </span>
              {!item.done && fixLink(item.key)}
            </li>
          ))}
        </ul>
      </section>

      <section className={cardClass} data-card="marketplace-listing">
        <SectionTitle><NotebookPen className="w-4 h-4 text-brand-accent" /> Datos de la ficha</SectionTitle>
        <p className="text-xs text-slate-500 font-medium">
          El nombre, los servicios, los horarios y el equipo salen de lo que ya tienes en el sistema: si cambias algo allí, la ficha se actualiza sola en unos minutos.
        </p>
        <label className="block" id="marketplace-description">
          <span className={labelClass}>Descripción corta</span>
          <textarea
            rows={3}
            maxLength={600}
            disabled={!canEdit}
            className={inputClass}
            value={form.description}
            onChange={(e) => setForm({ ...form, description: e.target.value })}
            placeholder={data.page_description ?? 'Ej. Barbería de barrio con 10 años en Surco. Cortes clásicos y modernos, sin apuro.'}
            data-marketplace-description
          />
          <span className="block text-xs text-slate-500 mt-1">
            {data.page_description
              ? 'Si la dejas vacía, usamos la descripción de tu página de reservas (la que ves en gris).'
              : 'Cuenta en dos o tres frases qué haces y qué te hace distinto.'}
          </span>
        </label>
        <div className="flex items-start gap-3" data-marketplace-phone>
          <Switch checked={form.show_phone} disabled={!canEdit} onChange={(on) => setForm({ ...form, show_phone: on })} label="Mostrar el teléfono de cada sede" />
          <span className="text-sm text-slate-700">
            Mostrar el teléfono de cada sede
            <span className="block text-xs text-slate-500">Apagado, solo se puede reservar en línea. Encendido, también pueden llamarte.</span>
          </span>
        </div>
        {canEdit && (
          <div className="flex flex-wrap items-center justify-end gap-3 pt-4 border-t border-slate-100">
            {dirty && <span className="text-xs text-amber-700">Tienes cambios sin guardar.</span>}
            <Button variant="primary" type="button" disabled={busy !== '' || !dirty} onClick={save} data-marketplace-save>
              {busy === 'save' ? 'Guardando...' : 'Guardar'}
            </Button>
          </div>
        )}
      </section>

      <MarketplacePhotos data={data} canEdit={canEdit} onChange={update} />

      <MarketplaceLocations data={data} canEdit={canEdit} onChange={update} />

      <section className={cardClass} data-card="marketplace-stats">
        <SectionTitle><BarChart3 className="w-4 h-4 text-brand-accent" /> Reservas desde el marketplace</SectionTitle>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <StatsBlock title={`Este mes · ${monthName(data.stats.month)}`} stats={data.stats} />
          <StatsBlock title={`Mes anterior · ${monthName(data.previous.month)}`} stats={data.previous} />
        </div>
        <p className="text-xs text-slate-500">
          <span className="font-semibold text-slate-700">Nuevos</span> son personas que nunca habían reservado contigo: llegaron gracias al marketplace. <span className="font-semibold text-slate-700">De siempre</span> son clientes que ya tenías y esta vez reservaron desde tu ficha, por ejemplo porque la encontraron en Google.
        </p>
        <Link href="/appointments" className="inline-block text-xs font-semibold text-brand-accent hover:text-brand-ink">Ver las citas</Link>
      </section>

      <MarketplaceReviewsCard published={data.visible} />

      <FormDrawer isOpen={terms} onClose={() => setTerms(false)} title="Aparecer en el marketplace" subtitle="Lee las condiciones antes de encenderlo" icon={<Store size={18} />}>
        <div className="space-y-5 text-sm text-slate-700" data-marketplace-terms>
          <div className="space-y-2">
            <p className="font-bold text-brand-ink">Lo que se muestra en tu ficha</p>
            <ul className="list-disc pl-5 space-y-1">{SHOWN.map((line) => <li key={line}>{line}</li>)}</ul>
          </div>
          <div className="space-y-2">
            <p className="font-bold text-brand-ink">Lo que nunca se muestra</p>
            <ul className="list-disc pl-5 space-y-1">{NEVER.map((line) => <li key={line}>{line}</li>)}</ul>
          </div>
          <div className="space-y-2">
            <p className="font-bold text-brand-ink">Bueno saber</p>
            <ul className="list-disc pl-5 space-y-1">
              <li>Puedes salir cuando quieras: apagas el interruptor y tu ficha deja de verse. Tus reseñas se guardan por si vuelves.</li>
              <li>Las reseñas las modera el equipo de CitasPro360. Tú puedes responderlas o reportarlas, pero no borrarlas, para que quien las lea confíe en ellas.</li>
              <li>Si algo de tu ficha no cumple las reglas, la plataforma puede suspenderla y te avisa el motivo.</li>
            </ul>
          </div>
          <label className="flex items-start gap-3 rounded-xl border border-slate-200 p-3 cursor-pointer" data-marketplace-accept>
            <input type="checkbox" checked={accepted} onChange={(e) => setAccepted(e.target.checked)} className="mt-0.5 w-4 h-4 accent-[var(--accent)]" />
            <span className="font-semibold text-slate-800">Acepto que mi negocio aparezca en el marketplace con estas condiciones.</span>
          </label>
          <ErrorAlert message={termsError} />
          <DrawerFooter look="modern" onCancel={() => setTerms(false)} onSubmit={() => publish(true)} saving={busy === 'publish'} savingLabel="Publicando..." disabled={!accepted} submitLabel="Aparecer en el marketplace" submitData={{ 'data-marketplace-publish': true }} />
        </div>
      </FormDrawer>
    </div>
  );
}
