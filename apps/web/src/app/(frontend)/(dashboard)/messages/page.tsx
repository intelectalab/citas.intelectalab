'use client';

import { useEffect } from 'react';
import { useRouter } from 'next/navigation';
import MessagesBoard from '@/features/messages/components/MessagesBoard';
import { INBOX } from '@/features/messages/inbox';
import { useAuth } from '@/hooks/useAuth';

export default function MessagesPage() {
  const { can, user } = useAuth();
  const router = useRouter();
  const onlyOwn = Boolean(user) && !can('messages.view') && can('messages.own');

  useEffect(() => { if (onlyOwn) router.replace(INBOX); }, [onlyOwn, router]);

  if (onlyOwn) return null;

  return (
    <div className="h-[calc(100vh-7rem)]">
      <MessagesBoard />
    </div>
  );
}
