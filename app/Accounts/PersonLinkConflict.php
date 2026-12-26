<?php

namespace App\Accounts;

use RuntimeException;

/**
 * The reported user clearly contradicts the person (another identity, or the identity or email
 * address belongs to someone else); an admin may still assign it with force.
 */
class PersonLinkConflict extends RuntimeException
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct(implode(' ', $reasons));
    }
}
