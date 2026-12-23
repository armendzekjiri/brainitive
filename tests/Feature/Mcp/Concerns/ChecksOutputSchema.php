<?php

namespace Tests\Feature\Mcp\Concerns;

use App\Mcp\Servers\BrainitiveServer;
use App\Models\User;
use Illuminate\Testing\Fluent\AssertableJson;

/**
 * Strict MCP clients check a tool's answer against its declared output schema and drop the whole answer when a
 * declared string comes back null (KNOWLEDGE → MCP output). This compares the two: every answered field is
 * declared, and has the declared type.
 */
trait ChecksOutputSchema
{
    /**
     * Call the tool and compare its answer with its output schema.
     *
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> the answer
     */
    protected function assertAnswerMatchesSchema(User $user, string $tool, array $arguments): array
    {
        $content = [];
        BrainitiveServer::actingAs($user)->tool($tool, $arguments)->assertOk()
            ->assertStructuredContent(function (AssertableJson $json) use (&$content) {
                $content = $json->toArray();

                return $json->etc();
            });

        $schema = json_decode((string) json_encode(app($tool)->toArray()['outputSchema']), true);
        $this->assertSame([], self::schemaViolations($schema, $content, class_basename($tool)), 'The answer does not match the declared output schema.');

        return $content;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private static function schemaViolations(array $schema, mixed $value, string $path): array
    {
        $types = (array) ($schema['type'] ?? []);
        $is = match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) && ($value === [] || array_is_list($value)) => 'array',
            default => 'object',
        };
        // JSON has one number type; an empty list and an empty object look the same in PHP
        $fits = in_array($is, $types, true)
            || ($is === 'integer' && in_array('number', $types, true))
            || ($value === [] && in_array('object', $types, true));
        if (! $fits) {
            return ["{$path}: {$is}, declared ".implode('|', $types)];
        }

        $violations = [];
        if ($is === 'object') {
            foreach ($value as $key => $item) {
                $violations = [...$violations, ...(isset($schema['properties'][$key])
                    ? self::schemaViolations($schema['properties'][$key], $item, "{$path}.{$key}")
                    : ["{$path}.{$key}: not declared"])];
            }
            foreach (array_keys($schema['properties'] ?? []) as $key) {
                if (! array_key_exists($key, $value)) {
                    $violations[] = "{$path}.{$key}: declared, not answered";
                }
            }
        }
        if ($is === 'array' && isset($schema['items'])) {
            foreach ($value as $index => $item) {
                $violations = [...$violations, ...self::schemaViolations($schema['items'], $item, "{$path}[{$index}]")];
            }
        }

        return $violations;
    }
}
