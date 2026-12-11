import type { TenantBranding } from '@/lib/brand';

import type { ConfiguracionSchemas } from '@/types/panel';
export type PortalTextKey = ConfiguracionSchemas['PortalTextKey'];

export type PortalTexts = ConfiguracionSchemas['PortalTexts'];

export type PortalLookData = ConfiguracionSchemas['PortalLookData'];

export type DocumentsLook = ConfiguracionSchemas['DocumentsLook'];

export type CodeType = ConfiguracionSchemas['CodeType'];

export type BrandPayload = ConfiguracionSchemas['BrandPayload'];

export const TEXT_FIELDS: { key: PortalTextKey; label: string; hint: string; max: number; long?: boolean }[] = [
  { key: 'subtitle', label: 'Debajo del nombre de tu empresa', hint: 'Se ve arriba, junto a tu logo.', max: 60 },
  { key: 'welcome', label: 'Mensaje de bienvenida (opcional)', hint: 'Sale en Inicio, debajo del saludo. Por ejemplo: "Recuerda traer tu DNI y llegar 10 minutos antes".', max: 300, long: true },
  { key: 'book_title', label: 'Título para invitar a reservar', hint: 'Cuando la persona no tiene citas próximas y puede reservar en línea.', max: 60 },
  { key: 'book_text', label: 'Texto para invitar a reservar', hint: 'Debajo de ese título.', max: 160, long: true },
  { key: 'no_booking_text', label: 'Si no tienes reserva en línea', hint: 'Qué debe hacer la persona para sacar una cita.', max: 220, long: true },
  { key: 'profile_note', label: 'Nota en "Mis datos"', hint: 'A quién acudir para corregir sus datos.', max: 220, long: true },
];

export const fillTokens = (body: string, values: Record<string, string>, missing = '(dato por completar)') =>
  body.replace(/\[([^\]\s][^\]]*)\]/g, (match, key: string) => (key in values ? (values[key]?.trim() ? escapeHtml(values[key]) : `<mark>${missing}</mark>`) : match));

const escapeHtml = (text: string) => text.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]!));
