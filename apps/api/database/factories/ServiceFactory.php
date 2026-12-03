<?php

namespace Database\Factories;

use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class ServiceFactory extends Factory
{
    protected $model = Service::class;

    public function definition(): array
    {
        return [
            'id'               => (string) Str::uuid(),
            'tenant_id'        => TenantFactory::new(),
            'name'             => fake()->randomElement(['Corte', 'Manicure', 'Limpieza facial', 'Masaje', 'Consulta']) . ' ' . fake()->unique()->numberBetween(1, 99999),
            'duration_minutes' => fake()->randomElement([30, 45, 60]),
            'price'            => fake()->randomElement([30, 50, 80, 120]),
        ];
    }
}
