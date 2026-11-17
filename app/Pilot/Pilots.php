<?php

namespace App\Pilot;

use App\Knowledge\WeeklyEmails;
use App\Models\ActivityEntry;
use App\Models\CatalogFamily;
use App\Models\Membership;
use App\Models\Pilot;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Planning, changing, ending and cancelling a pilot (docs/PILOT.md). Who: the
 * company's CEOs and the Super Admin inside the company. A company has at most
 * one open (planned or running) pilot. Every change is in the activity log.
 */
final class Pilots
{
    public const MAX_PEOPLE = 5;

    /** Days a pilot may last; the plan's pilot is two weeks. */
    public const MIN_DAYS = 7;

    public const MAX_DAYS = 42;

    public const DEFAULT_DAYS = 14;

    /** How far ahead a pilot may be planned. */
    public const AHEAD_DAYS = 90;

    public static function canSee(User $user, ?Tenant $company): bool
    {
        return $company !== null && $user->managesPeopleIn($company);
    }

    /** The company's calendar: the Brain Bank time zone (BRAINBANK_TIMEZONE), as the weekly email's default. */
    public static function timezone(): string
    {
        $zone = config('brainbank.timezone');

        return is_string($zone) && WeeklyEmails::validZone($zone) ? $zone : 'UTC';
    }

    /** The company's open pilot, if any. */
    public static function open(Tenant $company, ?CarbonImmutable $now = null): ?Pilot
    {
        // Only one pilot is open at a time, and none can be planned while one is, so it is the newest one left.
        $pilot = Pilot::query()->where('tenant_id', $company->id)->whereNull('cancelled_at')->whereNull('ended_at')->orderByDesc('id')->first();

        return $pilot?->isOpen($now) ? $pilot : null;
    }

