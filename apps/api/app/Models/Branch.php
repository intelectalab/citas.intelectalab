<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Branch extends Model
{
    use Concerns\BelongsToTenant;

    use HasFactory;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'tenant_id',
        'company_id',
        'name',
        'address',
        'district',
        'department',
        'phone',
        'timezone',
        'status',
        'is_main',
    ];

    public static function hasMain(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::hasColumn('branches', 'is_main');
    }

    public static function mainId(string $tenantId): ?string
    {
        $query = static::where('tenant_id', $tenantId)->where('status', 'active');

        if (static::hasMain() && ($id = (clone $query)->where('is_main', true)->value('id'))) {
            return $id;
        }

        return $query->orderBy('created_at')->value('id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}