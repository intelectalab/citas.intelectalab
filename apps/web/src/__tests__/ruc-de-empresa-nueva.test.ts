import { describe, expect, it } from 'vitest';
import { rucCheck } from '@/features/tenants/components/FormTenant';

describe('RUC al crear una empresa desde la consola', () => {
  it('acepta un RUC cuyo último número cuadra con los demás', () => {
    expect(rucCheck('20111111112')).toBe(true);
    expect(rucCheck('20100070970')).toBe(true);
  });

  it('rechaza un RUC con un número mal escrito o incompleto', () => {
    expect(rucCheck('20111111111')).toBe(false);
    expect(rucCheck('2011111111')).toBe(false);
    expect(rucCheck('2011111111a')).toBe(false);
  });
});
