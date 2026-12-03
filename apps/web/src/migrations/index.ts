import * as migration_20261201_164036_gestor_inicial from './20261201_164036_gestor_inicial';

export const migrations = [
  {
    up: migration_20261201_164036_gestor_inicial.up,
    down: migration_20261201_164036_gestor_inicial.down,
    name: '20261201_164036_gestor_inicial'
  },
];
