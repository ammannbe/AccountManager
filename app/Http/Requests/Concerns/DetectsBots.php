<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\Crypt;

/**
 * Honeypot `website` (hidden from humans and assistive technology) and a time trap with the encrypted
 * render time (`rendered_at`) for the public forms: bots fill every field and submit right away.
 */
trait DetectsBots
{
    /**
     * Humans need longer than this to fill in the form; bots submit right away.
     */
    public const MIN_SECONDS_TO_SUBMIT = 3;

    protected function addBotCheck(Validator $validator, string $field): void
    {
        $validator->after(function (Validator $validator) use ($field): void {
            if ($this->looksLikeABot()) {
                $validator->errors()->add($field, __('Registration failed. Please try again.'));
            }
        });
    }

    private function looksLikeABot(): bool
    {
        if ($this->filled('website')) {
            return true;
        }

        try {
            $renderedAt = (int) Crypt::decryptString((string) $this->input('rendered_at'));
        } catch (DecryptException) {
            return true;
        }

        return now()->getTimestamp() - $renderedAt < self::MIN_SECONDS_TO_SUBMIT;
    }
}
