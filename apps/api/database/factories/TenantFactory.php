<?php

namespace Database\Factories;

use App\Models\BusinessType;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    public function definition(): array
    {
        $name = 'Empresa ' . fake()->unique()->company();

        return [
            'id'               => (string) Str::uuid(),
            'name'             => $name,
            'slug'             => Str::slug($name) . '-' . Str::lower(Str::random(4)),
            'business_type_id' => fn () => BusinessType::where('slug', 'salon')->value('id') ?? BusinessType::query()->value('id'),
            'timezone'         => 'America/Lima',
            'status'           => 'active',
        ];
    }

    public function suspended(): static
    {
        return $this->state(['status' => 'suspended']);
    }
}
