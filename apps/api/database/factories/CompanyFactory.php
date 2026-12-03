<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class CompanyFactory extends Factory
{
    protected $model = Company::class;

    public function definition(): array
    {
        return [
            'id'         => (string) Str::uuid(),
            'tenant_id'  => TenantFactory::new(),
            'trade_name' => fn (array $attributes) => Tenant::query()->whereKey($attributes['tenant_id'])->value('name') ?? fake()->company(),
        ];
    }
}
