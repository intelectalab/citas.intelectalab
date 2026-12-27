export type DayHours = { opens: string; closes: string }[];

export type MarketLocation = {
  name: string;
  address: string | null;
  district: string | null;
  district_slug: string | null;
  department: string | null;
  phone: string | null;
  latitude: number | null;
  longitude: number | null;
  distance_km: number | null;
  hours: Record<string, DayHours>;
};

export type MarketCard = {
  slug: string;
  name: string;
  business_type: string | null;
  business_type_slug: string | null;
  business_group: string | null;
  business_group_slug: string | null;
  price_from: number | null;
  currency: string;
  rating: number | null;
  reviews: number;
  featured: boolean;
  cover: string | null;
  booking_path: string;
  open_on_day: boolean | null;
  locations: MarketLocation[];
};

export type MarketService = { id: string; name: string; category: string | null; description: string | null; price_from: number | null; duration_minutes: number };

export type MarketReview = { id: string; author: string; stars: number; comment: string | null; service: string | null; reviewed_at: string; reply: string | null; replied_at: string | null; photo?: string | null };

export type MarketListing = {
  listing: MarketCard;
  description: string | null;
  phone: string | null;
  socials: Partial<Record<'instagram' | 'facebook' | 'tiktok' | 'whatsapp', string>>;
  gallery: string[];
  professionals: { name: string; bio: string | null; photo: string | null }[];
  services: MarketService[];
  reviews: MarketReview[];
  stars: Record<string, number>;
  updated_at: string;
  search_open: boolean;
  portal_signup?: boolean;
};

export type MarketStatus = { search_open: boolean; zone: string; reasons: { value: string; label: string }[] };

export type SearchCard = MarketCard & { services?: { id: string; name: string; price_from: number | null; duration_minutes: number }[] };

export type MarketSearch = { featured: SearchCard[]; items: SearchCard[]; total: number; page: number; pages: number };

export type MarketFilters = {
  groups: { slug: string; name: string; total: number }[];
  types: { slug: string; name: string; group: string | null; total: number }[];
  districts: { slug: string; name: string; total: number; zone: boolean }[];
};

export type MarketSitemap = {
  search_open: boolean;
  listings: { slug: string; name: string; business_type: string | null; districts: string[]; updated_at: string }[];
  pages: { type: string; type_name: string; district: string; district_name: string; total: number }[];
};

export const WEEKDAYS = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
export const WEEK_ORDER = [1, 2, 3, 4, 5, 6, 0];
export const SHORT_DAYS = ['dom', 'lun', 'mar', 'mie', 'jue', 'vie', 'sab'];
export const SHORT_LABELS = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];

const LIMA_OFFSET = 5 * 3600 * 1000;

export function limaNow(at = Date.now()) {
  const shifted = new Date(at - LIMA_OFFSET);
  return { day: shifted.getUTCDay(), minutes: shifted.getUTCHours() * 60 + shifted.getUTCMinutes(), date: shifted.toISOString().slice(0, 10) };
}

export function limaDate(offsetDays: number, at = Date.now()): { date: string; day: number } {
  const shifted = new Date(at - LIMA_OFFSET + offsetDays * 86400000);
  return { date: shifted.toISOString().slice(0, 10), day: shifted.getUTCDay() };
}

const toMinutes = (time: string) => {
  const [h, m] = time.split(':').map(Number);
  return (h || 0) * 60 + (m || 0);
};

export const dayHours = (hours: Record<string, DayHours> | undefined, day: number): DayHours => {
  const list = hours?.[String(day)];
  return Array.isArray(list) ? list.filter((slot) => slot.opens && slot.closes) : [];
};

export const hasHours = (hours: Record<string, DayHours> | undefined) => [0, 1, 2, 3, 4, 5, 6].some((day) => dayHours(hours, day).length > 0);

export const hoursText = (list: DayHours) => (list.length ? list.map((slot) => `${slot.opens} a ${slot.closes}`).join(' y ') : 'Cerrado');

export function openState(hours: Record<string, DayHours> | undefined, at = Date.now()): { open: boolean; text: string } | null {
  if (!hasHours(hours)) return null;
  const now = limaNow(at);
  const today = dayHours(hours, now.day);
  const current = today.find((slot) => toMinutes(slot.opens) <= now.minutes && now.minutes < toMinutes(slot.closes));
  if (current) return { open: true, text: `Abierto ahora · cierra a las ${current.closes}` };
  const later = today.find((slot) => toMinutes(slot.opens) > now.minutes);
  if (later) return { open: false, text: `Cerrado · abre hoy a las ${later.opens}` };
  for (let step = 1; step <= 7; step++) {
    const day = (now.day + step) % 7;
    const first = dayHours(hours, day)[0];
    if (first) return { open: false, text: `Cerrado · abre ${step === 1 ? 'mañana' : `el ${WEEKDAYS[day].toLowerCase()}`} a las ${first.opens}` };
  }
  return null;
}

export function price(value: number | null | undefined, currency = 'PEN'): string | null {
  if (value === null || value === undefined) return null;
  const symbol = currency === 'PEN' ? 'S/' : currency === 'USD' ? 'US$' : currency;
  return `${symbol} ${Number.isInteger(value) ? value : value.toFixed(2)}`;
}

