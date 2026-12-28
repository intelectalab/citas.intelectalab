'use client';

import { useEffect } from 'react';
import { demoToken } from '@/lib/session';
import { registerWorker } from './push';
import { useAgendaCopy } from './useAgendaCopy';

export default function PanelApp() {
  useAgendaCopy();

  useEffect(() => { if (!demoToken()) void registerWorker(); }, []);

  return (
    <>
      <link rel="manifest" href="/panel.webmanifest" />
      <link rel="apple-touch-icon" href="/panel-icono/192" />
      <meta name="mobile-web-app-capable" content="yes" />
      <meta name="apple-mobile-web-app-capable" content="yes" />
    </>
  );
}
