<?php

namespace App\Models\Scopes;

use App\Support\Rls;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class TenantScope implements Scope
{
    public static function tenant(): ?string
    {
        ['tenant' => $tenant, 'bypass' => $bypass] = Rls::current();

        return $bypass ? null : $tenant;
    }

    public static function shared(Model $model): bool
    {
        return in_array($model->getTable(), Rls::SHARED_CATALOGS, true);
    }

    public function apply(Builder $builder, Model $model): void
    {
        $tenant = self::tenant();

        if ($tenant === null) {
            return;
        }

        $column = $model->qualifyColumn('tenant_id');

        if (self::shared($model)) {
            $builder->where(fn (Builder $query) => $query->where($column, $tenant)->orWhereNull($column));

            return;
        }

        $builder->where($column, $tenant);
    }
}
