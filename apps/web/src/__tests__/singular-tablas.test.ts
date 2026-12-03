import { describe, expect, it } from 'vitest';
import { singularLabel } from '@/app/components/ui/table/DataTable';

describe('Contador de las tablas en singular', () => {
  it('pasa a singular las etiquetas fijas', () => {
    expect(singularLabel('fichas')).toBe('ficha');
    expect(singularLabel('registros')).toBe('registro');
    expect(singularLabel('sucursales')).toBe('sucursal');
    expect(singularLabel('controles')).toBe('control');
    expect(singularLabel('planes registrados')).toBe('plan registrado');
    expect(singularLabel('empresas registradas')).toBe('empresa registrada');
    expect(singularLabel('plantillas de rubro')).toBe('plantilla de rubro');
    expect(singularLabel('automatizaciones')).toBe('automatización');
    expect(singularLabel('pacientes registrados')).toBe('paciente registrado');
  });

  it('deja igual lo que ya viene en singular', () => {
    expect(singularLabel('conversación')).toBe('conversación');
    expect(singularLabel('rol')).toBe('rol');
  });
});
