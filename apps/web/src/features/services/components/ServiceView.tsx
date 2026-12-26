'use client';

import { Briefcase } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { formatMoney } from '@/lib/currency';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import { categoryColor, taxLabel, taxNote } from '../services';

import type { ServiciosSchemas } from '@/types/panel';
export type ServiceViewData = ServiciosSchemas['ServiceRow'];

export default function ServiceView({ service, onClose }: { service: ServiceViewData | null; onClose: () => void }) {
  const { user } = useAuth();
  const vocab = useVocabulary();

  if (!service) return null;

  const rows: [string, React.ReactNode][] = [
    ['Código', service.code || '—'],
    ['Categoría', service.category ? (
      <span className="inline-flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-full" style={{ backgroundColor: categoryColor(service.category.color) }} />{service.category.name}</span>
    ) : 'Sin categoría'],
    ['Tipo', service.kind === 'group' ? `Clase grupal · cupo ${service.capacity ?? 1}` : 'Individual'],
    ['Duración', `${service.duration_minutes} min${service.buffer_before_minutes || service.buffer_after_minutes ? ` (+${service.buffer_before_minutes} antes / +${service.buffer_after_minutes} después)` : ''}`],
    ['Reposo', service.rest_minutes ? `${service.rest_minutes} min desde el minuto ${service.rest_start_minutes}` : 'No tiene'],
    ['Precio', `${formatMoney(Number(service.price))} (${taxNote(user?.tenant?.rules, service)})`],
    ['IGV', taxLabel(user?.tenant?.rules, service)],
    ['Requiere', service.room_names?.length ? service.room_names.join(', ') : '—'],
    [vocab.pros, service.professional_names?.length ? service.professional_names.join(', ') : '—'],
    ['Sedes', service.branch_names?.length ? service.branch_names.join(', ') : 'Todas las sedes'],
    ['Canal', [service.online_booking ? 'Se reserva en línea' : 'Solo interno', service.requires_deposit ? 'pide adelanto' : null, service.is_virtual ? 'por videollamada' : null].filter(Boolean).join(' · ')],
    ['Ficha', service.requires_record ? 'Exige la ficha firmada para darla por atendida' : 'No la exige'],
    ['Estado', service.status?.name ?? '—'],
    ['Descripción para el cliente', service.description || '—'],
  ];

  return (
    <FormDrawer isOpen onClose={onClose} title={service.name} subtitle="Solo lectura: tu rol no cambia servicios." icon={<Briefcase size={20} />}>
      <dl className="divide-y divide-slate-100 border border-slate-200 rounded-xl" data-service-view>
        {rows.map(([label, value]) => (
          <div key={label} className="grid grid-cols-1 sm:grid-cols-3 gap-1 px-4 py-3">
            <dt className="text-xs font-semibold uppercase tracking-wider text-slate-500">{label}</dt>
            <dd className="sm:col-span-2 text-sm text-slate-800 whitespace-pre-line break-words">{value}</dd>
          </div>
        ))}
      </dl>
    </FormDrawer>
  );
}
