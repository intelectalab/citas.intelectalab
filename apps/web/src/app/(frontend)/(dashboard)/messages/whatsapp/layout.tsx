import { Suspense, type ReactNode } from 'react';
import WhatsAppInbox from '@/features/messages/components/WhatsAppInbox';

export default function WhatsAppLayout({ children }: { children: ReactNode }) {
  return <><Suspense><WhatsAppInbox /></Suspense>{children}</>;
}
