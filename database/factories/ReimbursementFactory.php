<?php

namespace Database\Factories;

use App\Models\Reimbursement;
use App\Models\User;
use App\SettlementType;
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
            'project_id' => null,
            'carried_in_amount' => 0,
            'carried_from_reimbursement_id' => null,
            'settled_at' => null,
            'settlement_type' => null,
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

    /**
     * Pengajuan yang sudah diselesaikan (default: kekurangannya diganti kantor).
     */
    public function settled(SettlementType $type = SettlementType::Reimbursed): static
    {
        return $this->state(fn (array $attributes): array => ['settled_at' => Carbon::now(), 'settlement_type' => $type]);
    }
}