export const minutesText = (minutes: number) => (minutes >= 60 && minutes % 60 === 0 ? `${minutes / 60} h` : minutes > 60 ? `${Math.floor(minutes / 60)} h ${minutes % 60} min` : `${minutes} min`);

export const distanceText = (km: number | null | undefined) => (km === null || km === undefined ? null : km < 1 ? `a ${Math.max(100, Math.round(km * 10) * 100)} m` : `a ${km.toFixed(1).replace('.', ',')} km`);

export const ratingText = (rating: number) => rating.toFixed(1).replace('.', ',');

export const reviewsText = (count: number) => `${count} ${count === 1 ? 'reseña' : 'reseñas'}`;

export const withParams = (path: string, params: Record<string, string | null | undefined>) => {
  const [base, query = ''] = path.split('?');
  const search = new URLSearchParams(query);
  Object.entries(params).forEach(([key, value]) => { if (value) search.set(key, value); });
  const text = search.toString();
  return text ? `${base}?${text}` : base;
};

export const bookingSlug = (path: string) => path.split('?')[0].split('/').filter(Boolean).pop() ?? '';

export const districtsOf = (card: MarketCard) => Array.from(new Set(card.locations.map((place) => place.district).filter((name): name is string => Boolean(name))));

export function socialUrl(key: string, value: string): string {
  if (/^https?:\/\//i.test(value)) return value;
  const handle = value.replace(/^@/, '').trim();
  switch (key) {
    case 'instagram': return `https://instagram.com/${handle}`;
    case 'facebook': return `https://facebook.com/${handle}`;
    case 'tiktok': return `https://www.tiktok.com/@${handle}`;
    default: return `https://wa.me/${handle.replace(/\D/g, '').replace(/^9/, '519')}`;
  }
}

export function directionsUrl(place: MarketLocation): string | null {
  if (place.latitude !== null && place.longitude !== null) return `https://www.google.com/maps/dir/?api=1&destination=${place.latitude},${place.longitude}`;
  const address = [place.address, place.district, place.department].filter(Boolean).join(', ');
  return address ? `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(address)}` : null;
}

const TYPE_SCHEMA: Record<string, string> = {
  barber: 'HairSalon',
  salon: 'BeautySalon',
  nails: 'BeautySalon',
  aesthetics: 'BeautySalon',
  tattoo: 'TattooParlor',
  dental: 'Dentist',
  medical: 'MedicalClinic',
  physio: 'MedicalClinic',
  podiatry: 'MedicalClinic',
  nutrition: 'MedicalClinic',
  psychology: 'MedicalClinic',
  vet: 'VeterinaryCare',
  fitness: 'ExerciseGym',
};

export function schemaType(card: Pick<MarketCard, 'business_type_slug' | 'business_group_slug'>): string {
  if (card.business_type_slug && TYPE_SCHEMA[card.business_type_slug]) return TYPE_SCHEMA[card.business_type_slug];
  const group = card.business_group_slug ?? '';
  if (group.includes('salud')) return 'MedicalClinic';
  if (group.includes('mascota')) return 'VeterinaryCare';
  if (group.includes('belleza')) return 'BeautySalon';
  return 'LocalBusiness';
}

const TYPE_PLURALS: Record<string, string> = {
  barber: 'Barberías',
  salon: 'Salones de belleza y spa',
  aesthetics: 'Centros de estética',
  dental: 'Clínicas dentales',
  medical: 'Consultorios médicos',
  physio: 'Fisioterapia y rehabilitación',
  psychology: 'Psicología y terapias',
  fitness: 'Estudios de yoga, pilates y funcional',
  vet: 'Veterinarias',
  nails: 'Uñas, pestañas y cejas',
  tattoo: 'Estudios de tatuajes y piercing',
  podiatry: 'Podología',
  nutrition: 'Consultorios de nutrición',
  grooming: 'Baño y peluquería canina',
};

export const typePlural = (slug: string, name?: string | null) => TYPE_PLURALS[slug] ?? name ?? slug;

export function dayFromParam(value: string | null | undefined, at = Date.now()): number | null {
  if (!value) return null;
  if (value === 'hoy') return limaNow(at).day;
  if (value === 'manana') return limaDate(1, at).day;
  const index = SHORT_DAYS.indexOf(value);
  return index >= 0 ? index : null;
}

export const dayLabel = (value: string | null | undefined) => {
  if (!value) return null;
  if (value === 'hoy') return 'hoy';
  if (value === 'manana') return 'mañana';
  const index = SHORT_DAYS.indexOf(value);
  return index >= 0 ? `el ${WEEKDAYS[index].toLowerCase()}` : null;
};

export type SearchState = { q: string; grupo: string; rubro: string; distrito: string; dia: string; lat: string; lng: string };

export function searchHref(state: Partial<SearchState> & { pagina?: string }): string {
  const params = new URLSearchParams();
  (['q', 'grupo', 'rubro', 'distrito', 'dia', 'lat', 'lng', 'pagina'] as const).forEach((key) => {
    const value = state[key]?.trim();
    if (value) params.set(key, value);
  });
  const text = params.toString();
  return text ? `/buscar?${text}` : '/buscar';
}
