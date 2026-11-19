<?php

namespace App\Pilot;

use App\Models\ActivityEntry;
use App\Models\Membership;
use App\Models\Pilot;
use App\Models\PilotFeedback;
use App\Models\Tenant;
use App\Models\User;
use App\Work\Notices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The short feedback of a pilot's people (docs/PILOT.md "Feedback"): three
 * questions and an optional note, among them the plan's S7 acceptance, a
 * review session on a phone without anyone's help.
 *
 * - Open from the pilot's last OPEN_DAYS days, and after it ended, until the
 *   decision is taken (Decisions). A person can change their answers while it
 *   is open.
 * - Only the pilot's people who still work in the company give it. The CEOs
 *   and the Super Admin read it with the person's name: the form says so.
 * - When it opens, each person who has not answered is told once (bell, and
 *   email by their choice), from the hourly schedule (askDue).
 */
final class Feedback
{
    /** The feedback opens this many days before the pilot's last day, that day included. */
    public const OPEN_DAYS = 3;

    /** The pilot's people are told when it opens; not for pilots that ended longer ago than this. */
    public const ASK_DAYS = 30;

    public const NOTE_MAX = 1000;

    /** key => [question, [answer key => answer]]. The first answer is the one the pilot hopes for. */
    public const QUESTIONS = [
        'phone' => ['Did you finish a review session on a phone without anyone\'s help?', [
            'alone' => 'Yes, on my own',
            'helped' => 'Yes, but I needed help',
            'no_phone' => 'I did not review on a phone',
        ]],
        'ease' => ['How was the review work?', [
            'easy' => 'Easy',
            'fine' => 'Fine',
            'hard' => 'Hard',
        ]],
        'worth' => ['Is it worth doing for the next families?', [
            'yes' => 'Yes',
            'unsure' => 'Not sure',
            'no' => 'No',
        ]],
    ];

    /** The day the feedback opens: OPEN_DAYS before the last day, never before the first. */
    public static function opensOn(Pilot $pilot): CarbonImmutable
    {
        $day = $pilot->ends_on->subDays(self::OPEN_DAYS - 1);

        return $day->lt($pilot->starts_on) ? $pilot->starts_on : $day;
    }

    /**
     * Where the feedback stands: waiting (not open yet), open, decided (closed by the decision) or cancelled.
     */
    public static function status(Pilot $pilot, ?CarbonImmutable $now = null): string
    {
        $state = $pilot->state($now);

        return match (true) {
            $state === 'cancelled' => 'cancelled',
            $pilot->decision !== null => 'decided',
            $state === 'ended' || $pilot->today($now)->gte(self::opensOn($pilot)) => 'open',
            default => 'waiting',
        };
    }

    /** Is $user one of the pilot's people and still an active member of its company? */
    public static function takesPart(Pilot $pilot, User $user): bool
    {
        return DB::table('pilot_people')->where('tenant_id', $pilot->tenant_id)->where('pilot_id', $pilot->id)->where('user_id', $user->id)->exists()
            && Membership::query()->where('tenant_id', $pilot->tenant_id)->where('user_id', $user->id)->where('status', 'active')->exists();
    }

    public static function of(Pilot $pilot, User $user): ?PilotFeedback
    {
        return PilotFeedback::query()->where('tenant_id', $pilot->tenant_id)->where('pilot_id', $pilot->id)->where('user_id', $user->id)->first();
    }

