<?php

namespace Database\Factories;

use App\Models\DocumentCollection;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentCollection>
 */
class DocumentCollectionFactory extends Factory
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
