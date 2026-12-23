<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Tools → one-time secret links (v1.56.0, App\Support\Tools\ToolSecrets). The browser encrypts: `payload` and the
| file under `file_path` are ciphertext, the key never reaches this server. Of the link's id only the sha256 is
| kept; of the link key and of a passphrase only the sha256 of values the browser derives from them (`access_hash`,
| `proof_hash`); of an emailed code only an HMAC.
| A row loses its payload the moment it ends and stays as a status line until tools:prune-secrets removes it.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tool_secrets', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // personal data of its creator: it goes with the account
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            // a plain name the creator gives the link; not encrypted
            $table->string('label', 120)->nullable();

            // ciphertext (base64url) and the encrypted file on the private disk; null once the secret ended
            $table->longText('payload')->nullable();
            $table->unsignedBigInteger('payload_bytes')->default(0);
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('file_bytes')->default(0);
            $table->boolean('has_file')->default(false);

            // key derivation in the browser: the salt always, the iterations only with a passphrase
            $table->string('salt', 32);
            // proves the opener has the whole link (the key after #), without telling the server the key
            $table->char('access_hash', 64);
            $table->unsignedInteger('kdf_iterations')->nullable();
            $table->char('proof_hash', 64)->nullable();
            $table->unsignedTinyInteger('passphrase_attempts')->default(0);

            // "only for one email address": the address (encrypted cast) and the current emailed code
            $table->text('recipient_email')->nullable();
            $table->char('code_hash', 64)->nullable();
            $table->timestamp('code_expires_at')->nullable();
            $table->unsignedTinyInteger('code_attempts')->default(0);
            $table->timestamp('code_sent_at')->nullable();
            $table->unsignedSmallInteger('codes_sent')->default(0);

            $table->boolean('notify_on_open')->default(false);
            $table->unsignedTinyInteger('max_opens')->default(1);
            $table->unsignedTinyInteger('opens_count')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('last_opened_at')->nullable();
            // used_up | expired | wrong_passphrase | deleted
            $table->timestamp('ended_at')->nullable();
            $table->string('ended_reason', 20)->nullable();
            $table->timestamps();

            // "My links" and the per-person limits (also the index of the foreign key)
            $table->index(['user_id', 'id']);
            // the clean-up: what expired, what ended long ago
            $table->index(['ended_at', 'expires_at']);
            // which rows still point to a file (stray files, account deletion)
            $table->index('file_path');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tool_secrets');
    }
};
