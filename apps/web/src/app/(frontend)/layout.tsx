import type { Viewport } from 'next';
import { connection } from 'next/server';
import '../globals.css';
import { PlatformProvider } from '@/hooks/usePlatform';
import { PlatformStyle } from '@/app/components/layout/BrandStyle';
import MaintenanceBanner from '@/app/components/layout/MaintenanceBanner';
import ErrorReporter from '@/app/components/layout/ErrorReporter';
import FormErrorFocus from '@/app/components/layout/FormErrorFocus';
import { platformConfig } from '@/features/web/api';
import { resolveColors } from '@/lib/brand';
import { fontClasses } from '@/lib/fonts';

export async function generateViewport(): Promise<Viewport> {
  await connection();
  return { themeColor: resolveColors((await platformConfig())?.look.brand).menu };
}

export default async function RootLayout({ children }: { children: React.ReactNode }) {
  await connection();
  const platform = await platformConfig();
  return (
    <html lang="es" className={fontClasses}>
      <body className="font-sans bg-app text-slate-900 antialiased" suppressHydrationWarning>
        <PlatformProvider initial={platform}>
          <PlatformStyle />
          <MaintenanceBanner />
          <ErrorReporter />
          <FormErrorFocus />
          {children}
        </PlatformProvider>
      </body>
    </html>
  );
}