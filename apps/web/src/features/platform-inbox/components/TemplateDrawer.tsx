'use client';

import { useState } from 'react';
import { FileText } from 'lucide-react';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import Select from '@/app/components/common/Select';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { fillTemplate, type PlatformInboxOptions, type PlatformTemplate } from '../platformInbox';

interface TemplateDrawerProps {
  options: PlatformInboxOptions;
  name: string;
  busy: boolean;
  onClose: () => void;
  onSend: (template: { name: string; language: string; params: string[] }) => Promise<boolean>;
}

const keyOf = (t: PlatformTemplate) => `${t.name}|${t.language}`;

export default function TemplateDrawer({ options, name, busy, onClose, onSend }: TemplateDrawerProps) {
  const [key, setKey] = useState('');
  const [params, setParams] = useState<string[]>([]);
  const chosen = options.templates.find((t) => keyOf(t) === key);

  const choose = (value: string) => {
    const next = options.templates.find((t) => keyOf(t) === value);
    setKey(value);
    setParams(next ? Array.from({ length: next.params }, (_, index) => (index === 0 ? name.split(' ')[0] : '')) : []);
  };

  return (
    <FormDrawer isOpen onClose={onClose} title="Enviar una plantilla" subtitle="WhatsApp solo deja empezar una conversación con una plantilla aprobada por Meta" icon={<FileText size={18} />}>
      <form className="space-y-4" data-template-form onSubmit={(event) => { event.preventDefault(); if (chosen) onSend({ name: chosen.name, language: chosen.language, params: params.map((p) => p.trim()) }); }}>
        {options.templates.length === 0 ? (
          <p className="text-sm text-slate-600">{options.whatsapp ? 'Aún no hay plantillas aprobadas. Se crean en Meta y se traen desde Mensajería.' : 'El WhatsApp de la plataforma no está encendido. Se conecta desde Configuración.'}</p>
        ) : (
          <>
            <Select label="Plantilla" placeholder="Elige la plantilla" clearable={false} value={key} options={options.templates.map((t) => ({ value: keyOf(t), label: `${t.name} (${t.language})` }))} onChange={(e) => choose(String(e.target.value))} />
            {params.map((param, index) => (
              <div key={index}>
                <label className={labelClass} htmlFor={`template-${index}`}>Dato {index + 1}</label>
                <input id={`template-${index}`} required maxLength={300} className={inputClass} value={param} onChange={(e) => setParams(params.map((p, i) => (i === index ? e.target.value : p)))} />
              </div>
            ))}
            {chosen && (
              <div className="space-y-1">
                <span className="block text-xs font-semibold text-slate-600">Así le llega</span>
                <p className="whitespace-pre-line rounded-xl bg-slate-100 px-3.5 py-2.5 text-sm text-slate-800" data-template-preview>{fillTemplate(chosen.body, params)}</p>
              </div>
            )}
            <p className="text-xs text-slate-600">Meta cobra este mensaje a la plataforma.</p>
          </>
        )}
        <DrawerFooter look="modern" onCancel={onClose} saving={busy} savingLabel="Enviando..." disabled={!chosen} submitLabel={options.templates.length > 0 ? 'Enviar' : undefined} submitData={{ 'data-send-template': true }} />
      </form>
    </FormDrawer>
  );
}
