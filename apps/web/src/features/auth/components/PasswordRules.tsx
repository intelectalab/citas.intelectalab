export const PASSWORD_RULES = [
  { label: 'Al menos 8 caracteres', test: (value: string) => value.length >= 8 },
  { label: 'Una mayúscula', test: (value: string) => /[A-Z]/.test(value) },
  { label: 'Una minúscula', test: (value: string) => /[a-z]/.test(value) },
  { label: 'Un número', test: (value: string) => /[0-9]/.test(value) },
];

export const PASSWORD_HINT = 'Al menos 8 caracteres, con una mayúscula, una minúscula y un número.';

export const PASSWORD_WEAK = 'La contraseña debe tener al menos 8 caracteres, una mayúscula, una minúscula y un número.';

export const strongPassword = (value: string) => PASSWORD_RULES.every((rule) => rule.test(value));

export default function PasswordRules({ value, always = false }: { value: string; always?: boolean }) {
  if (!value && !always) return null;

  return (
    <ul className="grid grid-cols-2 gap-1 text-xs" data-password-rules>
      {PASSWORD_RULES.map((rule) => (
        <li key={rule.label} className={rule.test(value) ? 'text-emerald-700 font-semibold' : 'text-slate-500'}>{rule.test(value) ? '✓' : '·'} {rule.label}</li>
      ))}
    </ul>
  );
}
