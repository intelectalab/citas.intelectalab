'use client';

import Button from '@/app/components/common/Button';
import { ErrorAlert } from '@/app/components/common/Alert';
import { useState, useEffect, useRef } from 'react';
import { useVocabulary } from '@/hooks/useVocabulary';
import { useAuth } from '@/hooks/useAuth';
import { Plus, UserPlus } from 'lucide-react';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import SignatureField, { saveSignature, type SignatureChange } from './SignatureField';
import Link from 'next/link';
import { ColorPicker } from '@/features/customers/components/TagChip';
import { CATEGORY_COLORS } from '@/features/services/services';

import type { ProfesionalesSchemas, ServiciosSchemas, ConfiguracionSchemas } from '@/types/panel';
const AGENDA_COLORS = ['#022340', ...CATEGORY_COLORS];

interface FutureAppointment {
  id: string;
  code: string;
  starts_at: string;
  customer: string | null;
  service: string | null;
  branch: string | null;
}

type Professional = ProfesionalesSchemas['Professional'];

interface TransferPreview {
  to: { id: string; display_name: string };
  moved: FutureAppointment[];
  blocked: (FutureAppointment & { reason: string })[];
}

const shortDate = (local: string) => `${local.slice(0, 10).split('-').reverse().join('/')} ${local.slice(11, 16)}`;

interface FormProfessionalProps {
  isOpen: boolean;
  onClose: () => void;
  initialData?: Professional | null;
  onSubmitSuccess: (credentials?: { email?: string; tempPassword?: string; notice?: string; invited?: boolean }) => void;
  deactivate?: boolean;
}

