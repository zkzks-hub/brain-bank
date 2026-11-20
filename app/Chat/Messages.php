<?php

namespace App\Chat;

use App\Knowledge\Adding;
use App\Knowledge\WeeklyEmails;
use App\Models\ActivityEntry;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Work\Discussions;
use App\Work\Notices;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Messages (S13, system plan 14.3 and B12; docs/MESSAGES.md): one room for
 * the company and one-to-one private messages. Plain text, mentions in the
 * room, links to Brain Bank pages. No files.
 *
 * - Off for a company until one of its CEOs or the Super Admin switches it on
 *   (logged). Switching it off hides everything and keeps the messages.
 * - The room: the company's CEOs, people with C2, and the Super Admin inside
 *   the company. Private messages: CEOs and people with C3, with each other.
 *   The Super Admin has none, and cannot open anyone's: only the two people
 *   of a private conversation read it.
 * - Nothing here reaches the knowledge by itself. The author of a message
 *   who adds knowledge (R2) can start an Add text from it, which goes through
 *   the usual review.
 * - Messages are kept for the company's period (KEEP_DAYS), then deleted:
 *   every night, with one line in the company's log that says how many.
 * - Messages are not edited. The author can remove their own; in the room a
 *   CEO or the Super Admin can remove anyone's, and that is logged without
 *   the text. The activity log never holds message text.
 * - New messages reach an open screen in POLL_SECONDS (the hosting cannot
 *   hold live connections): the screen asks for what came after the last
 *   message it shows.
 * - The bell: a mention in the room, and a private message that arrives when
 *   the person had nothing unread in that conversation. Never the text.
 */
final class Messages
{
    /** Characters in one message. */
    public const BODY_MAX = 2000;

    /** People one room message can tell. */
    public const MENTIONS_MAX = 10;

    /** Messages on one page (newest page first, oldest first on the page). */
    public const PAGE = 50;

    /** Messages one check brings at most; a screen further behind is told to load the page again. */
    public const NEWS_MAX = 50;

    /** The same text twice from the same person in this many seconds is one message (a double press). */
    public const REPEAT_SECONDS = 30;

    /** Seconds between two checks of an open screen. */
    public const POLL_SECONDS = 12;

    /** Minutes without a key press, a tap or a scroll after which an open screen stops checking by itself. */
    public const IDLE_MINUTES = 30;

    /** A removal reaches open screens while the message is among the last this many of the conversation. */
    public const REMOVED_WINDOW = 500;

    /** The unread count stops here ("99+"). */
    public const COUNT_MAX = 99;

    /** Private conversations on the Messages page. */
    public const LIST_MAX = 50;

    /** Days a company keeps a message: at the start, the least, the most. */
    public const KEEP_DAYS = [365, 30, 3650];

    /** Messages one clean-up statement deletes, and statements a company gets in one run: the rest goes in the next hour. */
    private const PRUNE_BATCH = 2000;

    private const PRUNE_BATCHES = 25;

    // ------------------------------------------------------------------ the switch

    /** The company uses Messages (off unless a CEO or the Super Admin switched it on). */
    public static function on(Tenant|int|null $company): bool
    {
        return $company !== null && (bool) Setting::get(self::key($company), false);
    }

    /** Who switches Messages on and off: the company's CEOs and the Super Admin. */
    public static function canSwitch(User $user, ?Tenant $company): bool
    {
        return $company !== null && $user->managesPeopleIn($company);
    }

    /** @throws ValidationException */
    public static function switch(User $user, Tenant $company, bool $on): bool
    {
        if (! self::canSwitch($user, $company)) {
            self::fail('messages', 'Only a CEO or the Super Admin decides this.');
        }
        if (self::on($company) === $on) {
            return false;
        }
        DB::transaction(function () use ($user, $company, $on) {
            Setting::put(self::key($company), $on);
            ActivityEntry::record('chat.switched', $company, $company, before: ['messages' => $on ? 'Off' : 'On'],
                after: ['messages' => $on ? 'On' : 'Off'], actor: $user);
        });

        return true;
    }

    // ------------------------------------------------------------------ how long messages are kept

