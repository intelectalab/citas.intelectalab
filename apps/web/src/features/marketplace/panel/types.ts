export type MarketplaceStats = { month: string; total: number; new: number; known: number };

export type MarketplacePhoto = { id: string; url: string; shown: boolean };

export type MarketplaceBranch = { id: string; name: string; address: string | null; district: string | null; department: string | null; latitude: number | null; longitude: number | null };

export type MarketplaceCheck = { key: string; done: boolean; required: boolean; text: string };

export type MarketplaceData = {
  published: boolean;
  accepted_at: string | null;
  visible: boolean;
  suspended: { reason: string | null; at: string } | null;
  refreshed_at: string | null;
  url: string;
  booking_url: string;
  slug: string;
  description: string | null;
  page_description: string | null;
  title: string | null;
  cover_url: string | null;
  show_phone: boolean;
  photos: MarketplacePhoto[];
  limits: { photos: number; featured: boolean };
  business_type: string | null;
  business_group: string | null;
  branches: MarketplaceBranch[];
  checklist: MarketplaceCheck[];
  ready: boolean;
  stats: MarketplaceStats;
  previous: MarketplaceStats;
  search_open: boolean;
  terms_version: string | number;
  message?: string;
};

export type MarketplaceReview = {
  id: string;
  author: string;
  stars: number;
  comment: string | null;
  service: string | null;
  reviewed_at: string;
  reply: string | null;
  replied_at: string | null;
  shown: boolean;
  hidden: { reason: string | null } | null;
  reported: boolean;
  photo: string | null;
  photo_hidden: boolean;
};

export type ReasonOption = { value: string; label: string };

export type MarketplaceReviews = { rating: number | null; count: number; reasons: ReasonOption[]; items: MarketplaceReview[] };

export type PlatformListing = {
  tenant_id: string;
  slug: string;
  name: string;
  business_type: string | null;
  business_group: string | null;
  district: string | null;
  rating: number | null;
  reviews: number;
  status: string;
  suspended_reason: string | null;
  featured: boolean;
  published_at: string | null;
};

export type PlatformReport = {
  id: string;
  tenant_id: string;
  listing: string;
  origin: 'public' | 'business';
  reason: string;
  detail: string | null;
  status: 'open' | 'resolved' | 'dismissed';
  resolution: string | null;
  created_at: string;
  review: { id: string; author: string; stars: number; comment: string | null; reply: string | null; hidden: boolean; photo: string | null; photo_hidden: boolean } | null;
};

export type PlatformProgress = {
  zone: string;
  districts: string[];
  listings: number;
  needed: number;
  groups: { name: string; total: number }[];
  groups_ready: number;
  groups_needed: number;
  per_group: number;
  reached: boolean;
};

export type PlatformMarketplaceData = { search_open: boolean; search_closed: boolean; progress: PlatformProgress; listings: PlatformListing[]; reports: PlatformReport[] };

export type PortalReview = { id: string; answered: boolean; stars: number | null; comment: string | null; reply: string | null; shown: boolean; url: string | null; photo: boolean; photo_hidden: boolean };

export const monthName = (iso: string) => new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('es-PE', { month: 'long', year: 'numeric' });

export const shortDate = (iso: string) => new Date(iso).toLocaleDateString('es-PE', { day: 'numeric', month: 'short', year: 'numeric' });
