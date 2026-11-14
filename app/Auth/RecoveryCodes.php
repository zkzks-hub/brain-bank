<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * Eight one-time recovery codes for when the phone with the authenticator
 * app is lost. Shown once; only a keyed hash of each is stored (HMAC with the
 * app key, so a copy of the database alone does not reveal them). A code is
 * removed when it is used.
 */
final class RecoveryCodes
{
    public const COUNT = 8;

    /** New codes for the account (saved). Returns the plain codes to show once. */
    public static function replace(User $user): array
    {
        $codes = array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, self::COUNT));
        $user->forceFill(['two_factor_recovery_codes' => array_map(self::hash(...), $codes)])->save();

        return $codes;
    }

    public static function left(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }

    /** True when $code is one of the account's codes; that code is then used up. */
    public static function use(User $user, string $code): bool
    {
        $code = Str::lower(preg_replace('/\s+/', '', $code));
        if (! preg_match('/^[a-z0-9]{5}-[a-z0-9]{5}$/', $code)) {
            return false;
        }

        $hashes = $user->two_factor_recovery_codes ?? [];
        $hash = self::hash($code);
        foreach ($hashes as $i => $stored) {
            if (hash_equals($stored, $hash)) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    private static function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
