'use client';

import { createContext, useContext, useEffect, useRef, useState, ReactNode } from 'react';
import { api } from '@/lib/axios';
import { DEFAULT_BRAND } from '@/lib/brand';
import type { PlataformaSchemas } from '@/types/panel';

export type LookCard = PlataformaSchemas['LookCard'];

export type PlatformLook = PlataformaSchemas['PlatformLook'];

export type PlatformConfig = PlataformaSchemas['PlatformPublic'];

export const LOOK_DEFAULTS: PlatformLook = {
  brand: { short_name: null, primary: DEFAULT_BRAND.primary, accent: DEFAULT_BRAND.accent, menu: DEFAULT_BRAND.menu, pair: true, made_by: null, made_by_url: null, logo_url: null, logo_dark_url: null },
  landing: {
    tag: 'Citas, clientes y cobros para negocios con cita',
    title: 'Tu agenda, tus clientes y tu caja en un solo lugar.',
    highlight: null,
    description: 'Para consultorios, clínicas, salones, barberías, spas y todo negocio que trabaja con cita. Elige tu plan, registra tu negocio y empieza a agendar hoy mismo.',
    primary_button: 'Ver planes',
    secondary_button: 'Ya tengo una cuenta',
    plans_title: 'Elige el plan para tu empresa',
    plans_text: 'Los módulos disponibles dependen del plan contratado.',
    cards: [],
    image_url: null,
  },
  login: {
    tag: 'Para negocios con cita',
    title: 'Tu negocio con cita, en orden.',
    highlight: null,
    description: 'Entra para ver tu agenda del día, atender a tus clientes y cobrar sin papeles.',
    cards: [{ icon: 'shield', title: 'Todo tu negocio conectado', text: 'Mantén el control de tus ventas, sedes y citas en una sola plataforma.' }],
    background: 'brand',
    panel_side: 'left',
    image_url: null,
  },
  maintenance: null,
};

export const PLATFORM_DEFAULTS: PlatformConfig = {
  product_name: 'CitasPro360',
  support_email: null,
  accent_color: '#10B981',
  usage_warning_percent: 70,
  usage_danger_percent: 90,
  allow_tenant_signup: true,
  look: LOOK_DEFAULTS,
};

export const PREVIEW_MESSAGE = 'platform-preview';

interface PlatformContextType {
  platform: PlatformConfig;
  preview: boolean;
  applyPlatform: (values: Partial<PlatformConfig>) => void;
}

const PlatformContext = createContext<PlatformContextType>({
  platform: PLATFORM_DEFAULTS,
  preview: false,
  applyPlatform: () => { },
});

const merge = (data: Partial<PlatformConfig>): PlatformConfig => ({
  ...PLATFORM_DEFAULTS,
  ...data,
  look: { ...LOOK_DEFAULTS, ...(data.look ?? {}) },
});

export const PlatformProvider = ({ children, initial = null }: { children: ReactNode; initial?: PlatformConfig | null }) => {
  const [platform, setPlatform] = useState<PlatformConfig>(() => (initial ? merge(initial) : PLATFORM_DEFAULTS));
  const [preview, setPreview] = useState(false);
  const known = useRef(Boolean(initial));

  useEffect(() => {
    const isPreview = window.parent !== window && new URLSearchParams(window.location.search).get('preview') === 'platform';
    setPreview(isPreview);

    if (isPreview) {
      const receive = (event: MessageEvent) => {
        if (event.origin === window.location.origin && event.data?.type === PREVIEW_MESSAGE) setPlatform(merge(event.data.config));
      };
      window.addEventListener('message', receive);
      window.parent.postMessage({ type: `${PREVIEW_MESSAGE}-ready` }, window.location.origin);
      return () => window.removeEventListener('message', receive);
    }

    api.get<PlatformConfig>('/platform')
      .then((res) => setPlatform(merge(res.data)))
      .catch(() => { if (!known.current) setPlatform(PLATFORM_DEFAULTS); });
  }, []);

  useEffect(() => {
    document.documentElement.style.setProperty('--accent', platform.accent_color);
  }, [platform.accent_color]);

  const applyPlatform = (values: Partial<PlatformConfig>) => setPlatform((prev) => ({ ...prev, ...values }));

  return (
    <PlatformContext.Provider value={{ platform, preview, applyPlatform }}>
      {children}
    </PlatformContext.Provider>
  );
};

export const usePlatform = () => useContext(PlatformContext);
