'use client';

import Link from 'next/link';
import { useParams } from 'next/navigation';
import { useEffect, useMemo, useState } from 'react';
import { DatabaseBackup, Loader2, TriangleAlert } from 'lucide-react';
import Badge from '@/app/components/common/Badge';
import BackLink from '@/app/components/common/BackLink';
import { Pager } from '@/app/components/common/Pager';
import Select from '@/app/components/common/Select';
import { ErrorAlert } from '@/app/components/common/Alert';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { STATUS_TONE, stampOf, type BackupOptions } from '@/features/backups/backups';
import BackupList from '@/features/backups/components/BackupList';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import type { RespaldosConsolaSchemas } from '@/types/panel';

type Companies = RespaldosConsolaSchemas['AdminBackupCompanies'];
type Company = RespaldosConsolaSchemas['AdminCompanyBackups'];

const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs';
const SIZES = [6, 10, 25];
const PLATFORM_OPTIONS: BackupOptions = { params: { scope: 'platform' }, body: { scope: 'platform' }, confirmField: 'confirm' };
const TABS = [
  { id: 'tenants', label: 'Empresas' },
  { id: 'platform', label: 'Plataforma' },
] as const;

const OFFSITE_OFF = 'Tus respaldos solo están en este servidor. Si el servidor se daña, se pierden. Activa la copia fuera del servidor en Integraciones.';

function useCompanies(refresh = 0) {
  const [data, setData] = useState<Companies | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    api.get('/admin/backups', { params: { scope: 'tenant' } })
      .then((res) => { setData(res.data); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudo cargar la lista de empresas.')));
  }, [refresh]);

  return { data, error };
}

function KeyWarning({ text }: { text: string | null }) {
  if (!text) return null;

  return (
    <div role="alert" data-offsite-key-warning className="flex items-start gap-2 bg-rose-50 border border-rose-200 text-rose-900 text-sm font-medium rounded-xl px-4 py-3">
      <TriangleAlert size={16} className="shrink-0 mt-0.5" />
      <span>{text}</span>
    </div>
  );
}

function OffsiteNotice({ offsite }: { offsite: Companies['offsite'] }) {
  if (!offsite.enabled) {
    return (
      <>
        <KeyWarning text={offsite.key_warning} />
        <div role="status" data-offsite-off className="flex items-start gap-2 bg-amber-50 border border-amber-200 text-amber-900 text-sm font-medium rounded-xl px-4 py-3">
          <TriangleAlert size={16} className="shrink-0 mt-0.5" />
          <span>
            {OFFSITE_OFF}{' '}
            <Link href="/admin/configuration#integraciones" className="font-semibold underline">Ir a Integraciones</Link>
          </span>
        </div>
      </>
    );
  }

  return (
    <>
      <KeyWarning text={offsite.key_warning} />
      <div role="status" data-offsite-on className="bg-emerald-50 border border-emerald-100 text-emerald-900 text-sm rounded-xl px-4 py-3 space-y-1">
        <p className="font-semibold">Copia fuera del servidor encendida. {offsite.last_push_at ? `Última copia: ${stampOf(offsite.last_push_at)}.` : 'Todavía no se ha enviado la primera copia.'}</p>
        {offsite.key_notice && <p className="text-xs text-emerald-800">{offsite.key_notice}</p>}
      </div>
    </>
  );
}

function DiskNotice({ disk }: { disk: Companies['disk'] }) {
  if (disk.over) {
    return (
      <div role="status" data-backups-disk-over className="flex items-start gap-2 bg-amber-50 border border-amber-200 text-amber-900 text-sm font-medium rounded-xl px-4 py-3">
        <TriangleAlert size={16} className="shrink-0 mt-0.5" />
        <span>{disk.warning}</span>
      </div>
    );
  }

  return <p className="text-sm text-slate-600" data-backups-disk>Todos los respaldos ocupan {disk.size} en este servidor.</p>;
}

