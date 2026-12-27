import { Suspense } from 'react';
import CampaignWizard from '@/features/campaigns/components/CampaignWizard';

export default async function EditCampaignPage({ params }: { params: Promise<{ id: string }> }) {
  return <Suspense><CampaignWizard id={(await params).id} /></Suspense>;
}
