import type { components as PanelComponents } from './panel';

export type * as ApiV1 from './api-v1';
export type * as Panel from './panel';

export type PanelSchemas = PanelComponents['schemas'];

export type ApiError = PanelSchemas['Error'];

export type ApiErrorCode = PanelSchemas['ErrorCode'];

export type AgendaSchemas = import('./panel/agenda').components['schemas'];

export type ClientesSchemas = import('./panel/clientes').components['schemas'];

export type VentasSchemas = import('./panel/ventas').components['schemas'];
