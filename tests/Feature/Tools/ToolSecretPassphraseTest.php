<?php

namespace Tests\Feature\Tools;

use App\Models\ToolSecret;
use Illuminate\Support\Facades\Storage;

/**
 * Tools → one-time secret: the passphrase. The server only ever sees a proof the browser derived from the
 * passphrase and the link key; it keeps its hash and counts the wrong ones.
 */
class ToolSecretPassphraseTest extends ToolSecretsTestCase
{
    private function protected(array $overrides = []): array
    {
        return $this->secret($overrides + ['proof' => self::value('proof'), 'kdf_iterations' => 600000]);
    }

    public function test_the_right_proof_opens_the_secret(): void
    {
        [$id, $secret] = $this->protected();

        [$header] = $this->envelope($this->reveal($id, ['proof' => self::value('proof')]));

        $this->assertSame($secret->payload, $header['payload']);
        $this->assertSame(ToolSecret::USED_UP, $secret->fresh()->state());
    }

    public function test_without_a_proof_nothing_is_counted_and_nothing_is_revealed(): void
    {
        [$id, $secret] = $this->protected();

        foreach ([[], ['proof' => ''], ['proof' => 'too short'], ['proof' => ['a']]] as $attempt) {
            $this->reveal($id, $attempt)->assertStatus(422)->assertExactJson(['state' => 'passphrase_required', 'attempts_left' => null]);
        }

        $this->assertSame(0, $secret->fresh()->passphrase_attempts);
        $this->assertSame(0, $secret->fresh()->opens_count);
    }

    public function test_a_wrong_proof_is_counted_and_does_not_spend_an_open(): void
    {
        [$id, $secret] = $this->protected();

        $this->reveal($id, ['proof' => self::value('wrong 1')])->assertStatus(422)->assertExactJson(['state' => 'passphrase_wrong', 'attempts_left' => 4]);
        $this->reveal($id, ['proof' => self::value('wrong 2')])->assertStatus(422)->assertExactJson(['state' => 'passphrase_wrong', 'attempts_left' => 3]);

        $secret->refresh();
        $this->assertSame(2, $secret->passphrase_attempts);
        $this->assertSame(0, $secret->opens_count);
        $this->assertNotNull($secret->payload);

        // the right one still works afterwards
        [$header] = $this->envelope($this->reveal($id, ['proof' => self::value('proof')]));
        $this->assertSame(0, $header['opens_left']);
    }

    public function test_the_fifth_wrong_proof_destroys_the_secret_with_its_payload_and_file(): void
    {
        [$id, $secret] = $this->protected(['max_opens' => 5, 'file' => $this->blob(random_bytes(800))]);
        $path = $secret->file_path;
        Storage::disk('local')->assertExists($path);

        foreach ([4, 3, 2, 1] as $left) {
            $this->reveal($id, ['proof' => self::value("wrong {$left}")])->assertStatus(422)->assertJsonPath('attempts_left', $left);
        }
        $this->reveal($id, ['proof' => self::value('wrong 0')])->assertStatus(410)->assertExactJson(['state' => 'destroyed', 'attempts_left' => 0]);

        $secret->refresh();
        $this->assertNull($secret->payload);
        $this->assertNull($secret->file_path);
        $this->assertNull($secret->proof_hash);
        $this->assertSame(5, $secret->passphrase_attempts);
        $this->assertSame(0, $secret->opens_count);
        $this->assertSame(ToolSecret::WRONG_PASSPHRASE, $secret->state());
        Storage::disk('local')->assertMissing($path);
        $this->assertSame([], $this->storedFiles());

        // gone for everyone, also with the right passphrase
        $this->reveal($id, ['proof' => self::value('proof')])->assertNotFound()->assertExactJson(['state' => 'gone', 'attempts_left' => null]);
        $this->get(route('tools.secrets.open', ['id' => $id]))->assertNotFound();
    }

    public function test_wrong_attempts_are_not_forgotten_after_a_successful_open(): void
    {
        [$id, $secret] = $this->protected(['max_opens' => 3]);

        foreach (range(1, 3) as $i) {
            $this->reveal($id, ['proof' => self::value("wrong {$i}")])->assertStatus(422);
        }
        $this->reveal($id, ['proof' => self::value('proof')])->assertOk();
        // two more wrong ones (five in all) destroy what is left
        $this->reveal($id, ['proof' => self::value('wrong 4')])->assertStatus(422)->assertJsonPath('attempts_left', 1);
        $this->reveal($id, ['proof' => self::value('wrong 5')])->assertStatus(410);

        $this->assertSame(ToolSecret::WRONG_PASSPHRASE, $secret->fresh()->state());
        $this->assertSame(1, $secret->fresh()->opens_count);
    }
}