function CompanyTable({ companies }: { companies: Company[] }) {
  const [page, setPage] = useState(1);
  const [size, setSize] = useState(6);
  const isPhone = useMediaQuery('(max-width: 639px)', false);
  const pages = Math.max(1, Math.ceil(companies.length / size));
  const current = Math.min(page, pages);
  const shown = companies.slice((current - 1) * size, current * size);

  const last = (row: Company) => (
    <span className="inline-flex flex-col items-start gap-1">
      {row.last_status ? (
        <Badge tone={STATUS_TONE[row.last_status] ?? 'bg-slate-100 text-slate-700'} nowrap>{row.last_status_label}</Badge>
      ) : (
        <span className="text-xs text-slate-500">Sin respaldos</span>
      )}
      {row.nightly_failed && <span className="text-xs font-semibold text-red-700" data-nightly-failed>{row.nightly_error ?? 'El respaldo de anoche falló.'}</span>}
    </span>
  );

  return (
    <section className={`${cardClass} overflow-hidden`} data-company-table>
      {companies.length === 0 ? (
        <p className="px-5 py-4 text-sm text-slate-500">Todavía no hay empresas.</p>
      ) : isPhone ? (
        <ul className="divide-y divide-slate-100">
          {shown.map((row) => (
            <li key={row.tenant_id} className="px-4 py-3.5 space-y-1.5" data-company-row={row.tenant_id}>
              <div className="flex items-start justify-between gap-2">
                <Link href={`/admin/respaldos/${row.tenant_id}`} className="text-sm font-semibold text-brand-accent hover:text-brand-ink">{row.name}</Link>
                {last(row)}
              </div>
              {row.last_at && <p className="text-xs text-slate-600">{stampOf(row.last_at)} · {row.count} {row.count === 1 ? 'respaldo' : 'respaldos'} · {row.size}</p>}
            </li>
          ))}
        </ul>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-xs font-semibold uppercase tracking-wider text-slate-600 bg-slate-50/80">
                <th className="px-5 py-3">Empresa</th>
                <th className="px-3 py-3">Último respaldo</th>
                <th className="px-3 py-3">Estado</th>
                <th className="px-3 py-3 text-right">Respaldos</th>
                <th className="px-5 py-3 text-right">Espacio</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {shown.map((row) => (
                <tr key={row.tenant_id} data-company-row={row.tenant_id}>
                  <td className="px-5 py-3"><Link href={`/admin/respaldos/${row.tenant_id}`} className="font-semibold text-brand-accent hover:text-brand-ink">{row.name}</Link></td>
                  <td className="px-3 py-3 text-slate-700 whitespace-nowrap">{row.last_at ? stampOf(row.last_at) : '—'}</td>
                  <td className="px-3 py-3">{last(row)}</td>
                  <td className="px-3 py-3 text-right text-slate-700 tabular-nums">{row.count}</td>
                  <td className="px-5 py-3 text-right text-slate-700 whitespace-nowrap">{row.size}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {companies.length > 0 && (
        <div className="flex flex-wrap items-center justify-between gap-3 px-5 py-2.5 border-t border-slate-100">
          <div className="flex items-center gap-2 text-xs font-medium text-slate-500">
            Filas por página
            <div className="w-20">
              <Select variant="chip" ariaLabel="Filas por página" clearable={false} value={size} onChange={(e) => { setSize(Number(e.target.value)); setPage(1); }} options={SIZES.map((n) => ({ value: n, label: String(n) }))} />
            </div>
          </div>
          <Pager page={current} pages={pages} onChange={setPage} />
        </div>
      )}
    </section>
  );
}

export default function PlatformBackups() {
  const [tab, setTab] = useState<(typeof TABS)[number]['id']>('tenants');
  const [refresh, setRefresh] = useState(0);
  const { data, error } = useCompanies(refresh);

  const choose = (id: (typeof TABS)[number]['id']) => {
    if (id === 'tenants') setRefresh((n) => n + 1);
    setTab(id);
  };

  return (
    <div className="space-y-5 mb-8" data-platform-backups>
      <div className="flex flex-col gap-1">
        <h1 className="text-2xl font-bold text-slate-900 flex items-center gap-2"><DatabaseBackup size={22} className="text-brand-accent" /> Respaldos</h1>
        <p className="text-sm text-slate-500">Los respaldos de cada empresa y de la plataforma. Cada noche se guarda uno automático.</p>
      </div>

      <ErrorAlert message={error} />
      {data && <OffsiteNotice offsite={data.offsite} />}

      <div className="flex flex-wrap gap-2" role="tablist">
        {TABS.map((item) => (
          <button key={item.id} type="button" role="tab" aria-selected={tab === item.id} data-backups-tab={item.id} onClick={() => choose(item.id)} className={`px-4 py-2 rounded-xl text-sm font-semibold border transition-colors ${tab === item.id ? 'bg-brand text-white border-brand' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'}`}>
            {item.label}
          </button>
        ))}
      </div>

      {tab === 'tenants' ? (
        data ? (
          <>
            <DiskNotice disk={data.disk} />
            <CompanyTable companies={data.companies} />
          </>
        ) : !error && <p className="text-sm text-slate-500 flex items-center gap-2"><Loader2 size={14} className="animate-spin" /> Cargando…</p>
      ) : (
        <BackupList
          base="/admin/backups"
          options={PLATFORM_OPTIONS}
          expectedName="PLATAFORMA"
          nameLabel="Escribe PLATAFORMA para confirmar"
          title="Respaldos de la plataforma"
          intro="Planes, precios, cupones, configuración de la consola y el estado de cada empresa. Al restaurar, los pagos ya hechos se conservan y las claves de las pasarelas no cambian."
          subject="la plataforma"
          restoreWarning={(stamp) => `La plataforma volverá a como estaba el ${stamp}: planes, precios, cupones y configuración de la consola. El plan, la suscripción y el estado de cada empresa vuelven a esa fecha, salvo las que pagaron después. Los pagos ya hechos se conservan y las claves de las pasarelas no cambian. Antes guardaremos un respaldo de cómo está ahora.`}
          withHeading={false}
        />
      )}
    </div>
  );
}

export function PlatformTenantBackups() {
  const { tenant } = useParams<{ tenant: string }>();
  const { data, error } = useCompanies();
  const company = data?.companies.find((item) => item.tenant_id === tenant);
  const options = useMemo<BackupOptions>(() => ({ params: { scope: 'tenant', tenant_id: tenant }, body: { scope: 'tenant', tenant_id: tenant }, confirmField: 'confirm' }), [tenant]);

  return (
    <div className="space-y-5 mb-8" data-platform-tenant-backups>
      <BackLink href="/admin/respaldos">Respaldos</BackLink>
      <ErrorAlert message={error} />
      {data && <OffsiteNotice offsite={data.offsite} />}
      {data && !company && !error && <ErrorAlert message="No encontramos esa empresa." />}
      {company && (
        <BackupList
          base="/admin/backups"
          options={options}
          expectedName={company.name}
          nameLabel="Nombre de la empresa"
          title={company.name}
          intro="Respaldos de esta empresa. Se guarda uno automático cada noche."
          subject={`la empresa ${company.name}`}
        />
      )}
    </div>
  );
}
