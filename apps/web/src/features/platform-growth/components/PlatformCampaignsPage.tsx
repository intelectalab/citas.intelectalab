'use client';

import { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { Copy, Pencil } from 'lucide-react';
import { ErrorAlert } from '@/app/components/common/Alert';
import Badge from '@/app/components/common/Badge';
import SectionTitle from '@/app/components/common/SectionTitle';
import { DataTable, type Column, type ExportColumn } from '@/app/components/ui/table/DataTable';
import { useServerList } from '@/app/components/ui/table/useServerList';
import styles from '@/app/components/ui/table/DataTable.module.css';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import { unitMoney } from '@/features/wallet/wallet';
import { api } from '@/lib/axios';
import { CAMPAIGNS, CAMPAIGN_TONES, people, type PlatformCampaign, type PlatformCampaigns } from '../growth';
import Figures from './Figures';
import SendingNotice from './SendingNotice';

const TABS = [{ id: 'all', label: 'Todas' }, { id: 'sent', label: 'Enviadas' }, { id: 'scheduled', label: 'Programadas' }, { id: 'draft', label: 'Borradores' }];
const action = 'p-1.5 text-slate-500 rounded-lg hover:text-brand-ink hover:bg-slate-100 transition-colors disabled:opacity-50';
const key = (c: PlatformCampaign) => c.id;

export default function PlatformCampaignsPage() {
  const router = useRouter();
  const [tab, setTab] = useState('all');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const { rows, response, server, reload } = useServerList<PlatformCampaign, PlatformCampaigns>({
    url: '/admin/platform-campaigns',
    params: { status: tab === 'all' ? '' : tab },
    errorMessage: (err) => apiError(err, 'No se pudieron cargar las campañas.'),
    rowKey: key,
  });
  const month = response?.month;

  const duplicate = async (campaign: PlatformCampaign) => {
    try {
      setBusy(true);
      setError('');
      router.push(`${CAMPAIGNS}/${(await api.post<PlatformCampaign>(`/admin/platform-campaigns/${campaign.id}/duplicate`)).data.id}`);
    } catch (err) {
      setError(apiError(err, 'No se pudo duplicar la campaña.'));
      setBusy(false);
    }
  };

  const columns: Column<PlatformCampaign>[] = [
    {
      header: 'Campaña',
      cell: (c) => (
        <div key={`n-${c.id}`} className="min-w-0 max-w-sm">
          <Link href={`${CAMPAIGNS}/${c.id}`} data-open-campaign={c.name} className={`${styles.customerName} block truncate transition-colors hover:text-brand-accent`}>{c.name}</Link>
          <span className="block truncate text-xs text-slate-600">{c.channel_label} · {c.group_label}</span>
        </div>
      ),
    },
    { header: 'Fecha', cell: (c) => <span key={`d-${c.id}`} className="text-sm text-slate-700">{momentOf(c.sent_at ?? c.scheduled_at ?? c.created_at ?? '')}</span> },
    { header: 'Enviados', cell: (c) => <span key={`s-${c.id}`} className="text-sm tabular-nums text-slate-700">{c.results ? c.results.sent : '—'}</span> },
    { header: 'Los leyeron', cell: (c) => <span key={`r-${c.id}`} className="text-sm tabular-nums text-slate-700">{c.results ? c.results.read : '—'}</span> },
    { header: 'Respondieron', cell: (c) => <span key={`a-${c.id}`} className="text-sm tabular-nums text-slate-700">{c.results ? c.results.replied : '—'}</span> },
    { header: 'Ventas', cell: (c) => <span key={`v-${c.id}`} className="text-sm font-semibold tabular-nums text-slate-800">{c.results ? c.results.sales : '—'}</span> },
    { header: 'Costó', cell: (c) => <span key={`c-${c.id}`} className="whitespace-nowrap text-sm text-slate-700">{c.results ? unitMoney(c.results.cost, month?.currency) : '—'}</span> },
    { header: 'Estado', cell: (c) => <Badge key={`e-${c.id}`} data-campaign-status={c.status} tone={CAMPAIGN_TONES[c.status]} nowrap>{c.status_label}</Badge> },
    {
      header: 'Acciones',
      cell: (c) => (
        <div key={`x-${c.id}`} className="flex items-center gap-1">
          {c.editable && <Link href={`${CAMPAIGNS}/${c.id}?editar=1`} title={c.status === 'draft' ? 'Seguir con el borrador' : 'Cambiar campaña'} aria-label={`Cambiar ${c.name}`} className={action}><Pencil size={16} /></Link>}
          <button type="button" title="Duplicar" aria-label={`Duplicar ${c.name}`} data-duplicate={c.name} disabled={busy} onClick={() => duplicate(c)} className={action}><Copy size={16} /></button>
        </div>
      ),
    },
  ];

  const exportColumns: ExportColumn<PlatformCampaign>[] = [
    { header: 'Campaña', value: (c) => c.name },
    { header: 'Canal', value: (c) => c.channel_label },
    { header: 'A quién', value: (c) => c.group_label },
    { header: 'Estado', value: (c) => c.status_label },
    { header: 'Programada para', type: 'datetime', value: (c) => c.scheduled_at },
    { header: 'Enviada', type: 'datetime', value: (c) => c.sent_at },
    { header: 'Enviados', type: 'number', value: (c) => c.results?.sent },
    { header: 'Leídos', type: 'number', value: (c) => c.results?.read },
    { header: 'Respondieron', type: 'number', value: (c) => c.results?.replied },
    { header: 'Ventas', type: 'number', value: (c) => c.results?.sales },
    { header: 'Costó', value: (c) => (c.results ? unitMoney(c.results.cost, month?.currency) : '') },
  ];

  return (
    <div className="mb-8 space-y-6" data-platform-campaigns>
      <div>
        <h1 className="text-2xl font-bold text-brand-ink">Campañas</h1>
        <p className="text-sm text-slate-600">Mensajes de la plataforma para interesados y negocios.</p>
      </div>
      {response && <SendingNotice sending={response.sending} onChanged={reload} />}
      <ErrorAlert message={error} />

      {month && (
        <Figures label="Campañas de este mes" items={[
          { label: 'Enviados este mes', value: month.sent },
          { label: 'Los leyeron', value: month.read, note: month.sent > 0 ? `${Math.round((month.read / month.sent) * 100)} % de los enviados` : undefined },
          { label: 'Respondieron', value: month.replied },
          { label: 'Ventas', value: month.sales, note: `Costó ${unitMoney(month.cost, month.currency)}` },
        ]} />
      )}

      {response && response.ideas.length > 0 && (
        <section className="space-y-3" data-ideas>
          <SectionTitle>Empieza con una idea</SectionTitle>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            {response.ideas.map((idea) => (
              <Link key={idea.key} href={`${CAMPAIGNS}/new?objetivo=${idea.key}`} data-idea={idea.key} className="rounded-2xl border border-slate-200 bg-white p-4 transition-colors hover:border-brand hover:bg-slate-50">
                <span className="block text-sm font-bold text-slate-800">{idea.label}</span>
                <span className="mt-1 block text-xs text-slate-600">{idea.hint}</span>
                <span className="mt-2 block text-xs font-bold text-brand-ink">{people(idea.count)}</span>
              </Link>
            ))}
          </div>
        </section>
      )}

      <DataTable<PlatformCampaign>
        title="Campañas"
        primaryActionLabel="Nueva campaña"
        onPrimaryAction={() => router.push(`${CAMPAIGNS}/new`)}
        tabs={TABS}
        activeTab={tab}
        onTabChange={setTab}
        columns={columns}
        data={rows}
        getItemKey={key}
        entityLabel="campañas"
        exportTitle="Campañas de la plataforma"
        exportScreen="platform-campaigns"
        exportColumns={exportColumns}
        server={server}
      />
      <p className="px-1 text-xs text-slate-600">Una venta cuenta cuando el negocio hace su primer pago en los 7 días siguientes al mensaje. El costo lo paga la plataforma.</p>
    </div>
  );
}
