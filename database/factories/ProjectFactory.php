<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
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
            'name' => 'Proyek '.$this->faker->unique()->words(2, true),
            'client' => $this->faker->optional()->company(),
            'code' => $this->faker->optional()->bothify('PRJ-###'),
            'is_active' => true,
            'is_team' => false,
        ];
    }

    /**
     * Proyek tim yang dibuat super admin. Tambahkan anggota lewat ->hasAttached() atau members()->attach().
     */
    public function team(?User $admin = null): static
    {
        return $this->state(function (array $attributes) use ($admin): array {
            $admin ??= User::factory()->superAdmin()->create();

            return ['user_id' => $admin->id, 'created_by' => $admin->id, 'is_team' => true];
        });
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes): array => ['is_active' => false]);
    }
}
