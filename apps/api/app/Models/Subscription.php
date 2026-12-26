<?php

namespace App\Models;

use App\Enums\SubscriptionStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    use Concerns\BelongsToTenant;

    use HasFactory;

    public const RECURRING_FIELDS = ['plan_id', 'billing_cycle', 'pending_plan_id', 'pending_billing_cycle'];

    protected $table = 'subscriptions';

    protected static function booted(): void
    {
        static::updated(function (Subscription $subscription) {
            if ($subscription->wasChanged(['plan_id', 'pending_plan_id'])) {
                \App\Support\Addons::planChanged($subscription, $subscription->getOriginal('pending_plan_id'));
            }

            if ($subscription->wasChanged(self::RECURRING_FIELDS)) {
                \Illuminate\Support\Facades\DB::afterCommit(fn () => \App\Support\PlanBilling::syncRecurring($subscription->fresh()));
            }
        });
    }
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'tenant_id',
        'plan_id',
        'status',
        'billing_cycle',
        'starts_at',
        'ends_at',
        'trial_ends_at',
        'canceled_at',
        'external_provider',
        'external_subscription_id',
        'requires_card',
        'card_status',
        'card_brand',
        'card_last4',
        'card_authorized_at',
        'last_charge_failed_at',
        'pending_plan_id',
        'pending_billing_cycle',
        'grace_extra_days',
        'cancel_at',
        'discount_percent',
        'discount_cycles',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'trial_ends_at' => 'datetime',
        'canceled_at' => 'datetime',
        'requires_card' => 'boolean',
        'card_authorized_at' => 'datetime',
        'last_charge_failed_at' => 'datetime',
        'cancel_at' => 'datetime',
        'status' => SubscriptionStatus::class,
    ];

    public function isCurrent(): bool
    {
        return $this->status->isCurrent()
            && (is_null($this->ends_at) || $this->ends_at->isFuture());
    }

    public function invoices()
    {
        return $this->hasMany(SubscriptionInvoice::class, 'subscription_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SaaSPlan::class, 'plan_id');
    }
}