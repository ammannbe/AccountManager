<?php

namespace App\Quitto;

use RuntimeException;

/**
 * Quitto is not reachable or rejected a request. Messages never contain the token.
 */
class QuittoException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors  validation errors of a 422 answer
     */
    public function __construct(string $message, public readonly ?int $status = null, public readonly array $errors = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
