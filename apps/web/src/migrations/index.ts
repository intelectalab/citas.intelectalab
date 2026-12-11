import * as migration_20261201_164036_gestor_inicial from './20261201_164036_gestor_inicial';
import * as migration_20261211_142138_quitar_blog from './20261211_142138_quitar_blog';

export const migrations = [
  {
    up: migration_20261201_164036_gestor_inicial.up,
    down: migration_20261201_164036_gestor_inicial.down,
    name: '20261201_164036_gestor_inicial',
  },
  {
    up: migration_20261211_142138_quitar_blog.up,
    down: migration_20261211_142138_quitar_blog.down,
    name: '20261211_142138_quitar_blog'
  },
];
