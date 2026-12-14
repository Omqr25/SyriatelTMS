<?php

namespace App\Http\Requests\Auth;

use Illuminate\Validation\Rules\Password;

final class NewPassword
{
    public static function rules(): array
    {
        return [
            'bail', 'required', 'string', 'confirmed', Password::min(config('auth.accounts.password_min'))->letters()->mixedCase()->numbers()->symbols(),
            // bcrypt truncates at 72 bytes, including multibyte characters.
            static function (string $attribute, string $value, $fail): void {
                if (strlen($value) > 72) {
                    $fail(__('auth.password_bytes'));
                }
            },
        ];
    }
}
