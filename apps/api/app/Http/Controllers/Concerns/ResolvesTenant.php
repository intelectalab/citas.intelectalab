<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Tenant;
use App\Support\Access;
use Illuminate\Http\Request;

trait ResolvesTenant
{
    public const NO_COMPANY = 'Esta cuenta no pertenece a una empresa.';

    protected function currentTenant(Request $request, array|string $with = [], int $status = 403, string $message = ''): Tenant
    {
        $tenant = $request->user()?->tenant;
        abort_unless($tenant instanceof Tenant, $status, $message);

        return $with === [] ? $tenant : $tenant->loadMissing($with);
    }

    protected function permittedTenant(Request $request, string $permission, array|string $with = []): Tenant
    {
        $user = $request->user();
        abort_unless(filled($user?->tenant_id), 403);
        $tenant = $this->currentTenant($request);
        abort_unless($user->allows($permission), 403, Access::denial($permission, $tenant));

        return $with === [] ? $tenant : $tenant->loadMissing($with);
    }
}
