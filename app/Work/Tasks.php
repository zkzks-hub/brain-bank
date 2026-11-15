<?php

namespace App\Work;

use App\Knowledge\Gaps;
use App\Knowledge\Questions;
use App\Knowledge\Queue;
use App\Knowledge\Routing;
use App\Models\ActivityEntry;
use App\Models\Addition;
use App\Models\AskedQuestion;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Department;
use App\Models\Gap;
use App\Models\Membership;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Work routing (S8 part 1, system plan 13; docs/WORK.md): who has a piece of
 * work, and what happens when they cannot answer it.
 *
 * - A review card becomes a task when someone forwards it (to a person or a
 *   department), sends it to the open board, or a manager assigns it. An open
 *   question (a gap of kind question or test) is put on the open board by
 *   itself, and leaves it when the gap closes.
 * - A department or the board holds a task until someone allowed claims it:
 *   for a card, a reviewer (R1) who holds its topic (anyone of them when nobody
 *   holds it, never the card's author); for a question, someone who adds
 *   knowledge (R2), the same way. A card held by a department or the board is
 *   in nobody's review queue meanwhile (App\Knowledge\Routing).
 * - Two forwards without an answer send the task to the open board, where the
 *   CEO sees it. A claim with no answer for CLAIM_DAYS goes back to the board.
 *   A task waiting FLAG_DAYS with one owner, or past its due date, is flagged.
 * - Credit goes to whoever answers (done_by). Forwarding costs nothing.
 * - Every change is one activity log entry on the task (subject "task").
 *
 * Locks: always the card first, then the task, as the review app does.
 */
final class Tasks
{
    public const CLAIM_DAYS = 3;

    public const FLAG_DAYS = 7;

    /** The forward that reaches this count goes to the open board instead. */
    public const ESCALATE_AT = 2;

    public const NOTE_MAX = 255;

    /** Gaps that are open questions: a family question, a test question answered wrong, a question sent from Ask. */
    public const QUESTION_GAPS = ['question', 'test', 'asked'];

    /** A test question is a question customers ask (T5). */
    public const TEST_TOPIC = 'T5';

    /** A question sent from Ask (docs/ASK.md) is one too: it goes to the people who hold T5, or to everyone who adds knowledge when nobody does. */
    public const ASKED_TOPIC = 'T5';

    /** The time estimate shown on the board, in minutes. */
    public const MINUTES = ['card' => 1, 'question' => 5];

    /** Tasks one run of the sweep looks at, per kind of change. */
    public const SWEEP_MAX = 500;

    // ------------------------------------------------------------------ who

    /** The task desk (plan A21, CEO desk Tasks): the Super Admin, the company's CEOs and C4. */
    public static function canManage(User $user, ?Tenant $company): bool
    {
        return $company !== null && Queue::canAssign($user, $company);
    }

    /** The open board (plan B8): the company's people who review cards (R1) or add knowledge (R2). */
    public static function canBoard(User $user, ?Tenant $company): bool
    {
        $membership = $user->membershipIn($company);

        return $membership !== null && ($membership->allows('R1') || $membership->allows('R2'));
    }

    /** Who sees a task: the task desk, the person who has it, and anyone who may claim it. */
    public static function canSee(Task $task, User $user, Tenant $company): bool
    {
        return self::canManage($user, $company) || self::holds($task, $user) || self::canClaim($task, $user);
    }

    public static function holds(Task $task, User $user): bool
    {
        return $task->state === 'held' && (int) $task->owner_user_id === $user->id;
    }

    public static function canClaim(Task $task, User $user): bool
    {
        if ($task->state !== 'open') {
            return false;
        }
        $people = self::people($task);

        return $people->has($user->id)
            && ($task->owner_type !== 'department' || $people[$user->id]['department_id'] === (int) $task->owner_department_id);
    }

    /**
     * The people who may answer a task: R1 for a card, R2 for a question; the
     * ones who hold its topic, or all of them when nobody does. Never the
     * author of an added statement.
     *
     * @return Collection<int, array{user: int, name: string, department_id: ?int, department: ?string, own: list<string>}> by user id
     */
    public static function people(Task $task): Collection
    {
        $all = self::holders($task->tenant_id, $task->kind === 'card' ? 'R1' : 'R2');
        $author = $task->kind === 'card' ? (int) ($task->card?->added_by ?? 0) : 0;
        $all = $all->except($author);
        $topic = $all->filter(fn (array $p) => in_array($task->topic, $p['own'], true));

        return $topic->isNotEmpty() ? $topic : $all;
    }

    /**
     * Where a task can go from here: people (anyone who may review cards, or
     * add knowledge, other than $actor and the author) and the departments with
     * at least one person who may answer it.
     *
     * @return array{people: Collection<int, array{user: int, name: string, department_id: ?int, department: ?string, own: list<string>}>, departments: Collection<int, array{id: int, name: string, people: int}>}
     */
    public static function targets(Task $task, ?User $actor = null): array
    {
        $author = $task->kind === 'card' ? (int) ($task->card?->added_by ?? 0) : 0;
        $people = self::holders($task->tenant_id, $task->kind === 'card' ? 'R1' : 'R2')->except([$author, $actor?->id ?? 0]);
        $answer = self::people($task)->except($actor?->id ?? 0);
        $counts = $answer->pluck('department_id')->filter()->countBy();
        $departments = $counts->isEmpty() ? collect() : Department::query()->where('tenant_id', $task->tenant_id)->inUse()
            ->whereIn('id', $counts->keys())->orderBy('name')->get(['id', 'name'])
            ->map(fn (Department $d) => ['id' => $d->id, 'name' => $d->name, 'people' => (int) $counts[$d->id]])->keyBy('id');

        return ['people' => $people, 'departments' => $departments];
    }

    // ------------------------------------------------------------------ reading

    /** The live task of a card, if any (locked when $lock, inside a transaction). */
    public static function forCard(Card $card, bool $lock = false): ?Task
    {
        return Task::query()->where('tenant_id', $card->tenant_id)->where('active_key', Task::key('card', $card->id))
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    /** The tasks a person has. */
    public static function mine(User $user, Tenant $company): Builder
    {
        return Task::query()->where('tenant_id', $company->id)->where('state', 'held')->where('owner_user_id', $user->id);
    }

    /**
     * The open tasks this person may claim: on the open board, or with their
     * department, in the topics that reach them.
     */
    public static function board(Membership $membership): Builder
    {
        $query = Task::query()->where('tenant_id', $membership->tenant_id)->where('state', 'open');
        $cardTopics = Routing::topicsFor($membership);
        $questionTopics = self::questionTopics($membership);
        if ($cardTopics === [] && $questionTopics === []) {
            return $query->whereRaw('0 = 1');
        }
        $me = (int) $membership->user_id;
        // A statement added by the only person who holds its topic goes to every other reviewer (Routing).
        $sole = array_filter(Routing::soleHolders($membership->tenant_id), fn (int $holder) => $holder !== $me);

        return $query
            ->where(fn ($q) => $q->where('owner_type', 'board')
                ->orWhere(fn ($q) => $q->where('owner_type', 'department')->where('owner_department_id', (int) ($membership->department_id ?? 0))))
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('kind', 'card')->where(fn ($q) => $q->whereIn('topic', $cardTopics === [] ? ['--'] : $cardTopics)
                    ->when($sole !== [] && $membership->allows('R1'), fn ($q) => $q->orWhere(function ($q) use ($sole) {
                        foreach ($sole as $topic => $holder) {
                            $q->orWhere(fn ($q) => $q->where('topic', $topic)->whereExists(fn ($e) => $e->from('cards')
                                ->whereColumn('cards.id', 'tasks.card_id')->whereColumn('cards.tenant_id', 'tasks.tenant_id')->where('cards.added_by', $holder)));
                        }
                    }))))
                ->orWhere(fn ($q) => $q->where('kind', 'question')->whereIn('topic', $questionTopics === [] ? ['--'] : $questionTopics)))
            ->whereNotExists(fn ($e) => $e->from('cards')->whereColumn('cards.id', 'tasks.card_id')
                ->whereColumn('cards.tenant_id', 'tasks.tenant_id')->where('cards.added_by', $me));
    }

    /**
     * The topics of open questions this person may answer: their own when
     * they add knowledge (R2), plus the topics nobody who adds knowledge holds.
     *
     * @return list<string>
     */
    public static function questionTopics(Membership $membership): array
    {
        if (! $membership->allows('R2')) {
            return [];
        }
        $held = self::holders($membership->tenant_id, 'R2')->flatMap(fn (array $p) => $p['own'])->unique()->all();
        $own = $membership->switches();

        return array_values(array_filter(Routing::topicKeys(), fn (string $t) => in_array($t, $own, true) || ! in_array($t, $held, true)));
    }

    /**
     * Numbers for the task desk and the CEO desk.
     *
     * @return array{board: int, departments: int, held: int, flagged: int, overdue: int, escalated: int, oldest: ?CarbonImmutable}
     */
    public static function counts(Tenant $company): array
    {
        $row = Task::query()->where('tenant_id', $company->id)->active()->toBase()->selectRaw(
            "sum(case when owner_type = 'board' then 1 else 0 end) as board,
             sum(case when owner_type = 'department' then 1 else 0 end) as departments,
             sum(case when state = 'held' then 1 else 0 end) as held,
             sum(case when flagged_at is not null then 1 else 0 end) as flagged,
             sum(case when due_on is not null and due_on < ? then 1 else 0 end) as overdue,
             sum(case when escalated_at is not null then 1 else 0 end) as escalated,
             min(case when owner_type = 'board' then owned_at end) as oldest", [today()->toDateString()])->first();

        return [
            'board' => (int) ($row->board ?? 0), 'departments' => (int) ($row->departments ?? 0), 'held' => (int) ($row->held ?? 0),
            'flagged' => (int) ($row->flagged ?? 0), 'overdue' => (int) ($row->overdue ?? 0), 'escalated' => (int) ($row->escalated ?? 0),
            'oldest' => $row->oldest ? CarbonImmutable::parse($row->oldest) : null,
        ];
    }

    // ------------------------------------------------------------------ changing

    /**
     * Forward the card on a reviewer's screen (the review app's Forward), to a
     * person, a department or the open board. The card is locked by the caller.
     *
     * @return array{message: string, task: Task, person: ?int}
     */
    public static function forwardCard(Tenant $company, User $actor, Card $card, string $to, ?int $id, ?string $note, array $context = []): array
    {
        $task = self::forCard($card, true) ?? self::newFor($card, $actor);
        $task->setRelation('card', $card);

        return self::forward($company, $actor, $task, $to, $id, $note, $context);
    }

    /**
     * The person who has a task passes it on. The forward that reaches
     * ESCALATE_AT goes to the open board instead, and the CEO sees it.
     *
     * @return array{message: string, task: Task, person: ?int}
     */
    public static function forward(Tenant $company, User $actor, Task $task, string $to, ?int $id, ?string $note, array $context = []): array
    {
        $note = self::note($note);
        $target = self::target($task, $to, $id, $actor, forward: true);
        if ($target['type'] === 'board') {
            $label = self::move($company, $actor, $task, $target, 'board', $note, 'task.sent_to_board', $context);

            return ['message' => 'Sent to the open board. Anyone who may answer it can claim it there.', 'task' => $task, 'person' => null];
        }
        $forwards = $task->forwards + 1;
        if ($forwards >= self::ESCALATE_AT) {
            $task->forceFill(['escalated_at' => now()]);
            self::move($company, $actor, $task, ['type' => 'board', 'label' => 'The open board'], 'board', $note, 'task.escalated',
                $context + ['forwards' => $forwards, 'asked_for' => $target['label']], $forwards);

            return ['message' => 'This was forwarded twice without an answer, so it went to the open board instead of to '.$target['label']
                .'. Anyone who may answer it can claim it there, and the CEO sees it.', 'task' => $task, 'person' => null];
        }
        self::move($company, $actor, $task, $target, 'forward', $note, 'task.forwarded', $context, $forwards);

        return ['message' => 'Forwarded to '.$target['label'].'. '.($target['type'] === 'person' ? 'It waits for them now.'
            : 'The first of them to claim it has it.'), 'task' => $task, 'person' => $target['type'] === 'person' ? $target['user'] : null];
    }

    /** Pass on a task from its page: only the person who has it. */
    public static function forwardTask(Tenant $company, User $actor, int $taskId, string $to, ?int $id, ?string $note): string
    {
        return self::locked($company, $taskId, function (Task $task) use ($company, $actor, $to, $id, $note) {
            if (! self::holds($task, $actor)) {
                return 'You no longer have this task.';
            }

            return self::forward($company, $actor, $task, $to, $id, $note)['message'];
        });
    }

    /** Claim an open task from the board or one's department. */
    public static function claim(Tenant $company, User $user, int $taskId): string
    {
        return self::locked($company, $taskId, function (Task $task) use ($company, $user) {
            if ($task->state === 'held') {
                return self::holds($task, $user) ? 'You have this task already.' : 'Someone claimed it a moment ago.';
            }
            if (! self::canClaim($task, $user)) {
                self::fail('task', 'This task is not for you: it needs '.self::needs($task).'.');
            }
            self::move($company, $user, $task, ['type' => 'person', 'user' => $user->id, 'label' => $user->name], 'claim', null, 'task.claimed', [], 0);

            return $task->kind === 'card' ? 'Claimed. The card is in your review queue now: review it within '.self::CLAIM_DAYS.' days, or it goes back to the board.'
                : 'Claimed. Answer it in your own words within '.self::CLAIM_DAYS.' days, or it goes back to the board.';
        });
    }

    /** The person who has a task gives it back to the open board. */
    public static function giveBack(Tenant $company, User $user, int $taskId): string
    {
        return self::locked($company, $taskId, function (Task $task) use ($company, $user) {
            if (! self::holds($task, $user)) {
                return 'You no longer have this task.';
            }
            self::move($company, $user, $task, ['type' => 'board', 'label' => 'The open board'], 'board', null, 'task.returned');

            return 'Given back to the open board.';
        });
    }

    /**
     * A manager (Super Admin, CEO, C4) gives a task to a person, a department
     * or the open board, with an optional due date and note; "queue" gives a
     * card back to its topic's people and ends the task. Not a forward.
     */
    public static function assign(Tenant $company, User $actor, int $taskId, string $to, ?int $id, ?string $due, ?string $note): string
    {
        $note = self::note($note);
        $dueOn = self::due($due);

        return self::locked($company, $taskId, function (Task $task) use ($company, $actor, $to, $id, $dueOn, $note) {
            if ($to === 'queue') {
                if ($task->kind !== 'card') {
                    self::fail('to', 'An open question stays on the board until it is answered. Give it to a person or a department instead.');
                }
                self::end($company, $task, 'cancelled', 'given_back', null, 'task.cancelled', $actor);
                $task->card?->forceFill(['assignee_id' => null, 'assigned_by' => null, 'assigned_at' => null, 'assign_note' => null])->save();

                return 'Given back to the topic\'s people: the card is in their review queues again.';
            }
            $target = self::target($task, $to, $id, null, forward: false);
            $same = self::sameOwner($task, $target);
            $dueBefore = $task->due_on?->toDateString();
            $task->forceFill(['due_on' => $dueOn]);
            if ($same && $note === null) {
                if ($dueBefore === $dueOn) {
                    return 'Nothing changed.';
                }
                $task->save();
                ActivityEntry::record('task.due_changed', $company, $task, before: ['due_on' => $dueBefore], after: ['due_on' => $dueOn, 'owner' => $task->ownerLabel()]);

                return $dueOn ? 'Due date set to '.CarbonImmutable::parse($dueOn)->format('j M Y').'.' : 'Due date removed.';
            }
            self::move($company, $actor, $task, $target, $target['type'] === 'person' ? 'assign' : 'board', $note, 'task.assigned',
                ['due_on' => $dueOn], 0);

            return 'Given to '.$target['label'].($dueOn ? ', due '.CarbonImmutable::parse($dueOn)->format('j M Y') : '').'.';
        });
    }

    /**
     * A card was decided in the review app: its task is done, with the
     * credit to the person who decided it. The card is locked by the caller.
     */
    public static function cardDecided(Card $card, User $user, Tenant $company, array $context = []): ?Task
    {
        $task = self::forCard($card, true);
        if ($task) {
            self::end($company, $task, 'done', 'answered', $user->id, 'task.done', $user, $context);
        }

        return $task;
    }

    /** A card someone gives on the review queue (Queue::assign): its live tasks follow, or end when the card goes back to its topic's people. */
    public static function cardsGiven(Tenant $company, array $cardIds, ?int $to, User $actor): void
    {
        if ($cardIds === []) {
            return;
        }
        $keys = array_map(fn (int $id) => Task::key('card', $id), $cardIds);
        $now = now();
        $query = Task::query()->where('tenant_id', $company->id)->whereIn('active_key', $keys);
        $query->update($to === null
            ? ['state' => 'cancelled', 'end_reason' => 'given_back', 'ended_at' => $now, 'active_key' => null, 'updated_at' => $now]
            : ['state' => 'held', 'owner_type' => 'person', 'owner_user_id' => $to, 'owner_department_id' => null, 'held_via' => 'assign',
                'forwards' => 0, 'flagged_at' => null, 'owned_at' => $now, 'note' => null, 'note_by' => $actor->id, 'updated_at' => $now]);
    }

    /**
     * Where a task goes, from a form: "p:12" (or "12") a person, "d:3" a
     * department, "board" the open board, "queue" (when $queue) back to the
     * card's topic's people.
     *
     * @return array{0: string, 1: ?int}
     */
    public static function parseTarget(mixed $to, bool $queue = false): array
    {
        $to = (string) $to;

        return match (true) {
            $to === 'board' => ['board', null],
            $queue && $to === 'queue' => ['queue', null],
            ctype_digit($to) && strlen($to) < 19 => ['person', (int) $to],
            (bool) preg_match('/^p:(\d{1,18})$/', $to, $m) => ['person', (int) $m[1]],
            (bool) preg_match('/^d:(\d{1,18})$/', $to, $m) => ['department', (int) $m[1]],
            default => self::fail('to', 'Choose who should have it: a person, a department or the open board.'),
        };
    }

    /** The fields of a task a review decision changes, plain, so before and after compare (the review app's undo). */
    public static function snapshot(?Task $task): ?array
    {
        if (! $task) {
            return null;
        }
        $int = fn ($v) => $v === null ? null : (int) $v;

        return [
            'id' => (int) $task->id, 'state' => $task->state, 'owner_type' => $task->owner_type, 'owner_user_id' => $int($task->owner_user_id),
            'owner_department_id' => $int($task->owner_department_id), 'held_via' => $task->held_via, 'forwards' => (int) $task->forwards,
            'escalated_at' => $task->escalated_at?->toIso8601String(), 'flagged_at' => $task->flagged_at?->toIso8601String(),
            'due_on' => $task->due_on?->toDateString(), 'note' => $task->note, 'note_by' => $int($task->note_by),
            'owned_at' => $task->owned_at?->toIso8601String(), 'done_by' => $int($task->done_by), 'end_reason' => $task->end_reason,
            'ended_at' => $task->ended_at?->toIso8601String(), 'active_key' => $task->active_key,
        ];
    }

    /** The task is as a review decision left it (locked, inside a transaction). */
    public static function unchanged(Tenant $company, array $after): bool
    {
        $task = Task::query()->where('tenant_id', $company->id)->whereKey($after['id'] ?? 0)->lockForUpdate()->first();

        return $task !== null && self::snapshot($task) == $after;
    }

    /**
     * Undo what a review decision did to a task: put back $before, or end the
     * task the decision made. False when the task changed since.
     */
    public static function undo(Tenant $company, ?array $before, array $after): bool
    {
        if (! self::unchanged($company, $after)) {
            return false;
        }
        $task = Task::query()->where('tenant_id', $company->id)->whereKey($after['id'])->lockForUpdate()->firstOrFail();
        if ($before === null) {
            $task->forceFill(['state' => 'cancelled', 'end_reason' => 'undone', 'ended_at' => now(), 'active_key' => null])->save();
        } else {
            $task->forceFill(array_diff_key($before, ['id' => true]))->save();
        }

        return true;
    }

    // ------------------------------------------------------------------ open questions

    /**
     * Bring a family's open questions in line with its gaps: an open question
     * gap without a live task goes on the open board; a task whose gap closed
     * is done (credit: who added the answer someone found true, else who had
     * it), one whose gap was dismissed is cancelled.
     */
    public static function syncQuestions(CatalogFamily $family): void
    {
        $tenant = $family->tenant_id;
        $company = Tenant::query()->find($tenant);
        if (! $company) {
            return;
        }
        DB::transaction(function () use ($family, $tenant, $company) {
            $gaps = Gap::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->whereIn('kind', self::QUESTION_GAPS)
                ->lockForUpdate()->get(['id', 'tenant_id', 'catalog_family_id', 'kind', 'question', 'detail', 'status', 'test_case_id', 'asked_question_id'])->keyBy('id');
            $live = Task::query()->where('tenant_id', $tenant)->where('kind', 'question')->where('catalog_family_id', $family->id)->active()
                ->lockForUpdate()->get()->keyBy('gap_id');
            $now = now();

            foreach ($gaps->where('status', 'open') as $gap) {
                if ($live->has($gap->id)) {
                    continue;
                }
                $task = Task::query()->forceCreate([
                    'tenant_id' => $tenant, 'kind' => 'question', 'gap_id' => $gap->id, 'catalog_family_id' => $family->id,
                    'topic' => match ($gap->kind) {
                        'question' => Questions::topic((string) $gap->question),
                        'asked' => self::ASKED_TOPIC,
                        default => self::TEST_TOPIC,
                    },
                    'state' => 'open', 'owner_type' => 'board', 'owned_at' => $now, 'active_key' => Task::key('gap', $gap->id),
                ]);
                ActivityEntry::record('task.opened', $company, $task, after: ['owner' => 'The open board', 'kind' => Task::KINDS['question'],
                    'family' => $family->name, 'question' => self::questionText($gap)], kind: 'system');
            }

            foreach ($live as $gapId => $task) {
                $gap = $gaps->get($gapId);
                if ($gap && $gap->status === 'open') {
                    continue;
                }
                $asked = $gap?->kind === 'asked' && $gap->asked_question_id
                    ? AskedQuestion::query()->where('tenant_id', $tenant)->find($gap->asked_question_id) : null;
                if ($gap && $gap->status === 'closed' && $asked?->withdrawn()) {
                    // The person who asked took it back (docs/ASK.md): nobody answered it.
                    self::end($company, $task, 'cancelled', 'withdrawn', null, 'task.cancelled', null);
                } elseif ($gap && $gap->status === 'closed') {
                    $by = match ($gap->kind) {
                        'question' => Card::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)
                            ->where('kind', 'added')->where('question', $gap->question)->where('status', 'done')
                            ->whereIn('outcome', Gaps::ANSWERED)->latest('reviewed_at')->value('added_by'),
                        'asked' => Card::query()->where('cards.tenant_id', $tenant)->where('cards.kind', 'added')->where('cards.status', 'done')
                            ->whereIn('cards.outcome', Gaps::ANSWERED)
                            ->whereIn('cards.addition_id', Addition::query()->select('id')->where('tenant_id', $tenant)->where('asked_question_id', (int) $gap->asked_question_id))
                            ->latest('cards.reviewed_at')->value('cards.added_by'),
                        default => null,
                    };
                    $by ??= $task->state === 'held' ? $task->owner_user_id : null;
                    self::end($company, $task, 'done', 'gap_closed', $by ? (int) $by : null, 'task.done', null);
                } else {
                    self::end($company, $task, 'cancelled', 'gap_dismissed', null, 'task.cancelled', null);
                }
            }
        });
    }

    /** Someone added an answer to a family question, or to a question sent from Ask: the question they claimed counts as worked on (its 3 days start again). */
    public static function answered(Tenant $company, User $user, CatalogFamily $family, ?string $question, ?AskedQuestion $asked = null): void
    {
        if ($question === null && $asked === null) {
            return;
        }
        $gaps = Gap::query()->select('id')->where('tenant_id', $company->id)->where('catalog_family_id', $family->id)
            ->when($asked, fn ($q) => $q->where('kind', 'asked')->where('asked_question_id', $asked->id),
                fn ($q) => $q->where('kind', 'question')->where('question', $question));
        Task::query()->where('tenant_id', $company->id)->where('kind', 'question')->where('state', 'held')
            ->where('owner_user_id', $user->id)->whereIn('gap_id', $gaps)->update(['owned_at' => now(), 'flagged_at' => null, 'updated_at' => now()]);
    }

    public static function questionText(Gap $gap): string
    {
        return $gap->kind === 'question' ? Questions::text((string) $gap->question) : (string) $gap->detail;
    }

    // ------------------------------------------------------------------ the sweep

    /**
     * The background sweep (every 15 minutes, docs/WORK.md): card tasks whose
     * card was decided or retired elsewhere end; claims older than CLAIM_DAYS
     * and tasks whose person can no longer answer them go back to the board;
     * tasks waiting FLAG_DAYS or past their due date are flagged once.
     *
     * @return array{ended: int, returned: int, flagged: int}
     */
    public static function sweep(): array
    {
        $counts = ['ended' => 0, 'returned' => 0, 'flagged' => 0];
        $tenants = Task::query()->active()->distinct()->pluck('tenant_id');
        foreach ($tenants as $tenantId) {
            $company = Tenant::query()->find($tenantId);
            if (! $company) {
                continue;
            }
            $counts['ended'] += self::settleCards($company);
            $counts['returned'] += self::returnStale($company);
            $counts['flagged'] += self::flag($company);
        }

        return $counts;
    }

    /** Card tasks whose card no longer waits: done (decided elsewhere) or cancelled (retired). */
    public static function settleCards(Tenant $company): int
    {
        $ids = Task::query()->where('tenant_id', $company->id)->active()->where('kind', 'card')
            ->whereNotExists(fn ($e) => $e->from('cards')->whereColumn('cards.id', 'tasks.card_id')->whereColumn('cards.tenant_id', 'tasks.tenant_id')
                ->whereIn('cards.status', Card::WAITING))
            ->orderBy('id')->limit(self::SWEEP_MAX)->pluck('id');
        $n = 0;
        foreach ($ids as $id) {
            $n += (int) DB::transaction(function () use ($company, $id) {
                $task = Task::query()->where('tenant_id', $company->id)->whereKey($id)->first();
                $card = $task?->card_id ? Card::query()->where('tenant_id', $company->id)->whereKey($task->card_id)->lockForUpdate()->first() : null;
                $task = Task::query()->where('tenant_id', $company->id)->whereKey($id)->active()->lockForUpdate()->first();
                if (! $task || ($card && in_array($card->status, Card::WAITING, true))) {
                    return false;
                }
                if ($card && $card->status === 'done') {
                    self::end($company, $task, 'done', 'decided_elsewhere', $card->reviewed_by ? (int) $card->reviewed_by : null, 'task.done', null);
                } else {
                    self::end($company, $task, 'cancelled', 'card_gone', null, 'task.cancelled', null);
                }

                return true;
            });
        }

        return $n;
    }

    /** Claims with no answer for CLAIM_DAYS, and people who can no longer answer: back to the open board. */
    public static function returnStale(Tenant $company): int
    {
        $held = Task::query()->where('tenant_id', $company->id)->where('state', 'held')->orderBy('id')->limit(self::SWEEP_MAX * 4)
            ->get(['id', 'kind', 'owner_user_id', 'held_via', 'owned_at']);
        if ($held->isEmpty()) {
            return 0;
        }
        $r1 = self::holders($company->id, 'R1');
        $r2 = self::holders($company->id, 'R2');
        $limit = now()->subDays(self::CLAIM_DAYS);
        $n = 0;
        foreach ($held as $row) {
            $lost = ! ($row->kind === 'card' ? $r1 : $r2)->has((int) $row->owner_user_id);
            $stale = $row->held_via === 'claim' && $row->owned_at->lte($limit);
            if (! $lost && ! $stale) {
                continue;
            }
            if ($n >= self::SWEEP_MAX) {
                break;
            }
            $n += (int) self::locked($company, $row->id, function (Task $task) use ($company, $lost, $limit) {
                if ($task->state !== 'held' || (! $lost && ! ($task->held_via === 'claim' && $task->owned_at->lte($limit)))) {
                    return false;
                }
                self::move($company, null, $task, ['type' => 'board', 'label' => 'The open board'], 'board', null,
                    $lost ? 'task.returned' : 'task.expired', $lost ? ['why' => 'can no longer answer it'] : ['days' => self::CLAIM_DAYS]);

                return true;
            });
        }

        return $n;
    }

    /** Flag, once, the tasks waiting FLAG_DAYS with one owner or past their due date: the CEO desk shows them. */
    public static function flag(Tenant $company): int
    {
        $tasks = Task::query()->where('tenant_id', $company->id)->active()->whereNull('flagged_at')
            ->where(fn ($q) => $q->where('owned_at', '<=', now()->subDays(self::FLAG_DAYS))->orWhere('due_on', '<', today()->toDateString()))
            ->with(['holder:id,name', 'department:id,name'])->orderBy('id')->limit(self::SWEEP_MAX)->get();
        foreach ($tasks as $task) {
            $overdue = $task->isOverdue();
            Task::query()->whereKey($task->id)->whereNull('flagged_at')->update(['flagged_at' => now(), 'updated_at' => now()]);
            ActivityEntry::record('task.flagged', $company, $task, after: ['owner' => $task->ownerLabel(),
                'why' => $overdue ? 'past its due date' : 'waiting '.self::FLAG_DAYS.' days'] + ($overdue ? ['due_on' => $task->due_on->toDateString()] : []), kind: 'system');
        }

        return $tasks->count();
    }

    // ------------------------------------------------------------------ inside

    /**
     * Move a task to its new owner, keep its card in step, and log it.
     *
     * @param  array{type: string, user?: int, department?: int, label: string}  $target
     * @param  string  $via  claim, forward, assign, or board (no person has it)
     */
    private static function move(Tenant $company, ?User $actor, Task $task, array $target, string $via, ?string $note, string $action,
        array $context = [], ?int $forwards = null): string
    {
        $before = $task->exists ? $task->ownerLabel() : self::cardOwnerLabel($task);
        $person = $target['type'] === 'person';
        $now = now();
        $task->forceFill([
            'state' => $person ? 'held' : 'open',
            'owner_type' => $target['type'],
            'owner_user_id' => $person ? $target['user'] : null,
            'owner_department_id' => $target['type'] === 'department' ? $target['department'] : null,
            'held_via' => $person ? $via : null,
            'forwards' => $forwards ?? $task->forwards,
            'flagged_at' => null,
            'note' => $note,
            'note_by' => $note !== null ? $actor?->id : null,
            'owned_at' => $now,
        ])->save();
        $task->unsetRelation('holder')->unsetRelation('department');

        if ($task->kind === 'card' && $task->card_id) {
            $card = $task->relationLoaded('card') && $task->card ? $task->card
                : Card::query()->where('tenant_id', $company->id)->whereKey($task->card_id)->first();
            $card?->forceFill($person
                ? ['assignee_id' => $target['user'], 'assigned_by' => $actor?->id ?? $target['user'], 'assigned_at' => $now, 'assign_note' => $note]
                : ['assignee_id' => null, 'assigned_by' => null, 'assigned_at' => null, 'assign_note' => null])->save();
        }

        ActivityEntry::record($action, $company, $task, before: ['owner' => $before],
            after: ['owner' => $target['label'], 'kind' => Task::KINDS[$task->kind] ?? $task->kind]
                + ($task->card_id ? ['card' => (int) $task->card_id] : []) + ($note !== null ? ['with_note' => true] : []) + $context,
            actor: $actor, kind: $actor ? null : 'system');

        return $target['label'];
    }

    /** End a task: done (with who gets the credit) or cancelled. */
    private static function end(Tenant $company, Task $task, string $state, string $reason, ?int $by, string $action, ?User $actor, array $context = []): void
    {
        $before = $task->ownerLabel();
        $task->forceFill(['state' => $state, 'end_reason' => $reason, 'done_by' => $state === 'done' ? $by : null,
            'ended_at' => now(), 'active_key' => null])->save();
        $name = $by ? ($actor && $actor->id === $by ? $actor->name : User::query()->whereKey($by)->value('name')) : null;
        ActivityEntry::record($action, $company, $task, before: ['owner' => $before],
            after: ['state' => Task::STATES[$state], 'why' => Task::END_REASONS[$reason] ?? $reason, 'kind' => Task::KINDS[$task->kind] ?? $task->kind]
                + ($name ? ['by' => $name] : []) + ($task->card_id ? ['card' => (int) $task->card_id] : []) + $context,
            actor: $actor, kind: $actor ? null : 'system');
    }

    /**
     * Run $change with the task (and its card, first) locked. Not found when
     * the task is not the company's; a task that ended says so.
     */
    private static function locked(Tenant $company, int $taskId, callable $change): mixed
    {
        return DB::transaction(function () use ($company, $taskId, $change) {
            $peek = Task::query()->where('tenant_id', $company->id)->whereKey($taskId)->first(['id', 'card_id']);
            if (! $peek) {
                abort(404);
            }
            $card = $peek->card_id ? Card::query()->where('tenant_id', $company->id)->whereKey($peek->card_id)->lockForUpdate()->first() : null;
            $task = Task::query()->where('tenant_id', $company->id)->whereKey($taskId)->lockForUpdate()->first();
            if (! $task->isActive()) {
                return 'This task has ended: '.mb_strtolower(Task::END_REASONS[$task->end_reason] ?? Task::STATES[$task->state] ?? $task->state).'.';
            }
            if ($task->kind === 'card') {
                $task->setRelation('card', $card);
                if (! $card || ! in_array($card->status, Card::WAITING, true)) {
                    $card && $card->status === 'done'
                        ? self::end($company, $task, 'done', 'decided_elsewhere', $card->reviewed_by ? (int) $card->reviewed_by : null, 'task.done', null)
                        : self::end($company, $task, 'cancelled', 'card_gone', null, 'task.cancelled', null);

                    return 'This card was decided or retired meanwhile, so the task has ended.';
                }
            }

            return $change($task);
        });
    }

    /**
     * Check where a task may go.
     *
     * @return array{type: string, user?: int, department?: int, label: string}
     */
    private static function target(Task $task, string $to, ?int $id, ?User $actor, bool $forward): array
    {
        if ($to === 'board') {
            return ['type' => 'board', 'label' => 'The open board'];
        }
        $targets = self::targets($task, $forward ? $actor : null);
        if ($to === 'person') {
            if ($id !== null && $task->kind === 'card' && (int) ($task->card?->added_by ?? 0) === $id) {
                self::fail('to', (User::query()->where('id', $id)->value('name') ?? 'They').' added this statement. Choose someone else to check it.');
            }
            if ($id === null || ! $targets['people']->has($id)) {
                self::fail('to', $task->kind === 'card' ? 'Choose someone who may review cards.' : 'Choose someone who may add knowledge.');
            }

            return ['type' => 'person', 'user' => $id, 'label' => $targets['people'][$id]['name']];
        }
        if ($to === 'department') {
            if ($id === null || ! $targets['departments']->has($id)) {
                self::fail('to', 'Choose a department with someone who may answer it.');
            }

            return ['type' => 'department', 'department' => $id, 'label' => $targets['departments'][$id]['name']];
        }
        self::fail('to', 'Choose who should have it.');
    }

    private static function sameOwner(Task $task, array $target): bool
    {
        return $task->owner_type === $target['type'] && match ($target['type']) {
            'person' => $task->state === 'held' && (int) $task->owner_user_id === $target['user'],
            'department' => (int) $task->owner_department_id === $target['department'],
            default => true,
        };
    }

    /** A new task for a card that a person routes for the first time. */
    public static function newFor(Card $card, User $actor): Task
    {
        return new Task([
            'tenant_id' => $card->tenant_id, 'kind' => 'card', 'card_id' => $card->id, 'catalog_family_id' => $card->catalog_family_id,
            'topic' => $card->topic, 'state' => 'held', 'owner_type' => 'person', 'forwards' => 0, 'created_by' => $actor->id,
            'owned_at' => now(), 'active_key' => Task::key('card', $card->id),
        ]);
    }

    /** Who had a card before it became a task: the person it was given to, or its topic's people. */
    private static function cardOwnerLabel(Task $task): string
    {
        $assignee = $task->card?->assignee_id;

        return $assignee ? (string) (User::query()->whereKey($assignee)->value('name') ?? 'A person') : 'The topic\'s people';
    }

    /** @return Collection<int, array{user: int, name: string, department_id: ?int, department: ?string, own: list<string>}> active members with $switch, by user id, by name */
    private static function holders(int $tenant, string $switch): Collection
    {
        return Membership::query()->where('tenant_id', $tenant)->where('status', 'active')->with(['user:id,name', 'department:id,name'])
            ->get(['id', 'user_id', 'department_id', 'permissions', 'status'])
            ->filter(fn (Membership $m) => $m->allows($switch) && $m->user)
            ->map(fn (Membership $m) => [
                'user' => (int) $m->user_id, 'name' => (string) $m->user->name,
                'department_id' => $m->department_id ? (int) $m->department_id : null, 'department' => $m->department?->name,
                'own' => array_values(array_intersect(Routing::topicKeys(), $m->switches())),
            ])
            ->sortBy(fn (array $p) => mb_strtolower($p['name']))->keyBy('user');
    }

    /** What claiming a task needs, in words. */
    private static function needs(Task $task): string
    {
        $switch = $task->kind === 'card' ? 'review cards (R1)' : 'add knowledge (R2)';

        return 'someone who may '.$switch.($task->topic ? ' and holds topic '.$task->topic : '')
            .($task->owner_type === 'department' ? ', in '.($task->department?->name ?? 'its department') : '');
    }

    private static function note(?string $note): ?string
    {
        $note = trim((string) $note);
        if (mb_strlen($note) > self::NOTE_MAX) {
            self::fail('note', 'The note can have at most '.self::NOTE_MAX.' characters.');
        }

        return $note === '' ? null : $note;
    }

    private static function due(?string $due): ?string
    {
        $due = trim((string) $due);
        if ($due === '') {
            return null;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || ! checkdate((int) substr($due, 5, 2), (int) substr($due, 8, 2), (int) substr($due, 0, 4))) {
            self::fail('due', 'Write the due date as a date, for example '.today()->addWeek()->toDateString().'.');
        }
        if ($due < today()->toDateString()) {
            self::fail('due', 'The due date cannot be in the past.');
        }
        if ($due > today()->addYear()->toDateString()) {
            self::fail('due', 'The due date can be at most a year from today.');
        }

        return $due;
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
