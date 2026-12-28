<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use Concerns\BelongsToTenant;

    use HasApiTokens, HasFactory, Notifiable;

    protected $table = 'users';

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'tenant_id',
        'branch_id',
        'first_name',
        'last_name',
        'email',
        'password_hash',
        'phone',
        'avatar_url',
        'is_owner',
        'status',
        'email_verified_at',
        'extra_branch_ids',
    ];

    protected $hidden = [
        'password_hash',
        'notice_settings',
        'extra_branch_ids',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'last_login_at'     => 'datetime',
        'is_owner'          => 'boolean',
        'notice_settings'   => 'array',
        'extra_branch_ids'  => 'array',
    ];

    public ?array $accessCache = null;
    public ?string $scopeCache = null;

    public function allows(string $permission): bool
    {
        return \App\Support\Access::allows($this, $permission);
    }

    protected static function booted(): void
    {
        static::updated(function (User $user) {
            if ($user->tenant_id && $user->wasChanged('status') && $user->status !== 'active') {
                try {
                    \App\Support\Inbox\Share::release($user->tenant_id, $user->id);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    }

    public function getAuthPassword()
    {
        return $this->password_hash;
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles', 'user_id', 'role_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id')->withoutGlobalScope(Tenant::WITHOUT_DEMOS);
    }

    public function isTenantAdmin(): bool
    {
        if (!$this->tenant_id || $this->isCustomer()) {
            return false;
        }

        return $this->is_owner || $this->roles()->whereIn('slug', ['owner', 'admin'])->exists();
    }

    public function hasInactiveProfessional(): bool
    {
        return $this->tenant_id && \Illuminate\Support\Facades\DB::table('professionals as p')
            ->join('statuses as s', 's.id', '=', 'p.status_id')
            ->where('p.tenant_id', $this->tenant_id)
            ->where('p.user_id', $this->id)
            ->where('s.slug', \App\Support\Inactive::SLUG)
            ->exists() && !$this->isTenantAdmin();
    }

    public function canEnter(): bool
    {
        return $this->status === 'active' && !$this->hasInactiveProfessional();
    }

    public function isPlatformUser(): bool
    {
        return is_null($this->tenant_id) && !$this->isCustomer();
    }

    public function isSaasSupport(): bool
    {
        return $this->isPlatformUser() && $this->roles()->where('slug', 'saas_support')->exists();
    }

    public function isSaasAdmin(): bool
    {
        return $this->isPlatformUser() && !$this->isSaasSupport();
    }

    public function isCustomer(): bool
    {
        return false;
    }
}