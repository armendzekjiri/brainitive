<?php

namespace Database\Factories;

use App\Models\Document;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A document row without a stored file (tests of lists, permissions, search). Upload through
 * App\Support\Documents\Documents when the file matters.
 *
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'title' => fake()->sentence(3),
            'original_filename' => 'scan.pdf',
            'path' => 'documents/0/'.Str::uuid().'.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'sha256' => hash('sha256', Str::random(20)),
            'text_status' => Document::TEXT_READY,
        ];
    }
}
