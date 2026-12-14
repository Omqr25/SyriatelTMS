<?php

namespace App\Http\Requests\Auth;

use Illuminate\Validation\Rules\Password;

final class NewPassword
{
    public static function rules(): array
    {
        return [
            'bail', 'required', 'string', 'confirmed', Password::min(12)->letters()->numbers(),
            // bcrypt truncates at 72 bytes, including multibyte characters.
            static function (string $attribute, string $value, $fail): void {
                if (strlen($value) > 72) {
                    $fail(__('auth.password_bytes'));
                }
            },
        ];
    }
}
