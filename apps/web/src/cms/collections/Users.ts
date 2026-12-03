import type { CollectionConfig } from 'payload';
import { consoleStrategy } from '../auth';
import { signedIn } from '../access';

export const Users: CollectionConfig = {
  slug: 'users',
  labels: { singular: 'Persona del equipo', plural: 'Equipo con acceso' },
  admin: {
    useAsTitle: 'email',
    defaultColumns: ['name', 'email', 'updatedAt'],
    group: 'Ajustes',
    description: 'Se agregan solas al entrar desde la consola de la plataforma. Para quitar el acceso a alguien, quítale el permiso de administrador en la consola.',
  },
  auth: { disableLocalStrategy: true, strategies: [consoleStrategy] },
  access: { read: signedIn, create: () => false, update: () => false, delete: signedIn, admin: ({ req }) => Boolean(req.user) },
  fields: [
    { name: 'name', label: 'Nombre', type: 'text' },
    { name: 'email', label: 'Correo', type: 'email', required: true, unique: true, index: true },
  ],
};
