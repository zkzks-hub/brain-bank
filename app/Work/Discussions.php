<?php

namespace App\Work;

use App\Knowledge\Adding;
use App\Knowledge\FactDesk;
use App\Knowledge\Questions;
use App\Knowledge\Review;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Comment;
use App\Models\Fact;
use App\Models\Gap;
use App\Models\Membership;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Discussion on an object (S8 part 3, system plan 14.1 and B10; docs/WORK.md
 * "Part 3"): a comment thread on a review card, a fact or a gap (an open
 * question), with mentions. The conversation stays next to the thing it is
 * about; the author of a useful comment can add it to the knowledge (Add),
 * where it goes through normal review.
 *
 * - Who sees a thread is who may work on its object: the Super Admin, the
 *   company's CEOs, reviewers (R1), the knowledge desk (K1 to K5), the task
 *   desk (C4); for a gap also the people who add knowledge (R2); for an added
 *   statement also its author. Everyone else gets "not found".
 * - Mentions: only people who can see the thread, at most MENTIONS_MAX a
 *   comment, never oneself. Ticked on the form, or written as @ and the full name.
 * - Comments are not edited. The author, a CEO or the Super Admin can remove
 *   one: its text is gone, who wrote it and when stays.
 * - The activity log records that someone commented and how many people they
 *   told, never the text. The bell is written from the same entry
 *   (App\Work\Notices): a mention to each person told, a reply to the others
 *   in the thread.
 */
final class Discussions
{
    /** Address part => [what it is, model]. */
    public const SUBJECTS = [
        'card' => ['Review card', Card::class],
        'fact' => ['Fact', Fact::class],
        'gap' => ['Gap', Gap::class],
    ];

    /** Characters in one comment. */
    public const BODY_MAX = 2000;

    /** People one comment can tell. */
    public const MENTIONS_MAX = 10;

    /** Comments on one page of a thread (newest page first, oldest first on the page). */
    public const PAGE = 50;

    /** The same text twice from the same person in this many seconds is one comment (a double press). */
    public const REPEAT_SECONDS = 30;

    /** People in a thread told about a reply, at most. */
    public const REPLY_MAX = 50;

    // ------------------------------------------------------------------ the object

    /** The object of a thread in the company, or null (another company's, or gone). */
    public static function subject(Tenant $company, string $type, int $id): ?Model
    {
        if (! isset(self::SUBJECTS[$type])) {
            return null;
        }
        $query = self::SUBJECTS[$type][1]::query()->where('tenant_id', $company->id)->whereKey($id);

        return match ($type) {
            'card' => $query->with(['family:id,name', 'fact'])->first(),
            'gap' => $query->with('family:id,name')->first(),
            default => $query->first(),
        };
    }

    /**
     * The object whose thread it is: a review card about a fact (a conflict or
     * a claim) shares the fact's thread, so the talk about one fact stays in
     * one place; a drafted or added statement has its own.
     */
    public static function about(Model $subject): Model
    {
        return $subject instanceof Card && ! $subject->isText() && $subject->fact && (int) $subject->fact->tenant_id === (int) $subject->tenant_id
            ? $subject->fact : $subject;
    }

    public static function typeOf(Model $subject): string
    {
        return match (true) {
            $subject instanceof Card => 'card',
            $subject instanceof Fact => 'fact',
            $subject instanceof Gap => 'gap',
        };
    }

    /** What the object is, in a few words ("Review card", "Open question"). */
    public static function label(Model $subject): string
    {
        return match (true) {
            $subject instanceof Card => 'Review card',
            $subject instanceof Fact => 'Fact',
            $subject instanceof Gap => in_array($subject->kind, ['question', 'test'], true) ? 'Open question' : 'Gap',
        };
    }

    /** What the object says, in one line (knowledge text: only on screens behind the sign-in, never in notices or the log). */
    public static function title(Model $subject): string
    {
        if ($subject instanceof Gap) {
            return Tasks::questionText($subject) ?: (Gap::KINDS[$subject->kind] ?? 'A gap');
        }
        if ($subject instanceof Fact) {
            return $subject->attribute.': '.$subject->current();
        }
        if ($subject->isText()) {
            return (string) $subject->statement;
        }

        return $subject->fact ? $subject->fact->attribute.': '.$subject->fact->current() : 'A fact that is gone';
    }

