import type { Metadata } from 'next';
import PlanPurchase from '@/features/web/components/PlanPurchase';

export const metadata: Metadata = { title: { absolute: 'Medición' }, robots: { index: false, follow: false } };

export default function PlanPurchasePage() {
  return <PlanPurchase />;
}
