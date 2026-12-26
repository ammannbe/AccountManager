<?php

namespace App\Http\Requests;

use App\Accounts\InvitationsWithoutEmail;
use App\Http\Controllers\ServicePasswordController;
use App\Http\Requests\Concerns\DetectsBots;
use App\Models\AccountInvitation;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * The invited person enters the names (unless preset) and an address (unless preset; a preset one
 * wins over what the form sends). Without an email (AccountInvitation::needsEmail() false) the address
 * is optional and the person chooses the password of the services that have one (min. 12 characters
 * like the portal; never flashed back into the session). Same bot traps as the registration.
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

        if ($invitation !== null && ! $invitation->needsEmail()) {
            $password = app(InvitationsWithoutEmail::class)->passwordServices($invitation)->isNotEmpty()
                ? ['password' => ['required', 'string', 'confirmed', 'max:256', Password::min(ServicePasswordController::MIN_LENGTH)]]
                : [];

            return [
                'first_name' => [...$names, 'string', 'max:100'],
                'last_name' => [...$names, 'string', 'max:100'],
                'email' => ['nullable', 'string', 'email', 'max:255'],
                ...$password,
                'rendered_at' => ['required', 'string'],
            ];
        }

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
