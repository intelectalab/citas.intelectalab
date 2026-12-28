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

export type SedesSchemas = import('./panel/sedes').components['schemas'];

export type PortalSchemas = import('./panel/portal').components['schemas'];

export type ReservaSchemas = import('./panel/reserva').components['schemas'];

export type SitioSchemas = import('./panel/sitio').components['schemas'];

export type MensajesSchemas = import('./panel/mensajes').components['schemas'];

export type CampanasSchemas = import('./panel/campanas').components['schemas'];

export type AutomatizacionesSchemas = import('./panel/automatizaciones').components['schemas'];

export type EncuestasSchemas = import('./panel/encuestas').components['schemas'];

export type ReportesSchemas = import('./panel/reportes').components['schemas'];

export type ComisionesSchemas = import('./panel/comisiones').components['schemas'];

export type ClasesSchemas = import('./panel/clases').components['schemas'];

export type ListaEsperaSchemas = import('./panel/lista-espera').components['schemas'];

export type SinCitaSchemas = import('./panel/sin-cita').components['schemas'];

export type ControlesSchemas = import('./panel/controles').components['schemas'];

export type FichasSchemas = import('./panel/fichas').components['schemas'];

export type CuponesSchemas = import('./panel/cupones').components['schemas'];

export type PagosSchemas = import('./panel/pagos').components['schemas'];

export type ReclamacionesSchemas = import('./panel/reclamaciones').components['schemas'];

export type SoporteSchemas = import('./panel/soporte').components['schemas'];

export type AccesosSchemas = import('./panel/accesos').components['schemas'];

export type AnunciosSchemas = import('./panel/anuncios').components['schemas'];

export type IntegracionesSchemas = import('./panel/integraciones').components['schemas'];

export type AyudaSchemas = import('./panel/ayuda').components['schemas'];

export type ConfiguracionSchemas = import('./panel/configuracion').components['schemas'];

export type EmpresaSchemas = import('./panel/empresa').components['schemas'];

export type CanalesSchemas = import('./panel/canales').components['schemas'];

export type RubrosSchemas = import('./panel/rubros').components['schemas'];

export type FacturacionSchemas = import('./panel/facturacion').components['schemas'];

export type SaldoSchemas = import('./panel/saldo').components['schemas'];

export type PlanesSchemas = import('./panel/planes').components['schemas'];

export type EmpresasConsolaSchemas = import('./panel/empresas-consola').components['schemas'];

export type PlataformaSchemas = import('./panel/plataforma').components['schemas'];

export type UsuariosPlataformaSchemas = import('./panel/usuarios-plataforma').components['schemas'];

export type ConsolaInicioSchemas = import('./panel/consola-inicio').components['schemas'];
export type ConsolaReportesSchemas = import('./panel/consola-reportes').components['schemas'];
export type ConsolaBandejaSchemas = import('./panel/consola-bandeja').components['schemas'];
export type InicioSchemas = import('./panel/inicio').components['schemas'];

export type MicrositioSchemas = import('./panel/micrositio').components['schemas'];
