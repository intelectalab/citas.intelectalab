<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Service extends Model
{
    use Concerns\BelongsToTenant;

    use HasFactory;

    public const KIND_INDIVIDUAL = 'individual';
    public const KIND_GROUP = 'group';

    protected $table = 'services';

    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'tenant_id',
        'category_id',
        'name',
        'code',
        'duration_minutes',
        'buffer_before_minutes',
        'buffer_after_minutes',
        'rest_start_minutes',
        'rest_minutes',
        'price',
        'tax_mode',
        'tax_rate',
        'requires_deposit',
        'deposit_type',
        'deposit_value',
        'online_booking',
        'is_virtual',
        'video_url',
        'kind',
        'capacity',
        'recall_label',
        'recall_days',
        'recall_service_id',
        'status_id',
        'description',
        'requires_record',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'duration_minutes' => 'integer',
        'buffer_before_minutes' => 'integer',
        'buffer_after_minutes' => 'integer',
        'rest_start_minutes' => 'integer',
        'rest_minutes' => 'integer',
        'requires_deposit' => 'boolean',
        'deposit_value' => 'decimal:2',
        'online_booking' => 'boolean',
        'is_virtual' => 'boolean',
        'capacity' => 'integer',
        'recall_days' => 'integer',
        'requires_record' => 'boolean',
    ];

    public function restAt(\Illuminate\Support\Carbon $start, int $duration): ?array
    {
        $from = (int) $this->rest_start_minutes;
        $length = (int) $this->rest_minutes;

        return $from > 0 && $length > 0 && $from + $length < $duration
            ? [$start->copy()->addMinutes($from), $start->copy()->addMinutes($from + $length)]
            : null;
    }

    public function category()
    {
        return $this->belongsTo(ServiceCategory::class, 'category_id');
    }

    public function status()
    {
        return $this->belongsTo(Status::class, 'status_id');
    }

    public function recallService()
    {
        return $this->belongsTo(Service::class, 'recall_service_id');
    }

    protected $appends = ['branch_ids'];

    private static array $branchMaps = [];

    public static function branchMap(string $tenantId): array
    {
        if (!array_key_exists($tenantId, self::$branchMaps)) {
            self::$branchMaps[$tenantId] = \Illuminate\Support\Facades\DB::table('service_branches')->where('tenant_id', $tenantId)->get(['service_id', 'branch_id'])
                ->groupBy('service_id')->map(fn ($rows) => $rows->pluck('branch_id')->all())->all();
        }

        return self::$branchMaps[$tenantId];
    }

    public static function forgetBranchMap(string $tenantId): void
    {
        unset(self::$branchMaps[$tenantId]);
    }

    public function getBranchIdsAttribute(): array
    {
        return $this->tenant_id ? (self::branchMap($this->tenant_id)[$this->id] ?? []) : [];
    }

    public function offeredAt(?string $branchId): bool
    {
        $branches = $this->branch_ids;

        return !$branchId || $branches === [] || in_array($branchId, $branches, true);
    }

    public function branchPrices(): array
    {
        if (!$this->id) {
            return [];
        }

        return \Illuminate\Support\Facades\DB::table('service_branch_prices')
            ->where('service_id', $this->id)
            ->pluck('price', 'branch_id')
            ->map(fn ($price) => (float) $price)
            ->all();
    }

    public static function pricesAt(?string $branchId): array
    {
        if (!$branchId) {
            return [];
        }

        return \Illuminate\Support\Facades\DB::table('service_branch_prices')
            ->where('branch_id', $branchId)
            ->pluck('price', 'service_id')
            ->map(fn ($price) => (float) $price)
            ->all();
    }

    public function priceAt(?string $branchId): string|float
    {
        if (!$branchId) {
            return $this->price;
        }

        $price = \Illuminate\Support\Facades\DB::table('service_branch_prices')
            ->where('service_id', $this->id)
            ->where('branch_id', $branchId)
            ->value('price');

        return $price ?? $this->price;
    }
}
