<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AvailabilityBlock extends Model
{
    use Concerns\BelongsToTenant;

    use HasUuids;

    public const KIND_VACATION = 'vacation';
    public const KIND_LEAVE = 'leave';
    public const KIND_CLOSURE = 'closure';
    public const KIND_OTHER = 'other';

    public const KINDS = [
        self::KIND_VACATION => 'Vacaciones',
        self::KIND_LEAVE    => 'Permiso o descanso médico',
        self::KIND_CLOSURE  => 'Cierre de la sede',
        self::KIND_OTHER    => 'Bloqueo de horario',
    ];

    public const PROFESSIONAL_KINDS = [self::KIND_VACATION, self::KIND_LEAVE, self::KIND_OTHER];
    public const BRANCH_KINDS = [self::KIND_CLOSURE, self::KIND_OTHER];

    protected $table = 'availability_blocks';
    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'professional_id',
        'starts_at',
        'ends_at',
        'reason',
        'kind',
        'created_by',
        'series_id',
        'repeat_label',
    ];

    public function kindKey(): string
    {
        return $this->kind ?: self::KIND_OTHER;
    }

    public function isOverridable(): bool
    {
        return $this->kindKey() === self::KIND_OTHER;
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(Professional::class, 'professional_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