    /**
     * Days the company keeps a message: KEEP_DAYS[0] until a CEO or the Super
     * Admin chose another period. Only a whole number from the least on is a
     * choice (the form writes nothing else). A setting that holds anything
     * else is read on the safe side, since deleting is final: the period of
     * the start, never the shortest one.
     */
    public static function keepDays(Tenant|int $company): int
    {
        $days = Setting::get(self::key($company, 'keep'));

        return is_int($days) && $days >= self::KEEP_DAYS[1] ? min($days, self::KEEP_DAYS[2]) : self::KEEP_DAYS[0];
    }

    /**
     * Messages written before this moment are past the period: the start of
     * the day, that many days ago, in Brain Bank's time zone. So the moment
     * moves once a day, and a company's old messages go in one run a night.
     */
    public static function keptSince(Tenant|int $company, ?int $days = null): CarbonInterface
    {
        return now(self::zone(null))->startOfDay()->subDays($days ?? self::keepDays($company))->utc();
    }

    /** How many of the company's messages a period of $days would delete at the next clean-up. */
    public static function olderThan(Tenant $company, int $days): int
    {
        return ChatMessage::query()->where('tenant_id', $company->id)->where('created_at', '<', self::keptSince($company, $days))->count();
    }

    /** "365 days". */
    public static function daysText(int $days): string
    {
        return number_format($days).' '.($days === 1 ? 'day' : 'days');
    }

    /**
     * Change how long the company keeps its messages (logged). A shorter
     * period deletes at the next clean-up: the screen asks first.
     *
     * @throws ValidationException
     */
    public static function keep(User $user, Tenant $company, int $days): bool
    {
        if (! self::canSwitch($user, $company)) {
            self::fail('days', 'Only a CEO or the Super Admin decides this.');
        }
        if ($days < self::KEEP_DAYS[1] || $days > self::KEEP_DAYS[2]) {
            self::fail('days', 'Choose between '.number_format(self::KEEP_DAYS[1]).' and '.number_format(self::KEEP_DAYS[2]).' days.');
        }
        $was = self::keepDays($company);
        if ($was === $days) {
            return false;
        }
        DB::transaction(function () use ($user, $company, $days, $was) {
            Setting::put(self::key($company, 'keep'), $days);
            ActivityEntry::record('chat.kept_changed', $company, $company, before: ['kept_for' => self::daysText($was)],
                after: ['kept_for' => self::daysText($days)], actor: $user);
        });

        return true;
    }

    /**
     * Delete the messages past each company's period (hourly, with
     * App\Support\Cleanup; the period ends at the start of a day, so the
     * first run after midnight in Brain Bank's time zone does the work and
     * the others find nothing). Their mentions go with them, the bell's
     * notices about them are read, a conversation left without messages
     * leaves the list, and the company's log gets one line: how many, never
     * what. In batches ($batch messages a statement), a limited number
     * ($batches) for a company in one run: the rest goes in the next run.
     * A statement that fails (a busy table) is reported and ends that
     * company's turn: what was deleted before it is still logged, the other
     * companies go on, and the next run takes up the rest.
     */
    public static function prune(?int $batch = null, ?int $batches = null): int
    {
        $batch ??= self::PRUNE_BATCH;
        $batches ??= self::PRUNE_BATCHES;
        $deleted = 0;
        $tenants = DB::table('chat_conversations')->whereNotNull('last_message_id')->distinct()->pluck('tenant_id');
        foreach ($tenants as $tenant) {
            $tenant = (int) $tenant;
            $days = self::keepDays($tenant);
            $before = self::keptSince($tenant, $days);
            $gone = 0;
            try {
                $done = false;
                for ($i = 0; $i < $batches && ! $done; $i++) {
                    $ids = DB::table('chat_messages')->where('tenant_id', $tenant)->where('created_at', '<', $before)
                        ->orderBy('created_at')->limit($batch)->pluck('id')->all();
                    if ($ids !== []) {
                        // Three tries: a message sent at the same moment can make the database ask for the statement again.
                        DB::transaction(function () use ($tenant, $ids) {
                            DB::table('chat_mentions')->where('tenant_id', $tenant)->whereIn('message_id', $ids)->delete();
                            DB::table('chat_messages')->where('tenant_id', $tenant)->whereIn('id', $ids)->delete();
                        }, 3);
                        $gone += count($ids);
                    }
                    $done = count($ids) < $batch;
                }
                if ($done) {
                    // Every message before that moment is gone: a conversation whose last one was among them is empty.
                    DB::table('chat_conversations')->where('tenant_id', $tenant)->where('last_message_at', '<', $before)
                        ->update(['last_message_id' => null, 'last_message_at' => null]);
                }
            } catch (Throwable $e) {
                report($e);
            }
            if ($gone === 0) {
                continue;
            }
            // A notice is written with its message: the ones from before that moment call to messages that are gone.
            self::quiet(Notice::query()->where('tenant_id', $tenant)->where('created_at', '<', $before));
            if ($company = Tenant::query()->find($tenant)) {
                ActivityEntry::record('chat.messages_deleted', $company, $company,
                    after: ['deleted' => $gone, 'older_than' => self::daysText($days)], kind: 'system');
            }
            $deleted += $gone;
        }

        return $deleted;
    }

