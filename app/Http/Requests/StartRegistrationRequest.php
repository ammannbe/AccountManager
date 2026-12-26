<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\DetectsBots;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StartRegistrationRequest extends FormRequest
{
    use DetectsBots;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'rendered_at' => ['required', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $this->addBotCheck($validator, 'email');
    }
}
