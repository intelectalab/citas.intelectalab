'use client';

import { useEffect, useState } from 'react';
import dynamic from 'next/dynamic';
import { whenIdle } from './whenIdle';
import type { SitePayload, WebBusinessType, WebPlan } from '../web';

const SiteChat = dynamic(() => import('./SiteChat'), { ssr: false });
const SitePopup = dynamic(() => import('./SitePopup'), { ssr: false });

export default function SiteLater({ site, plans, businessTypes, popup }: { site: SitePayload; plans: WebPlan[]; businessTypes: Pick<WebBusinessType, 'slug' | 'name' | 'short_name'>[]; popup: { title: string; text: string | null; delay: number } | null }) {
  const [ready, setReady] = useState(false);

  useEffect(() => whenIdle(() => setReady(true)), []);

  if (!ready) return null;

  return (
    <>
      {site.chat?.enabled && <SiteChat site={site} plans={plans} businessTypes={businessTypes} />}
      {popup && <SitePopup popup={popup} />}
    </>
  );
}
