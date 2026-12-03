const WATCH_MS = 10000;
const ERROR_SELECTOR = '[aria-invalid="true"], [data-field-error], [role="alert"]';

let fieldKeys: string[] = [];
let installed = false;

const escape = (value: string) => (typeof CSS !== 'undefined' && CSS.escape ? CSS.escape(value) : value.replace(/["\\]/g, '\\$&'));

const isField = (el: Element): el is HTMLElement =>
  el instanceof HTMLElement && (el.matches('input, select, textarea, [contenteditable="true"], [role="combobox"], [role="switch"]') || el.tabIndex >= 0);

export const fieldFor = (root: ParentNode, key: string): HTMLElement | null => {
  const variants = Array.from(new Set([key, key.split('.')[0], key.replace(/\.\d+\./g, '.'), key.replace(/\./g, '_')]));
  for (const name of variants) {
    const safe = escape(name);
    const found = root.querySelector(`[name="${safe}"], #${safe}, [data-field="${safe}"], [id$="-${safe}"]`);
    if (found && isField(found)) return found;
    if (found) {
      const inner = found.querySelector('input, select, textarea, button, [tabindex]');
      if (inner instanceof HTMLElement) return inner;
    }
  }
  return null;
};

export const firstErrorTarget = (root: ParentNode, keys: string[] = []): HTMLElement | null => {
  for (const key of keys) {
    const field = fieldFor(root, key);
    if (field) return field;
  }
  const invalid = root.querySelector('[aria-invalid="true"]');
  if (invalid instanceof HTMLElement) return invalid;
  const fieldError = root.querySelector('[data-field-error]');
  if (fieldError) {
    const field = fieldFor(root, fieldError.getAttribute('data-field-error') ?? '');
    if (field) return field;
  }
  const alert = root.querySelector('[role="alert"]');
  return alert instanceof HTMLElement ? alert : null;
};

export const focusTarget = (el: HTMLElement) => {
  if (!el.matches('input, select, textarea, button, a[href], [tabindex]')) el.setAttribute('tabindex', '-1');
  el.focus({ preventScroll: true });
  el.scrollIntoView({ block: 'center', behavior: 'smooth' });
};

const watch = (root: HTMLElement) => {
  const before = new Set(Array.from(root.querySelectorAll(ERROR_SELECTOR)));
  const until = Date.now() + WATCH_MS;
  fieldKeys = [];

  const check = () => {
    const fresh = Array.from(root.querySelectorAll(ERROR_SELECTOR)).filter((el) => !before.has(el));
    if (fresh.length === 0) return false;
    const target = firstErrorTarget(root, fieldKeys) ?? (fresh[0] as HTMLElement);
    if (!target || root.contains(document.activeElement) && document.activeElement?.getAttribute('aria-invalid') === 'true') return true;
    focusTarget(target);
    return true;
  };

  const observer = new MutationObserver(() => {
    if (Date.now() > until || !root.isConnected) {
      observer.disconnect();
      return;
    }
    if (check()) observer.disconnect();
  });
  observer.observe(root, { childList: true, subtree: true, attributes: true, attributeFilter: ['aria-invalid', 'role'] });
  setTimeout(() => observer.disconnect(), WATCH_MS);
};

const containerOf = (el: Element): HTMLElement | null =>
  el.closest<HTMLElement>('[role="dialog"]') ?? el.closest<HTMLElement>('form') ?? el.closest<HTMLElement>('section, main');

export const reportFieldErrors = (keys: string[]) => {
  fieldKeys = keys;
};

export const nativeMessage = (field: HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement): string => {
  const v = field.validity;
  if (v.valueMissing) {
    if (field instanceof HTMLInputElement && field.type === 'checkbox') return 'Marca esta casilla para seguir.';
    if (field instanceof HTMLSelectElement) return 'Elige una opción.';
    return 'Completa este dato.';
  }
  if (v.typeMismatch && field.type === 'email') return 'Escribe un correo válido, por ejemplo nombre@correo.com.';
  if (v.typeMismatch && field.type === 'url') return 'Escribe una dirección web válida, por ejemplo https://tusitio.com.';
  if (v.tooShort && 'minLength' in field) return `Escribe al menos ${field.minLength} caracteres.`;
  if (v.tooLong && 'maxLength' in field) return `Escribe como máximo ${field.maxLength} caracteres.`;
  if (v.rangeUnderflow && field instanceof HTMLInputElement) return `El valor mínimo es ${field.min}.`;
  if (v.rangeOverflow && field instanceof HTMLInputElement) return `El valor máximo es ${field.max}.`;
  if (v.stepMismatch) return 'Revisa el número: no tiene el formato esperado.';
  if (v.badInput) return 'Escribe un número válido.';
  return field.title || 'Revisa este dato.';
};

const NATIVE_ATTR = 'data-native-error';

const clearNative = (field: HTMLElement) => {
  if (field.getAttribute('aria-invalid') === 'true' && field.hasAttribute(NATIVE_ATTR)) {
    field.removeAttribute('aria-invalid');
    field.removeAttribute(NATIVE_ATTR);
  }
  const id = field.getAttribute('aria-describedby');
  const note = id ? document.getElementById(id) : null;
  if (note?.hasAttribute(NATIVE_ATTR)) note.remove();
};

let nativeFocused = 0;

const showNative = (field: HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement) => {
  clearNative(field);
  const note = document.createElement('p');
  note.id = `native-error-${Math.random().toString(36).slice(2, 9)}`;
  note.setAttribute(NATIVE_ATTR, '');
  note.className = 'mt-1 text-xs font-medium text-rose-600';
  note.textContent = nativeMessage(field);
  const anchor = field.type === 'checkbox' || field.type === 'radio' ? (field.closest('label') ?? field) : field;
  anchor.insertAdjacentElement('afterend', note);
  field.setAttribute('aria-invalid', 'true');
  field.setAttribute(NATIVE_ATTR, '');
  field.setAttribute('aria-describedby', note.id);
  if (Date.now() - nativeFocused > 300) {
    nativeFocused = Date.now();
    focusTarget(field);
  }
  const off = () => { clearNative(field); field.removeEventListener('input', off); field.removeEventListener('change', off); };
  field.addEventListener('input', off);
  field.addEventListener('change', off);
};

export const installFormErrorFocus = () => {
  if (installed || typeof document === 'undefined') return;
  installed = true;

  document.addEventListener('invalid', (event) => {
    const field = event.target;
    if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement || field instanceof HTMLTextAreaElement) {
      event.preventDefault();
      showNative(field);
    }
  }, true);

  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (form instanceof HTMLFormElement) watch(containerOf(form) ?? form);
  }, true);

  document.addEventListener('click', (event) => {
    const button = (event.target as Element | null)?.closest?.('button');
    if (!button || button.type === 'submit' && button.form) return;
    const primary = button.type === 'submit' || button.hasAttribute('data-submit') || /(^|\s)bg-brand(\s|$)/.test(button.className) || /btnPrimary/.test(button.className);
    if (!primary) return;
    const root = containerOf(button);
    if (root) watch(root);
  }, true);
};