    // ------------------------------------------------------------------ who

    /** Who reads and writes in the room: the Super Admin inside the company, its CEOs and people with C2. */
    public static function canRoom(User $user, ?Tenant $company): bool
    {
        if (! self::on($company)) {
            return false;
        }

        return $user->is_super_admin || self::inRoom($user->membershipIn($company));
    }

    /** Who has private messages: the company's CEOs and people with C3. Not the Super Admin. */
    public static function canDirect(User $user, ?Tenant $company): bool
    {
        return self::on($company) && ! $user->is_super_admin && self::hasDirect($user->membershipIn($company));
    }

    /** The Messages item of the side menu: people who use it, and the people who can switch it on. */
    public static function canOpen(User $user, ?Tenant $company): bool
    {
        return $company !== null && (self::canSwitch($user, $company) || self::canRoom($user, $company) || self::canDirect($user, $company));
    }

    public static function inRoom(?Membership $membership): bool
    {
        return $membership !== null && $membership->isActive() && ($membership->isCeo() || $membership->allows('C2'));
    }

    public static function hasDirect(?Membership $membership): bool
    {
        return $membership !== null && $membership->isActive() && ($membership->isCeo() || $membership->allows('C3'));
    }

    /**
     * The company's people in the room (whom a room message can tell), or
     * with private messages (whom one can write to). The Super Admin is not a
     * company member and is on neither list.
     *
     * @return Collection<int, array{id: int, name: string, department: ?string}> by user id, by name
     */
    public static function people(Tenant $company, string $kind): Collection
    {
        return Membership::query()->where('memberships.tenant_id', $company->id)->where('memberships.status', 'active')
            ->join('users', 'users.id', '=', 'memberships.user_id')->where('users.status', 'active')->where('users.is_super_admin', false)
            ->orderBy('users.name')->orderBy('users.id')
            ->with('department:id,name')
            ->get(['memberships.*', 'users.name as person_name'])
            ->filter(fn (Membership $m) => $kind === 'room' ? self::inRoom($m) : self::hasDirect($m))
            ->mapWithKeys(fn (Membership $m) => [(int) $m->user_id => [
                'id' => (int) $m->user_id, 'name' => (string) $m->person_name, 'department' => $m->department?->name,
            ]]);
    }

    // ------------------------------------------------------------------ conversations

    /** The company's room (made the first time someone opens it). */
    public static function room(Tenant $company): ChatConversation
    {
        $find = fn () => ChatConversation::query()->where('tenant_id', $company->id)->where('pair_key', 'room')->first();
        try {
            return $find() ?? ChatConversation::query()->create(['tenant_id' => $company->id, 'kind' => 'room', 'pair_key' => 'room']);
        } catch (UniqueConstraintViolationException) {
            return $find();
        }
    }

