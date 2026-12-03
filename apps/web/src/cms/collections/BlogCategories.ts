import type { CollectionConfig } from 'payload';
import { anyone, signedIn } from '../access';
import { slugField } from '../slug';

export const BlogCategories: CollectionConfig = {
  slug: 'blog-categories',
  labels: { singular: 'Categoría', plural: 'Categorías del blog' },
  admin: { useAsTitle: 'name', group: 'Blog', defaultColumns: ['name', 'slug'] },
  access: { read: anyone, create: signedIn, update: signedIn, delete: signedIn },
  fields: [
    { name: 'name', label: 'Nombre', type: 'text', required: true },
    slugField('name'),
  ],
};
