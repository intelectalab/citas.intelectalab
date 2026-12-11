'use client';

import Button from '@/app/components/common/Button';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useEffect, useState } from 'react';
import { DoorOpen } from 'lucide-react';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { apiError } from '@/features/appointments/appointments';
import type { Room as RoomRow } from '@/features/branches/branches';

interface FormRoomProps {
  isOpen: boolean;
  onClose: () => void;
  initialData: RoomRow | null;
  branches: { id: string; name: string }[];
  rooms: RoomRow[];
  defaultBranchId?: string;
  onSaved: () => void;
  types?: RoomType[];
}

export type RoomType = { value: string; label: string; kind: RoomRow['kind'] };

export const ROOM_TYPES: RoomType[] = [
  { value: 'sala', label: 'Sala', kind: 'room' },
  { value: 'consultorio', label: 'Consultorio', kind: 'room' },
  { value: 'cabina', label: 'Cabina', kind: 'room' },
  { value: 'sillon', label: 'Sillón', kind: 'room' },
  { value: 'camilla', label: 'Camilla', kind: 'room' },
  { value: 'mesa', label: 'Mesa de trabajo', kind: 'room' },
  { value: 'topico', label: 'Tópico', kind: 'room' },
  { value: 'sala_grupal', label: 'Sala grupal', kind: 'room' },
  { value: 'quirofano', label: 'Quirófano', kind: 'room' },
  { value: 'equipo', label: 'Equipo', kind: 'equipment' },
];


const empty = { branch_id: '', parent_id: '', name: '', description: '', kind: 'room' as RoomRow['kind'], type: 'sala', active: true, capacity: '1' };

