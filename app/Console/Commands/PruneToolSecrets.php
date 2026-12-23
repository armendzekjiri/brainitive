<?php

namespace App\Console\Commands;

use App\Support\Tools\ToolSecrets;
use Illuminate\Console\Command;

/**
 * Tools → one-time secret (v1.56.0): deletes the payload (ciphertext and file) of every expired secret, removes
 * the status lines of secrets that ended more than `tools.secrets.retention_days` ago, and deletes files in
 * tool-secrets/ that no row points to any more. Scheduled every five minutes (routes/console.php).
 */
class PruneToolSecrets extends Command
{
    protected $signature = 'tools:prune-secrets';

    protected $description = 'Delete expired one-time secrets, old status lines and stray files';

    public function handle(): int
    {
        $done = ToolSecrets::prune();

        $this->info("Expired: {$done['expired']} · status lines removed: {$done['removed']} · stray files deleted: {$done['files']}");

        return self::SUCCESS;
    }
}
