<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class BranchFactory extends Factory
{
    protected $model = Branch::class;

    public function definition(): array
    {
        return [
            'id'         => (string) Str::uuid(),
            'company_id' => CompanyFactory::new(),
            'tenant_id'  => fn (array $attributes) => Company::find($attributes['company_id'])?->tenant_id,
            'name'       => 'Sede ' . fake()->city(),
        ];
    }
}
