<?php

namespace App\Knowledge;

use App\Models\Addition;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Draft;
use App\Models\Fact;
use App\Models\Gap;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "What we know about this family" (system plan B3; architecture doc
 * section 7, step 3; docs/KNOWLEDGE.md "Review app, part 2"): coverage by
 * heading, the eight family questions with what is answered, waiting or
 * missing, the family's open gaps, and what waits for the person. Worked out
 * live in a fixed number of queries, whatever the family's size.
 */
final class FamilySummary
{
    /** Approved answers shown per question. */
    public const ANSWERS_SHOWN = 3;

    /** Open gaps listed (the count shows all). */
    public const GAPS_SHOWN = 8;

    /** The person's own texts listed. */
    public const TEXTS_SHOWN = 5;

    /** Outcomes that make an answer part of what the company knows. */
    public const KNOWN = ['approved', 'corrected', 'internal'];

    public static function for(CatalogFamily $family, User $user, Tenant $company): array
    {
        $tenant = $company->id;
        $exportId = $family->current_export_id;
        $items = CatalogItem::query()->select('site_id')->where('tenant_id', $tenant)->where('catalog_export_id', (int) $exportId);
        $products = $exportId ? CatalogItem::query()->where('tenant_id', $tenant)->where('catalog_export_id', $exportId)->count() : 0;

        // Facts of the family's products: specifications, and what else the sources say (uses, limits, compatibility).
        $facts = $exportId ? Fact::query()->where('tenant_id', $tenant)->whereIn('site_id', $items)->where('status', '!=', 'rejected')->toBase()
            ->selectRaw("sum(case when kind = 'spec' then 1 else 0 end) as specs")
            ->selectRaw("sum(case when kind = 'spec' and status in ('approved', 'corrected') then 1 else 0 end) as specs_checked")
            ->selectRaw("sum(case when kind <> 'spec' then 1 else 0 end) as other")
            ->selectRaw("sum(case when kind <> 'spec' and status in ('approved', 'corrected') then 1 else 0 end) as other_checked")
            ->selectRaw("sum(case when agreement = 'conflict' and status not in ('approved', 'corrected') then 1 else 0 end) as conflicts")
            ->first() : null;

        // Cards of the family by kind, question and state.
        $cards = Card::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->where('status', '!=', 'retired')->toBase()
            ->selectRaw('kind, question, status, outcome, count(*) as n')->groupBy('kind', 'question', 'status', 'outcome')->get();
        $waiting = $cards->whereIn('status', Card::WAITING);

        // The latest known answers of each question (at most ANSWERS_SHOWN each).
        $ranked = Card::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->whereIn('kind', Card::TEXT_KINDS)
            ->where('status', 'done')->whereIn('outcome', self::KNOWN)->whereNotNull('question')
            ->select(['id', 'kind', 'question', 'statement', 'final_statement', 'outcome', 'reviewed_at'])
            ->selectRaw('row_number() over (partition by question order by reviewed_at desc, id desc) as rn');
        $answers = DB::query()->fromSub($ranked, 'a')->where('rn', '<=', self::ANSWERS_SHOWN)->orderBy('rn')->get()->groupBy('question');

        $draft = Draft::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->first(['status', 'notes']);
        $notes = is_array($draft?->notes) ? $draft->notes : [];

        $openGaps = Gap::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->where('status', 'open');
        $gapCounts = (clone $openGaps)->toBase()->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind')->map(fn ($n) => (int) $n);
        $gaps = (clone $openGaps)->orderByRaw("kind = 'question' desc")->orderByDesc('found_at')->orderBy('id')->limit(self::GAPS_SHOWN)
            ->get(['id', 'kind', 'question', 'detail', 'found_at']);
        $questionGaps = $gaps->where('kind', 'question')->keyBy('question');
        if ($gapCounts->get('question', 0) > $questionGaps->count()) {
            $questionGaps = Gap::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->where('status', 'open')
                ->where('kind', 'question')->get(['id', 'question', 'detail'])->keyBy('question');
        }

        $questions = [];
        foreach (Questions::ALL as $key => [$topic, $text]) {
            $known = $answers->get($key, collect());
            $questions[$key] = [
                'key' => $key, 'topic' => $topic, 'text' => $text,
                'answers' => $known->take(self::ANSWERS_SHOWN)->values(),
                'known' => (int) $cards->where('question', $key)->where('status', 'done')->whereIn('outcome', self::KNOWN)->sum('n'),
                'waiting' => (int) $waiting->where('question', $key)->sum('n'),
                'gap' => $questionGaps->get($key)?->detail,
                'drafted' => array_key_exists($key, $notes),
            ];
        }

        $mine = Review::canReview($user, $company)
            ? (int) Review::waiting($user, $company)->reorder()->where('catalog_family_id', $family->id)->count() : 0;

        return [
            'products' => $products,
            'specs' => ['total' => (int) ($facts->specs ?? 0), 'checked' => (int) ($facts->specs_checked ?? 0), 'conflicts' => (int) ($facts->conflicts ?? 0)],
            'other' => ['total' => (int) ($facts->other ?? 0), 'checked' => (int) ($facts->other_checked ?? 0)],
            'questions' => $questions,
            'answered' => count(array_filter($questions, fn ($q) => $q['known'] > 0)),
            'waiting' => (int) $waiting->sum('n'),
            'claims' => (int) $waiting->where('kind', 'claim')->sum('n'),
            'added' => (int) $waiting->where('kind', 'added')->sum('n'),
            'gaps' => $gaps,
            'gapCounts' => $gapCounts,
            'gapTotal' => (int) $gapCounts->sum(),
            'mine' => $mine,
            'mineMinutes' => Review::minutes(min($mine, Review::MAX_CARDS)),
            'texts' => self::texts($tenant, $user, $family->id),
            'drafting' => $draft?->status,
        ];
    }

