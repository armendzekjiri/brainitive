<?php

namespace Database\Factories;

use App\Models\Contract;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A contract without dates or a cost; tests set what they are about.
 *
 * @extends Factory<Contract>
 */
class ContractFactory extends Factory
{
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'name' => fake()->unique()->words(2, true),
            'category' => 'other',
            'currency' => 'EUR',
            'auto_renews' => false,
        ];
    }
}
