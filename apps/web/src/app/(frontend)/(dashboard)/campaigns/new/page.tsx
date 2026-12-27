import { Suspense } from 'react';
import CampaignWizard from '@/features/campaigns/components/CampaignWizard';

export default function NewCampaignPage() {
  return <Suspense><CampaignWizard /></Suspense>;
}
