<?php

namespace App\Http\Requests\Account;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    /** The account page shows each form's errors beside that form. */
    protected $errorBag = 'profile';

    /** Back to this form on the account page, where its errors show. */
    protected function getRedirectUrl(): string
    {
        return route('account').'#profile';
    }

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->user()->getKey())],
            // A new address is a new way into the account, so it needs the
            // current password; a name change alone does not.
            'current_password' => [
                Rule::requiredIf(fn (): bool => $this->changesEmail()),
                'nullable',
                'string',
                'current_password:web',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => 'Enter your current password to change your email address.',
            'current_password.current_password' => 'That is not your current password.',
        ];
    }

    public function changesEmail(): bool
    {
        return (string) $this->input('email') !== (string) $this->user()->email;
    }
}
