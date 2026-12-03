'use client';

import React, { useId, useState, useRef } from 'react';
import { ChevronDown, Plus } from 'lucide-react';
import Floating from './Floating';

export interface Option {
  label: string;
  value: string | number;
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

export default function Select({
  label,
  options,
  placeholder = 'Seleccione una opción...',
  icon,
  value,
  onChange,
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
  const triggerRef = useRef<HTMLDivElement>(null);
  const listId = useId();

  const selectedOption = options.find((opt) => opt.value === value);
  const choices: (string | number)[] = [...(clearable ? [''] : []), ...options.map((opt) => opt.value)];

  const handleSelect = (optionValue: string | number) => {
    onChange({ target: { value: optionValue } });
    setIsOpen(false);
    triggerRef.current?.focus();
  };

  const open = () => {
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
    else if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); if (active >= 0 && active <= last) handleSelect(choices[active]); }
    else if (event.key === 'Tab') setIsOpen(false);
  };

  const optionId = (index: number) => `${listId}-${index}`;
  const keyboard = {
    tabIndex: disabled ? -1 : 0,
    onKeyDown,
    'aria-haspopup': 'listbox' as const,
    'aria-controls': isOpen ? listId : undefined,
    'aria-activedescendant': isOpen && active >= 0 ? optionId(active) : undefined,
    'aria-invalid': error ? true : undefined,
  };
  const isChip = variant === 'chip';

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
      <div className="max-h-60 min-h-0 overflow-y-auto select-scroll py-1">
      {clearable && (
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
      {options.map((opt, index) => {
        const isSelected = opt.value === value;
        const position = index + (clearable ? 1 : 0);
        return (
          <div
            key={opt.value}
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
            disabled ? 'text-slate-400 cursor-not-allowed' : 'text-slate-700 cursor-pointer hover:bg-slate-100'
          } ${isOpen ? 'bg-slate-100' : ''}`}
        >
          <span className={`truncate max-w-48 ${!selectedOption ? 'text-slate-500' : ''}`}>{selectedOption ? selectedOption.label : placeholder}</span>
          <ChevronDown size={13} className={`text-slate-400 transition-transform duration-200 ${isOpen ? 'transform rotate-180' : ''}`} />
        </div>
        {menu}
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
            disabled ? 'bg-slate-50 text-slate-400 cursor-not-allowed' : 'bg-white text-slate-800 cursor-pointer'
          } ${
            icon ? 'pl-9 pr-3' : 'px-3.5'
          } ${
            isOpen
              ? 'border-brand ring-2 ring-brand/20'
              : 'border-slate-200 hover:border-slate-300'
          } ${error ? 'border-red-500 ring-red-200' : ''}`}
        >
          {icon && (
            <span className="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none text-slate-400 mt-6">
              {icon}
            </span>
          )}

          <span className={`truncate ${!selectedOption ? 'text-slate-500' : disabled ? 'text-slate-500' : 'text-slate-800'}`}>
            {selectedOption ? selectedOption.label : placeholder}
          </span>

          <ChevronDown
            size={16}
            className={`text-slate-400 shrink-0 transition-transform duration-200 ${isOpen ? 'transform rotate-180' : ''}`}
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

      {error && <p className="mt-1 text-xs text-red-500">{error}</p>}
    </div>
  );
}
