export const cashLabel = (session: { register_name: string; opened_by_name?: string | null }) =>
  session.opened_by_name ? `${session.register_name}, abierta por ${session.opened_by_name}` : session.register_name;
