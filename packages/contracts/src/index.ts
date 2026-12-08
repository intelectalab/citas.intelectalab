import type { components as PanelComponents } from './panel';

export type * as ApiV1 from './api-v1';
export type * as Panel from './panel';

export type PanelSchemas = PanelComponents['schemas'];

export type ApiError = PanelSchemas['Error'];

export type ApiErrorCode = PanelSchemas['ErrorCode'];

export type AgendaSchemas = import('./panel/agenda').components['schemas'];

export type ClientesSchemas = import('./panel/clientes').components['schemas'];

export type VentasSchemas = import('./panel/ventas').components['schemas'];

export type ServiciosSchemas = import('./panel/servicios').components['schemas'];

export type ProfesionalesSchemas = import('./panel/profesionales').components['schemas'];

export type InventarioSchemas = import('./panel/inventario').components['schemas'];

export type PaquetesSchemas = import('./panel/paquetes').components['schemas'];

export type MembresiasSchemas = import('./panel/membresias').components['schemas'];

export type PresupuestosSchemas = import('./panel/presupuestos').components['schemas'];

export type FidelizacionSchemas = import('./panel/fidelizacion').components['schemas'];

export type RespaldosSchemas = import('./panel/respaldos').components['schemas'];

export type RespaldosConsolaSchemas = import('./panel/respaldos-consola').components['schemas'];
