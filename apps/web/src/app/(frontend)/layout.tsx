import { connection } from 'next/server';
import { Plus_Jakarta_Sans, JetBrains_Mono } from 'next/font/google';
import '../globals.css';
import { PlatformProvider } from '@/hooks/usePlatform';
import { PlatformStyle } from '@/app/components/layout/BrandStyle';
import MaintenanceBanner from '@/app/components/layout/MaintenanceBanner';
import ErrorReporter from '@/app/components/layout/ErrorReporter';
import FormErrorFocus from '@/app/components/layout/FormErrorFocus';

const plusJakarta = Plus_Jakarta_Sans({
  subsets: ['latin'],
  variable: '--font-sans',
  weight: ['400', '500', '600', '700', '800'],
  display: 'swap',
});

const jetbrainsMono = JetBrains_Mono({
  subsets: ['latin'],
  variable: '--font-mono',
  display: 'swap',
});

export default async function RootLayout({ children }: { children: React.ReactNode }) {
  await connection();
  return (
    <html lang="es" className={`${plusJakarta.variable} ${jetbrainsMono.variable}`}>
      <body className="font-sans bg-[#F2F2F2] text-slate-900 antialiased" suppressHydrationWarning>
        <PlatformProvider>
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