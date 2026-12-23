<?php

/*
| Tools (v1.56.0): small helpers that belong to a person, not to a workspace. The first one shares a secret
| through a link that destroys itself. The browser encrypts; this server only ever stores ciphertext, so the
| limits below are byte limits on ciphertext (see App\Support\Tools\ToolSecrets::payloadLimit()).
*/
return [
    'secrets' => [
        // characters of the text a person may share (the browser checks this; the server bounds the bytes)
        'max_text_chars' => 10000,
        // the largest file one secret may carry, in KB (25 MB). PHP's upload_max_filesize / post_max_size must allow it
        'max_file_kb' => (int) env('TOOLS_SECRETS_MAX_FILE_KB', 25600),
        // secrets of one person that still hold a payload
        'max_active' => (int) env('TOOLS_SECRETS_MAX_ACTIVE', 200),
        // stored payload of one person in bytes, text and files together (500 MB)
        'max_active_bytes' => (int) env('TOOLS_SECRETS_MAX_ACTIVE_BYTES', 524288000),
        // wrong passphrases before the secret is destroyed
        'max_passphrase_attempts' => 5,
        // emailed code: minutes it works, wrong tries per code, seconds between two codes, codes per secret
        'code_minutes' => 10,
        'code_max_attempts' => 5,
        'code_resend_seconds' => 60,
        'max_codes' => 20,
        // code mails to one address in an hour, over all secrets of all people (nobody is mail-bombed through this tool)
        'code_mails_per_hour' => 10,
        // days a status line stays in "My links" after the secret ended (its payload is gone at once)
        'retention_days' => 30,
    ],
];
