import FlowEditor from '@/features/automations/components/FlowEditor';

export default async function AutomationPage({ params }: { params: Promise<{ id: string }> }) {
  return <FlowEditor id={(await params).id} />;
}
