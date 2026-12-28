import { Suspense, type ReactNode } from 'react';
import PlatformInboxPage from '@/features/platform-inbox/components/PlatformInboxPage';

export default function InboxLayout({ children }: { children: ReactNode }) {
  return <><Suspense><PlatformInboxPage /></Suspense>{children}</>;
}
