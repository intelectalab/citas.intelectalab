import path from 'path';
import { fileURLToPath } from 'url';
import type { CollectionConfig } from 'payload';
import { anyone, signedIn } from '../access';

const dirname = path.dirname(fileURLToPath(import.meta.url));

export const Media: CollectionConfig = {
  slug: 'media',
  labels: { singular: 'Imagen', plural: 'Imágenes' },
  admin: { group: 'Sitio', description: 'Imágenes del sitio: portada, rubros y artículos. Ideal 1200 × 630 px para que se vean bien al compartir en redes.' },
  access: { read: anyone, create: signedIn, update: signedIn, delete: signedIn },
  upload: {
    staticDir: process.env.CMS_MEDIA_DIR || path.resolve(dirname, '../../../media'),
    mimeTypes: ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/svg+xml'],
    imageSizes: [
      { name: 'card', width: 600, height: 315, position: 'centre' },
      { name: 'social', width: 1200, height: 630, position: 'centre' },
    ],
    adminThumbnail: 'card',
  },
  fields: [
    { name: 'alt', label: 'Texto alternativo', type: 'text', required: true, admin: { description: 'Qué muestra la imagen, en pocas palabras. Lo leen los buscadores y las personas con lector de pantalla.' } },
  ],
};
