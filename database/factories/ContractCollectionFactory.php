<?php

namespace Database\Factories;

use App\Models\ContractCollection;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContractCollection>
 */
class ContractCollectionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'name' => fake()->unique()->words(2, true),
            'visibility' => 'private',
        ];
    }

    public function shared(): static
    {
        return $this->state(fn () => ['visibility' => 'workspace']);
    }
}
