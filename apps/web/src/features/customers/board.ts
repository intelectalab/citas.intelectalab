import type { ClientesSchemas } from '@/types/panel';
export type BoardStage = ClientesSchemas['BoardStage'];

export type BoardInfo = ClientesSchemas['BoardInfo'];

export type StageChange = ClientesSchemas['StageChange'];

export const STAGE_SOURCE: Record<StageChange['source'], string> = {
  board: 'desde el tablero',
  form: 'desde el formulario',
  detail: 'desde su página',
  column_deleted: 'al borrar su columna',
  auto: 'solo, según sus citas',
};

export const AUTO_STAGE = 'auto';

export const stageOf = (info: BoardInfo | null, stageId?: string | null): BoardStage | undefined => {
  if (!info) return undefined;
  return info.stages.find((stage) => stage.id === stageId) ?? info.stages.find((stage) => stage.id === info.default_stage_id);
};