export default function FormRoom({ isOpen, onClose, initialData, branches, rooms, defaultBranchId, onSaved, types = ROOM_TYPES }: FormRoomProps) {
  const [form, setForm] = useState(empty);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!isOpen) return;

    setError('');
    setForm(initialData ? {
      branch_id: initialData.branch_id,
      parent_id: initialData.parent_id ?? '',
      name: initialData.name,
      description: initialData.description ?? '',
      kind: initialData.kind,
      type: initialData.type ?? (initialData.kind === 'equipment' ? 'equipo' : 'sala'),
      active: initialData.status === 'active',
      capacity: String((initialData as RoomRow & { capacity?: number }).capacity ?? 1),
    } : { ...empty, branch_id: defaultBranchId || (branches.length === 1 ? branches[0].id : '') });
  }, [isOpen, initialData, defaultBranchId, branches]);

  const set = (changes: Partial<typeof empty>) => setForm((current) => ({ ...current, ...changes }));

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();

    if (!form.branch_id) {
      setError('Elige la sede donde está.');
      return;
    }

    const payload = {
      name: form.name.trim(),
      description: form.description.trim() || null,
      kind: form.kind,
      type: form.type,
      ...(initialData ? { branch_id: form.branch_id } : {}),
      status: form.active ? 'active' : 'inactive',
      parent_id: form.kind === 'equipment' && form.parent_id ? form.parent_id : null,
      capacity: Math.max(1, Number(form.capacity) || 1),
    };

    try {
      setSaving(true);
      setError('');
      if (initialData) {
        await api.put(`/rooms/${initialData.id}`, payload);
      } else {
        await api.post(`/branches/${form.branch_id}/rooms`, payload);
      }
      onSaved();
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setSaving(false);
    }
  };

  const formId = 'room-form';
  const isEquipment = form.kind === 'equipment';
  const roomsHere = rooms.filter((r) => r.branch_id === form.branch_id);

  return (
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title={initialData ? `Editar: ${initialData.name}` : 'Nueva sala o equipo'}
      subtitle={initialData ? `En ${initialData.branch_name ?? 'su sede'}` : 'Un consultorio, una cabina, un sillón o un equipo de la sede'}
      icon={<DoorOpen size={20} />}
    >
      <div className="flex flex-col h-full justify-between">
        <form id={formId} onSubmit={handleSubmit} className="space-y-5 overflow-y-auto flex-1 pr-1 pb-4">
          <div>
            <Select
              label="Tipo"
              clearable={false}
              value={form.type}
              onChange={(e) => {
                const type = types.find((t) => t.value === String(e.target.value)) ?? types[0];
                set({ type: type.value, kind: type.kind });
              }}
              options={types.map((t) => ({ value: t.value, label: t.kind === 'equipment' ? `${t.label} (ecógrafo, láser…)` : t.label }))}
            />
          </div>

          <div>
            <Select
              label="Sede *"
              placeholder="Elige la sede"
              clearable={false}
              value={form.branch_id}
              onChange={(e) => set({ branch_id: String(e.target.value), parent_id: '' })}
              options={(initialData && !branches.some((b) => b.id === initialData.branch_id)
                ? [...branches, { id: initialData.branch_id, name: initialData.branch_name ?? 'Sede' }]
                : branches
              ).map((b) => ({ value: b.id, label: b.name }))}
            />
            {initialData && form.branch_id !== initialData.branch_id && (
              <p className="text-xs text-amber-800 mt-1.5" data-branch-move>
                Pasará a {branches.find((b) => b.id === form.branch_id)?.name ?? 'la otra sede'}{initialData.kind === 'room' ? ' con los equipos instalados en ella' : ''}. Si tiene citas o clases próximas, primero pásalas a otra sala.
              </p>
            )}
          </div>

          {isEquipment && rooms.length > 0 && (
            <div data-field="parent">
              <Select
                label="Sala donde está"
                placeholder={form.branch_id ? 'No está en una sala fija' : 'Elige primero la sede'}
                disabled={!form.branch_id}
                value={form.parent_id}
                onChange={(e) => set({ parent_id: String(e.target.value) })}
                options={roomsHere.map((r) => ({ value: r.id, label: r.name }))}
              />
              <p className="text-xs text-slate-500 mt-1.5">
                {form.branch_id && roomsHere.length === 0
                  ? 'Esta sede aún no tiene salas registradas.'
                  : 'Opcional. Sirve para saber qué sala se ve afectada si el equipo queda fuera de uso.'}
              </p>
            </div>
          )}

          <div>
            <label className={labelClass} htmlFor="room-name">Nombre *</label>
            <input id="room-name" type="text" required maxLength={100} placeholder={isEquipment ? 'Ej. Ecógrafo 1' : 'Ej. Consultorio 101'} className={inputClass} value={form.name} onChange={(e) => set({ name: e.target.value })} />
          </div>

          <div>
            <label className={labelClass} htmlFor="room-description">Descripción</label>
            <input id="room-description" type="text" maxLength={255} placeholder={isEquipment ? 'Ej. Para ecografías obstétricas' : 'Ej. Segundo piso, con camilla'} className={inputClass} value={form.description} onChange={(e) => set({ description: e.target.value })} />
          </div>

          <div data-field="capacity">
            <label className={labelClass} htmlFor="room-capacity">Capacidad simultánea</label>
            <input id="room-capacity" inputMode="numeric" className={`${inputClass} w-32`} value={form.capacity} onChange={(e) => set({ capacity: e.target.value.replace(/\D/g, '').slice(0, 3) })} />
            <p className="text-xs text-slate-500 mt-1.5">Cuántas personas caben a la vez (ej.: una sala grupal con 10 cupos; una cabina es 1). La agenda deja poner en esta sala hasta esa cantidad de citas a la misma hora. Con 1, una cita a la vez.</p>
          </div>

          <div className="flex items-center justify-between gap-3 border border-slate-200 rounded-xl px-4 py-3">
            <div>
              <span className="block text-sm font-semibold text-slate-800">En uso</span>
              <span className="block text-xs text-slate-500">Apágalo si está en mantenimiento o ya no se usa.</span>
            </div>
            <Switch checked={form.active} onChange={(active) => set({ active })} label="En uso" />
          </div>

          <ErrorAlert message={error} />
        </form>

        <div className="flex items-center justify-end gap-3 pt-4 border-t border-slate-100">
          <Button type="button" onClick={onClose} variant="secondary">
            Cancelar
          </Button>
          <Button type="submit" form={formId} disabled={saving} variant="primary">
            {saving ? 'Guardando...' : initialData ? 'Guardar cambios' : isEquipment ? 'Registrar equipo' : 'Registrar sala'}
          </Button>
        </div>
      </div>
    </FormDrawer>
  );
}
