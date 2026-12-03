import type { CollectionConfig } from 'payload';
import { anyone, refreshAfterChange, refreshAfterDelete, signedIn } from '../access';

const rubroPaths = (doc: Record<string, unknown>) => (doc.rubro ? [`/rubros/${String(doc.rubro)}`] : []);

export const RubrosLanding: CollectionConfig = {
  slug: 'rubros-landing',
  labels: { singular: 'Página de rubro', plural: 'Páginas de rubros' },
  admin: {
    useAsTitle: 'name',
    defaultColumns: ['name', 'rubro', 'updatedAt'],
    group: 'Sitio',
    description: 'El texto de cada página /rubros/…. El nombre, el color, el vocabulario y los servicios de ejemplo del rubro se siguen tomando del sistema (Consola → Rubros).',
  },
  access: { read: anyone, create: signedIn, update: signedIn, delete: signedIn },
  hooks: { afterChange: [refreshAfterChange(rubroPaths)], afterDelete: [refreshAfterDelete(rubroPaths)] },
  fields: [
    {
      type: 'row',
      fields: [
        { name: 'name', label: 'Rubro', type: 'text', required: true, admin: { width: '50%', description: 'Solo para reconocerlo en esta lista.' } },
        { name: 'rubro', label: 'Dirección del rubro', type: 'text', required: true, unique: true, index: true, admin: { width: '50%', description: 'Igual que en el sistema, por ejemplo «dental» para /rubros/dental.' } },
      ],
    },
    { name: 'h1', label: 'Titular', type: 'text', required: true },
    { name: 'sub', label: 'Bajada', type: 'textarea' },
    {
      name: 'pains',
      label: 'Antes y después',
      labels: { singular: 'Problema', plural: 'Problemas' },
      type: 'array',
      maxRows: 6,
      fields: [
        { type: 'row', fields: [
          { name: 'before', label: 'Antes (el problema)', type: 'text', required: true, admin: { width: '50%' } },
          { name: 'after', label: 'Con el sistema', type: 'text', required: true, admin: { width: '50%' } },
        ] },
      ],
    },
    {
      name: 'feats',
      label: 'Funciones destacadas',
      labels: { singular: 'Función', plural: 'Funciones' },
      type: 'array',
      maxRows: 9,
      fields: [
        { name: 'title', label: 'Título', type: 'text', required: true },
        { name: 'text', label: 'Texto', type: 'textarea' },
      ],
    },
    { name: 'plan', label: 'Plan recomendado', type: 'text', admin: { description: 'La dirección del plan, por ejemplo «esencial». Vacío: no se destaca ninguno.' } },
    {
      name: 'faq',
      label: 'Preguntas frecuentes',
      labels: { singular: 'Pregunta', plural: 'Preguntas' },
      type: 'array',
      maxRows: 10,
      fields: [
        { name: 'q', label: 'Pregunta', type: 'text', required: true },
        { name: 'a', label: 'Respuesta', type: 'textarea', required: true },
      ],
    },
  ],
};
