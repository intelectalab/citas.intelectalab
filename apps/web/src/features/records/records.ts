import type { FichasSchemas } from '@/types/panel';
export type RecordField = FichasSchemas['RecordField'];

export type RecordTemplate = FichasSchemas['RecordTemplate'];

export type TemplateService = FichasSchemas['RecordTemplateService'];

export type RecordValue = FichasSchemas['RecordValue'] | undefined;
export type RecordData = Record<string, RecordValue>;

export type CareRecord = FichasSchemas['CareRecord'];

export type RecordRead = FichasSchemas['RecordRead'];

export const READ_ACTIONS: Record<RecordRead['action'], string> = {
  view: 'Abrió la ficha',
  appointment: 'Abrió la ficha desde la cita',
  previous: 'La vio como ficha anterior al atender otra cita',
  pdf: 'Descargó el PDF',
  emergency: 'Pidió acceso de emergencia',
  file: 'Abrió un archivo adjunto',
};

export type AppointmentRecord = FichasSchemas['AppointmentRecord'];

export const FIELD_TYPES: { value: string; label: string }[] = [
  { value: 'text', label: 'Texto corto' },
  { value: 'textarea', label: 'Texto largo' },
  { value: 'number', label: 'Número' },
  { value: 'select', label: 'Lista (una opción)' },
  { value: 'multiselect', label: 'Lista (varias opciones)' },
  { value: 'boolean', label: 'Sí / No' },
  { value: 'date', label: 'Fecha' },
  { value: 'scale', label: 'Escala 0 a 10' },
  { value: 'odontogram', label: 'Odontograma' },
  { value: 'next_control', label: 'Próximo control' },
];

export const FIELD_TYPE_LABELS: Record<string, string> = Object.fromEntries(FIELD_TYPES.map((type) => [type.value, type.label]));

export const TOOTH_STATES: { key: string; label: string; className: string }[] = [
  { key: 'caries', label: 'Caries', className: 'bg-rose-200 border-rose-200 text-rose-700' },
  { key: 'restored', label: 'Restaurada', className: 'bg-sky-200 border-sky-200 text-sky-700' },
  { key: 'crown', label: 'Corona', className: 'bg-amber-200 border-amber-200 text-amber-800' },
  { key: 'treatment', label: 'En tratamiento', className: 'bg-violet-100 border-violet-100 text-violet-600' },
  { key: 'missing', label: 'Ausente', className: 'bg-slate-200 border-slate-300 text-slate-500 line-through' },
];

export const TEETH_ROWS: string[][] = [
  ['18', '17', '16', '15', '14', '13', '12', '11', '21', '22', '23', '24', '25', '26', '27', '28'],
  ['48', '47', '46', '45', '44', '43', '42', '41', '31', '32', '33', '34', '35', '36', '37', '38'],
];

export const CHILD_TEETH_ROWS: string[][] = [
  ['55', '54', '53', '52', '51', '61', '62', '63', '64', '65'],
  ['85', '84', '83', '82', '81', '71', '72', '73', '74', '75'],
];

export const FACE_STATES = ['caries', 'restored', 'treatment'];

export const FACE_NAMES: Record<string, string> = { V: 'vestibular', L: 'lingual o palatina', M: 'mesial', D: 'distal', O: 'oclusal o incisal' };

export const RECORD_STATUS: Record<string, { label: string; badge: string }> = {
  draft: { label: 'Borrador', badge: 'bg-amber-50 text-amber-700' },
  signed: { label: 'Firmada', badge: 'bg-emerald-50 text-emerald-700' },
  locked: { label: 'Firmada', badge: 'bg-emerald-50 text-emerald-700' },
};

export const isEmptyValue = (value: RecordValue): boolean =>
  value === null || value === undefined || value === '' ||
  (Array.isArray(value) && value.length === 0) ||
  (typeof value === 'object' && !Array.isArray(value) && Object.keys(value as object).length === 0);

export const NEW_FIELD: RecordField = { key: '', label: '', type: 'text', required: false };

export type RecordFile = FichasSchemas['RecordFile'];

export const fileSize = (bytes: number): string => (bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`);
