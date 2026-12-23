const EXAMPLES: Record<string, string> = {
  dental: 'Dra. Rosa Medina',
  medical: 'Dra. Rosa Medina',
  aesthetics: 'Dra. Rosa Medina',
  psychology: 'Ps. Rosa Medina',
  physio: 'Lic. Rosa Medina',
  nutrition: 'Lic. Rosa Medina',
  podiatry: 'Lic. Rosa Medina',
  kids_therapy: 'Lic. Rosa Medina',
  vet: 'M.V. Rosa Medina',
};

export const professionalExample = (businessType?: string | null) => EXAMPLES[businessType ?? ''] ?? 'Rosa Medina';

const SPECIALTIES: Record<string, string> = {
  dental: 'salud dental y tratamiento de conductos',
  medical: 'consulta médica general',
  aesthetics: 'tratamientos faciales y corporales',
  psychology: 'terapia con adolescentes y adultos',
  physio: 'rehabilitación de rodilla y espalda',
  nutrition: 'planes de alimentación',
  podiatry: 'cuidado del pie',
  kids_therapy: 'terapia de lenguaje con niños',
  vet: 'atención de perros y gatos',
  salon: 'color y corte de cabello',
};

export const bioExample = (businessType?: string | null) => `10 años de experiencia en ${SPECIALTIES[businessType ?? ''] ?? 'atención personalizada'}.`;