    /**
     * The private conversation of two people, started when it does not exist.
     *
     * @throws ValidationException
     */
    public static function direct(Tenant $company, User $user, int $otherId): ChatConversation
    {
        if (! self::canDirect($user, $company)) {
            self::fail('person', 'You cannot send private messages in '.$company->name.'.');
        }
        if ($otherId === $user->id || ! self::people($company, 'direct')->has($otherId)) {
            self::fail('person', 'Choose a person from the list: only colleagues who have private messages can be written to.');
        }
        $pair = [min($user->id, $otherId), max($user->id, $otherId)];
        $key = $pair[0].':'.$pair[1];
        $find = fn () => ChatConversation::query()->where('tenant_id', $company->id)->where('pair_key', $key)->first();
        try {
            // The conversation and the two people's rows are written together, or not at all.
            return $find() ?? DB::transaction(function () use ($company, $pair, $key) {
                $conversation = ChatConversation::query()->create(['tenant_id' => $company->id, 'kind' => 'direct', 'pair_key' => $key]);
                $now = now();
                DB::table('chat_members')->insert(array_map(fn (int $id) => [
                    'tenant_id' => $company->id, 'conversation_id' => $conversation->id, 'user_id' => $id,
                    'last_read_id' => 0, 'created_at' => $now, 'updated_at' => $now,
                ], $pair));

                return $conversation;
            });
        } catch (UniqueConstraintViolationException) {
            return $find(); // the other person started it at the same moment
        }
    }

    /** A conversation of the company this person may open, or null: the room, or a private one they are in. */
    public static function find(User $user, Tenant $company, int $id): ?ChatConversation
    {
        $conversation = ChatConversation::query()->where('tenant_id', $company->id)->find($id);
        if (! $conversation) {
            return null;
        }
        $may = $conversation->isRoom() ? self::canRoom($user, $company) : self::canDirect($user, $company) && $conversation->has($user->id);

        return $may ? $conversation : null;
    }

    /**
     * Why this person cannot write in the conversation now, or null when they
     * can. A private conversation stays readable when the other person left
     * or lost private messages; nothing more can be sent.
     */
    public static function closed(User $user, Tenant $company, ChatConversation $conversation): ?string
    {
        if ($conversation->isRoom()) {
            return self::canRoom($user, $company) ? null : 'You cannot write in the room.';
        }
        if (! self::canDirect($user, $company) || ! $conversation->has($user->id)) {
            return 'You cannot write in this conversation.';
        }
        $other = User::query()->find($conversation->otherThan($user->id));

        return $other && $other->isActive() && ! $other->is_super_admin && self::hasDirect($other->membershipIn($company))
            ? null : 'This colleague no longer has private messages in '.$company->name.'. You can read the conversation, and nothing more can be sent.';
    }

    /**
     * The person's private conversations that have messages, latest first,
     * each with the other person's name and what is unread.
     *
     * @return Collection<int, array{conversation: ChatConversation, name: string, unread: int}>
     */
    public static function conversations(User $user, Tenant $company): Collection
    {
        $rows = ChatConversation::query()->where('chat_conversations.tenant_id', $company->id)->where('kind', 'direct')
            ->whereNotNull('last_message_id')
            ->join('chat_members', fn ($join) => $join->on('chat_members.conversation_id', '=', 'chat_conversations.id')
                ->where('chat_members.tenant_id', $company->id)->where('chat_members.user_id', $user->id))
            ->orderByDesc('last_message_id')->limit(self::LIST_MAX)->get('chat_conversations.*');
        $names = User::query()->whereIn('id', $rows->map(fn (ChatConversation $c) => $c->otherThan($user->id))->filter())->pluck('name', 'id');
        $unread = self::unreadIn($user, $company, $rows->pluck('id')->all());

        return $rows->map(fn (ChatConversation $c) => [
            'conversation' => $c,
            'name' => (string) ($names[$c->otherThan($user->id)] ?? 'A former colleague'),
            'unread' => $unread[$c->id] ?? 0,
        ]);
    }

    // ------------------------------------------------------------------ reading

    /** One page of a conversation: the newest PAGE messages (or earlier ones), oldest first on the page. */
    public static function page(ChatConversation $conversation, ?int $before): array
    {
        $rows = self::messages($conversation)->when($before, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $earlier = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE)->reverse()->values();

        return ['messages' => $rows, 'earlier' => $earlier ? (int) $rows->first()->id : null];
    }

