import type { ReactNode } from 'react';
import Button from './Button';

const LOOKS = {
  classic: {
    footer: 'pt-4 border-t border-slate-100 flex items-center justify-end gap-3 bg-white sticky -bottom-4 sm:-bottom-6 -mb-4 sm:-mb-6 py-3 sm:py-4 mt-auto',
    submit: 'classic',
  },
  modern: {
    footer: 'flex items-center justify-end gap-3 pt-4 border-t border-slate-100',
    submit: 'primary',
  },
} as const;

const CLASSIC_CANCEL = 'px-4 py-2.5 text-sm font-medium border border-slate-200 rounded-lg text-slate-600 hover:bg-slate-50 transition-colors';

interface DrawerFooterProps {
  look?: keyof typeof LOOKS;
  onCancel?: () => void;
  cancelLabel?: ReactNode;
  form?: string;
  saving?: boolean;
  disabled?: boolean;
  submitLabel?: ReactNode;
  savingLabel?: ReactNode;
  onSubmit?: () => void;
  submitData?: Record<`data-${string}`, string | boolean>;
  children?: ReactNode;
}

export default function DrawerFooter({ look = 'classic', onCancel, cancelLabel = 'Cancelar', form, saving = false, disabled = false, submitLabel, savingLabel = 'Guardando...', onSubmit, submitData, children }: DrawerFooterProps) {
  const { footer, submit } = LOOKS[look];

  return (
    <div className={footer}>
      {onCancel && (look === 'classic' ? (
        <button type="button" onClick={onCancel} className={CLASSIC_CANCEL}>
          {cancelLabel}
        </button>
      ) : (
        <Button type="button" onClick={onCancel} variant="secondary">
          {cancelLabel}
        </Button>
      ))}
      {children}
      {submitLabel !== undefined && (
        <Button type={onSubmit ? 'button' : 'submit'} form={form} onClick={onSubmit} {...submitData} disabled={saving || disabled} variant={submit}>
          {saving ? savingLabel : submitLabel}
        </Button>
      )}
    </div>
  );
}
