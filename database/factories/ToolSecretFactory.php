<?php

namespace Database\Factories;

use App\Models\ToolSecret;
use App\Models\User;
use App\Support\Tools\ToolSecrets;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A secret link that can still be opened, with a made-up payload and no file (tests of lists, states and the
 * clean-up). Its link id is random and not kept: create through App\Support\Tools\ToolSecrets when a test opens it.
 *
 * @extends Factory<ToolSecret>
 */
class ToolSecretFactory extends Factory
{
    public function definition(): array
    {
        $payload = rtrim(strtr(base64_encode(random_bytes(80)), '+/', '-_'), '=');

        return [
            'user_id' => User::factory(),
            'token_hash' => ToolSecrets::hashId(ToolSecrets::newId()),
            'payload' => $payload,
            'payload_bytes' => strlen($payload),
            'salt' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            'access_hash' => hash('sha256', Str::random(43)),
            'max_opens' => 1,
            'expires_at' => now()->addDays(7),
        ];
    }

    public function ended(string $reason, mixed $at = null): static
    {
        return $this->state(fn () => [
            'payload' => null, 'payload_bytes' => 0, 'ended_at' => $at ?? now(), 'ended_reason' => $reason,
        ]);
    }
}
