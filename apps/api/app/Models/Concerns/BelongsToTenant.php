<?php

namespace App\Models\Concerns;

use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;

trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope());

        static::creating(function (Model $model) {
            $tenant = TenantScope::tenant();

            if ($tenant !== null && $model->getAttribute('tenant_id') === null) {
                $model->setAttribute('tenant_id', $tenant);
            }
        });
    }
}
