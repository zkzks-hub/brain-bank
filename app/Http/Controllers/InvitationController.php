<?php

namespace App\Http\Controllers;

use App\Auth\SignIn;
use App\Models\ActivityEntry;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The invited person opens the link, sets a password and is signed in. The
 * account and its membership are created here, in one transaction, and the
 * link stops working. An email that already has an account (invited twice,
 * or by two companies) gets the membership only: its password stays.
 */
class InvitationController extends Controller
{
    public function show(string $token): View|Response
    {
        $invitation = Invitation::findByToken($token);
        if (! $invitation?->usable()) {
            return $this->closed();
        }

        return view('auth.invitation', [
            'invitation' => $invitation->load('tenant'),
            'token' => $token,
            'hasAccount' => User::where('email', $invitation->email)->exists(),
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse|Response
    {
        $found = Invitation::findByToken($token);
        if (! $found?->usable()) {
            return $this->closed();
        }

        $data = User::where('email', $found->email)->exists()
            ? []
            : $request->validate(['name' => AccountRules::name(), 'password' => AccountRules::password()]);

        $result = DB::transaction(function () use ($found, $data) {
            $invitation = Invitation::whereKey($found->id)->lockForUpdate()->first();
            if (! $invitation->usable()) {
                return null;
            }

            $user = User::where('email', $invitation->email)->lockForUpdate()->first();
            $existing = $user !== null;
            if ($existing && ! $user->isActive()) {
                return null;
            }

            if (! $existing) {
                if (! isset($data['password'])) {
                    return null; // the account was removed between the check and now
                }
                $user = new User(['name' => $data['name'], 'email' => $invitation->email, 'password' => $data['password']]);
                $user->forceFill(['status' => 'active'])->save();
            }

            $department = $invitation->level === 'member' ? $invitation->department()->inUse()->first() : null;
            Membership::firstOrCreate(
                ['tenant_id' => $invitation->tenant_id, 'user_id' => $user->id],
                ['level' => $invitation->level, 'department_id' => $department?->id,
                    'permissions' => Membership::startingPermissions($invitation->level, $department), 'status' => 'active'],
            );
            $invitation->forceFill(['accepted_at' => now(), 'user_id' => $user->id])->save();

            ActivityEntry::record('invitation.accepted', $invitation->tenant, $invitation,
                after: ['email' => $invitation->email, 'level' => $invitation->level], actor: $user);
            if (! $existing) {
                ActivityEntry::record('access.password_set', subject: $user, actor: $user);
            }

            return [$user, $existing];
        });

        if (! $result) {
            return $this->closed();
        }
        [$user, $existing] = $result;

        if ($existing) {
            return redirect('/')->withInput(['email' => $user->email])
                ->with('status', 'You already have an account, so your password stays the same. Sign in to see the new company.');
        }

        SignIn::complete($request, $user, 'invitation');

        return redirect('/');
    }

    /** One answer for unknown, used, cancelled and expired links, so a link tells nothing about others. */
    private function closed(): Response
    {
        return response()->view('auth.invitation-closed', [], 410);
    }
}