    /**
     * Save a person's answers. Returns false when nothing changed.
     *
     * @param  array{phone: string, ease: string, worth: string, note: ?string}  $data
     */
    public static function give(Pilot $pilot, Tenant $company, User $user, array $data): bool
    {
        return DB::transaction(function () use ($pilot, $company, $user, $data) {
            // The pilot row is the lock: a decision taken at the same moment closes the feedback first or after, never half.
            $pilot = Pilot::query()->whereKey($pilot->id)->lockForUpdate()->firstOrFail();
            if (self::status($pilot) !== 'open') {
                throw ValidationException::withMessages(['feedback' => match (self::status($pilot)) {
                    'decided' => 'The decision on this pilot is taken, so its feedback is closed.',
                    'cancelled' => 'This pilot was cancelled, so it has no feedback.',
                    default => 'The feedback opens on '.self::opensOn($pilot)->format('l j M Y').'.',
                }]);
            }
            $values = ['phone' => $data['phone'], 'ease' => $data['ease'], 'worth' => $data['worth'], 'note' => self::note($data['note'] ?? null)];
            $row = self::of($pilot, $user) ?? new PilotFeedback(['tenant_id' => $company->id, 'pilot_id' => $pilot->id, 'user_id' => $user->id]);
            $first = ! $row->exists;
            $row->fill($values);
            if (! $row->isDirty()) {
                return false;
            }
            $row->save();
            // The log says that feedback was given, not what it says: the answers are on the pilot page.
            ActivityEntry::record($first ? 'pilot.feedback_given' : 'pilot.feedback_changed', $company, $pilot,
                after: ['pilot' => $pilot->title()], actor: $user);

            return true;
        });
    }

    /**
     * Everyone's answers, for the pilot page and the report.
     *
     * @return array{people: int, answered: int, counts: array<string, array<string, int>>, rows: list<array<string, mixed>>, missing: list<string>}
     */
    public static function summary(Pilot $pilot): array
    {
        $people = $pilot->people()->orderBy('name')->get(['users.id', 'users.name']);
        $rows = PilotFeedback::query()->where('tenant_id', $pilot->tenant_id)->where('pilot_id', $pilot->id)->get()->keyBy('user_id');
        $counts = array_map(fn (array $q) => array_fill_keys(array_keys($q[1]), 0), self::QUESTIONS);
        $list = [];
        $missing = [];
        foreach ($people as $person) {
            $row = $rows->get($person->id);
            if (! $row) {
                $missing[] = (string) $person->name;

                continue;
            }
            foreach (array_keys(self::QUESTIONS) as $key) {
                if (isset($counts[$key][$row->{$key}])) {
                    $counts[$key][$row->{$key}]++;
                }
            }
            $list[] = ['name' => (string) $person->name, 'phone' => $row->phone, 'ease' => $row->ease, 'worth' => $row->worth,
                'note' => $row->note, 'at' => $row->updated_at];
        }

        return ['people' => $people->count(), 'answered' => count($list), 'counts' => $counts, 'rows' => $list, 'missing' => $missing];
    }

    /** The words of an answer, or a dash for an answer that is no longer offered. */
    public static function answer(string $question, ?string $value): string
    {
        return self::QUESTIONS[$question][1][(string) $value] ?? '–';
    }

    /**
     * Tell the people of each pilot whose feedback has opened, once each, if
     * they have not answered yet. Hourly (routes/console.php); returns how many
     * notices were written.
     */
    public static function askDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $written = 0;
        // Pilots not cancelled, not decided, whose last day is from ASK_DAYS ago to OPEN_DAYS ahead (a wide date window, then the exact check).
        $pilots = Pilot::query()->whereNull('cancelled_at')->whereNull('decision')
            ->where('ends_on', '>=', $now->subDays(self::ASK_DAYS + 1)->toDateString())
            ->where('ends_on', '<=', $now->addDays(self::OPEN_DAYS + 1)->toDateString())
            ->with('family:id,name', 'tenant:id,name')->orderBy('id')->limit(500)->get();
        foreach ($pilots as $pilot) {
            if (self::status($pilot, $now) !== 'open' || ! $pilot->tenant) {
                continue;
            }
            $answered = PilotFeedback::query()->where('tenant_id', $pilot->tenant_id)->where('pilot_id', $pilot->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $ids = array_values(array_diff(self::peopleIds($pilot), $answered));
            $written += Notices::notify($ids, 'pilot', $pilot->tenant, null, 'pilot:'.$pilot->id.':feedback',
                'Tell how the pilot went: three short questions', $pilot->title(), route('pilot.feedback', $pilot->id, false));
        }

        return $written;
    }

    /** @return list<int> */
    public static function peopleIds(Pilot $pilot): array
    {
        return DB::table('pilot_people')->where('tenant_id', $pilot->tenant_id)->where('pilot_id', $pilot->id)
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    private static function note(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, self::NOTE_MAX);
    }
}
