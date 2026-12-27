'use client';

import { useEffect } from 'react';
import { registerWorker } from './push';
import { useAgendaCopy } from './useAgendaCopy';

export default function PanelApp() {
  useAgendaCopy();

  useEffect(() => { void registerWorker(); }, []);

  return (
    <>
      <link rel="manifest" href="/panel.webmanifest" />
      <link rel="apple-touch-icon" href="/marca/app-192.png" />
      <meta name="mobile-web-app-capable" content="yes" />
      <meta name="apple-mobile-web-app-capable" content="yes" />
    </>
  );
}
