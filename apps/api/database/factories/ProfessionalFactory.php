<?php

namespace Database\Factories;

use App\Models\Professional;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class ProfessionalFactory extends Factory
{
    protected $model = Professional::class;

    public function definition(): array
    {
        return [
            'id'           => (string) Str::uuid(),
            'tenant_id'    => TenantFactory::new(),
            'display_name' => fake()->firstName() . ' ' . fake()->lastName(),
        ];
    }
}