    /**
     * What an open screen that shows everything up to $after has not seen:
     * the messages that came since (oldest first, NEWS_MAX at most; "more"
     * when there are more than that), and the ids of messages it shows that
     * were removed since its last check ($since, a Unix time).
     *
     * @return array{messages: Collection<int, ChatMessage>, more: bool, removed: list<int>}
     */
    public static function news(ChatConversation $conversation, int $after, ?int $since = null): array
    {
        $rows = self::messages($conversation)->where('id', '>', $after)->orderBy('id')->limit(self::NEWS_MAX + 1)->get();
        $removed = ChatMessage::query()->where('tenant_id', $conversation->tenant_id)->where('conversation_id', $conversation->id)
            ->where('id', '>', max(0, $after - self::REMOVED_WINDOW))->where('id', '<=', $after)->whereNotNull('removed_at')
            ->where('removed_at', '>=', $since !== null ? now()->setTimestamp(max(0, $since - 5)) : now()->subMinutes(self::IDLE_MINUTES + 5))
            ->orderByDesc('id')->limit(self::NEWS_MAX)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return ['messages' => $rows->take(self::NEWS_MAX)->values(), 'more' => $rows->count() > self::NEWS_MAX, 'removed' => $removed];
    }

    /** The person has read the conversation up to this message. */
    public static function read(ChatConversation $conversation, User $user, int $upTo): void
    {
        if ($upTo <= 0) {
            return;
        }
        $mine = DB::table('chat_members')->where('tenant_id', $conversation->tenant_id)->where('conversation_id', $conversation->id)
            ->where('user_id', $user->id);
        $now = now();
        $read = (clone $mine)->value('last_read_id');
        if ($read === null) {
            // The room: a person's row is written the first time they read it.
            DB::table('chat_members')->insertOrIgnore([
                'tenant_id' => $conversation->tenant_id, 'conversation_id' => $conversation->id, 'user_id' => $user->id,
                'last_read_id' => $upTo, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } elseif ((int) $read < $upTo) {
            $mine->where('last_read_id', '<', $upTo)->update(['last_read_id' => $upTo, 'updated_at' => $now]);
        }
    }

    /**
     * The person has these messages of the conversation on their screen: the
     * bell's notices about them are read, and are not emailed any more (the
     * email is for people who are not looking).
     *
     * @param  iterable<int|string>  $ids  message ids of one page or one check (PAGE or NEWS_MAX at most)
     */
    public static function seen(ChatConversation $conversation, User $user, iterable $ids): void
    {
        $keys = [];
        foreach ($ids as $id) {
            $keys[] = 'chat:'.(int) $id;
        }
        if ($keys === []) {
            return;
        }
        self::quiet(Notice::query()->where('user_id', $user->id)->where('tenant_id', $conversation->tenant_id)->whereIn('key', $keys));
    }

    /** The address of a conversation inside the app (the links of notices start with it). */
    public static function address(ChatConversation $conversation): string
    {
        return $conversation->isRoom() ? route('messages.room', absolute: false) : route('messages.show', $conversation->id, false);
    }

    /**
     * Unread messages of everything the person may open, for the side menu
     * (one query, capped at COUNT_MAX + 1). Their own messages and removed
     * ones do not count. The room counts from the start for someone who never
     * opened it.
     */
    public static function unread(User $user, ?Tenant $company, ?int $except = null): int
    {
        $room = self::canRoom($user, $company);
        $direct = self::canDirect($user, $company);
        if (! $room && ! $direct) {
            return 0;
        }
        $parts = [];
        $bindings = [];
        $unreadOf = 'chat_messages m on m.tenant_id = c.tenant_id and m.conversation_id = c.id and m.id > coalesce(cm.last_read_id, 0)'
            .' and m.user_id <> ? and m.removed_at is null';
        if ($room) {
            $parts[] = '(select 1 from chat_conversations c'
                .' left join chat_members cm on cm.tenant_id = c.tenant_id and cm.conversation_id = c.id and cm.user_id = ?'
                .' join '.$unreadOf.' where c.tenant_id = ? and c.pair_key = ? and c.last_message_id > coalesce(cm.last_read_id, 0) and c.id <> ? limit '.(self::COUNT_MAX + 1).')';
            array_push($bindings, $user->id, $user->id, $company->id, 'room', (int) $except);
        }
        if ($direct) {
            // straight_join: always from the person's own conversations (a few), never from all the company's
            // (measured: the database chose the second in a company with many conversations, 60 times slower).
            $parts[] = '(select 1 from chat_members cm'
                .' straight_join chat_conversations c on c.id = cm.conversation_id and c.tenant_id = cm.tenant_id and c.kind = ? and c.last_message_id > cm.last_read_id'
                .' straight_join '.$unreadOf.' where cm.tenant_id = ? and cm.user_id = ? and c.id <> ? limit '.(self::COUNT_MAX + 1).')';
            array_push($bindings, 'direct', $user->id, $company->id, $user->id, (int) $except);
        }
        $n = (int) DB::selectOne('select count(*) as n from ('.implode(' union all ', $parts).') t', $bindings)->n;

        return min($n, self::COUNT_MAX + 1);
    }

    /**
     * Unread messages in each of these conversations of the person.
     *
     * @param  list<int>  $ids
     * @return array<int, int> conversation id => unread, capped at COUNT_MAX + 1
     */
    public static function unreadIn(User $user, Tenant $company, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        // How far the person read each conversation that has something new: the others are left out before any message is read.
        $behind = DB::select('select c.id, coalesce(cm.last_read_id, 0) as read_id from chat_conversations c'
            .' left join chat_members cm on cm.tenant_id = c.tenant_id and cm.conversation_id = c.id and cm.user_id = ?'
            .' where c.tenant_id = ? and c.id in ('.$marks.') and c.last_message_id > coalesce(cm.last_read_id, 0)',
            [$user->id, $company->id, ...array_map('intval', $ids)]);
        if ($behind === []) {
            return [];
        }
        // Then at most COUNT_MAX + 1 messages of each are read, from where the person stopped (someone who never
        // opened a room of 200,000 messages reads 100 of them, not all).
        $parts = [];
        $bindings = [];
        foreach ($behind as $row) {
            $parts[] = '(select '.(int) $row->id.' as id from chat_messages m where m.tenant_id = ? and m.conversation_id = ? and m.id > ?'
                .' and m.user_id <> ? and m.removed_at is null limit '.(self::COUNT_MAX + 1).')';
            array_push($bindings, $company->id, (int) $row->id, (int) $row->read_id, $user->id);
        }
        $counts = [];
        foreach (DB::select('select id, count(*) as n from ('.implode(' union all ', $parts).') t group by id', $bindings) as $row) {
            $counts[(int) $row->id] = (int) $row->n;
        }

        return $counts;
    }

    /** "3", or "99+". */
    public static function countLabel(int $n): string
    {
        return $n > self::COUNT_MAX ? self::COUNT_MAX.'+' : (string) $n;
    }

    // ------------------------------------------------------------------ writing

    /**
     * Send a message. Returns it (the earlier one when the same text came
     * twice in REPEAT_SECONDS).
     *
     * @throws ValidationException
     */
    public static function send(Tenant $company, User $author, ChatConversation $conversation, string $body): ChatMessage
    {
        if ((int) $conversation->tenant_id !== (int) $company->id) {
            self::fail('body', 'You cannot write in this conversation.');
        }
        $closed = self::closed($author, $company, $conversation);
        if ($closed !== null) {
            self::fail('body', $closed);
        }
        $body = Discussions::clean($body);
        if ($body === '') {
            self::fail('body', 'Write your message.');
        }
        if (mb_strlen($body) > self::BODY_MAX) {
            self::fail('body', 'A message can have at most '.number_format(self::BODY_MAX).' characters.');
        }
        $mentions = $conversation->isRoom() ? Discussions::written($body, self::people($company, 'room')->except($author->id)) : [];
        if (count($mentions) > self::MENTIONS_MAX) {
            self::fail('body', 'A message can tell at most '.self::MENTIONS_MAX.' people.');
        }

        return DB::transaction(function () use ($company, $author, $conversation, $body, $mentions) {
            // One person's messages at a time, so a double press writes one.
            User::query()->whereKey($author->id)->lockForUpdate()->first();
            // One message of a conversation at a time: ids then follow the order in which messages become
            // visible, so an open screen that asks for "everything after the last id I show" never misses one.
            ChatConversation::query()->where('tenant_id', $company->id)->whereKey($conversation->id)->lockForUpdate()->first();
            $same = ChatMessage::query()->where('tenant_id', $company->id)->where('conversation_id', $conversation->id)
                ->where('user_id', $author->id)->whereNull('removed_at')
                ->where('created_at', '>=', now()->subSeconds(self::REPEAT_SECONDS))->orderByDesc('id')->first();
            if ($same && $same->body === $body) {
                return $same;
            }
            $other = $conversation->isRoom() ? null : $conversation->otherThan($author->id);
            // A private message rings the bell when the other person had read everything so far.
            $ring = $other !== null && ! ChatMessage::query()->where('tenant_id', $company->id)->where('conversation_id', $conversation->id)
                ->where('user_id', $author->id)->whereNull('removed_at')
                ->where('id', '>', (int) DB::table('chat_members')->where('tenant_id', $company->id)->where('conversation_id', $conversation->id)
                    ->where('user_id', $other)->value('last_read_id'))
                ->exists();
            $message = ChatMessage::query()->create([
                'tenant_id' => $company->id, 'conversation_id' => $conversation->id, 'user_id' => $author->id, 'body' => $body,
            ]);
            $conversation->forceFill(['last_message_id' => $message->id, 'last_message_at' => $message->created_at])->save();
            self::read($conversation, $author, (int) $message->id);
            $who = $author->is_super_admin ? 'The Super Admin' : $author->name;
            if ($mentions !== []) {
                $now = now();
                DB::table('chat_mentions')->insert(array_map(fn (int $id) => [
                    'tenant_id' => $company->id, 'message_id' => $message->id, 'user_id' => $id, 'created_at' => $now,
                ], $mentions));
                Notices::notify($mentions, 'chat_mention', $company, null, 'chat:'.$message->id, "{$who} mentioned you in the room",
                    'In '.$company->name, self::address($conversation).'#m-'.$message->id);
            }
            if ($ring) {
                Notices::notify([$other], 'chat_direct', $company, null, 'chat:'.$message->id, "{$who} sent you a private message",
                    'In '.$company->name, self::address($conversation).'#m-'.$message->id);
            }

            return $message;
        });
    }

    /** Who may remove a message: its author; in the room also the company's CEOs and the Super Admin. */
    public static function canRemove(ChatMessage $message, ChatConversation $conversation, User $user, Tenant $company): bool
    {
        return ! $message->isRemoved()
            && ((int) $message->user_id === $user->id || ($conversation->isRoom() && $user->managesPeopleIn($company)));
    }

    /** Remove a message: its text is gone, who wrote it and when stays. A removal by someone else is logged, without the text. */
    public static function remove(Tenant $company, User $user, ChatConversation $conversation, int $messageId): string
    {
        return DB::transaction(function () use ($company, $user, $conversation, $messageId) {
            $message = ChatMessage::query()->where('tenant_id', $company->id)->where('conversation_id', $conversation->id)
                ->lockForUpdate()->find($messageId);
            if (! $message || $message->isRemoved()) {
                return 'This message was removed already.';
            }
            if (! self::canRemove($message, $conversation, $user, $company)) {
                return $conversation->isRoom()
                    ? 'Only the person who wrote it, a CEO or the Super Admin can remove a message in the room.'
                    : 'Only the person who wrote it can remove a private message.';
            }
            $message->forceFill(['body' => null, 'removed_at' => now(), 'removed_by' => $user->id])->save();
            // Nobody is called to a message that is gone: its notices are read, and not emailed any more.
            $told = $conversation->isRoom()
                ? DB::table('chat_mentions')->where('tenant_id', $company->id)->where('message_id', $message->id)->pluck('user_id')->all()
                : [$conversation->otherThan((int) $message->user_id)];
            if (array_filter($told) !== []) {
                self::quiet(Notice::query()->whereIn('user_id', array_filter($told))->where('key', 'chat:'.$message->id));
            }
            DB::table('chat_mentions')->where('tenant_id', $company->id)->where('message_id', $message->id)->delete();
            if ((int) $message->user_id !== $user->id) {
                ActivityEntry::record('chat.message_removed', $company, $message,
                    after: ['written_by' => User::query()->whereKey($message->user_id)->value('name') ?? 'someone', 'in' => 'the room'], actor: $user);
            }

            return 'Message removed.';
        });
    }

    // ------------------------------------------------------------------ into the knowledge

    /**
     * The author may add their message to the knowledge when they add
     * knowledge (R2): once, and not a removed one. Nobody adds someone else's
     * message: what is added carries the name of the person who knows it.
     */
    public static function canAddAsKnowledge(ChatMessage $message, User $user, Tenant $company): bool
    {
        return ! $message->isRemoved() && $message->addition_id === null && (int) $message->user_id === $user->id
            && Adding::canAdd($user, $company);
    }

    /**
     * The message the author may start an Add text from: theirs, in the
     * company, in a conversation they still open, not removed and not added
     * yet. Anything else is null.
     */
    public static function forAdding(Tenant $company, User $user, mixed $messageId): ?ChatMessage
    {
        if (! (is_int($messageId) || is_string($messageId)) || ! ctype_digit((string) $messageId) || strlen((string) $messageId) > 18) {
            return null;
        }
        $message = ChatMessage::query()->where('tenant_id', $company->id)->whereKey((int) $messageId)->first();
        if (! $message || ! self::canAddAsKnowledge($message, $user, $company) || ! self::find($user, $company, (int) $message->conversation_id)) {
            return null;
        }

        return $message;
    }

    /**
     * The author added their message to the knowledge as $additionId (the
     * Add form). Once only; a removed message cannot be. Logged without the
     * text and without the conversation.
     */
    public static function addedAsKnowledge(Tenant $company, User $user, int $messageId, int $additionId): bool
    {
        $done = ChatMessage::query()->where('tenant_id', $company->id)->whereKey($messageId)->where('user_id', $user->id)
            ->whereNull('removed_at')->whereNull('addition_id')->update(['addition_id' => $additionId, 'updated_at' => now()]);
        if ($done) {
            ActivityEntry::record('chat.message_added', $company, ChatMessage::query()->find($messageId), actor: $user);
        }

        return $done > 0;
    }

    // ------------------------------------------------------------------ showing

    /**
     * A message's text for the page: escaped, with addresses of Brain Bank's
     * own pages as links (links to objects). Any other address stays text.
     */
    public static function html(string $body): HtmlString
    {
        $base = rtrim((string) config('app.url'), '/').'/';
        $parts = preg_split('~(https?://[^\s<>"\']+)~u', $body, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$body];
        $html = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0 || ! str_starts_with($part, $base)) {
                $html .= e($part);

                continue;
            }
            $tail = '';
            if (preg_match('~[.,;:!?)\]]+$~', $part, $m)) {
                $tail = $m[0];
                $part = substr($part, 0, -strlen($tail));
            }
            $html .= '<a href="'.e($part).'">'.e($part).'</a>'.e($tail);
        }

        return new HtmlString($html);
    }

