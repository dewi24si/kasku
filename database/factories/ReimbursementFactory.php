<?php

namespace Database\Factories;

use App\Models\Reimbursement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Reimbursement>
 */
class ReimbursementFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'code' => 'RB-'.Carbon::now()->format('Ym').'-'.$this->faker->unique()->numerify('###'),
            'submitted_at' => Carbon::now(),
            'reimbursed_at' => null,
            'cancelled_at' => null,
            'cancelled_snapshot' => null,
            'note' => null,
        ];
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => [
            'cancelled_at' => Carbon::now(),
            'cancelled_snapshot' => ['count' => 0, 'total' => 0, 'transactions' => []],
        ]);
    }

    public function reimbursed(): static
    {
        return $this->state(fn (array $attributes): array => ['reimbursed_at' => Carbon::now()]);
    }
}