    /**
     * Active members of the company who may review cards: the people a pilot can take.
     *
     * @return Collection<int, User> by user id
     */
    public static function candidates(Tenant $company): Collection
    {
        $ids = Membership::query()->where('tenant_id', $company->id)->where('status', 'active')->get(['id', 'user_id', 'level', 'department_id', 'permissions', 'status'])
            ->filter(fn (Membership $m) => $m->allows('R1'))->pluck('user_id');

        return User::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'email'])->keyBy('id');
    }

    /**
     * Plan a pilot.
     *
     * @param  array{family: int, people: list<int>, starts_on: string, days: int, targets: array<string, int>, note: ?string}  $data
     */
    public static function plan(Tenant $company, User $actor, array $data): Pilot
    {
        $zone = self::timezone();
        $family = self::family($company, $data['family']);
        $people = self::people($company, $data['people']);
        $start = self::startDate($data['starts_on'], $zone);

        return DB::transaction(function () use ($company, $actor, $data, $zone, $family, $people, $start) {
            // One open pilot per company: the company row is the lock, so two CEOs planning at once cannot both succeed.
            Tenant::query()->whereKey($company->id)->lockForUpdate()->first();
            if (self::open($company)) {
                throw ValidationException::withMessages(['family' => 'This company already has a planned or running pilot. End or cancel it first.']);
            }
            $pilot = Pilot::query()->create([
                'tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'starts_on' => $start->toDateString(),
                'ends_on' => $start->addDays($data['days'] - 1)->toDateString(), 'timezone' => $zone,
                'targets' => Targets::clean($data['targets']), 'note' => self::note($data['note'] ?? null), 'created_by' => $actor->id,
            ]);
            self::syncPeople($pilot, $people->keys()->all());
            $pilot->setRelation('family', $family);
            ActivityEntry::record('pilot.planned', $company, $pilot, after: self::described($pilot, $people), actor: $actor);

            return $pilot;
        });
    }

    /**
     * Change an open pilot: its people, length, targets and note; the first day only while it is planned.
     *
     * @param  array{people: list<int>, starts_on: ?string, days: int, targets: array<string, int>, note: ?string}  $data
     */
    public static function change(Pilot $pilot, Tenant $company, User $actor, array $data): bool
    {
        $state = $pilot->state();
        if (! in_array($state, Pilot::OPEN, true)) {
            throw ValidationException::withMessages(['days' => 'This pilot has ended, so it can no longer be changed.']);
        }
        $people = self::people($company, $data['people']);
        $start = $state === 'planned' && ($data['starts_on'] ?? null) !== null ? self::startDate($data['starts_on'], $pilot->timezone) : $pilot->starts_on;
        $ends = $start->addDays($data['days'] - 1);
        if ($state === 'running' && $ends->lt($pilot->today())) {
            throw ValidationException::withMessages(['days' => 'The last day cannot be before today. To stop the pilot now, use End the pilot now.']);
        }

        return DB::transaction(function () use ($pilot, $company, $actor, $data, $people, $start, $ends) {
            $oldPeople = $pilot->people()->orderBy('name')->get(['users.id', 'users.name']);
            $before = self::described($pilot, $oldPeople);
            $pilot->fill([
                'starts_on' => $start->toDateString(), 'ends_on' => $ends->toDateString(),
                'targets' => Targets::clean($data['targets']), 'note' => self::note($data['note'] ?? null),
            ]);
            $peopleChanged = $oldPeople->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all() !== $people->keys()->sort()->values()->all();
            if (! $pilot->isDirty() && ! $peopleChanged) {
                return false;
            }
            $pilot->save();
            self::syncPeople($pilot, $people->keys()->all());
            $after = self::described($pilot, $people);
            $changed = array_keys(array_filter($after, fn ($value, $key) => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));
            ActivityEntry::record('pilot.changed', $company, $pilot, before: array_intersect_key($before, array_flip($changed)),
                after: array_intersect_key($after, array_flip($changed)), actor: $actor);

            return true;
        });
    }

    /** End a running pilot now; its results count up to this moment. */
    public static function end(Pilot $pilot, Tenant $company, User $actor): void
    {
        if ($pilot->state() !== 'running') {
            throw ValidationException::withMessages(['pilot' => 'Only a running pilot can be ended early.']);
        }
        $pilot->forceFill(['ended_at' => now(), 'ended_by' => $actor->id])->save();
        ActivityEntry::record('pilot.ended', $company, $pilot, after: ['pilot' => $pilot->title(), 'ended' => 'Early, on day '.self::dayOf($pilot).' of '.$pilot->days()], actor: $actor);
    }

    /** Call off a planned pilot before it starts. */
    public static function cancel(Pilot $pilot, Tenant $company, User $actor): void
    {
        if ($pilot->state() !== 'planned') {
            throw ValidationException::withMessages(['pilot' => 'Only a pilot that has not started can be cancelled. End a running pilot instead.']);
        }
        $pilot->forceFill(['cancelled_at' => now(), 'cancelled_by' => $actor->id])->save();
        ActivityEntry::record('pilot.cancelled', $company, $pilot, after: ['pilot' => $pilot->title()], actor: $actor);
    }

    private static function family(Tenant $company, int $id): CatalogFamily
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->find($id);
        if (! $family) {
            throw ValidationException::withMessages(['family' => 'Choose one of the company\'s families.']);
        }

        return $family;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, User> by user id
     */
    private static function people(Tenant $company, array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === [] || count($ids) > self::MAX_PEOPLE) {
            throw ValidationException::withMessages(['people' => 'Choose one to '.self::MAX_PEOPLE.' people.']);
        }
        $candidates = self::candidates($company);
        if (array_diff($ids, $candidates->keys()->all()) !== []) {
            throw ValidationException::withMessages(['people' => 'Choose people who are active members of the company and may review cards.']);
        }

        // filter, not only(): an Eloquent collection's only() numbers its models again, and the ids are the keys here.
        return $candidates->filter(fn (User $u) => in_array((int) $u->id, $ids, true))->sortBy(fn (User $u) => mb_strtolower($u->name));
    }

    private static function startDate(string $date, string $zone): CarbonImmutable
    {
        $today = CarbonImmutable::now($zone)->startOfDay();
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $date, $zone);
        if (! $start || $start->lt($today) || $start->gt($today->addDays(self::AHEAD_DAYS))) {
            throw ValidationException::withMessages(['starts_on' => 'Choose a first day from today to '.$today->addDays(self::AHEAD_DAYS)->format('j M Y').'.']);
        }

        return $start;
    }

    private static function note(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, 500);
    }

    /** @param  list<int>  $ids */
    private static function syncPeople(Pilot $pilot, array $ids): void
    {
        DB::table('pilot_people')->where('pilot_id', $pilot->id)->whereNotIn('user_id', $ids)->delete();
        $have = DB::table('pilot_people')->where('pilot_id', $pilot->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $new = array_diff($ids, $have);
        if ($new !== []) {
            DB::table('pilot_people')->insert(array_map(fn (int $id) => ['tenant_id' => $pilot->tenant_id, 'pilot_id' => $pilot->id,
                'user_id' => $id, 'created_at' => now()], array_values($new)));
        }
    }

    private static function dayOf(Pilot $pilot): int
    {
        return min($pilot->days(), (int) $pilot->starts_on->diffInDays($pilot->today()) + 1);
    }

    /**
     * The pilot as the log shows it.
     *
     * @param  Collection<int, User>  $people
     * @return array<string, string>
     */
    private static function described(Pilot $pilot, Collection $people): array
    {
        $targets = Targets::clean($pilot->targets);

        return [
            'family' => (string) ($pilot->family?->name ?? 'Family '.$pilot->catalog_family_id),
            'from' => $pilot->starts_on->toDateString(),
            'to' => $pilot->ends_on->toDateString(),
            'people' => $people->pluck('name')->implode(', '),
            'targets' => collect($targets)->map(fn (int $v, string $k) => Targets::DEFAULTS[$k][3].': '.Targets::shown($k, $v))->implode('; '),
            'aim' => $pilot->note === null ? 'None' : 'Written',
        ];
    }
}
