<?php

namespace App\Advisor;

use App\Models\AdvisorConversation;
use App\Models\AdvisorMessage;
use App\Models\Tenant;
use App\Models\User;
use App\Publishing\PublicCopy;
use Illuminate\Database\Eloquent\Builder;

/**
 * The advisor's records for the back office (screen A14, docs/ADVISOR.md):
 * who may see them, the numbers, the lists, and the retention clean-up.
 */
final class Records
{
    public const PER_PAGE = 20;

    /** Days the numbers on the Advisor screen cover. */
    public const DAYS = 30;

    /** Conversation lists: filter => label. */
    public const FILTERS = ['all' => 'All', 'handoff' => 'Handed to a colleague', 'lead' => 'Sent an enquiry', 'down' => 'Rated not helpful'];

    private const BATCH = 500;

    private const MAX_BATCHES = 20;

    /** Day rows older than this are deleted (they hold counts only). */
    private const DAY_ROWS_KEPT = 400;

    /** The Super Admin, the company's CEOs, and people with M3 ("See advisor conversations and leads"). */
    public static function canSee(User $user, ?Tenant $company): bool
    {
        return $company !== null && ($user->managesPeopleIn($company) || $user->holds('M3', $company));
    }

    /**
     * Today and the last DAYS days, for the company.
     *
     * @return array{today: array{conversations: int, turns: int, spend: float}, conversations: int, leads: int, questions: int, answered: int, unanswered: int, handoffs: int, failed: int, up: int, down: int}
     */
    public static function numbers(int $tenant): array
    {
        $db = PublicCopy::db();
        $today = $db->table('advisor_days')->where('tenant_id', $tenant)->where('day', now()->toDateString())->first();
        $since = now()->subDays(self::DAYS);
        $m = $db->table('advisor_messages')->where('tenant_id', $tenant)->where('created_at', '>=', $since)
            ->selectRaw('count(*) as total')
            ->selectRaw("sum(case when status in ('answered', 'partial') then 1 else 0 end) as answered")
            ->selectRaw("sum(case when status = 'not_answered' then 1 else 0 end) as unanswered")
            ->selectRaw("sum(case when status = 'failed' then 1 else 0 end) as failed")
            ->selectRaw("sum(case when rating = 'up' then 1 else 0 end) as up")
            ->selectRaw("sum(case when rating = 'down' then 1 else 0 end) as down")
            ->first();
        $c = $db->table('advisor_conversations')->where('tenant_id', $tenant)->where('started_at', '>=', $since)
            ->selectRaw('count(*) as total')->selectRaw('sum(case when handoff_at is not null then 1 else 0 end) as handoffs')
            ->selectRaw('sum(case when lead_at is not null then 1 else 0 end) as leads')->first();

        return [
            'today' => ['conversations' => (int) ($today->conversations ?? 0), 'turns' => (int) ($today->turns ?? 0), 'spend' => (float) ($today->spend ?? 0)],
            'conversations' => (int) ($c->total ?? 0), 'handoffs' => (int) ($c->handoffs ?? 0), 'leads' => (int) ($c->leads ?? 0),
            'questions' => (int) ($m->total ?? 0), 'answered' => (int) ($m->answered ?? 0), 'unanswered' => (int) ($m->unanswered ?? 0),
            'failed' => (int) ($m->failed ?? 0), 'up' => (int) ($m->up ?? 0), 'down' => (int) ($m->down ?? 0),
        ];
    }

    /** The company's conversations, newest first (keyset pagination on id). */
    public static function conversations(int $tenant, string $filter): Builder
    {
        return AdvisorConversation::query()->where('tenant_id', $tenant)->where('turns', '>', 0)
            ->when($filter === 'handoff', fn (Builder $q) => $q->whereNotNull('handoff_at'))
            ->when($filter === 'lead', fn (Builder $q) => $q->whereNotNull('lead_at'))
            ->when($filter === 'down', fn (Builder $q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('advisor_messages as m')
                ->whereColumn('m.tenant_id', 'advisor_conversations.tenant_id')->whereColumn('m.conversation_id', 'advisor_conversations.id')->where('m.rating', 'down')))
            ->orderByDesc('id');
    }

    /** Questions the public copy did not answer, or answered in part, newest first. */
    public static function unanswered(int $tenant): Builder
    {
        return AdvisorMessage::query()->where('tenant_id', $tenant)->whereIn('status', AdvisorMessage::UNANSWERED)->orderByDesc('id');
    }

    /** The first question of each conversation on a page, in one query. */
    public static function firstQuestions(int $tenant, array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        return AdvisorMessage::query()->where('tenant_id', $tenant)->whereIn('conversation_id', $conversationIds)->where('turn', 1)
            ->pluck('question', 'conversation_id')->all();
    }

    /**
     * Conversations past their retention: those that did not become an
     * enquiry after the company's retention days, the others after LEAD_DAYS
     * (both counted from the last message). Their messages go with them.
     * Runs hourly with Cleanup.
     */
    public static function prune(): int
    {
        $db = PublicCopy::db();
        $deleted = 0;
        $tenants = $db->table('advisor_conversations')->distinct()->pluck('tenant_id');
        foreach ($tenants as $tenant) {
            $tenant = (int) $tenant;
            $keep = Settings::for($tenant)['retention_days'];
            for ($i = 0; $i < self::MAX_BATCHES; $i++) {
                $ids = $db->table('advisor_conversations')->where('tenant_id', $tenant)
                    ->where(fn ($q) => $q->where(fn ($w) => $w->whereNull('lead_at')->where('last_at', '<', now()->subDays($keep)))
                        ->orWhere('last_at', '<', now()->subDays(Advisor::LEAD_DAYS)))
                    ->orderBy('id')->limit(self::BATCH)->pluck('id')->all();
                if ($ids === []) {
                    break;
                }
                $db->transaction(function () use ($db, $tenant, $ids) {
                    $db->table('advisor_messages')->where('tenant_id', $tenant)->whereIn('conversation_id', $ids)->delete();
                    $db->table('advisor_conversations')->where('tenant_id', $tenant)->whereIn('id', $ids)->delete();
                });
                $deleted += count($ids);
                if (count($ids) < self::BATCH) {
                    break;
                }
            }
        }
        $db->table('advisor_days')->where('day', '<', now()->subDays(self::DAY_ROWS_KEPT)->toDateString())->delete();

        return $deleted;
    }
}
