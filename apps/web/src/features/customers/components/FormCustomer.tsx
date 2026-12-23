'use client';

import { useState, useEffect, useRef } from 'react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { api } from '@/lib/axios';
import { useVocabulary } from '@/hooks/useVocabulary';
import { useAuth } from '@/hooks/useAuth';
import CustomerDependents, { type CustomerDependent } from './CustomerDependents';
import { User, ChevronDown } from 'lucide-react';
import Select from '@/app/components/common/Select';
import DateField from '@/app/components/common/DateField';
import { AUTO_STAGE, stageOf, type BoardInfo } from '../board';
import { ErrorAlert } from '@/app/components/common/Alert';
import { apiError } from '@/features/appointments/appointments';
import type { SedesSchemas, ConfiguracionSchemas } from '@/types/panel';

interface FormCustomerProps {
  isOpen: boolean;
  onClose: () => void;
  initialData?: any | null;
  onSubmitSuccess: (customer?: any) => void;
}

export default function FormCustomer({ isOpen, onClose, initialData, onSubmitSuccess }: FormCustomerProps) {
  const vocab = useVocabulary();
  const clientLower = vocab.client.toLowerCase();
  const { user, can } = useAuth();
  const seesHealth = can('records.view|records.edit|records.all');
  const usesDependents = Boolean(user?.tenant?.dependents?.enabled);
  const clinical = Boolean(user?.tenant?.rules?.['customers.clinical_fields']);
  const [pendingDependents, setPendingDependents] = useState<CustomerDependent[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [board, setBoard] = useState<BoardInfo | null>(null);
  const [documentTypes, setDocumentTypes] = useState<any[]>([]);
  const [branches, setBranches] = useState<{ id: string; name: string }[]>([]);
  const [professionals, setProfessionals] = useState<{ id: string; display_name: string }[]>([]);
  const [heardFrom, setHeardFrom] = useState<{ ready: boolean; options: string[] }>({ ready: false, options: [] });
  const [activeAccordion, setActiveAccordion] = useState<number | string>(1);
  const sectionRefs = useRef<{ [key: string]: HTMLDivElement | null }>({});

  const [form, setForm] = useState({
    code: '',
    first_name: '',
    last_name: '',
    birth_date: '',
    biological_sex: '',
    blood_type: '',
    type_document_id: '',
    document_number: '',
    email: '',
    phone: '',
    emergency_contact_name: '',
    emergency_contact_phone: '',
    address: '',
    district: '',
    department: '',
    postal_code: '',
    medical_notes: '',
    pipeline_stage_id: AUTO_STAGE,
    home_branch_id: '',
    preferred_professional_id: '',
    alert: '',
    heard_from: '',
  });

  const sections = [
    { id: 1, title: '1. Información Personal' },
    { id: 2, title: '2. Identificación' },
    { id: 3, title: '3. Contacto y Ubicación' },
    { id: 4, title: '4. Alerta, preferencias y observaciones' },
    ...(usesDependents ? [{ id: 5, title: `5. ${vocab.dependents}` }] : []),
  ];

  const bloodTypes = ['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'];

  useEffect(() => {
    if (initialData) {
      setForm({
        code: initialData.code || '',
        first_name: initialData.first_name || '',
        last_name: initialData.last_name || '',
        birth_date: initialData.birth_date ? initialData.birth_date.split('T')[0] : '',
        biological_sex: initialData.biological_sex || '',
        blood_type: initialData.blood_type || '',
        type_document_id: initialData.type_document_id || '',
        document_number: initialData.document_number || '',
        email: initialData.email || '',
        phone: initialData.phone || '',
        emergency_contact_name: initialData.emergency_contact_name || '',
        emergency_contact_phone: initialData.emergency_contact_phone || '',
        address: initialData.address || '',
        district: initialData.district || '',
        department: initialData.department || '',
        postal_code: initialData.postal_code || '',
        medical_notes: initialData.medical_notes || '',
        pipeline_stage_id: initialData.stage_manual_at && initialData.pipeline_stage_id ? initialData.pipeline_stage_id : AUTO_STAGE,
        home_branch_id: initialData.home_branch_id || '',
        preferred_professional_id: initialData.preferred_professional_id || '',
        alert: initialData.alert || '',
        heard_from: initialData.heard_from || '',
      });
    } else {
      setForm({
        code: '',
        first_name: '',
        last_name: '',
        birth_date: '',
        biological_sex: '',
        blood_type: '',
        type_document_id: '',
        document_number: '',
        email: '',
        phone: '',
        emergency_contact_name: '',
        emergency_contact_phone: '',
        address: '',
        district: '',
        department: '',
        postal_code: '',
        medical_notes: '',
        pipeline_stage_id: AUTO_STAGE,
        home_branch_id: '',
        preferred_professional_id: '',
        alert: '',
        heard_from: '',
      });
    }
    setPendingDependents([]);
  }, [initialData, isOpen]);

  useEffect(() => {
    if (isOpen) {
      api.get('/customer-board')
        .then(res => setBoard(res.data?.ready ? res.data : null))
        .catch(() => setBoard(null));

      api.get<SedesSchemas['BranchList']>('/branches')
        .then((res) => {
          const list = res.data.branches;
          setBranches(list.filter((b) => b.status !== 'inactive').map((b) => ({ id: b.id, name: b.name })));
        })
        .catch(() => setBranches([]));

      api.get('/professionals')
        .then((res) => setProfessionals((Array.isArray(res.data) ? res.data : res.data?.data ?? []).map((p: { id: string; display_name: string }) => ({ id: p.id, display_name: p.display_name }))))
        .catch(() => setProfessionals([]));

      api.get('/customers/heard-from')
        .then((res) => setHeardFrom({ ready: Boolean(res.data?.ready), options: res.data?.options ?? [] }))
        .catch(() => setHeardFrom({ ready: false, options: [] }));

      api.get<ConfiguracionSchemas['TypeDocument'][]>('/type-documents')
        .then(res => {
          setDocumentTypes(res.data);
          if (!form.type_document_id && res.data.length > 0) {
            setForm(prev => ({ ...prev, type_document_id: res.data[0].id }));
          }
        })
        .catch(err => console.error('Error cargando tipos de documento:', err));
    }
  }, [isOpen]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      setLoading(true);
      setError('');
      if (initialData?.id) {
        await api.put(`/customers/${initialData.id}`, form);
        onSubmitSuccess();
      } else {
        const res = await api.post('/customers', usesDependents ? { ...form, dependents: pendingDependents } : form);
        onSubmitSuccess(res.data?.customer);
      }
      onClose();
    } catch (error) {
      setError(apiError(error, `No se pudo guardar. Revisa los datos e inténtalo de nuevo.`));
    } finally {
      setLoading(false);
    }
  };

  const isEditing = Boolean(initialData?.id);

  return (
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title={isEditing ? `Editar ${vocab.client.toLowerCase()}` : `${vocab.pick('client', 'Nuevo', 'Nueva')} ${vocab.client.toLowerCase()}`}
      subtitle={`Complete la información personal y de contacto del ${clientLower}.`}
      icon={<User size={20} />}
    >
      <form onSubmit={handleSubmit} className="flex flex-col h-full justify-between">
        <div className="divide-y divide-slate-200 pb-24 overflow-y-auto px-1">
          {sections.map((sec) => {
            const isOpenSection = activeAccordion === sec.id;

            return (
              <div
                key={sec.id}
                ref={(el) => {
                  sectionRefs.current[sec.id] = el;
                }}
                className="bg-white transition-all duration-300"
              >
                <button
                  type="button"
                  onClick={() => setActiveAccordion(isOpenSection ? 0 : sec.id)}
                  className="w-full flex items-center justify-between py-4 px-2 bg-white hover:bg-slate-50/85 transition-colors text-left"
                >
                  <span className="text-xs font-bold uppercase tracking-wider text-slate-800">{sec.title}</span>
                  <div className={`p-1 rounded-full bg-slate-100 text-slate-600 transition-transform duration-200 ${isOpenSection ? 'rotate-180' : ''}`}>
                    <ChevronDown size={14} />
                  </div>
                </button>

                <div
                  className={`grid transition-all duration-300 ease-in-out overflow-hidden ${
                    isOpenSection ? 'grid-rows-[1fr] opacity-100 pb-6 pt-2 px-2' : 'grid-rows-[0fr] opacity-0'
                  }`}
                >
                  <div className="overflow-hidden space-y-4">
                    {sec.id === 1 && (
                      <div className="space-y-4">
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Código Interno</label>
                          <input
                            type="text"
                            value={form.code}
                            onChange={(e) => setForm({ ...form, code: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder="Ej. CLI-0001"
                          />
                        </div>
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Nombres *</label>
                          <input
                            type="text"
                            required
                            value={form.first_name}
                            onChange={(e) => setForm({ ...form, first_name: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder="Ej. Juliana"
                          />
                        </div>
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Apellidos *</label>
                          <input
                            type="text"
                            required
                            value={form.last_name}
                            onChange={(e) => setForm({ ...form, last_name: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder="Ej. Díaz"
                          />
                        </div>
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">F. Nacimiento</label>
                          <DateField
                            ariaLabel="Fecha de nacimiento"
                            max={new Date().toLocaleDateString('en-CA')}
                            value={form.birth_date ?? ''}
                            onChange={(value) => setForm({ ...form, birth_date: value })}
                          />
                        </div>
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">{clinical ? 'Sexo Biológico' : 'Sexo'}</label>
                          <Select
                            ariaLabel="Sexo"
                            placeholder="Sin indicar"
                            value={form.biological_sex}
                            onChange={(e) => setForm({ ...form, biological_sex: String(e.target.value) })}
                            options={[{ value: 'M', label: 'Masculino' }, { value: 'F', label: 'Femenino' }]}
                          />
                        </div>
                        {clinical && seesHealth && (
                        <div data-field="blood-type">
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Tipo de Sangre</label>
                          <Select
                            ariaLabel="Tipo de sangre"
                            placeholder="Seleccione tipo..."
                            value={form.blood_type}
                            onChange={(e) => setForm({ ...form, blood_type: String(e.target.value) })}
                            options={bloodTypes.map((bt) => ({ value: bt, label: bt }))}
                          />
                        </div>
                        )}
                      </div>
                    )}

                    {sec.id === 2 && (
                      <div className="space-y-4">
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Tipo de Documento</label>
                          <Select
                            ariaLabel="Tipo de documento"
                            placeholder="Seleccione documento..."
                            value={form.type_document_id}
                            onChange={(e) => setForm({ ...form, type_document_id: String(e.target.value) })}
                            options={documentTypes.map((dt) => ({ value: dt.id, label: dt.name || dt.display_name }))}
                          />
                        </div>
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">N° de Documento</label>
                          <input
                            type="text"
                            value={form.document_number}
                            onChange={(e) => setForm({ ...form, document_number: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder="Número de documento..."
                          />
                        </div>
                      </div>
                    )}

                    {sec.id === 3 && (
                      <div className="space-y-4">
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Correo Electrónico</label>
                          <input
                            type="email"
                            value={form.email}
                            onChange={(e) => setForm({ ...form, email: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder="correo@ejemplo.com"
                          />
                          <p className="text-xs text-slate-500 mt-1.5" data-hint="portal">
                            Con su correo y su número de documento podrá ingresar a su portal: la primera vez, su contraseña es su número de documento.
                          </p>
                        </div>
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Celular</label>
                          <input
                            type="tel"
                            data-field="phone"
                            value={form.phone}
                            onChange={(e) => setForm({ ...form, phone: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder="987 654 321"
                          />
                          <p className="text-xs text-slate-500 mt-1.5">Escríbelo con o sin +51: se guarda con el código del país y se muestra ordenado.</p>
                        </div>
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Dirección</label>
                          <input
                            type="text"
                            value={form.address}
                            onChange={(e) => setForm({ ...form, address: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder="Av. Principal 123"
                          />
                        </div>
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Distrito</label>
                          <input
                            type="text"
                            value={form.district}
                            onChange={(e) => setForm({ ...form, district: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder="Distrito"
                          />
                        </div>
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Departamento</label>
                          <input
                            type="text"
                            value={form.department}
                            onChange={(e) => setForm({ ...form, department: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder="Departamento"
                          />
                        </div>
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Nombre de Contacto de Emergencia</label>
                          <input
                            type="text"
                            value={form.emergency_contact_name}
                            onChange={(e) => setForm({ ...form, emergency_contact_name: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder="Nombre del contacto"
                          />
                        </div>
                        <div>
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Teléfono de Contacto de Emergencia</label>
                          <input
                            type="text"
                            value={form.emergency_contact_phone}
                            onChange={(e) => setForm({ ...form, emergency_contact_phone: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder="+51 ..."
                          />
                        </div>
                      </div>
                    )}

                    {sec.id === 4 && (
                      <div className="space-y-4">
                        <div data-field="alert">
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Alerta</label>
                          <input
                            type="text"
                            maxLength={160}
                            value={form.alert}
                            onChange={(e) => setForm({ ...form, alert: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder={clinical ? 'Ej. Alérgica a la penicilina' : 'Ej. Prefiere que la llamen antes de su cita'}
                          />
                          <p className="text-xs text-slate-500 mt-1.5">Un aviso corto que el equipo ve en su página y al agendarle.</p>
                        </div>
                        <div data-field="home-branch">
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Sede habitual</label>
                          <Select
                            ariaLabel="Sede habitual"
                            placeholder="Sin sede habitual"
                            value={form.home_branch_id}
                            onChange={(e) => setForm({ ...form, home_branch_id: String(e.target.value) })}
                            options={branches.map((b) => ({ value: b.id, label: b.name }))}
                          />
                        </div>
                        {heardFrom.ready && (
                        <div data-field="heard-from">
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Cómo nos conoció</label>
                          <Select
                            ariaLabel="Cómo nos conoció"
                            placeholder="Sin dato"
                            value={form.heard_from}
                            onChange={(e) => setForm({ ...form, heard_from: String(e.target.value) })}
                            options={[...heardFrom.options, ...(form.heard_from && !heardFrom.options.includes(form.heard_from) ? [form.heard_from] : [])].map((o) => ({ value: o, label: o }))}
                          />
                          <p className="text-xs text-slate-500 mt-1.5">Opcional. La lista se cambia en Configuración, Reglas del negocio.</p>
                        </div>
                        )}
                        <div data-field="preferred-professional">
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">{vocab.pro} preferido</label>
                          <Select
                            ariaLabel={`${vocab.pro} preferido`}
                            placeholder="Sin preferencia"
                            value={form.preferred_professional_id}
                            onChange={(e) => setForm({ ...form, preferred_professional_id: String(e.target.value) })}
                            options={professionals.map((p) => ({ value: p.id, label: p.display_name }))}
                          />
                        </div>
                        {(seesHealth || !clinical) && (
                        <div data-field="medical-notes">
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">{clinical ? 'Antecedentes y observaciones' : 'Observaciones'}</label>
                          <textarea
                            rows={3}
                            value={form.medical_notes}
                            onChange={(e) => setForm({ ...form, medical_notes: e.target.value })}
                            className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                            placeholder={clinical ? 'Alergias, antecedentes y otros datos relevantes...' : 'Preferencias o datos a tener en cuenta...'}
                          />
                        </div>
                        )}
                        {board && (
                        <div data-field="stage">
                          <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">Etapa en el tablero</label>
                          <Select
                            ariaLabel="Etapa en el tablero"
                            clearable={false}
                            value={board.stages.some((stage) => stage.id === form.pipeline_stage_id) ? form.pipeline_stage_id : AUTO_STAGE}
                            onChange={(e) => setForm({ ...form, pipeline_stage_id: String(e.target.value) })}
                            options={[
                              { value: AUTO_STAGE, label: initialData?.pipeline_stage_id && !initialData.stage_manual_at ? `Que se ubique solo (hoy: ${stageOf(board, initialData.pipeline_stage_id)?.name ?? ''})` : 'Que se ubique solo según sus citas' },
                              ...board.stages.map((stage) => ({ value: stage.id, label: stage.name })),
                            ]}
                          />
                          <p className="text-xs text-slate-500 mt-1.5">Es la columna donde aparece en el tablero de {vocab.clients.toLowerCase()}. Si eliges una a mano, se queda ahí hasta su próxima cita. Cada cambio queda en su página.</p>
                        </div>
                        )}
                      </div>
                    )}

                    {sec.id === 5 && isOpen && (
                      <CustomerDependents
                        customerId={initialData?.id ?? null}
                        onPendingChange={setPendingDependents}
                      />
                    )}
                  </div>
                </div>
              </div>
            );
          })}
        </div>

        <div className="absolute bottom-0 left-0 right-0 bg-white border-t border-slate-200 p-4 space-y-3 z-10">
          <ErrorAlert message={error} />
          <div className="flex items-center justify-end gap-3">
          <button
            type="button"
            onClick={onClose}
            className="px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-slate-600 bg-slate-100 hover:bg-slate-200 rounded-lg transition-colors"
          >
            Cancelar
          </button>
          <button
            type="submit"
            disabled={loading}
            className="px-5 py-2.5 text-xs font-semibold uppercase tracking-wider text-white bg-brand hover:bg-brand/90 rounded-lg transition-colors shadow-sm disabled:opacity-50"
          >
            {loading ? 'Guardando...' : isEditing ? `Actualizar ${clientLower}` : `Crear ${clientLower}`}
          </button>
          </div>
        </div>
      </form>
    </FormDrawer>
  );
}