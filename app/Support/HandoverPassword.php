<?php

namespace App\Support;

/**
 * A strong random password that a person can type from a note: 4 groups of 5 characters without
 * look-alikes (no 0/O, 1/l/I), about 113 bits. Shown once to the staff member who hands it over;
 * never stored or logged.
 */
final class HandoverPassword
{
    private const ALPHABET = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function generate(): string
    {
        $groups = [];

        for ($group = 0; $group < 4; $group++) {
            $chars = '';

            for ($i = 0; $i < 5; $i++) {
                $chars .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }

            $groups[] = $chars;
        }

        return implode('-', $groups);
    }
}