    /**
     * When a message was written, in the reader's time zone (their own
     * choice on My profile, else Brain Bank's): "14:05" today, else
     * "18 Nov, 14:05", with the year when it is another.
     */
    public static function when(CarbonInterface $at, ?User $reader = null): string
    {
        $zone = self::zone($reader);
        $local = $at->copy()->setTimezone($zone);
        $now = now()->setTimezone($zone);

        return match (true) {
            $local->isSameDay($now) => $local->format('H:i'),
            $local->year === $now->year => $local->format('j M, H:i'),
            default => $local->format('j M Y, H:i'),
        };
    }

    /** The full date and time of a message with its time zone, for the tooltip of the short time. */
    public static function whenFull(CarbonInterface $at, ?User $reader = null): string
    {
        $zone = self::zone($reader);

        return $at->copy()->setTimezone($zone)->format('j M Y, H:i').' ('.$zone.')';
    }

    public static function zone(?User $reader): string
    {
        return $reader ? WeeklyEmails::timezone($reader) : ((string) config('brainbank.timezone') ?: 'UTC');
    }

    // ------------------------------------------------------------------ inside

    private static function messages(ChatConversation $conversation)
    {
        return ChatMessage::query()->where('tenant_id', $conversation->tenant_id)->where('conversation_id', $conversation->id)
            ->with(['author:id,name,is_super_admin', 'remover:id,name,is_super_admin']);
    }

    /** Mark the unread Messages notices of a query as read, and take those still waiting for an email out of it. */
    private static function quiet(Builder $notices): void
    {
        $notices->whereIn('type', ['chat_mention', 'chat_direct'])->whereNull('read_at')->update([
            'read_at' => now(),
            'mail' => DB::raw("case when mail = 'waiting' and mail_batch is null then 'none' else mail end"),
        ]);
    }

    /** The Setting key of a company: "on" (the switch) or "keep" (days a message is kept). */
    private static function key(Tenant|int $company, string $what = 'on'): string
    {
        return 'chat.'.$what.'.'.($company instanceof Tenant ? $company->id : $company);
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
