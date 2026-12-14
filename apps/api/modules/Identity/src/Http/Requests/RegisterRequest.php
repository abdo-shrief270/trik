<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

final class RegisterRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
            'workspace_name' => ['required_without:invitation', 'nullable', 'string', 'max:120'],
            // a team invitation link's token (#36): joins that workspace instead of creating one
            'invitation' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{43}$/'],
            'device_name' => ['sometimes', 'string', 'max:100'],
            // the person's language (#89); without it, the browser's (Accept-Language), else Arabic
            'locale' => ['sometimes', 'nullable', 'string', 'in:ar,en'],
        ];
    }

    /** The language chosen at sign-up, or the browser's first supported one, or Arabic (Trik's default). */
    public function locale(): string
    {
        $chosen = $this->input('locale');

        return is_string($chosen) && in_array($chosen, ['ar', 'en'], true) ? $chosen : (string) $this->getPreferredLanguage(['ar', 'en']);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }
}
