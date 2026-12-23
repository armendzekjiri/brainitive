<?php

namespace App\Support\Tools;

use DomainException;

/**
 * A secret cannot be stored: the file is too large, or the person holds too many / too much already.
 * `field` is the form field the message belongs to (`file`, or `limit` for the person's own limits).
 */
class ToolSecretLimit extends DomainException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
