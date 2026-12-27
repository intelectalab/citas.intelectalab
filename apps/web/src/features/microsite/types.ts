import type { MicrositioSchemas } from '@/types/panel';

export type PublicSite = MicrositioSchemas['PublicSite'];
export type SiteContent = MicrositioSchemas['SiteContent'];
export type SiteSectionKey = MicrositioSchemas['SiteSectionKey'];
export type SiteConfig = MicrositioSchemas['SiteConfig'];
export type SiteReviews = MicrositioSchemas['SiteReviews'];
export type SiteReview = MicrositioSchemas['SiteReview'];
export type SiteReviewsPage = MicrositioSchemas['SiteReviewsPage'];
export type SiteWork = MicrositioSchemas['SiteWork'];
export type BusinessApp = MicrositioSchemas['BusinessAppIdentity'];
export type MicrositeData = MicrositioSchemas['MicrositeEditor'];
export type WorkPhoto = MicrositioSchemas['WorkPhoto'];
export type WorkPhotosPage = MicrositioSchemas['WorkPhotosPage'];
export type PushState = MicrositioSchemas['PushState'];
export type MicrositeRollout = MicrositioSchemas['MicrositeRollout'];

export const SECTION_NAMES: Record<SiteSectionKey, string> = {
  about: 'Quiénes somos',
  team: 'Equipo',
  photos: 'Fotos',
  works: 'Trabajos',
  reviews: 'Comentarios',
  packages: 'Paquetes',
  faq: 'Preguntas frecuentes',
};

export function visibleSections(sections: SiteConfig['sections'], content: SiteContent): SiteSectionKey[] {
  return sections.filter((section) => section.on && hasContent(section.key, content)).map((section) => section.key);
}

export function hasContent(key: SiteSectionKey, content: SiteContent): boolean {
  const value = content[key];
  return Array.isArray(value) ? value.length > 0 : Boolean(value);
}
