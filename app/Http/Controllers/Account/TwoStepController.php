<?php

namespace App\Http\Controllers\Account;

use App\Auth\RecoveryCodes;
use App\Auth\Totp;
use App\Auth\TrustedBrowsers;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\View;

/**
 * Turn on two-step verification with an authenticator app: scan the QR code
 * (or type the key), enter a code to prove it works, keep the recovery codes.
 * The new key waits in the session, encrypted, until a code confirms it.
 * Required for the Super Admin and CEOs, optional for everyone else.
 */
class TwoStepController extends Controller
{
    private const SETUP_KEY = 'two_step.setup';

    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if ($user->hasTwoStep()) {
            return redirect()->route('account.security');
        }

        $secret = $this->setupSecret($request) ?? Totp::newSecret();
        $request->session()->put(self::SETUP_KEY, Crypt::encryptString($secret));
        $uri = Totp::uri($secret, $user->email, (string) config('app.name'));

        return view('account.two-step', [
            'active' => 'security',
            'required' => $user->requiresTwoStep(),
            'qr' => Totp::qrSvg($uri),
            'key' => Totp::grouped($secret),
            'uri' => $uri,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $secret = $this->setupSecret($request);
        if ($user->hasTwoStep() || ! $secret) {
            return redirect()->route('account.security');
        }

        $step = Totp::verify($secret, (string) $request->input('code'));
        if ($step === null) {
            return back()->withErrors(['code' => 'That code did not work. Make sure the app shows '.config('app.name').' and try the newest code.']);
        }

        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step])->save();
        $codes = RecoveryCodes::replace($user);
        $request->session()->forget(self::SETUP_KEY);
        ActivityEntry::record('access.two_step_enabled', subject: $user);

        return redirect()->route('account.recovery-codes')->with('recovery_codes', $codes);
    }

    /** The recovery codes, right after they were made. Shown once. */
    public function codes(Request $request): View|RedirectResponse
    {
        $codes = $request->session()->get('recovery_codes');

        return $codes
            ? view('account.recovery-codes', ['active' => 'security', 'codes' => $codes])
            : redirect()->route('account.security');
    }

    public function replaceCodes(Request $request): RedirectResponse
    {
        $request->validateWithBag('codes', ['password' => ['required', 'string', 'current_password']],
            ['password.current_password' => 'That is not your current password.']);
        $user = $request->user();
        abort_unless($user->hasTwoStep(), 404);

        $codes = RecoveryCodes::replace($user);
        ActivityEntry::record('access.recovery_codes_replaced', subject: $user);

        return redirect()->route('account.recovery-codes')->with('recovery_codes', $codes);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_if($user->requiresTwoStep() || ! $user->hasTwoStep(), 404);
        $request->validateWithBag('off', ['password' => ['required', 'string', 'current_password']],
            ['password.current_password' => 'That is not your current password.']);

        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
        TrustedBrowsers::detach($request, passwordChecked: true); // the save forgot every trusted browser (User::booted); this session goes on
        ActivityEntry::record('access.two_step_disabled', subject: $user);

        return redirect()->route('account.security')->with('status', 'Two-step verification is off.');
    }

    private function setupSecret(Request $request): ?string
    {
        $stored = $request->session()->get(self::SETUP_KEY);
        if (! is_string($stored)) {
            return null;
        }
        try {
            return Crypt::decryptString($stored);
        } catch (\Throwable) {
            return null;
        }
    }
}
