<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\DetectsBots;
use App\Models\AccountInvitation;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The invited person enters the names (unless preset) and an address (unless preset; a preset one
 * wins over what the form sends). Same bot traps as the registration.
 */
class JoinInvitationRequest extends FormRequest
{
    use DetectsBots;

    public ?AccountInvitation $invitation = null;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $invitation = $this->invitation();
        $names = $invitation?->hasPresetName() ? ['nullable'] : ['required'];
        $email = $invitation?->email !== null ? ['nullable'] : ['required'];

        return [
            'first_name' => [...$names, 'string', 'max:100'],
            'last_name' => [...$names, 'string', 'max:100'],
            'email' => [...$email, 'string', 'email', 'max:255'],
            'rendered_at' => ['required', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $this->addBotCheck($validator, 'form');
    }

    public function invitation(): ?AccountInvitation
    {
        return $this->invitation ??= AccountInvitation::findOpenByToken((string) $this->route('token'));
    }
}