    /**
     * The product families of the object: one for a card or a gap; for a fact,
     * the families its product is in now.
     *
     * @return Collection<int, CatalogFamily>
     */
    public static function families(Tenant $company, Model $subject): Collection
    {
        if (! $subject instanceof Fact) {
            return $subject->family ? collect([$subject->family]) : collect();
        }

        return CatalogFamily::query()->where('tenant_id', $company->id)->whereNotNull('current_export_id')
            ->whereIn('current_export_id', CatalogItem::query()->select('catalog_export_id')->where('tenant_id', $company->id)->where('site_id', $subject->site_id))
            ->orderBy('name')->limit(10)->get(['id', 'name', 'current_export_id', 'tenant_id']);
    }

    /** Where the Add form starts from for a comment on this object: the family question and the product, when the object has them. */
    public static function addContext(Model $subject): array
    {
        $question = match (true) {
            $subject instanceof Gap && $subject->kind === 'question' => $subject->question,
            $subject instanceof Card && $subject->kind === 'draft' => $subject->question,
            default => null,
        };

        return array_filter([
            'question' => $question !== null && Questions::exists((string) $question) ? (string) $question : null,
            'product' => $subject->site_id ? (int) $subject->site_id : null,
        ]);
    }

    // ------------------------------------------------------------------ who

    /** Who sees a thread (and may write in it). */
    public static function canSee(User $user, Tenant $company, Model $subject): bool
    {
        if ($user->is_super_admin) {
            return true;
        }
        $membership = $user->membershipIn($company);

        return $membership !== null && self::sees($membership, $subject);
    }

    /** The same rule for one membership, without more queries (for the list of people). */
    public static function sees(Membership $membership, Model $subject): bool
    {
        if (! $membership->isActive() || (int) $membership->tenant_id !== (int) $subject->tenant_id) {
            return false;
        }
        if ($membership->isCeo()) {
            return true;
        }
        foreach (['R1', 'K1', 'K2', 'K3', 'K4', 'K5', 'C4'] as $switch) {
            if ($membership->allows($switch)) {
                return true;
            }
        }

        return match (true) {
            $subject instanceof Gap => $membership->allows('R2'),
            $subject instanceof Card => $subject->kind === 'added' && (int) $subject->added_by === (int) $membership->user_id,
            default => false,
        };
    }

    /** Who may remove a comment: its author, the company's CEOs and the Super Admin. */
    public static function canRemove(Comment $comment, User $user, Tenant $company): bool
    {
        return ! $comment->isRemoved() && ((int) $comment->user_id === $user->id || $user->managesPeopleIn($company));
    }

    /** The author may add their comment to the knowledge when they add knowledge (R2) and the object has a family. */
    public static function canAddAsKnowledge(Comment $comment, User $user, Tenant $company): bool
    {
        return ! $comment->isRemoved() && $comment->addition_id === null && (int) $comment->user_id === $user->id
            && Adding::canAdd($user, $company);
    }

    /**
     * The company's people who see the thread: whom a comment can tell. The
     * Super Admin is not a company member and is not on the list.
     *
     * @return Collection<int, array{id: int, name: string, department: ?string}> by user id, by name
     */
    public static function people(Tenant $company, Model $subject): Collection
    {
        return Membership::query()->where('memberships.tenant_id', $company->id)->where('memberships.status', 'active')
            ->join('users', 'users.id', '=', 'memberships.user_id')->where('users.status', 'active')->where('users.is_super_admin', false)
            ->orderBy('users.name')->orderBy('users.id')
            ->with('department:id,name')
            ->get(['memberships.*', 'users.name as person_name'])
            ->filter(fn (Membership $m) => self::sees($m, $subject))
            ->mapWithKeys(fn (Membership $m) => [(int) $m->user_id => [
                'id' => (int) $m->user_id, 'name' => (string) $m->person_name, 'department' => $m->department?->name,
            ]]);
    }

    // ------------------------------------------------------------------ reading

    /**
     * Comments on an object, by id, not removed.
     *
     * @param  list<int>  $ids
     * @return array<int, int> subject id => comments
     */
    public static function counts(int $tenant, string $type, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Comment::query()->where('tenant_id', $tenant)->where('subject_type', $type)->whereIn('subject_id', array_values(array_unique($ids)))
            ->whereNull('removed_at')->groupBy('subject_id')->selectRaw('subject_id, count(*) as n')
            ->pluck('n', 'subject_id')->map(fn ($n) => (int) $n)->all();
    }

    public static function count(Model $subject): int
    {
        return self::counts((int) $subject->tenant_id, self::typeOf($subject), [(int) $subject->getKey()])[(int) $subject->getKey()] ?? 0;
    }

