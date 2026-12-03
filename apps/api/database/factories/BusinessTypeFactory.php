<?php

namespace Database\Factories;

use App\Models\BusinessType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class BusinessTypeFactory extends Factory
{
    protected $model = BusinessType::class;

    public function definition(): array
    {
        $name = 'Rubro ' . fake()->unique()->word();

        return [
            'slug'       => Str::slug($name) . '-' . Str::lower(Str::random(4)),
            'name'       => $name,
            'short_name' => Str::limit($name, 20, ''),
        ];
    }
}
