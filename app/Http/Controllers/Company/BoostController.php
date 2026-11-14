<?php

namespace App\Http\Controllers\Company;

use App\Ai\AccountAi;
use App\Ai\Providers;
use App\Ai\Tasks;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\AiBoost;
use App\Models\AiModel;
use App\Models\Membership;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Boosts (system plan 8.7, CEO desk "Boosts"): more effort for one person,
 * for one task or all their AI features, with a reason, an expiry and a cost
 * limit, logged. A member asks from My profile; the company's CEOs and the
 * Super Admin grant, decline or end them. A CEO's boost draws on the company's
 * cap and cannot set a model; the Super Admin's can.
 */
class BoostController extends Controller
{
    public function index(Request $request): View
    {
        $company = Workspace::current()?->tenant;
        abort_unless($request->user()->managesPeopleIn($company), 404);
        $boosts = AiBoost::query()->where('tenant_id', $company->id)->with(['membership.user', 'aiModel', 'decider', 'requester']);

        return view('boosts.index', [
            'active' => 'boosts',
            'company' => $company,
            'requests' => (clone $boosts)->where('status', 'requested')->orderBy('id')->get(),
            'live' => (clone $boosts)->live()->orderBy('expires_at')->get(),
            'past' => (clone $boosts)->where(fn ($q) => $q->whereIn('status', ['declined', 'revoked'])
                ->orWhere(fn ($q) => $q->where('status', 'granted')->where('expires_at', '<=', now())))
                ->orderByDesc('id')->limit(20)->get(),
            'people' => Membership::query()->where('tenant_id', $company->id)->where('status', 'active')
                ->with(['user', 'department'])->get()
                ->filter(fn (Membership $m) => $this->mayBoost($request->user(), $m))
                ->sortBy(fn (Membership $m) => mb_strtolower($m->user->name))->values(),
            'models' => $request->user()->is_super_admin ? AccountAi::models($company) : collect(), // a CEO cannot change the model
        ]);
    }

    /** Grant a boost nobody asked for. */
    public function store(Request $request): RedirectResponse
    {
        $membership = Membership::query()->with(['tenant', 'user'])->findOrFail((int) $request->input('membership_id'));
        $this->authorizeFor($request->user(), $membership);
        $data = $this->validated($request, $membership);

        $boost = AiBoost::create($data + ['tenant_id' => $membership->tenant_id, 'membership_id' => $membership->id, 'status' => 'granted',
            'decided_by' => $request->user()->id, 'decided_at' => now()]);
        $this->log('ai.boost_granted', $boost, $membership);

        return back()->with('status', "Boost granted to {$membership->user->name} until {$boost->expires_at->format('j M, H:i')} UTC.");
    }

    /** Grant what a person asked for, with the granter's effort, limit, expiry and reason. */
    public function grant(Request $request, AiBoost $boost): RedirectResponse
    {
        $membership = $boost->membership()->with(['tenant', 'user'])->firstOrFail();
        $this->authorizeFor($request->user(), $membership);
        $this->refuseUnless($boost->status === 'requested', 'This request was already answered.');
        $boost->update($this->validated($request, $membership) + ['status' => 'granted', 'decided_by' => $request->user()->id, 'decided_at' => now()]);
        $this->log('ai.boost_granted', $boost, $membership);

        return back()->with('status', "Boost granted to {$membership->user->name} until {$boost->expires_at->format('j M, H:i')} UTC.");
    }

    public function decline(Request $request, AiBoost $boost): RedirectResponse
    {
        $membership = $boost->membership()->with(['tenant', 'user'])->firstOrFail();
        $this->authorizeFor($request->user(), $membership);
        $this->refuseUnless($boost->status === 'requested', 'This request was already answered.');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $boost->update(['status' => 'declined', 'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
            'decided_by' => $request->user()->id, 'decided_at' => now()]);
        $this->log('ai.boost_declined', $boost, $membership);

        return back()->with('status', "Request from {$membership->user->name} declined.");
    }

    /** End a granted boost before its expiry. */
    public function revoke(Request $request, AiBoost $boost): RedirectResponse
    {
        $membership = $boost->membership()->with(['tenant', 'user'])->firstOrFail();
        $this->authorizeFor($request->user(), $membership);
        $this->refuseUnless($boost->isLive(), 'This boost has already ended.');
        $boost->update(['status' => 'revoked']);
        $this->log('ai.boost_revoked', $boost, $membership);

        return back()->with('status', "The boost for {$membership->user->name} has ended.");
    }

