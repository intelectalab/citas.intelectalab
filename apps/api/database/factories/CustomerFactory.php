<?php

namespace Database\Factories;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    public function definition(): array
    {
        return [
            'tenant_id'  => TenantFactory::new(),
            'code'       => fn (array $attributes) => Customer::nextCode($attributes['tenant_id']),
            'first_name' => fake()->firstName(),
            'last_name'  => fake()->lastName(),
            'phone'      => '9' . fake()->numerify('########'),
            'email'      => fake()->unique()->safeEmail(),
        ];
    }
}