    /**
     * The link to an object's thread for a reader who sees it: [type, id, comments], or null.
     *
     * @return ?array{type: string, id: int, count: int}
     */
    public static function linkFor(User $user, Tenant $company, ?Model $subject): ?array
    {
        $subject = $subject ? self::about($subject) : null;
        if (! $subject || ! self::canSee($user, $company, $subject)) {
            return null;
        }

        return ['type' => self::typeOf($subject), 'id' => (int) $subject->getKey(), 'count' => self::count($subject)];
    }

    /** One page of a thread: the newest PAGE comments (or earlier ones), oldest first on the page. */
    public static function page(Model $subject, ?int $before): array
    {
        $rows = Comment::query()->where('tenant_id', $subject->tenant_id)->where('subject_type', self::typeOf($subject))
            ->where('subject_id', $subject->getKey())->when($before, fn ($q) => $q->where('id', '<', $before))
            ->with(['author:id,name,is_super_admin', 'remover:id,name,is_super_admin', 'mentioned:users.id,users.name'])
            ->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $earlier = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE)->reverse()->values();

        return ['comments' => $rows, 'earlier' => $earlier ? (int) $rows->first()->id : null];
    }

    // ------------------------------------------------------------------ writing

    /**
     * Write a comment, tell the people it mentions. Returns the comment (the
     * earlier one when the same text came twice in REPEAT_SECONDS).
     *
     * @param  list<int>  $picked  people ticked on the form
     *
     * @throws ValidationException
     */
    public static function comment(Tenant $company, User $author, Model $subject, string $body, array $picked = []): Comment
    {
        if (! self::canSee($author, $company, $subject)) {
            self::fail('body', 'You cannot write in this discussion.');
        }
        $body = self::clean($body);
        if ($body === '') {
            self::fail('body', 'Write your comment.');
        }
        if (mb_strlen($body) > self::BODY_MAX) {
            self::fail('body', 'A comment can have at most '.number_format(self::BODY_MAX).' characters.');
        }
        $people = self::people($company, $subject)->except($author->id);
        $picked = array_values(array_unique(array_map('intval', $picked)));
        if (array_diff($picked, $people->keys()->all()) !== []) {
            self::fail('mention', 'Choose people from the list: only people who can see this discussion can be told.');
        }
        $mentions = array_values(array_unique(array_merge($picked, self::written($body, $people))));
        if (count($mentions) > self::MENTIONS_MAX) {
            self::fail('mention', 'A comment can tell at most '.self::MENTIONS_MAX.' people.');
        }
        $type = self::typeOf($subject);

        return DB::transaction(function () use ($company, $author, $subject, $body, $mentions, $type) {
            // One person's comments at a time, so a double press writes one.
            User::query()->whereKey($author->id)->lockForUpdate()->first();
            $same = Comment::query()->where('tenant_id', $company->id)->where('user_id', $author->id)
                ->where('subject_type', $type)->where('subject_id', $subject->getKey())->whereNull('removed_at')
                ->where('created_at', '>=', now()->subSeconds(self::REPEAT_SECONDS))->orderByDesc('id')->first();
            if ($same && $same->body === $body) {
                return $same;
            }
            $comment = Comment::query()->create([
                'tenant_id' => $company->id, 'subject_type' => $type, 'subject_id' => $subject->getKey(),
                'user_id' => $author->id, 'body' => $body,
            ]);
            if ($mentions !== []) {
                $now = now();
                DB::table('comment_mentions')->insert(array_map(fn (int $id) => [
                    'tenant_id' => $company->id, 'comment_id' => $comment->id, 'user_id' => $id, 'created_at' => $now,
                ], $mentions));
            }
            ActivityEntry::record('discussion.commented', $company, $comment, after: array_filter([
                'on' => mb_strtolower(self::label($subject)),
                'family' => self::families($company, $subject)->first()?->name,
                'told' => count($mentions) ?: null,
            ]), actor: $author);

            return $comment;
        });
    }

    /** Remove a comment: its text is gone, who wrote it and when stays. */
    public static function remove(Tenant $company, User $user, int $commentId): string
    {
        return DB::transaction(function () use ($company, $user, $commentId) {
            $comment = Comment::query()->where('tenant_id', $company->id)->lockForUpdate()->find($commentId);
            if (! $comment || $comment->isRemoved()) {
                return 'This comment was removed already.';
            }
            if (! self::canRemove($comment, $user, $company)) {
                return 'Only the person who wrote it, a CEO or the Super Admin can remove a comment.';
            }
            $own = (int) $comment->user_id === $user->id;
            $comment->forceFill(['body' => null, 'removed_at' => now(), 'removed_by' => $user->id])->save();
            ActivityEntry::record('discussion.comment_removed', $company, $comment,
                after: ['written_by' => $own ? 'themselves' : (User::query()->whereKey($comment->user_id)->value('name') ?? 'someone')], actor: $user);

            return 'Comment removed.';
        });
    }

    /**
     * The author added their comment to the knowledge as $additionId (the Add
     * form). Once only; a removed comment cannot be.
     */
    public static function addedAsKnowledge(Tenant $company, User $user, int $commentId, int $additionId): bool
    {
        $done = Comment::query()->where('tenant_id', $company->id)->whereKey($commentId)->where('user_id', $user->id)
            ->whereNull('removed_at')->whereNull('addition_id')->update(['addition_id' => $additionId, 'updated_at' => now()]);
        if ($done) {
            ActivityEntry::record('discussion.comment_added', $company, Comment::query()->find($commentId), actor: $user);
        }

        return $done > 0;
    }

    /**
     * The comment the author may start an Add text from: theirs, in the
     * company, not removed and not added yet, on an object they still see,
     * and about the family of the Add form.
     */
    public static function forAdding(Tenant $company, User $user, mixed $commentId, CatalogFamily $family): ?Comment
    {
        if (! ctype_digit((string) $commentId)) {
            return null;
        }
        $comment = Comment::query()->where('tenant_id', $company->id)->whereKey((int) $commentId)->first();
        if (! $comment || ! self::canAddAsKnowledge($comment, $user, $company)) {
            return null;
        }
        $subject = self::subject($company, $comment->subject_type, (int) $comment->subject_id);
        if (! $subject || ! self::canSee($user, $company, $subject) || ! self::families($company, $subject)->contains('id', $family->id)) {
            return null;
        }

        return $comment;
    }

    // ------------------------------------------------------------------ for the bell

    /**
     * Who a new comment tells: [mentioned, others in the thread]. Others: the
     * people who wrote in it or were told before, and the author of an added
     * statement; only people who still see it, never the author of the comment.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    public static function audience(Tenant $company, Comment $comment, Model $subject): array
    {
        $mentioned = DB::table('comment_mentions')->where('comment_id', $comment->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $thread = Comment::query()->where('tenant_id', $company->id)->where('subject_type', $comment->subject_type)
            ->where('subject_id', $comment->subject_id)->where('id', '<', $comment->id);
        $earlier = (clone $thread)->distinct()->pluck('user_id')
            ->merge(DB::table('comment_mentions')->whereIn('comment_id', (clone $thread)->select('id'))->distinct()->pluck('user_id'))
            ->when($subject instanceof Card && $subject->kind === 'added' && $subject->added_by, fn ($c) => $c->push($subject->added_by))
            ->map(fn ($id) => (int) $id)->unique()->reject(fn (int $id) => $id === (int) $comment->user_id || in_array($id, $mentioned, true))
            ->take(self::REPLY_MAX)->values();
        if ($earlier->isEmpty()) {
            return [$mentioned, []];
        }
        $users = User::query()->whereIn('id', $earlier)->where('status', 'active')->get();
        $others = $users->filter(fn (User $u) => self::canSee($u, $company, $subject))->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        return [$mentioned, $others];
    }

    /** The task of an object, while it is live (the task page is where the work on it happens). */
    public static function liveTask(Tenant $company, Model $subject): ?Task
    {
        $column = match (true) {
            $subject instanceof Card => 'card_id',
            $subject instanceof Gap => 'gap_id',
            default => null,
        };

        return $column ? Task::query()->where('tenant_id', $company->id)->where($column, $subject->getKey())->active()->first() : null;
    }

    // ------------------------------------------------------------------ inside

    /** People written as "@Full Name" in the text (longest names first, so "@Sam Lee" is not also "@Sam"). @return list<int> */
    public static function written(string $body, Collection $people): array
    {
        if (! str_contains($body, '@')) {
            return [];
        }
        $found = [];
        foreach ($people->sortByDesc(fn (array $p) => mb_strlen($p['name'])) as $person) {
            $name = trim($person['name']);
            if ($name === '') {
                continue;
            }
            $pattern = '/(^|[^\p{L}\p{N}_@])@'.preg_quote($name, '/').'(?![\p{L}\p{N}_])/iu';
            if (preg_match($pattern, $body)) {
                $found[] = $person['id'];
                $body = (string) preg_replace($pattern, '$1 ', $body);
            }
        }

        return $found;
    }

    /** Plain text: one kind of line break, no control characters, no space at the ends, at most two empty lines in a row. */
    public static function clean(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = (string) preg_replace('/[^\P{C}\n\t]/u', '', $body);
        $body = (string) preg_replace("/\n{4,}/", "\n\n\n", $body);

        return trim($body);
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
