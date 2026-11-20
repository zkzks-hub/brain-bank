<?php

namespace App\Pilot;

use App\Models\ActivityEntry;
use App\Models\Pilot;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The decision a pilot ends with (system plan S12: "Go or no-go for the next
 * families"; docs/PILOT.md "Decision"): go, no-go or extend, with the reason
 * in the decider's words. A CEO of the company or the Super Admin inside it
 * takes it once the pilot has ended. It closes the feedback. It can be
 * changed later with a new reason; both are in the activity log.
 */
final class Decisions
{
    /** key => [short label, what it means]. */
    public const DECISIONS = [
        'go' => ['Go', 'The next families follow, the same way.'],
        'extend' => ['Extend', 'Not decided yet: run another pilot first, longer or with other people.'],
        'no_go' => ['No-go', 'Stop here: the next families do not go through the review work as it is.'],
    ];

    public const REASON_MIN = 10;

    public const REASON_MAX = 1000;

    public static function label(?string $decision): string
    {
        return self::DECISIONS[(string) $decision][0] ?? '–';
    }

    /** Returns false when nothing changed. */
    public static function decide(Pilot $pilot, Tenant $company, User $actor, string $decision, string $reason): bool
    {
        $reason = trim(preg_replace('/[ \t]+/', ' ', $reason) ?? '');
        if (! array_key_exists($decision, self::DECISIONS)) {
            throw ValidationException::withMessages(['decision' => 'Choose go, extend or no-go.']);
        }
        if (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > self::REASON_MAX) {
            throw ValidationException::withMessages(['reason' => 'Write the reason in '.self::REASON_MIN.' to '.number_format(self::REASON_MAX).' characters.']);
        }

        return DB::transaction(function () use ($pilot, $company, $actor, $decision, $reason) {
            $pilot = Pilot::query()->whereKey($pilot->id)->where('tenant_id', $company->id)->with('family:id,name')->lockForUpdate()->firstOrFail();
            if ($pilot->state() !== 'ended') {
                throw ValidationException::withMessages(['decision' => $pilot->state() === 'cancelled'
                    ? 'This pilot was cancelled, so there is nothing to decide.'
                    : 'Decide once the pilot has ended. To stop it now, use End the pilot now.']);
            }
            if ($pilot->decision === $decision && $pilot->decision_reason === $reason) {
                return false;
            }
            $before = $pilot->decision === null ? [] : ['decision' => self::label($pilot->decision), 'reason' => (string) $pilot->decision_reason];
            $pilot->forceFill(['decision' => $decision, 'decision_reason' => $reason, 'decided_by' => $actor->id, 'decided_at' => now()])->save();
            $feedback = Feedback::summary($pilot);
            ActivityEntry::record($before === [] ? 'pilot.decided' : 'pilot.decision_changed', $company, $pilot, before: $before,
                after: ['pilot' => $pilot->title(), 'decision' => self::label($decision), 'reason' => $reason,
                    'feedback' => $feedback['answered'].' of '.$feedback['people'].' people answered'],
                actor: $actor);

            return true;
        });
    }
}
