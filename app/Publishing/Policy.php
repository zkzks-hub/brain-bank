<?php

namespace App\Publishing;

use App\Models\ActivityEntry;
use App\Models\PublishPolicy;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The policy table (docs/PUBLISHING.md; architecture doc section 8): which
 * kinds of fact a company lets customers see. Signed by a company member with
 * K5 (the CEO by default), never by the Super Admin: it is the company's own
 * rule. A new version is proposed, then signed; signing replaces the version
 * before, and facts of a kind that turns internal leave the public copy at once.
 *
 * The policy only says what MAY be public. A fact still needs a person's
 * approval, a person with K3 making it public, and a signed publish batch.
 */
final class Policy
{
    /** The rules a proposal starts from, when there is no signed policy yet. */
    public const DEFAULTS = [
        'spec' => 'public',
        'application' => 'public',
        'compatibility' => 'public',
        'limitation' => 'public',
        'other' => 'internal',
    ];

    public const RULES = [
        'public' => 'May be public',
        'internal' => 'Internal only',
    ];

    /** What each kind of fact holds, in the words of the policy table. */
    public const HINTS = [
        'spec' => 'Figures the manufacturer publishes: read range, temperature, size, chip, rating.',
        'application' => 'What the product is used for and the surfaces it suits, as the sources say it.',
        'compatibility' => 'What it works with: readers, printers, standards.',
        'limitation' => 'Where it must not be used, as the sources say it.',
        'other' => 'Anything the sources say that fits none of the kinds above.',
    ];

    /** Knowledge this version never publishes, whatever the policy says (shown on the policy page). */
    public const ALWAYS_INTERNAL = [
        'Drafted answers to the family questions, and statements your people add',
        'Test questions and their answers',
        'Discussions, tasks and review notes',
    ];

    /** Knowledge Brain Bank does not collect at all. */
    public const NOT_COLLECTED = 'System designs, bills of materials, configuration and tuning values, integration details and project pricing.';

    public static function current(Tenant|int $company): ?PublishPolicy
    {
        return PublishPolicy::query()->where('tenant_id', is_int($company) ? $company : $company->id)
            ->where('status', 'signed')->orderByDesc('version')->first();
    }

    public static function proposal(Tenant $company): ?PublishPolicy
    {
        return PublishPolicy::query()->where('tenant_id', $company->id)->where('status', 'draft')->orderByDesc('version')->first();
    }

    /** @return list<string> the kinds the signed policy lets the company show; none without a signed policy */
    public static function publicKinds(Tenant|int $company): array
    {
        return self::current($company)?->publicKinds() ?? [];
    }

    /** Who may propose a version: the Super Admin, people who prepare (K4) or sign (K5) publish batches. */
    public static function canPropose(User $user, Tenant $company): bool
    {
        return $user->holds('K4', $company) || Batches::canSign($user, $company);
    }

    /**
     * Save a proposal: a new draft, or the waiting one changed. A proposal that
     * says what the signed policy says is refused.
     *
     * @param  array<string, mixed>  $rules  kind => public | internal
     */
    public static function propose(Tenant $company, User $actor, array $rules): PublishPolicy
    {
        $clean = [];
        foreach (array_keys(Statement::KINDS) as $kind) {
            $rule = $rules[$kind] ?? null;
            if (! is_string($rule) || ! array_key_exists($rule, self::RULES)) {
                throw ValidationException::withMessages(['rules' => 'Choose a rule for every kind of fact.']);
            }
            $clean[$kind] = $rule;
        }

        return DB::transaction(function () use ($company, $actor, $clean) {
            Tenant::query()->whereKey($company->id)->lockForUpdate()->first();
            $current = self::current($company);
            if ($current && $current->rules == $clean) {
                throw ValidationException::withMessages(['rules' => 'This is what the signed policy says already. Change at least one rule.']);
            }
            $draft = self::proposal($company);
            $before = $draft?->rules;
            if ($draft) {
                $draft->forceFill(['rules' => $clean, 'proposed_by' => $actor->id])->save();
            } else {
                $version = (int) PublishPolicy::query()->where('tenant_id', $company->id)->max('version') + 1;
                $draft = PublishPolicy::query()->forceCreate(['tenant_id' => $company->id, 'version' => $version, 'status' => 'draft',
                    'rules' => $clean, 'proposed_by' => $actor->id]);
            }
            ActivityEntry::record('publish.policy_proposed', $company, $draft, before: $before ? ['rules' => self::summary($before)] : [],
                after: ['version' => $draft->version, 'rules' => self::summary($clean)]);

            return $draft;
        });
    }

    /** Sign the waiting proposal (K5 member; the caller checked the password). */
    public static function sign(Tenant $company, User $actor, int $policyId): PublishPolicy
    {
        if (! Batches::canSign($actor, $company)) {
            throw ValidationException::withMessages(['password' => 'Only a person of the company who signs publish batches can sign the policy.']);
        }

        $policy = DB::transaction(function () use ($company, $actor, $policyId) {
            Tenant::query()->whereKey($company->id)->lockForUpdate()->first();
            $draft = PublishPolicy::query()->where('tenant_id', $company->id)->whereKey($policyId)->lockForUpdate()->first();
            if (! $draft || $draft->status !== 'draft') {
                throw ValidationException::withMessages(['password' => 'This proposal is not waiting for a signature any more.']);
            }
            $old = self::current($company);
            $old?->forceFill(['status' => 'replaced'])->save();
            $draft->forceFill(['status' => 'signed', 'signed_by' => $actor->id, 'signed_at' => now()])->save();
            // A batch prepared under the old version no longer matches the policy: it must be prepared again.
            Batches::staleOpen($company, 'policy');
            ActivityEntry::record('publish.policy_signed', $company, $draft, before: $old ? ['rules' => self::summary($old->rules)] : [],
                after: ['version' => $draft->version, 'rules' => self::summary($draft->rules)]);

            return $draft;
        });

        // Kinds that turned internal leave the public copy now, not with the next batch.
        PublicCopy::recheck($company->id);

        return $policy;
    }

    public static function discard(Tenant $company, User $actor, int $policyId): void
    {
        DB::transaction(function () use ($company, $actor, $policyId) {
            $draft = PublishPolicy::query()->where('tenant_id', $company->id)->whereKey($policyId)->lockForUpdate()->first();
            if (! $draft || $draft->status !== 'draft') {
                throw ValidationException::withMessages(['rules' => 'This proposal is not waiting any more.']);
            }
            $draft->forceFill(['status' => 'discarded', 'ended_by' => $actor->id])->save();
            ActivityEntry::record('publish.policy_discarded', $company, $draft, after: ['version' => $draft->version]);
        });
    }

    /** "Specification: public, Other: internal" style, for the activity log. */
    public static function summary(array $rules): string
    {
        return implode(', ', array_map(fn ($kind, $rule) => (Statement::KINDS[$kind] ?? $kind).': '.($rule === 'public' ? 'public' : 'internal'),
            array_keys($rules), $rules));
    }
}
