<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Backup extends Model
{
    use Concerns\BelongsToTenant;

    use HasUuids;

    public const TENANT = 'tenant';
    public const PLATFORM = 'platform';

    public const MANUAL = 'manual';
    public const AUTO = 'auto';
    public const PRE_RESTORE = 'pre_restore';

    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const READY = 'ready';
    public const FAILED = 'failed';
    public const RESTORING = 'restoring';
    public const INCOMPATIBLE = 'incompatible';

    public const KINDS = [
        self::MANUAL      => 'Manual',
        self::AUTO        => 'Automático',
        self::PRE_RESTORE => 'Antes de restaurar',
    ];

    public const STATUSES = [
        self::QUEUED       => 'Preparando',
        self::RUNNING      => 'Preparando',
        self::READY        => 'Listo',
        self::FAILED       => 'Falló',
        self::RESTORING    => 'Restaurando',
        self::INCOMPATIBLE => 'No se puede restaurar',
    ];

    protected $table = 'backups';

    protected $fillable = [
        'scope',
        'tenant_id',
        'kind',
        'status',
        'path',
        'excel_path',
        'files_path',
        'size_bytes',
        'schema_migrations',
        'created_by',
        'error',
        'result',
        'started_at',
        'finished_at',
        'expires_at',
        'restored_at',
        'offsite_at',
    ];

    protected $hidden = ['path', 'excel_path', 'files_path'];

    protected function casts(): array
    {
        return [
            'size_bytes'        => 'integer',
            'schema_migrations' => 'array',
            'result'            => 'array',
            'started_at'        => 'datetime',
            'finished_at'       => 'datetime',
            'expires_at'        => 'datetime',
            'restored_at'       => 'datetime',
            'offsite_at'        => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
