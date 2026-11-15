<?php

namespace App\Http\Controllers\Account;

use App\Auth\RecoveryCodes;
use App\Auth\SignIn;
use App\Auth\Totp;
use App\Auth\TrustedBrowsers;
use App\Http\Controllers\Controller;
use App\Mail\TwoStepMoved;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/**
 * Move two-step verification to a new phone (quality review M12), for every
 * account that has it, also those that must keep it on (Super Admin, CEOs):
 *
 *   1. prove it is you: your password and a code from the old phone, or a
 *      recovery code (used up like at sign-in);
 *   2. scan the new key with the new phone and enter a code from it.
 *
 * Until step 2 the old phone keeps working; the new key waits in the session,
 * encrypted, for MOVE_SECONDS. Wrong passwords or codes here count on their
 * own limit (MAX_TRIES per LIMIT_SECONDS for the account), not on the sign-in
 * lock, so a typo while signed in never locks you out of signing in.
 * A new key forgets every trusted browser (User::booted); this session goes on.
 */
class TwoStepMoveController extends Controller
{
    public const SESSION = 'two_step.move';

    public const MOVE_SECONDS = 600;

    public const MAX_TRIES = 5;

    public const LIMIT_SECONDS = 900;

    /** Step 2: the new key, while step 1 is fresh. */
    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        $pending = $this->pending($request, $user);
        if (! $pending) {
            return redirect()->route('account.security');
        }

        $uri = Totp::uri($pending['secret'], $user->email, (string) config('app.name'));

        return view('account.two-step-move', [
            'active' => 'security',
            'qr' => Totp::qrSvg($uri),
            'key' => Totp::grouped($pending['secret']),
            'uri' => $uri,
            'minutes' => intdiv(self::MOVE_SECONDS, 60),
            'usedRecoveryCode' => $pending['proof'] === 'recovery code',
            'codesLeft' => RecoveryCodes::left($user),
        ]);
    }

    /** Step 1: password and a code from the old phone or a recovery code. */
    public function start(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasTwoStep(), 404);
        $request->validateWithBag('move', [
            'password' => ['required', 'string', 'max:1024'],
            'code' => ['required', 'string', 'max:64'],
        ], [
            'password.required' => 'Enter your password.',
            'code.required' => 'Enter a code from your old phone, or a recovery code.',
        ]);

        $key = self::limitKey($user);
        if (RateLimiter::tooManyAttempts($key, self::MAX_TRIES)) {
            return $this->refuse('code', 'Too many wrong tries. Wait '.self::wait(RateLimiter::availableIn($key)).' and try again.');
        }
        if (! Hash::check((string) $request->input('password'), $user->password)) {
            RateLimiter::hit($key, self::LIMIT_SECONDS);

            return $this->refuse('password', 'That is not your current password.');
        }
        $proof = SignIn::useCode($user, (string) $request->input('code'));
        if (! $proof) {
            RateLimiter::hit($key, self::LIMIT_SECONDS);

            return $this->refuse('code', 'That code did not work. Use the newest code from your old phone, or one of your recovery codes.');
        }

        RateLimiter::clear($key);
        $request->session()->put(self::SESSION, [
            'user' => $user->getKey(),
            'secret' => Crypt::encryptString(Totp::newSecret()),
            'since' => now()->getTimestamp(),
            'proof' => $proof === 'two-step' ? 'old phone' : 'recovery code',
        ]);

        return redirect()->route('account.two-step.move');
    }

    /** Step 2 done: a code from the new phone switches the key. */
    public function finish(Request $request): RedirectResponse
    {
        $user = $request->user();
        $pending = $this->pending($request, $user);
        if (! $pending) {
            return redirect()->route('account.security')->with('warning', 'The move took longer than '.intdiv(self::MOVE_SECONDS, 60).' minutes. Start it again; your old phone still works.');
        }

        $step = Totp::verify($pending['secret'], (string) $request->input('code'));
        if ($step === null) {
            return back()->withErrors(['code' => 'That code did not work. Enter the newest code the new phone shows for '.config('app.name').'.']);
        }

        $user->forceFill(['two_factor_secret' => $pending['secret'], 'two_factor_last_step' => $step])->save();
        $request->session()->forget(self::SESSION);
        TrustedBrowsers::detach($request, passwordChecked: true); // password typed in step 1, at most MOVE_SECONDS ago; the new key forgot every trusted browser (User::booted); this session goes on
        ActivityEntry::record('access.two_step_moved', subject: $user, after: ['method' => $pending['proof']]);
        Mail::to($user->email)->send(new TwoStepMoved($user->name, now()));

        return redirect()->route('account.security')->with('status', 'Two-step verification moved to your new phone. Codes from the old phone no longer work.');
    }

    /** Cancel: the old phone stays. */
    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESSION);

        return redirect()->route('account.security')->with('status', 'Nothing changed. Your old phone still gives your codes.');
    }

    public static function limitKey(User $user): string
    {
        return 'two-step-move:'.$user->getKey();
    }

    /** @return ?array{secret: string, proof: string} */
    private function pending(Request $request, User $user): ?array
    {
        $stored = $request->session()->get(self::SESSION);
        if (! is_array($stored) || ($stored['user'] ?? null) !== $user->getKey() || ! $user->hasTwoStep()
            || now()->getTimestamp() - (int) ($stored['since'] ?? 0) > self::MOVE_SECONDS) {
            $request->session()->forget(self::SESSION);

            return null;
        }
        try {
            return ['secret' => Crypt::decryptString((string) $stored['secret']), 'proof' => (string) $stored['proof']];
        } catch (\Throwable) {
            $request->session()->forget(self::SESSION);

            return null;
        }
    }

    private function refuse(string $field, string $message): RedirectResponse
    {
        return back()->withErrors([$field => $message], 'move');
    }

    private static function wait(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
    }
}
