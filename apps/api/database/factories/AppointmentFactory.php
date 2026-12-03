<?php

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\Branch;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class AppointmentFactory extends Factory
{
    protected $model = Appointment::class;

    public function definition(): array
    {
        $starts = Carbon::now()->addDays(3)->setTime(10, 0);

        return [
            'branch_id'       => BranchFactory::new(),
            'tenant_id'       => fn (array $attributes) => Branch::find($attributes['branch_id'])?->tenant_id,
            'code'            => 'C-' . Str::upper(Str::random(8)),
            'customer_id'     => fn (array $attributes) => CustomerFactory::new()->createOne(['tenant_id' => $attributes['tenant_id']])->getKey(),
            'service_id'      => fn (array $attributes) => ServiceFactory::new()->createOne(['tenant_id' => $attributes['tenant_id']])->getKey(),
            'professional_id' => fn (array $attributes) => ProfessionalFactory::new()->createOne(['tenant_id' => $attributes['tenant_id']])->getKey(),
            'starts_at'       => $starts,
            'ends_at'         => $starts->copy()->addMinutes(60),
        ];
    }
}
