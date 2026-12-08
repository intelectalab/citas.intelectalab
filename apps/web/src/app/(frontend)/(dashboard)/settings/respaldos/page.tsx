'use client';

import BackLink from '@/app/components/common/BackLink';
import BackupList from '@/features/backups/components/BackupList';
import { useAuth } from '@/hooks/useAuth';

export default function BackupsPage() {
  const { user } = useAuth();

  return (
    <div className="space-y-6 mb-8">
      <BackLink href="/settings">Configuración</BackLink>
      <BackupList base="/backups" expectedName={user?.tenant?.name ?? ''} nameLabel="Nombre de la empresa" />
    </div>
  );
}
