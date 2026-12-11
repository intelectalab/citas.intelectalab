import type { AnunciosSchemas, PanelSchemas } from '@/types/panel';

export type AnnouncementKind = PanelSchemas['AnnouncementKind'];

export type Announcement = AnunciosSchemas['Announcement'];

export type FeedItem = PanelSchemas['AnnouncementFeedItem'];
export type AnnouncementFeed = PanelSchemas['AnnouncementFeed'];

export const KIND_TONE: Record<AnnouncementKind, string> = {
  news: 'bg-sky-50 text-sky-700',
  maintenance: 'bg-amber-50 text-amber-800',
  important: 'bg-rose-50 text-rose-700',
};

export const KIND_CARD: Record<AnnouncementKind, string> = {
  news: 'border-sky-200 bg-sky-50/60',
  maintenance: 'border-amber-200 bg-amber-50/70',
  important: 'border-rose-200 bg-rose-50/60',
};
