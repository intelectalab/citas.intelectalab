import type { GlobalConfig } from 'payload';
import { anyone, refreshGlobal, signedIn } from '../access';

export const SearchSettings: GlobalConfig = {
  slug: 'search-settings',
  label: 'Buscadores (robots.txt)',
  admin: { group: 'Ajustes', description: 'Qué partes del sitio pueden revisar Google y los demás buscadores. El panel, el portal y los pagos siempre quedan fuera.' },
  access: { read: anyone, update: signedIn },
  hooks: { afterChange: [refreshGlobal] },
  fields: [
    { name: 'blockAll', label: 'Ocultar todo el sitio de los buscadores', type: 'checkbox', defaultValue: false, admin: { description: 'Úsalo solo en un sitio de pruebas: Google dejará de mostrar cualquier página.' } },
    {
      name: 'disallow',
      label: 'Direcciones que no deben aparecer en Google',
      labels: { singular: 'Dirección', plural: 'Direcciones' },
      type: 'array',
      fields: [{ name: 'path', label: 'Dirección', type: 'text', required: true, validate: (value: unknown) => (typeof value === 'string' && value.startsWith('/') ? true : 'Empieza con «/», por ejemplo /blog/borrador.') }],
    },
  ],
};
