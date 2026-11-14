<?php

namespace App\Http\Controllers;

/** Validation rules shared by the invitation, password reset and security screens. */
final class AccountRules
{
    public const PASSWORD_MIN = 12;

    /** 12 characters or more; paste and password managers welcome (WCAG 2.2, 3.3.8). */
    public static function password(): array
    {
        return ['required', 'string', 'min:'.self::PASSWORD_MIN, 'max:200', 'confirmed'];
    }

    public static function name(): array
    {
        return ['required', 'string', 'max:120'];
    }
}
