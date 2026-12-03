<?php

namespace App\Platform;

use App\Models\Scopes\TenantScope;
use App\Support\Rls;

final class AllTenants
{
    public static function query(string $model, callable $callback): mixed
    {
        return Rls::bypass(fn () => $callback($model::query()->withoutGlobalScope(TenantScope::class)));
    }
}
