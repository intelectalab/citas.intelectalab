<?php

namespace App\Support;

use App\Models\BusinessType;
use App\Models\Tenant;

class HealthData
{
    public const GROUP = 'Salud y bienestar';

    public static function sensitive(Tenant $tenant): bool
    {
        $type = $tenant->businessType;

        return ($type instanceof BusinessType && $type->group === self::GROUP)
            || (bool) AppointmentFlow::rule($tenant, 'customers.clinical_fields');
    }
}