export default function FormProfessional({ isOpen, onClose, onSubmitSuccess, initialData, deactivate = false }: FormProfessionalProps) {
  const vocab = useVocabulary();
  const { user, hasModule, can } = useAuth();
  const usesCommission = hasModule('commissions') && can('commissions.rules');
  const usesLicense = Boolean(user?.tenant?.rules?.['professionals.license']);
  const [form, setForm] = useState({
    display_name: '',
    first_name: '',
    last_name: '',
    email: '',
    type_document_id: '',
    document_number: '',
    license_number: '',
    phone: '',
    commission_percent: '',
    goal_month: '',
    online_booking: true,
    status_id: '',
    specialties: [] as string[],
    color_code: AGENDA_COLORS[0],
    bio: '',
  });
  const [catalog, setCatalog] = useState<{ id: string; name: string; professional_ids: string[]; inactive: boolean }[]>([]);
  const [serviceIds, setServiceIds] = useState<string[]>([]);
  const [servicesTouched, setServicesTouched] = useState(false);
  const canPickServices = can('services.edit');

  const [typeDocuments, setTypeDocuments] = useState<any[]>([]);
  const [statuses, setStatuses] = useState<any[]>([]);
  const [specialtiesList, setSpecialtiesList] = useState<any[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [signature, setSignature] = useState<SignatureChange>(undefined);
  const [newSpecialty, setNewSpecialty] = useState('');
  const [addingSpecialty, setAddingSpecialty] = useState(false);
  const [future, setFuture] = useState<{ count: number; message: string; appointments: FutureAppointment[]; options: { id: string; display_name: string }[] } | null>(null);
  const [transferTo, setTransferTo] = useState('');
  const [transferPreview, setTransferPreview] = useState<TransferPreview | null>(null);
  const [previewing, setPreviewing] = useState(false);
  const futureRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (future) setTimeout(() => futureRef.current?.scrollIntoView({ block: 'center' }), 0);
  }, [future]);
  const [keepFuture, setKeepFuture] = useState(false);

  const addSpecialty = async () => {
    const name = newSpecialty.trim();
    if (!name) return;

    try {
      setAddingSpecialty(true);
      setError('');
      const res = await api.post<ConfiguracionSchemas['Specialty']>('/specialties', { name });
      const created = res.data;
      if (created?.id) {
        setSpecialtiesList((current) => [...current, created]);
        setForm((current) => ({ ...current, specialties: [...current.specialties, created.id] }));
        setNewSpecialty('');
      }
    } catch (err: any) {
      const first = Object.values(err?.response?.data?.errors ?? {})[0] as string[] | undefined;
      setError(first?.[0] || err?.response?.data?.message || 'No se pudo agregar la especialidad.');
    } finally {
      setAddingSpecialty(false);
    }
  };

  useEffect(() => {
    if (isOpen) {
      Promise.all([
        api.get<ConfiguracionSchemas['TypeDocument'][]>('/type-documents'),
        api.get<ConfiguracionSchemas['Status'][]>('/statuses', { params: { module: 'professionals' } }),
        api.get<ConfiguracionSchemas['Specialty'][]>('/specialties')
      ])
        .then(([docRes, statusRes, specRes]) => {
          setTypeDocuments(docRes.data);
          setStatuses(statusRes.data);
          setSpecialtiesList(specRes.data);
        })
        .catch(err => console.error('Error cargando catálogos', err));
    }
  }, [isOpen]);

  useEffect(() => { if (isOpen) { setError(''); setSignature(undefined); setFuture(null); setKeepFuture(false); setTransferTo(''); setTransferPreview(null); } }, [isOpen]);

  const chooseTransfer = async (to: string) => {
    setTransferTo(to);
    setTransferPreview(null);
    if (!to || !initialData) return;
    setKeepFuture(false);
    try {
      setPreviewing(true);
      const res = await api.get<TransferPreview>(`/professionals/${initialData.id}/transfer-preview`, { params: { to } });
      setTransferPreview(res.data);
    } catch (err: any) {
      setError(err?.response?.data?.message || 'No se pudo revisar qué citas se pueden pasar.');
    } finally {
      setPreviewing(false);
    }
  };

  useEffect(() => {
    if (!isOpen || !canPickServices) return;
    setServicesTouched(false);
    api.get<ServiciosSchemas['ServiceRow'][]>('/services')
      .then((res) => {
        const list = res.data.map((s) => ({ id: s.id, name: s.name, professional_ids: s.professional_ids, inactive: s.status?.slug === 'inactive' }));
        setCatalog(list.sort((a, b) => a.name.localeCompare(b.name)));
        setServiceIds(list.filter((s) => s.professional_ids.length === 0 || (initialData?.id ? s.professional_ids.includes(initialData.id) : false)).map((s) => s.id));
      })
      .catch(() => setCatalog([]));
  }, [isOpen, canPickServices, initialData?.id]);

  useEffect(() => {
    if (!isOpen || !deactivate || !initialData) return;
    const inactive = statuses.find((st) => st.slug === 'inactive');
    if (inactive) setForm((current) => ({ ...current, status_id: String(inactive.id) }));
  }, [isOpen, deactivate, initialData, statuses]);

  useEffect(() => {
    if (initialData) {
      setForm({
        display_name: initialData.display_name || '',
        first_name: initialData.user?.first_name || '',
        last_name: initialData.user?.last_name || '',
        email: initialData.user?.email || '',
        type_document_id: initialData.type_document_id || '',
        document_number: initialData.document_number || '',
        license_number: initialData.license_number || '',
        phone: initialData.phone || '',
        commission_percent: initialData.commission_percent === null || initialData.commission_percent === undefined ? '' : String(Number(initialData.commission_percent)),
        goal_month: initialData.goal_month === null || initialData.goal_month === undefined ? '' : String(Number(initialData.goal_month)),
        online_booking: initialData.online_booking !== false,
        status_id: initialData.status_id || '',
        specialties: initialData.specialties ? initialData.specialties.map((s: any) => s.id) : [],
        color_code: initialData.color_code || AGENDA_COLORS[0],
        bio: initialData.bio || '',
      });
    } else {
      setForm({
        display_name: '',
        first_name: '',
        last_name: '',
        email: '',
        type_document_id: '',
        document_number: '',
        license_number: '',
        phone: '',
        commission_percent: '',
        goal_month: '',
        online_booking: true,
        status_id: '',
        specialties: [],
        color_code: AGENDA_COLORS[0],
        bio: '',
      });
    }
  }, [initialData, isOpen]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setLoading(true);
      setError('');
      
      const payload = {
        display_name: form.display_name,
        first_name: form.first_name,
        last_name: form.last_name,
        email: form.email,
        type_document_id: form.type_document_id || null,
        document_number: form.document_number || null,
        ...(usesLicense ? { license_number: form.license_number || null } : {}),
        phone: form.phone || null,
        ...(usesCommission ? { commission_percent: form.commission_percent === '' ? null : Number(form.commission_percent), goal_month: form.goal_month === '' ? null : Number(form.goal_month) } : {}),
        ...(hasModule('booking') ? { online_booking: form.online_booking } : {}),
        status_id: form.status_id || null,
        specialties: form.specialties,
        color_code: form.color_code,
        bio: form.bio.trim() || null,
        ...(canPickServices && servicesTouched ? { service_ids: serviceIds } : {}),
        ...(future && transferTo ? { future_action: 'transfer', transfer_to: transferTo } : future && keepFuture ? { future_action: 'keep' } : {}),
      };

      if (initialData) {
        const res = await api.put<ProfesionalesSchemas['UpdatedProfessional']>(`/professionals/${initialData.id}`, payload);
        await saveSignature(initialData.id, signature);
        onClose();
        onSubmitSuccess(res.data?.notice ? { notice: res.data.notice } : undefined);
      } else {
        const res = await api.post<ProfesionalesSchemas['CreatedProfessional']>('/professionals', payload);
        const responseData = res.data;
        const createdId = responseData.professional.id;
        if (createdId) await saveSignature(createdId, signature);
        const tempPassword = responseData.temporary_password ?? undefined;
        const userEmail = responseData.professional.user?.email || form.email;
        onClose();
        
        onSubmitSuccess({ email: userEmail, tempPassword, invited: responseData.invited });
      }
    } catch (err: any) {
      if (err?.response?.data?.code === 'HAS_FUTURE') {
        setFuture({ count: err.response.data.future_count, message: err.response.data.message, appointments: err.response.data.appointments ?? [], options: err.response.data.transfer_options ?? [] });
        setKeepFuture(false);
        setTransferTo('');
        setTransferPreview(null);
        return;
      }
      console.error('Error al guardar profesional:', err);
      const first = Object.values(err?.response?.data?.errors ?? {})[0] as string[] | undefined;
      setError(first?.[0] || err?.response?.data?.message || 'No se pudo guardar.');
    } finally {
      setLoading(false);
    }
  };

  const isEditing = Boolean(initialData);

  return (
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title={isEditing ? `Editar ${vocab.pro}` : `${vocab.pick('pro', 'Nuevo', 'Nueva')} ${vocab.pro}`}
      subtitle={isEditing ? 'Actualiza sus datos' : 'Registra sus datos y crea su cuenta de acceso'}
      icon={<UserPlus size={20} />}
    >
      <div className="flex flex-col h-full justify-between">
        <form 
          id="professional-form" 
          onSubmit={handleSubmit} 
          className="space-y-4 overflow-y-auto flex-1 pr-1 pb-4"
        >
          <Select
            label="Tipo de Documento"
            placeholder="Seleccione..."
            value={form.type_document_id}
            onChange={(e) => setForm({ ...form, type_document_id: String(e.target.value) })}
            options={typeDocuments.map(doc => ({
              value: doc.id,
              label: doc.name,
            }))}
          />

          <div>
            <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Nro. de Documento</label>
            <input 
              type="text"
              placeholder="Ej. 45879632"
              className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800 font-mono"
              value={form.document_number}
              onChange={e => setForm({...form, document_number: e.target.value})}
            />
            <span className="text-[10px] text-slate-500 mt-1 block">Se usará como contraseña inicial.</span>
          </div>

          {usesLicense && (
            <div>
              <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Nro. de Colegiatura</label>
              <input
                type="text"
                placeholder="Ej. CMP-12345"
                className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800 font-mono"
                value={form.license_number}
                onChange={e => setForm({...form, license_number: e.target.value})}
              />
            </div>
          )}

          {usesCommission && (
            <div>
              <label htmlFor="pro-commission" className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Comisión por defecto (%)</label>
              <input
                id="pro-commission"
                inputMode="decimal"
                placeholder="Sin comisión"
                className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800"
                value={form.commission_percent}
                onChange={e => { const v = e.target.value.replace(',', '.').replace(/[^\d.]/g, '').slice(0, 6); setForm({...form, commission_percent: Number(v) > 100 ? '100' : v}); }}
              />
              <span className="text-[10px] text-slate-500 mt-1 block">Lo que gana por los servicios que atiende y que no tienen una regla de comisión. Las reglas están en Comisiones → Reglas.</span>
            </div>
          )}

          {usesCommission && (
            <div>
              <label htmlFor="pro-goal" className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Meta del mes</label>
              <input
                id="pro-goal"
                inputMode="decimal"
                placeholder="Sin meta"
                className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800"
                value={form.goal_month}
                onChange={e => setForm({...form, goal_month: e.target.value.replace(',', '.').replace(/[^\d.]/g, '').slice(0, 11)})}
              />
              <span className="text-[10px] text-slate-500 mt-1 block">Cuánto debería producir en el mes (servicios y productos que vende). Se ve con su avance en su página.</span>
            </div>
          )}

          {hasModule('booking') && (
            <div className="flex items-start gap-3" data-field="online_booking">
              <Switch checked={form.online_booking} onChange={(checked) => setForm({ ...form, online_booking: checked })} label="Aparece en la reserva en línea" />
              <span className="text-sm text-slate-700">
                Aparece en la reserva en línea
                <span className="block text-[10px] text-slate-500">Si lo apagas, los clientes no lo ven en la página de reservas ni en el portal. El personal sí puede agendarle.</span>
              </span>
            </div>
          )}

          <SignatureField
            professionalId={initialData?.id ?? null}
            hasSignature={Boolean(initialData?.signature_url)}
            change={signature}
            onChange={setSignature}
            onError={setError}
          />

          <div>
            <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Nombre Público / Visual *</label>
            <input 
              type="text" required
              placeholder="Ej. Dr. Carlos Pérez"
              className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800"
              value={form.display_name}
              onChange={e => setForm({...form, display_name: e.target.value})}
            />
          </div>

          <div>
            <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Nombres *</label>
            <input 
              type="text" required
              placeholder="Carlos Alberto"
              className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800"
              value={form.first_name}
              onChange={e => setForm({...form, first_name: e.target.value})}
            />
          </div>

          <div>
            <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Apellidos *</label>
            <input 
              type="text" required
              placeholder="Pérez Gómez"
              className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800"
              value={form.last_name}
              onChange={e => setForm({...form, last_name: e.target.value})}
            />
          </div>

          <div>
            <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Correo Electrónico (Acceso) *</label>
            <input 
              type="email" required
              placeholder="carlos.perez@clinica.com"
              className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800"
              value={form.email}
              onChange={e => setForm({...form, email: e.target.value})}
            />
          </div>

          <div>
            <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Teléfono / Celular</label>
            <input 
              type="text"
              placeholder="+51 999888777"
              className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800"
              value={form.phone}
              onChange={e => setForm({...form, phone: e.target.value})}
            />
          </div>

          <div data-field="color_code">
            <span className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Color en la agenda</span>
            <ColorPicker colors={AGENDA_COLORS} value={form.color_code} onChange={(color) => setForm({ ...form, color_code: color })} />
            <span className="text-[10px] text-slate-500 mt-1 block">Sus citas se pintan con este color en la agenda.</span>
          </div>

          <div>
            <label htmlFor="pro-bio" className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Presentación</label>
            <textarea
              id="pro-bio"
              rows={3}
              maxLength={1000}
              placeholder="Ej. Cosmetóloga con 10 años de experiencia en tratamientos faciales."
              className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800 resize-y"
              value={form.bio}
              onChange={(e) => setForm({ ...form, bio: e.target.value })}
            />
            <span className="text-[10px] text-slate-500 mt-1 block">Se muestra en la reserva en línea, junto a su nombre.</span>
          </div>

          {canPickServices && catalog.length > 0 && (
            <div data-field="service_ids">
              <span className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Servicios que realiza</span>
              <div className="border border-slate-200 rounded-lg p-3 max-h-48 overflow-y-auto space-y-1 bg-white">
                {catalog.filter((s) => !s.inactive || serviceIds.includes(s.id)).map((service) => (
                  <label key={service.id} className="flex items-center gap-2.5 cursor-pointer text-sm text-slate-700 hover:bg-slate-50 p-1.5 rounded transition-colors" data-pro-service={service.id}>
                    <input
                      type="checkbox"
                      checked={serviceIds.includes(service.id)}
                      onChange={(e) => { setServicesTouched(true); setServiceIds(e.target.checked ? [...serviceIds, service.id] : serviceIds.filter((id) => id !== service.id)); }}
                      className="rounded border-slate-300 text-brand-ink focus:ring-brand"
                    />
                    <span>{service.name}</span>
                    {service.inactive && <span className="text-xs text-amber-700">Inactivo</span>}
                  </label>
                ))}
              </div>
              <span className="text-[10px] text-slate-500 mt-1 block">Solo se le puede agendar lo que marques. Es lo mismo que «{vocab.pros} que lo hacen» en cada servicio.</span>
            </div>
          )}

          <div>
            <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">
              Especialidades (Puedes seleccionar varias)
            </label>
            <div className="border border-slate-200 rounded-lg p-3 max-h-48 overflow-y-auto space-y-2 bg-white">
              {specialtiesList.length === 0 ? (
                <p className="text-xs text-slate-500 italic">Aún no hay especialidades. Agrega la primera abajo.</p>
              ) : (
                specialtiesList.map(spec => {
                  const isSelected = form.specialties.includes(spec.id);
                  return (
                    <label 
                      key={spec.id} 
                      className="flex items-center gap-2.5 cursor-pointer text-sm text-slate-700 hover:bg-slate-50 p-1.5 rounded transition-colors"
                    >
                      <input 
                        type="checkbox"
                        checked={isSelected}
                        onChange={() => {
                          const updated = isSelected
                            ? form.specialties.filter(id => id !== spec.id)
                            : [...form.specialties, spec.id];
                          setForm({ ...form, specialties: updated });
                        }}
                        className="rounded border-slate-300 text-brand-ink focus:ring-brand"
                      />
                      <span>{spec.name}</span>
                    </label>
                  );
                })
              )}
            </div>
            <div className="flex items-center gap-2 mt-2" data-new-specialty>
              <input
                type="text"
                maxLength={150}
                aria-label="Nueva especialidad"
                placeholder="Nueva especialidad"
                className="flex-1 text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800"
                value={newSpecialty}
                onChange={(e) => setNewSpecialty(e.target.value)}
                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addSpecialty(); } }}
              />
              <button
                type="button"
                data-action="add-specialty"
                title="Agregar especialidad"
                aria-label="Agregar especialidad"
                disabled={addingSpecialty || !newSpecialty.trim()}
                onClick={addSpecialty}
                className="shrink-0 p-2.5 bg-brand text-white rounded-lg hover:bg-brand-hover shadow-sm transition-colors disabled:opacity-50"
              >
                <Plus size={18} className="stroke-[2.5]" />
              </button>
            </div>
          </div>

          <Select
            label="Estado"
            placeholder="Seleccione estado..."
            value={form.status_id || (initialData ? String(statuses.find((st) => st.slug === 'active')?.id ?? '') : '')}
            onChange={(e) => { setForm({ ...form, status_id: String(e.target.value) }); setFuture(null); setKeepFuture(false); setTransferTo(''); setTransferPreview(null); }}
            options={statuses.map(st => ({
              value: st.id,
              label: st.name,
            }))}
          />

          {future && (
            <div ref={futureRef} data-professional-future className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-3 space-y-2">
              <p className="font-semibold">{future.message}</p>
              <ul className="text-xs space-y-0.5">
                {future.appointments.slice(0, 10).map((a) => (
                  <li key={a.id}>
                    <span className="font-semibold">{a.code}</span> · {a.starts_at.slice(0, 10).split('-').reverse().join('/')} {a.starts_at.slice(11, 16)}
                    {a.customer ? ` · ${a.customer}` : ''}{a.service ? ` · ${a.service}` : ''}
                  </li>
                ))}
                {future.count > 10 && <li>y {future.count - 10} más</li>}
              </ul>
              {future.options.length > 0 && (
                <div data-transfer-future className="space-y-2 pt-1">
                  <Select
                    label="Pasar todas a…"
                    placeholder="Elige a quién"
                    value={transferTo}
                    onChange={(e) => chooseTransfer(String(e.target.value))}
                    options={future.options.map((p) => ({ value: p.id, label: p.display_name }))}
                  />
                  {previewing && <p className="text-xs text-slate-600">Revisando su agenda...</p>}
                  {transferPreview && (
                    <div data-transfer-preview className="text-xs space-y-1.5">
                      <p className="font-semibold text-emerald-700">
                        {transferPreview.moved.length === 0
                          ? `Ninguna cita se puede pasar a ${transferPreview.to.display_name}.`
                          : `Se ${transferPreview.moved.length === 1 ? 'pasa 1 cita' : `pasan ${transferPreview.moved.length} citas`} a ${transferPreview.to.display_name}.`}
                      </p>
                      {transferPreview.blocked.length > 0 && (
                        <>
                          <p className="font-semibold">No se {transferPreview.blocked.length === 1 ? 'puede pasar 1 cita' : `pueden pasar ${transferPreview.blocked.length} citas`}; seguirán a su nombre:</p>
                          <ul className="space-y-0.5" data-transfer-blocked>
                            {transferPreview.blocked.map((a) => (
                              <li key={a.id}><span className="font-semibold">{a.code}</span> · {shortDate(a.starts_at)}{a.customer ? ` · ${a.customer}` : ''}: {a.reason}</li>
                            ))}
                          </ul>
                        </>
                      )}
                      <p>Al guardar, se pasan las citas y queda inactivo.</p>
                    </div>
                  )}
                </div>
              )}
              <Link href="/appointments" className="inline-block text-xs font-semibold text-brand-ink underline">Ir a Citas para pasarlas una por una</Link>
              <label className="flex items-start gap-2.5 cursor-pointer">
                <input
                  type="checkbox"
                  data-keep-future
                  checked={keepFuture}
                  onChange={(e) => { setKeepFuture(e.target.checked); if (e.target.checked) { setTransferTo(''); setTransferPreview(null); } }}
                  className="mt-0.5 rounded border-amber-300 text-brand-ink focus:ring-brand"
                />
                <span className="text-xs">Desactivar igual. Las citas siguen agendadas a su nombre hasta que las pases a otra persona o las canceles.</span>
              </label>
            </div>
          )}

          <ErrorAlert message={error} />
        </form>

        <div className="pt-4 border-t border-slate-100 flex items-center justify-end gap-3 bg-white sticky bottom-0 py-3 mt-auto">
          <button 
            type="button" 
            onClick={onClose}
            className="px-4 py-2.5 text-sm font-medium border border-slate-200 rounded-lg text-slate-600 hover:bg-slate-50 transition-colors"
          >
            Cancelar
          </button>
          <Button 
            type="submit" 
            form="professional-form"
            disabled={loading} variant="classic"
          >
            {loading ? 'Guardando...' : (isEditing ? 'Guardar Cambios' : `Crear ${vocab.pro}`)}
          </Button>
        </div>
      </div>
    </FormDrawer>
  );
}