<?php

namespace App\Support\Filters;

use RuntimeException;

/** A filter query that cannot be read: what is wrong, and where (character offset, 0-based). */
class FilterSyntaxError extends RuntimeException
{
    public function __construct(string $message, public readonly int $position = 0)
    {
        parent::__construct($message);
    }
}
