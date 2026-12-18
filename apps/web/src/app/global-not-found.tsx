import { connection } from 'next/server';
import type { Metadata } from 'next';
import { Plus_Jakarta_Sans } from 'next/font/google';
import './globals.css';
import { PlatformProvider } from '@/hooks/usePlatform';
import { PlatformStyle } from './components/layout/BrandStyle';
import ErrorScreen from './components/common/ErrorScreen';

const plusJakarta = Plus_Jakarta_Sans({ subsets: ['latin'], variable: '--font-sans', weight: ['400', '500', '600', '700', '800'], display: 'swap' });

export const metadata: Metadata = { title: 'Página no encontrada', robots: { index: false } };

export default async function GlobalNotFound() {
  await connection();
  return (
    <html lang="es" className={plusJakarta.variable}>
      <body className="font-sans bg-[#F2F2F2] text-slate-900 antialiased">
        <PlatformProvider>
          <PlatformStyle />
          <ErrorScreen kind="not-found" fullPage />
        </PlatformProvider>
      </body>
    </html>
  );
}
