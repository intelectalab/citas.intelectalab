'use client';

import React, { useId, useState, useRef } from 'react';
import { ChevronDown, Plus } from 'lucide-react';
import Floating from './Floating';

export interface Option {
  label: string;
  value: string | number;
  group?: string;
}

interface SelectProps {
  label?: string;
  options: Option[];
  placeholder?: string;
  icon?: React.ReactNode;
  value: string | number;
  onChange: (e: { target: { value: string | number } }) => void;
  required?: boolean;
  error?: string;
  clearable?: boolean;
  disabled?: boolean;
  variant?: 'field' | 'chip';
  onAdd?: () => void;
  addLabel?: string;
  ariaLabel?: string;
  align?: 'left' | 'right';
}

const SEARCH_FROM = 8;

function normalize(text: string): string {
  return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
}

export default function Select({
  label,
  options,
  placeholder = 'Seleccione una opción...',
  icon,
  value,
  onChange,
  required = false,
  error,
  clearable = true,
  disabled = false,
  variant = 'field',
  onAdd,
  addLabel,
  ariaLabel,
  align = 'left',
}: SelectProps) {
  const [isOpen, setIsOpen] = useState(false);
  const [active, setActive] = useState(-1);
  const [query, setQuery] = useState('');
  const [invalid, setInvalid] = useState(false);
  const triggerRef = useRef<HTMLDivElement>(null);
  const typed = useRef({ text: '', at: 0 });
  const listId = useId();

  const searchable = options.length >= SEARCH_FROM;
  const needle = normalize(query.trim());
  const visible = needle ? options.filter((opt) => normalize(opt.label).includes(needle)) : options;
  const showEmpty = clearable && !needle;
  const selectedOption = options.find((opt) => opt.value === value);
  const choices: (string | number)[] = [...(showEmpty ? [''] : []), ...visible.map((opt) => opt.value)];

  const handleSelect = (optionValue: string | number) => {
    onChange({ target: { value: optionValue } });
    setInvalid(false);
    setIsOpen(false);
    triggerRef.current?.focus();
  };

  const open = () => {
    setQuery('');
    setActive(Math.max(0, choices.indexOf(selectedOption ? selectedOption.value : '')));
    setIsOpen(true);
  };

  const toggle = () => {
    if (disabled) return;
    if (isOpen) setIsOpen(false);
    else open();
  };

  const onKeyDown = (event: React.KeyboardEvent) => {
    if (disabled) return;
    const last = choices.length - 1;
    if (!isOpen) {
      if (['Enter', ' ', 'ArrowDown', 'ArrowUp'].includes(event.key)) {
        event.preventDefault();
        open();
      }
      return;
    }
    if (event.key === 'ArrowDown') { event.preventDefault(); setActive((i) => Math.min(last, i + 1)); }
    else if (event.key === 'ArrowUp') { event.preventDefault(); setActive((i) => Math.max(0, i - 1)); }
    else if (event.key === 'Home') { event.preventDefault(); setActive(0); }
    else if (event.key === 'End') { event.preventDefault(); setActive(last); }
    else if (event.key === 'Enter' || (event.key === ' ' && !searchable)) { event.preventDefault(); if (active >= 0 && active <= last) handleSelect(choices[active]); }
    else if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); setIsOpen(false); triggerRef.current?.focus(); }
    else if (event.key === 'Tab') setIsOpen(false);
    else if (!searchable && event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) jumpTo(event.key);
  };

  const jumpTo = (key: string) => {
    const now = Date.now();
    typed.current = { text: now - typed.current.at > 700 ? key : typed.current.text + key, at: now };
    const start = normalize(typed.current.text);
    const index = choices.findIndex((choice) => {
      const option = options.find((opt) => opt.value === choice);
      return option ? normalize(option.label).startsWith(start) : false;
    });
    if (index >= 0) setActive(index);
  };

  const changeQuery = (text: string) => {
    setQuery(text);
    const at = options.findIndex((opt) => opt.value === value);
    setActive(text.trim() || at < 0 ? 0 : at + (clearable ? 1 : 0));
  };

  const missing = invalid && required && (value === '' || value === null || value === undefined);
  const optionId = (index: number) => `${listId}-${index}`;
  const keyboard = {
    tabIndex: disabled ? -1 : 0,
    onKeyDown,
    'aria-haspopup': 'listbox' as const,
    'aria-controls': isOpen ? listId : undefined,
    'aria-activedescendant': isOpen && active >= 0 ? optionId(active) : undefined,
    'aria-invalid': error || missing ? true : undefined,
  };
  const isChip = variant === 'chip';
  const hiddenRequired = (
    <input
      tabIndex={-1}
      aria-hidden="true"
      required
      data-select-required
      value={value === null || value === undefined ? '' : String(value)}
      onChange={() => {}}
      onInvalid={(e) => { e.preventDefault(); triggerRef.current?.focus(); setInvalid(true); }}
      className="absolute left-3 bottom-0 h-px w-px opacity-0 pointer-events-none"
    />
  );

  const menu = (
    <Floating
      anchorRef={triggerRef}
      open={isOpen}
      onClose={() => setIsOpen(false)}
      align={align}
      matchWidth={!isChip}
      role="listbox"
      id={listId}
      className={`bg-white border border-slate-200 rounded-lg shadow-xl overflow-hidden flex flex-col animate-in fade-in duration-150 ${
        isChip ? 'min-w-44 w-max max-w-72' : ''
      }`}
    >
      {searchable && (
        <div className="p-1.5 border-b border-slate-100">
          <input
            autoFocus
            type="text"
            data-select-search
            aria-label="Buscar en la lista"
            placeholder="Buscar..."
            value={query}
            onChange={(e) => changeQuery(e.target.value)}
            onKeyDown={onKeyDown}
            className="w-full px-2.5 py-1.5 text-sm text-slate-800 border border-slate-200 rounded-md outline-none focus:border-brand"
          />
        </div>
      )}
      <div className="max-h-60 min-h-0 overflow-y-auto select-scroll py-1">
      {showEmpty && (
        <div
          role="option"
          id={optionId(0)}
          aria-selected={!selectedOption}
          onClick={() => handleSelect('')}
          className={`px-3.5 py-2 text-sm text-slate-500 hover:bg-slate-50 cursor-pointer transition-colors ${active === 0 ? 'bg-slate-100' : ''}`}
        >
          {placeholder}
        </div>
      )}
      {visible.length === 0 && (
        <div className="px-3.5 py-2 text-sm text-slate-500">{query.trim() ? `Nada coincide con «${query.trim()}»` : 'No hay opciones para elegir'}</div>
      )}
      {visible.map((opt, index) => {
        const isSelected = opt.value === value;
        const position = index + (showEmpty ? 1 : 0);
        const heading = opt.group && opt.group !== visible[index - 1]?.group ? opt.group : null;
        return (
          <React.Fragment key={opt.value}>
          {heading && (
            <div role="presentation" data-option-group className="px-3.5 pt-2.5 pb-1 text-[10px] font-bold uppercase tracking-wider text-slate-500 select-none">
              {heading}
            </div>
          )}
          <div
            role="option"
            id={optionId(position)}
            aria-selected={isSelected}
            data-option={opt.value}
            onClick={() => handleSelect(opt.value)}
            className={`px-3.5 py-2 text-sm cursor-pointer transition-colors truncate ${active === position ? 'ring-1 ring-inset ring-brand/40 ' : ''}${
              isSelected
                ? 'bg-blue-50 text-brand-ink font-medium'
                : 'text-slate-700 hover:bg-slate-50'
            }`}
          >
            {opt.label}
          </div>
          </React.Fragment>
        );
      })}
      </div>
    </Floating>
  );

  if (isChip) {
    return (
      <div className="relative inline-flex items-center">
        <div
          ref={triggerRef}
          role="combobox"
          aria-expanded={isOpen}
          aria-label={ariaLabel ?? label}
          aria-disabled={disabled}
          {...keyboard}
          onClick={toggle}
          className={`flex items-center gap-1 text-xs leading-5 font-medium rounded-md pl-2 pr-1 select-none transition-colors ${
            disabled ? 'text-slate-500 cursor-not-allowed' : 'text-slate-700 cursor-pointer hover:bg-slate-100'
          } ${isOpen ? 'bg-slate-100' : ''}`}
        >
          <span className={`truncate max-w-48 ${!selectedOption ? 'text-slate-500' : ''}`}>{selectedOption ? selectedOption.label : placeholder}</span>
          <ChevronDown size={13} className={`text-slate-500 transition-transform duration-200 ${isOpen ? 'transform rotate-180' : ''}`} />
        </div>
        {menu}
        {required && hiddenRequired}
      </div>
    );
  }

  return (
    <div className="w-full relative">
      {label && (
        <label className="block text-xs font-semibold uppercase tracking-wider text-slate-600 mb-1.5">
          {label}
        </label>
      )}

      <div className={onAdd ? 'flex items-center gap-2' : undefined}>
        <div
          ref={triggerRef}
          role="combobox"
          aria-expanded={isOpen}
          aria-label={ariaLabel ?? label}
          aria-disabled={disabled}
          {...keyboard}
          onClick={toggle}
          className={`text-sm border rounded-lg py-2.5 flex items-center justify-between transition-all select-none ${
            onAdd ? 'flex-1 min-w-0' : 'w-full'
          } ${
            disabled ? 'bg-slate-50 text-slate-500 cursor-not-allowed' : 'bg-white text-slate-800 cursor-pointer'
          } ${
            icon ? 'pl-9 pr-3' : 'px-3.5'
          } ${
            isOpen
              ? 'border-brand ring-2 ring-brand/20'
              : 'border-slate-200 hover:border-slate-300'
          } ${error || missing ? 'border-red-500 ring-red-200' : ''}`}
        >
          {icon && (
            <span className="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none text-slate-500 mt-6">
              {icon}
            </span>
          )}

          <span className={`truncate ${!selectedOption ? 'text-slate-500' : disabled ? 'text-slate-500' : 'text-slate-800'}`}>
            {selectedOption ? selectedOption.label : placeholder}
          </span>

          <ChevronDown
            size={16}
            className={`text-slate-500 shrink-0 transition-transform duration-200 ${isOpen ? 'transform rotate-180' : ''}`}
          />
        </div>

        {onAdd && (
          <button
            type="button"
            data-select-add
            title={addLabel ?? 'Agregar'}
            aria-label={addLabel ?? 'Agregar'}
            onClick={() => { setIsOpen(false); onAdd(); }}
            className="shrink-0 p-2.5 bg-brand text-white rounded-lg hover:bg-brand-hover shadow-sm transition-colors"
          >
            <Plus size={18} className="stroke-[2.5]" />
          </button>
        )}
      </div>

      {menu}
      {required && hiddenRequired}

      {error && <p className="mt-1 text-xs text-red-500">{error}</p>}
      {!error && missing && <p className="mt-1 text-xs text-red-600" data-select-missing>Elige una opción de la lista.</p>}
    </div>
  );
}
