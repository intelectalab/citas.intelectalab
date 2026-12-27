import { connection } from 'next/server';
import type { Metadata } from 'next';
import { fontClasses } from '@/lib/fonts';
import './globals.css';
import { PlatformProvider } from '@/hooks/usePlatform';
import { PlatformStyle } from './components/layout/BrandStyle';
import ErrorScreen from './components/common/ErrorScreen';

export const metadata: Metadata = { title: 'Página no encontrada', robots: { index: false } };

export default async function GlobalNotFound() {
  await connection();
  return (
    <html lang="es" className={fontClasses}>
      <body className="font-sans bg-app text-slate-900 antialiased">
        <PlatformProvider>
          <PlatformStyle />
          <ErrorScreen kind="not-found" fullPage />
        </PlatformProvider>
      </body>
    </html>
  );
}
