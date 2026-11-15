<?php

namespace App\Http\Controllers\Platform;

use App\Auth\SignIn;
use App\Http\Controllers\AccountRules;
use App\Http\Controllers\Controller;
use App\Mail\AddedToCompany;
use App\Mail\InvitationLink;
use App\Models\ActivityEntry;
use App\Models\Department;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * The Super Admin invites people into a company with a level (system plan
 * 5.7: only the Super Admin creates accounts). Super Admin only (route).
 *
 * New email: an invitation is emailed, and its link is shown once on the
 * company page as well, for when mail is not set up or does not arrive.
 * Email with an account already: the membership is added at once and the
 * person gets a short note.
 */
class InvitationController extends Controller
{
    public function create(Tenant $company): View
    {
        return view('platform.invitations.create', [
            'active' => 'companies',
            'company' => $company,
            'departments' => $company->departments()->inUse()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, Tenant $company): RedirectResponse
    {
        $request->merge(['email' => SignIn::normalise($request->input('email'))]);
        $data = $request->validate([
            'name' => AccountRules::name(),
            'email' => ['required', 'string', 'email', 'max:254'],
            'level' => ['required', Rule::in(array_keys(Membership::LEVELS))],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('tenant_id', $company->id)->whereNull('retired_at')],
        ], ['department_id.exists' => 'Choose one of the company\'s departments.']);
        $level = Membership::LEVELS[$data['level']];
        // CEOs belong to no department (system plan 5.1).
        $department = $data['level'] === 'member' && ! empty($data['department_id']) ? Department::find($data['department_id']) : null;

        if ($user = User::where('email', $data['email'])->first()) {
            $this->refuseExisting($user, $company);

            $membership = Membership::create(['tenant_id' => $company->id, 'user_id' => $user->id, 'level' => $data['level'],
                'department_id' => $department?->id, 'permissions' => Membership::startingPermissions($data['level'], $department), 'status' => 'active']);
            ActivityEntry::record('membership.created', $company, $membership,
                after: array_filter(['account' => $user->email, 'level' => $data['level'], 'department' => $department?->name]));
            $this->mail($user->email, new AddedToCompany($user->name, $company->name, $level));

            return redirect()->route('platform.companies.show', $company)
                ->with('status', "{$user->name} already had an account and now has access to {$company->name} as {$level}.");
        }

        if ($company->invitations()->open()->where('email', $data['email'])->where('expires_at', '>', now())->exists()) {
            throw ValidationException::withMessages(['email' => 'An invitation to this email is already waiting. Send it again from the company page instead.']);
        }

        [$invitation, $token] = DB::transaction(function () use ($company, $data, $department, $request) {
            $invitation = new Invitation(['tenant_id' => $company->id, 'email' => $data['email'], 'name' => $data['name'],
                'level' => $data['level'], 'department_id' => $department?->id, 'invited_by' => $request->user()->id]);
            $token = $invitation->issueToken();
            $invitation->save();
            ActivityEntry::record('invitation.sent', $company, $invitation,
                after: array_filter(['email' => $invitation->email, 'level' => $invitation->level, 'department' => $department?->name]));

            return [$invitation, $token];
        });

        return $this->sent($company, $invitation, $token, 'Invitation created.');
    }

    public function resend(Tenant $company, int $invitation): RedirectResponse
    {
        $invitation = $company->invitations()->open()->findOrFail($invitation);
        $token = $invitation->issueToken();
        $invitation->save();
        ActivityEntry::record('invitation.resent', $company, $invitation, after: ['email' => $invitation->email]);

        return $this->sent($company, $invitation, $token, 'Invitation sent again. The earlier link no longer works.');
    }

    public function destroy(Tenant $company, int $invitation): RedirectResponse
    {
        $invitation = $company->invitations()->open()->findOrFail($invitation);
        $invitation->forceFill(['cancelled_at' => now()])->save();
        ActivityEntry::record('invitation.cancelled', $company, $invitation, after: ['email' => $invitation->email]);

        return redirect()->route('platform.companies.show', $company)->with('status', "Invitation for {$invitation->email} cancelled. Its link no longer works.");
    }

    private function refuseExisting(User $user, Tenant $company): void
    {
        $problem = match (true) {
            $user->is_super_admin => 'This is the Super Admin account. It can open every company already.',
            ! $user->isActive() => 'This account is disabled. Enable it before giving it access.',
            $user->memberships()->where('tenant_id', $company->id)->exists() => "This person is already in {$company->name}.",
            default => null,
        };

        if ($problem) {
            throw ValidationException::withMessages(['email' => $problem]);
        }
    }

    private function sent(Tenant $company, Invitation $invitation, string $token, string $status): RedirectResponse
    {
        $link = Invitation::link($token);
        $mailed = $this->mail($invitation->email, new InvitationLink(
            $invitation->name, $company->name, Membership::LEVELS[$invitation->level] ?? $invitation->level, $link,
        ));

        return redirect()->route('platform.companies.show', $company)
            ->with('status', $status)
            ->with('invitation_link', ['email' => $invitation->email, 'link' => $link, 'mailed' => $mailed]);
    }

    /**
     * Queued: the background worker sends it within a minute or two, so a slow
     * mail server never holds this page (quality review L10). False when it
     * could not be queued or mail only goes to the log; the link is shown either way.
     */
    private function mail(string $to, $mailable): bool
    {
        try {
            Mail::to($to)->queue($mailable);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return config('mail.default') !== 'log';
    }
}
