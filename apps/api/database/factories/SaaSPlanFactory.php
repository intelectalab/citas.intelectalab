<?php

namespace Database\Factories;

use App\Models\SaaSPlan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class SaaSPlanFactory extends Factory
{
    protected $model = SaaSPlan::class;

    public function definition(): array
    {
        $name = 'Plan ' . fake()->unique()->word();

        return [
            'id'            => (string) Str::uuid(),
            'name'          => $name,
            'slug'          => Str::slug($name) . '-' . Str::lower(Str::random(4)),
            'price_monthly' => 99,
            'price_yearly'  => 990,
        ];
    }
}
