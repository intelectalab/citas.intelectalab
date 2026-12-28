'use client';

import { useEffect, useState } from 'react';
import { ArrowDown, ArrowUp, Plus, Settings2 } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import Select from '@/app/components/common/Select';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import ColorField from '@/features/personalization/components/ColorField';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import type { InboxSettings } from '../messages';
import { ruleText, shortcutOf, type RuleDraft } from '../inbox';
import CategoryTag from './CategoryTag';
import InboxLinks from './InboxLinks';

interface InboxSettingsDrawerProps {
  isOpen: boolean;
  settings: InboxSettings;
  endpoint?: string;
  shareHint?: string;
  onClose: () => void;
  onSaved: (settings: InboxSettings) => void;
}

type CategoryDraft = { id: string; name: string; color: string; is_complaint: boolean };

const NOBODY = 'nobody';
const removeClass = 'shrink-0 rounded px-1.5 py-1 text-sm font-medium text-brand-ink underline underline-offset-2 hover:text-brand-accent';
const addClass = 'inline-flex w-full items-center justify-center gap-1.5 rounded-xl border border-slate-300 px-4 py-2.5 text-sm font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50';
const titleClass = 'text-base font-bold text-brand-ink';

export default function InboxSettingsDrawer({ isOpen, settings, endpoint = '/inbox/settings', shareHint = 'Reciben quienes pueden responder mensajes, están activos y tienen turno hoy en la sede. Quien pide una persona también entra al reparto.', onClose, onSaved }: InboxSettingsDrawerProps) {
  const [categories, setCategories] = useState<CategoryDraft[]>([]);
  const [replies, setReplies] = useState<InboxSettings['quick_replies']>([]);
  const [rules, setRules] = useState<RuleDraft[]>([]);
  const [share, setShare] = useState<InboxSettings['share']>('none');
  const [editing, setEditing] = useState<string | null>(null);
  const [name, setName] = useState('');
  const [quick, setQuick] = useState({ shortcut: '', body: '' });
  const [when, setWhen] = useState('');
  const [who, setWho] = useState('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!isOpen) return;
    setCategories(settings.categories.map((c) => ({ ...c })));
    setReplies(settings.quick_replies.map((r) => ({ ...r })));
    setRules(settings.rules.map((r) => ({ ...r })));
    setShare(settings.share);
    setEditing(null);
    setName('');
    setQuick({ shortcut: '', body: '' });
    setWhen('');
    setWho('');
    setError('');
  }, [isOpen, settings]);

  const same = (a: string, b: string) => a.trim().toLowerCase() === b.trim().toLowerCase();

  const addCategory = () => {
    const text = name.trim();
    if (!text) return;
    if (categories.some((c) => same(c.name, text))) return setError('Ya tienes una categoría con ese nombre.');
    const free = settings.colors.find((color) => !categories.some((c) => c.color.toUpperCase() === color.toUpperCase())) ?? settings.colors.at(-1)!;
    setError('');
    setCategories([...categories, { id: `nueva-${Date.now()}`, name: text, color: free, is_complaint: false }]);
    setName('');
  };

  const removeCategory = (id: string) => {
    setCategories(categories.filter((c) => c.id !== id));
    setRules(rules.filter((r) => !(r.match_field === 'category' && r.match_value === id)));
  };

  const editCategory = (id: string, changes: Partial<CategoryDraft>) => setCategories(categories.map((c) => (c.id === id ? { ...c, ...changes } : c)));

  const addQuick = () => {
    const shortcut = shortcutOf(quick.shortcut);
    const body = quick.body.trim();
    if (!shortcut || !body) return setError('Escribe el atajo y el texto de la respuesta.');
    if (replies.some((r) => r.shortcut === shortcut)) return setError(`Ya tienes una respuesta con el atajo /${shortcut}.`);
    setError('');
    setReplies([...replies, { shortcut, body }]);
    setQuick({ shortcut: '', body: '' });
  };

  const addRule = () => {
    const at = when.indexOf(':');
    if (at < 0 || !who) return setError('Elige la condición y quién la atiende.');
    const rule = { match_field: when.slice(0, at) as RuleDraft['match_field'], match_value: when.slice(at + 1), assign_to: who === NOBODY ? null : who };
    if (rules.some((r) => r.match_field === rule.match_field && r.match_value === rule.match_value)) return setError('Ya tienes una regla para esa condición: quítala antes de poner otra.');
    setError('');
    setRules([...rules, rule]);
    setWhen('');
    setWho('');
  };

  const move = (index: number, by: number) => {
    const next = [...rules];
    [next[index], next[index + by]] = [next[index + by], next[index]];
    setRules(next);
  };

  const save = async (event: React.FormEvent) => {
    event.preventDefault();
    if (name.trim()) return setError('Toca «Agregar» para sumar la categoría que escribiste, o borra el nombre.');
    if (quick.shortcut.trim() || quick.body.trim()) return setError('Toca «Agregar respuesta» para sumar la que escribiste, o bórrala.');
    if (when && who) return setError('Toca «Agregar regla» para sumar la que elegiste, o quítala.');
    try {
      setSaving(true);
      setError('');
      const res = await api.put<InboxSettings>(endpoint, { categories: categories.map(({ id, name: text, color }) => ({ id, name: text, color })), quick_replies: replies, rules, share });
      onSaved(res.data);
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar.'));
    } finally {
      setSaving(false);
    }
  };

  const conditions = [
    ...settings.sources.map((s) => ({ value: `source:${s.value}`, label: `Viene de: ${s.label}`, group: 'De dónde viene' })),
    ...categories.map((c) => ({ value: `category:${c.id}`, label: `Es: ${c.name}`, group: 'Categoría' })),
    ...settings.channels.map((c) => ({ value: `channel:${c.value}`, label: `Escribe por: ${c.label}`, group: 'Canal' })),
  ];

  return (
    <FormDrawer isOpen={isOpen} onClose={onClose} title="Categorías y reparto" subtitle="Cómo se ordenan las conversaciones y quién las recibe" icon={<Settings2 size={18} />}>
      <form onSubmit={save} className="space-y-8" data-inbox-settings>
        <section className="space-y-3">
          <h2 className={titleClass}>Categorías</h2>
          <p className="text-sm text-slate-600">Toca una categoría para cambiarle el nombre o el color. «Quitar» no borra las conversaciones que ya la tienen.</p>
          <ul className="divide-y divide-slate-200">
            {categories.map((category) => (
              <li key={category.id} className="py-3" data-category-row={category.name}>
                <div className="flex items-center justify-between gap-3">
                  <button type="button" aria-expanded={editing === category.id} aria-label={`Cambiar ${category.name}`} onClick={() => setEditing(editing === category.id ? null : category.id)} className="min-w-0 rounded-md"><CategoryTag category={{ name: category.name || 'Sin nombre', color: category.color }} /></button>
                  <button type="button" aria-label={`Quitar ${category.name}`} onClick={() => removeCategory(category.id)} className={removeClass}>Quitar</button>
                </div>
                {category.is_complaint && <p className="mt-1 text-xs text-slate-600">La IA nunca responde estas conversaciones: siempre pasan a una persona.</p>}
                {editing === category.id && (
                  <div className="mt-3 space-y-3 rounded-xl border border-slate-200 p-3">
                    <div>
                      <label className={labelClass} htmlFor={`category-${category.id}`}>Nombre</label>
                      <input id={`category-${category.id}`} type="text" required maxLength={40} className={inputClass} value={category.name} onChange={(e) => editCategory(category.id, { name: e.target.value })} />
                    </div>
                    <ColorField id={`category-${category.id}`} label="Color" hint="El texto se pone claro u oscuro para que se lea." value={category.color} original={category.color} presets={settings.colors} onChange={(color) => { if (color) editCategory(category.id, { color }); }} />
                  </div>
                )}
              </li>
            ))}
          </ul>
          {categories.length === 0 && <p className="text-sm text-slate-600">No tienes categorías.</p>}
          {categories.length < settings.limits.categories && (
            <div>
              <label className={labelClass} htmlFor="new-category">Nueva categoría</label>
              <div className="flex gap-2">
                <input id="new-category" type="text" maxLength={40} className={`${inputClass} min-w-0`} value={name} onChange={(e) => setName(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addCategory(); } }} />
                <button type="button" data-add-category onClick={addCategory} disabled={!name.trim()} className="shrink-0 rounded-xl border border-slate-300 px-4 text-sm font-semibold text-brand-ink hover:bg-slate-50 disabled:opacity-50">Agregar</button>
              </div>
            </div>
          )}
        </section>

        <section className="space-y-3">
          <h2 className={titleClass}>Quién recibe</h2>
          {rules.length > 1 && <p className="text-sm text-slate-600">Se usa la primera regla que se cumple, de arriba hacia abajo.</p>}
          <ul className="divide-y divide-slate-200">
            {rules.map((rule, index) => {
              const text = ruleText(rule, settings, categories);
              return (
                <li key={`${rule.match_field}:${rule.match_value}`} className="flex items-center justify-between gap-2 py-3" data-rule={index}>
                  <p className="min-w-0 text-sm text-slate-700">{text.when} <strong className="font-semibold text-slate-900">{text.value}</strong>, {text.who ? <>lo atiende <strong className="font-semibold text-slate-900">{text.who}</strong></> : 'queda sin responsable'}</p>
                  <div className="flex shrink-0 items-center">
                    {rules.length > 1 && (
                      <>
                        <button type="button" aria-label="Subir la regla" disabled={index === 0} onClick={() => move(index, -1)} className="rounded p-1.5 text-slate-600 hover:bg-slate-100 disabled:opacity-40"><ArrowUp size={15} /></button>
                        <button type="button" aria-label="Bajar la regla" disabled={index === rules.length - 1} onClick={() => move(index, 1)} className="rounded p-1.5 text-slate-600 hover:bg-slate-100 disabled:opacity-40"><ArrowDown size={15} /></button>
                      </>
                    )}
                    <button type="button" aria-label={`Quitar la regla de ${text.value}`} onClick={() => setRules(rules.filter((_, i) => i !== index))} className={removeClass}>Quitar</button>
                  </div>
                </li>
              );
            })}
          </ul>
          {rules.length < settings.limits.rules && (
            <div className="space-y-3">
              <div className="grid gap-3 sm:grid-cols-2">
                <Select label="Si" placeholder="Elige" value={when} options={conditions} onChange={(e) => setWhen(String(e.target.value))} />
                <Select label="Lo atiende" placeholder="Elige" value={who} options={[...settings.team.map((p) => ({ value: p.id, label: p.name })), { value: NOBODY, label: 'Nadie: queda sin responsable' }]} onChange={(e) => setWho(String(e.target.value))} />
              </div>
              <button type="button" data-add-rule onClick={addRule} disabled={!when || !who} className={addClass}><Plus size={15} /> Agregar regla</button>
            </div>
          )}
          <Select label="Para el resto" clearable={false} value={share} options={settings.shares} onChange={(e) => setShare(e.target.value as InboxSettings['share'])} />
          {share !== 'none' && <p className="text-xs text-slate-600">{shareHint}</p>}
        </section>

        <section className="space-y-3">
          <h2 className={titleClass}>Respuestas rápidas</h2>
          <p className="text-sm text-slate-600">Al responder, escribe / y elige una.</p>
          <ul className="divide-y divide-slate-200">
            {replies.map((reply, index) => (
              <li key={reply.shortcut} className="space-y-2 py-3" data-quick-row={reply.shortcut}>
                <div className="flex items-center justify-between gap-3">
                  <span className="text-sm font-semibold text-slate-900">/{reply.shortcut}</span>
                  <button type="button" aria-label={`Quitar /${reply.shortcut}`} onClick={() => setReplies(replies.filter((_, i) => i !== index))} className={removeClass}>Quitar</button>
                </div>
                <textarea aria-label={`Texto de /${reply.shortcut}`} required rows={2} maxLength={1000} className={inputClass} value={reply.body} onChange={(e) => setReplies(replies.map((r, i) => (i === index ? { ...r, body: e.target.value } : r)))} />
              </li>
            ))}
          </ul>
          {replies.length < settings.limits.quick_replies && (
            <div className="space-y-3">
              <div>
                <label className={labelClass} htmlFor="quick-shortcut">Atajo</label>
                <input id="quick-shortcut" type="text" maxLength={30} placeholder="Ej.: horario" className={inputClass} value={quick.shortcut} onChange={(e) => setQuick({ ...quick, shortcut: e.target.value })} onBlur={() => setQuick((current) => ({ ...current, shortcut: shortcutOf(current.shortcut) }))} />
              </div>
              <div>
                <label className={labelClass} htmlFor="quick-body">Texto</label>
                <textarea id="quick-body" rows={2} maxLength={1000} placeholder="Ej.: Atendemos de lunes a sábado de 9:00 a 19:00." className={inputClass} value={quick.body} onChange={(e) => setQuick({ ...quick, body: e.target.value })} />
              </div>
              <button type="button" data-add-quick onClick={addQuick} disabled={!quick.shortcut.trim() || !quick.body.trim()} className={addClass}><Plus size={15} /> Agregar respuesta</button>
            </div>
          )}
        </section>

        {(settings.links.microsite || settings.links.qr || endpoint === '/inbox/settings') && (
          <section className="space-y-3">
            <h2 className={titleClass}>Tu enlace y tu código QR</h2>
            <InboxLinks links={settings.links} />
          </section>
        )}

        <div className="sticky -bottom-4 -mb-4 space-y-2 bg-white pb-4 sm:-bottom-6 sm:-mb-6 sm:pb-6">
          <ErrorAlert message={error} />
          <DrawerFooter look="modern" onCancel={onClose} saving={saving} submitLabel="Guardar" submitData={{ 'data-save-inbox': true }} />
        </div>
      </form>
    </FormDrawer>
  );
}