    /** A person asks for more effort (My profile). One open request at a time. */
    public function ask(Request $request): RedirectResponse
    {
        $membership = $request->user()->membershipIn(Workspace::current()?->tenant);
        abort_unless($membership !== null, 404);
        $data = $request->validate([
            'task' => ['nullable', Rule::in(array_keys(Tasks::personal()))],
            'effort' => ['required', Rule::in(array_keys(Providers::EFFORT))],
            'request_reason' => ['required', 'string', 'max:500'],
        ], ['request_reason.required' => 'Say what the extra effort is for.']);
        $this->refuseUnless(! AiBoost::query()->where('membership_id', $membership->id)->where('status', 'requested')->exists(),
            'You already have a request waiting. Your CEO or the Super Admin will answer it.');

        $boost = AiBoost::create(['tenant_id' => $membership->tenant_id, 'membership_id' => $membership->id, 'status' => 'requested',
            'task' => $data['task'] ?? null, 'effort' => $data['effort'], 'request_reason' => trim($data['request_reason']),
            'requested_by' => $request->user()->id]);
        $this->log('ai.boost_requested', $boost, $membership);

        return back()->with('status', 'Request sent. Your CEO and the Super Admin see it on their Boosts screen.');
    }

    /** The Super Admin boosts anyone; a CEO boosts the people they manage, never themselves. */
    private function mayBoost(User $actor, Membership $membership): bool
    {
        return $membership->isActive() && $membership->editableBy($actor);
    }

    private function authorizeFor(User $actor, Membership $membership): void
    {
        abort_unless($actor->managesPeopleIn($membership->tenant), 404);
        $this->refuseUnless($this->mayBoost($actor, $membership), $membership->isActive()
            ? 'Only the Super Admin can boost this person.' : 'This person is disabled in the company.');
    }

    private function validated(Request $request, Membership $membership): array
    {
        $superAdmin = $request->user()->is_super_admin;
        $data = $request->validate([
            'task' => ['nullable', Rule::in(array_keys(Tasks::personal()))],
            'effort' => ['required', Rule::in(array_keys(Providers::EFFORT))],
            'ai_model_id' => $superAdmin ? ['nullable', 'integer', Rule::exists('ai_models', 'id')->where('active', true)] : ['prohibited'],
            'cost_limit' => ['required', 'numeric', 'min:0.01', 'max:1000'],
            'hours' => ['required', 'integer', Rule::in(array_keys(AiBoost::DURATIONS))],
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'ai_model_id.prohibited' => 'Only the Super Admin can change the model.',
            'cost_limit.required' => 'Set how much this boost may spend.',
            'cost_limit.numeric' => 'Type an amount in dollars, like 2 or 2.50.',
            'cost_limit.min' => 'The limit must be at least $0.01.',
            'cost_limit.max' => 'A boost cannot spend more than $1,000.',
            'reason.required' => 'Say why, for the log.',
        ]);
        if (! empty($data['ai_model_id']) && $reason = AccountAi::refusal(AiModel::with('provider')->find($data['ai_model_id']), $membership->tenant)) {
            throw ValidationException::withMessages(['ai_model_id' => $reason]);
        }

        return [
            'task' => $data['task'] ?? null ?: null,
            'effort' => $data['effort'],
            'ai_model_id' => ($data['ai_model_id'] ?? null) ? (int) $data['ai_model_id'] : null,
            'cost_limit' => round((float) $data['cost_limit'], 2),
            'expires_at' => now()->addHours((int) $data['hours']),
            'reason' => trim($data['reason']),
        ];
    }

    private function log(string $action, AiBoost $boost, Membership $membership): void
    {
        $model = $boost->ai_model_id ? AiModel::with('provider')->find($boost->ai_model_id) : null;
        ActivityEntry::record($action, tenant: $membership->tenant, subject: $boost, after: array_filter([
            'person' => $membership->user->name,
            'task' => $boost->taskLabel(),
            'effort' => $boost->effortLabel(),
            'model' => $model ? $model->provider->name.' · '.$model->label : null,
            'limit' => $boost->cost_limit === null ? null : '$'.number_format((float) $boost->cost_limit, 2),
            'until' => $boost->expires_at?->format('j M Y, H:i').($boost->expires_at ? ' UTC' : ''),
            'reason' => $action === 'ai.boost_requested' ? $boost->request_reason : $boost->reason,
        ], fn ($value) => $value !== null && $value !== ''));
    }

    private function refuseUnless(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['boost' => $message]);
        }
    }
}
