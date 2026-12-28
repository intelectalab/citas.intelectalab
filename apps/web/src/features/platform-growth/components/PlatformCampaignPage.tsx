'use client';

import { useParams, useSearchParams } from 'next/navigation';
import { useState } from 'react';
import { LoadError } from '@/app/components/common/Alert';
import BackLink from '@/app/components/common/BackLink';
import { apiError } from '@/features/appointments/appointments';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import { CAMPAIGNS, type PlatformCampaign, type PlatformCampaignOptions } from '../growth';
import PlatformCampaignDetail from './PlatformCampaignDetail';
import PlatformCampaignWizard from './PlatformCampaignWizard';

export default function PlatformCampaignPage() {
  const params = useParams<{ id?: string }>();
  const search = useSearchParams();
  const [id] = useState(params.id ?? null);
  const [goal] = useState(search.get('objetivo'));
  const [editing] = useState(search.get('editar') === '1');
  const { data, setData, error, reload } = useLoad(
    () => Promise.all([api.get<PlatformCampaignOptions>('/admin/platform-campaigns/options'), id ? api.get<PlatformCampaign>(`/admin/platform-campaigns/${id}`) : null]).then(([options, campaign]) => ({ options: options.data, campaign: campaign?.data ?? null })),
    [id],
    (err) => apiError(err, 'No se pudo abrir la campaña.'),
  );

  if (!data) {
    return error ? <div className="space-y-4"><BackLink href={CAMPAIGNS}>Campañas</BackLink><LoadError message={error} onRetry={reload} /></div> : <p className="py-10 text-center text-sm text-slate-500" role="status">Abriendo la campaña…</p>;
  }

  if (!data.campaign || (data.campaign.editable && (editing || data.campaign.status === 'draft'))) {
    return <PlatformCampaignWizard options={data.options} campaign={data.campaign} goal={goal} onOptions={reload} />;
  }

  return <PlatformCampaignDetail campaign={data.campaign} options={data.options} onChanged={(campaign) => setData({ ...data, campaign })} onReload={reload} />;
}