    /** @return Collection<int, Addition> the person's latest texts about the family */
    public static function texts(int $tenant, User $user, ?int $familyId = null, int $limit = self::TEXTS_SHOWN): Collection
    {
        return Addition::query()->where('tenant_id', $tenant)->where('user_id', $user->id)
            ->when($familyId, fn ($q) => $q->where('catalog_family_id', $familyId))
            ->orderByDesc('id')->limit($limit)
            ->get(['id', 'catalog_family_id', 'site_id', 'question', 'status', 'kept', 'sent', 'created_at', 'error']);
    }

    /**
     * The families of a company for the review app's list: name, products,
     * cards waiting for the person, open gaps. Three queries.
     *
     * @return Collection<int, array{family: CatalogFamily, mine: int, gaps: int}>
     */
    public static function families(User $user, Tenant $company, string $find = '', int $limit = 200): Collection
    {
        $families = CatalogFamily::query()->where('tenant_id', $company->id)->whereNotNull('current_export_id')
            ->when($find !== '', fn ($q) => $q->where('name', 'like', '%'.addcslashes($find, '%_\\').'%'))
            ->orderBy('name')->orderBy('id')->limit($limit)->get(['id', 'tenant_id', 'name', 'current_export_id']);
        if ($families->isEmpty()) {
            return collect();
        }
        $mine = Review::canReview($user, $company) ? Review::waiting($user, $company)->reorder()->whereIn('catalog_family_id', $families->pluck('id'))
            ->toBase()->selectRaw('catalog_family_id, count(*) as n')->groupBy('catalog_family_id')->pluck('n', 'catalog_family_id') : collect();
        $gaps = Gap::query()->where('tenant_id', $company->id)->whereIn('catalog_family_id', $families->pluck('id'))->where('status', 'open')
            ->toBase()->selectRaw('catalog_family_id, count(*) as n')->groupBy('catalog_family_id')->pluck('n', 'catalog_family_id');

        return $families->map(fn (CatalogFamily $f) => ['family' => $f, 'mine' => (int) ($mine[$f->id] ?? 0), 'gaps' => (int) ($gaps[$f->id] ?? 0)]);
    }
}
