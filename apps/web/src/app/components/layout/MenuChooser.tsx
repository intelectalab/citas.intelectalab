'use client';

import { useEffect, useState } from 'react';
import { Check, ListChecks } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import { CHOOSE_MENU_EVENT, QUICK_MAX, SETTINGS_NAME, saveQuick, useMenu, type MenuItem } from './menu';

export default function MenuChooser() {
  const { groups, footer, daily, userId } = useMenu();
  const [open, setOpen] = useState(false);
  const [picked, setPicked] = useState<string[]>([]);
  const current = daily?.quick.map((item) => item.href) ?? [];
  const available = Boolean(daily);

  useEffect(() => {
    if (!available) return;
    const show = () => {
      setPicked(current);
      setOpen(true);
    };
    window.addEventListener(CHOOSE_MENU_EVENT, show);
    return () => window.removeEventListener(CHOOSE_MENU_EVENT, show);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [available, current.join('|')]);

  if (!daily) return null;

  const full = picked.length >= QUICK_MAX;
  const toggle = (href: string) => setPicked((prev) => (prev.includes(href) ? prev.filter((item) => item !== href) : [...prev, href]));
  const blocks: { title: string; items: MenuItem[] }[] = [
    ...groups.map(({ group, items }) => ({ title: group.groupName ?? 'Lo de siempre', items })),
    ...(footer.length > 0 ? [{ title: SETTINGS_NAME, items: footer }] : []),
  ];

  return (
    <FormDrawer isOpen={open} onClose={() => setOpen(false)} title="Elegir mi menú" subtitle="Marca lo que quieres arriba. Nada se quita: lo demás sigue en sus grupos." icon={<ListChecks size={18} />} allowWhenReadOnly>
      <form
        className="space-y-6"
        data-menu-chooser
        onSubmit={(event) => {
          event.preventDefault();
          saveQuick(userId, picked);
          setOpen(false);
        }}
      >
        <p className="text-sm text-slate-600" aria-live="polite">
          <strong className="text-brand-ink">{picked.length} de {QUICK_MAX}</strong> a la vista. {full ? 'Quita una para poder marcar otra.' : 'Lo demás sigue en sus grupos, más abajo.'}
        </p>

        {blocks.map((block) => (
          <fieldset key={block.title}>
            <legend className="text-sm font-semibold text-brand-ink mb-2">{block.title}</legend>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
              {block.items.map((item) => {
                const Icon = item.icon;
                const on = picked.includes(item.href);
                const locked = item.href === '/home' || (!on && full);
                return (
                  <button
                    key={item.href}
                    type="button"
                    role="checkbox"
                    aria-checked={on}
                    disabled={locked}
                    data-quick={item.href}
                    onClick={() => toggle(item.href)}
                    className={`flex items-center gap-2.5 px-3 py-2.5 rounded-xl border text-sm text-left transition-colors cursor-pointer disabled:cursor-not-allowed ${on ? 'border-brand bg-brand-tint text-brand-ink font-semibold' : 'border-slate-200 text-slate-700 hover:border-slate-300 disabled:text-slate-500'}`}
                  >
                    <span aria-hidden="true" className={`w-5 h-5 rounded-md border flex items-center justify-center shrink-0 ${on ? 'bg-brand border-brand text-white' : 'border-slate-300'}`}>{on && <Check size={14} />}</span>
                    <Icon size={16} className="shrink-0" />
                    <span className="min-w-0">{item.name}</span>
                  </button>
                );
              })}
            </div>
          </fieldset>
        ))}

        <DrawerFooter onCancel={() => setOpen(false)} submitLabel="Guardar mi menú">
          {daily.chosen && (
            <button type="button" data-menu-reset onClick={() => { saveQuick(userId, null); setOpen(false); }} className="px-2 py-2.5 text-sm font-semibold text-brand-accent hover:text-brand-ink cursor-pointer">
              Volver a lo sugerido
            </button>
          )}
        </DrawerFooter>
      </form>
    </FormDrawer>
  );
}
