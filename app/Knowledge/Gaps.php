<?php

namespace App\Knowledge;

use App\Models\ActivityEntry;
use App\Models\AskedQuestion;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Draft;
use App\Models\Fact;
use App\Models\Gap;
use App\Models\Tenant;
use App\Models\TestQuestion;
use App\Models\User;
use App\Work\Tasks;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What a family's knowledge does not cover yet (system plan A11;
 * docs/KNOWLEDGE.md "Knowledge desk, part 3"), found without AI:
 *
 * - question: a family question the facts cannot answer. The drafting says
 *   what is missing (drafts.notes[question].missing), or no drafted answer
 *   passed the checks; an added answer someone found true fills it;
 * - no_source: a fact that no source backs any more (and nobody rejected);
 * - no_datasheet: a product with no stored datasheet. One that waits to be
 *   fetched is not a gap yet; one that failed or is not on the allowed list is;
 * - test: a test question (review app, part 3) whose latest rated answer was
 *   wrong or incomplete, until a later answer to it is rated right;
 * - asked: a question a colleague sent from Ask to the open board
 *   (docs/ASK.md), until they withdraw it or a statement added to answer it
 *   is found true.
 *
 * Kept in step after each build of the family's cards, each drafted
 * question and each test rating: new gaps open, gaps that went away close,
 * and a closed gap that comes back opens again. A gap a person dismissed
 * ("not a gap") stays dismissed while it holds.
 */
final class Gaps
{
    /** Outcomes of an added statement that answer the question it was added for. */
    public const ANSWERED = ['approved', 'corrected', 'internal'];

    public const JOB_TIMEOUT = 50;

    /**
     * Bring every family of a company up to date (the "Look again" button).
     * Null when another look at the company is running.
     *
     * @return ?array{families: int, written: int}
     */
    public static function tenant(int $tenant): ?array
    {
        $lock = Cache::lock('gaps:'.$tenant, self::JOB_TIMEOUT + 30);
        if (! $lock->get()) {
            return null;
        }
        try {
            $families = CatalogFamily::query()->where('tenant_id', $tenant)->orderBy('id')->get();
            $written = 0;
            foreach ($families as $family) {
                $written += self::family($family);
            }

            return ['families' => $families->count(), 'written' => $written];
        } finally {
            $lock->release();
        }
    }

    /** Bring one family's gaps up to date. Returns the gaps opened, changed or closed. */
    public static function family(CatalogFamily $family): int
    {
        $wanted = $family->current_export_id ? self::wanted($family) : [];
        $tenant = $family->tenant_id;

        $written = DB::transaction(function () use ($family, $tenant, $wanted) {
            $now = now();
            $written = 0;
            $existing = Gap::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->lockForUpdate()->get()->keyBy('gap_key');

            $new = [];
            foreach ($wanted as $key => $gap) {
                $old = $existing[$key] ?? null;
                if (! $old) {
                    $new[] = $gap + ['tenant_id' => $tenant, 'catalog_family_id' => $family->id, 'gap_key' => $key, 'status' => 'open',
                        'found_at' => $now, 'created_at' => $now, 'updated_at' => $now];

                    continue;
                }
                if ($old->status === 'closed') {
                    $old->forceFill($gap + ['status' => 'open', 'found_at' => $now, 'closed_at' => null,
                        'dismissed_by' => null, 'dismissed_at' => null, 'reason' => null])->save();
                    $written++;
                } elseif ($old->detail !== $gap['detail']) {
                    $old->forceFill(['detail' => $gap['detail']])->save();
                    $written++;
                }
            }
            foreach (array_chunk($new, 500) as $chunk) {
                $written += Gap::query()->insertOrIgnore($chunk);
            }

            $gone = $existing->diffKeys($wanted)->whereIn('status', ['open', 'dismissed'])->pluck('id')->all();
            foreach (array_chunk($gone, 500) as $ids) {
                $written += Gap::query()->where('tenant_id', $tenant)->whereIn('id', $ids)
                    ->update(['status' => 'closed', 'closed_at' => $now, 'updated_at' => $now]);
            }

            return $written;
        });
        // Open questions go on the open board, and leave it when they close (docs/WORK.md).
        Tasks::syncQuestions($family);

        return $written;
    }

    /**
     * The gaps the family has now, by key.
     *
     * @return array<string, array{kind: string, question: ?string, site_id: ?int, fact_id: ?int, test_case_id: ?int, asked_question_id: ?int, detail: string}>
     */
    private static function wanted(CatalogFamily $family): array
    {
        $tenant = $family->tenant_id;
        $products = CatalogItem::query()->select('site_id')->where('tenant_id', $tenant)->where('catalog_export_id', $family->current_export_id);
        $wanted = [];

        // Family questions the drafting could not answer from the facts.
        $draft = Draft::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->first(['id', 'plan', 'notes']);
        $notes = is_array($draft?->notes) ? $draft->notes : [];
        if ($notes !== []) {
            $answered = Card::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->where('kind', 'draft')
                ->where('status', '!=', 'retired')->selectRaw('question, count(*) as n')->groupBy('question')->pluck('n', 'question');
            // A colleague added an answer and someone else found it true: the question is answered (review app, part 2).
            $filled = Card::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->where('kind', 'added')
                ->whereNotNull('question')->where('status', 'done')->whereIn('outcome', ['approved', 'corrected', 'internal'])
                ->distinct()->pluck('question')->flip();
            foreach (Questions::ALL as $question => $_) {
                if (! array_key_exists($question, $notes)) {
                    continue; // not drafted yet
                }
                if (isset($filled[$question])) {
                    continue;
                }
                $missing = trim((string) ($notes[$question]['missing'] ?? ''));
                if ($missing === '' && (int) ($answered[$question] ?? 0) > 0) {
                    continue;
                }
                $wanted[self::key('question', $family->id, $question)] = [
                    'kind' => 'question', 'question' => $question, 'site_id' => null, 'fact_id' => null, 'test_case_id' => null, 'asked_question_id' => null,
                    'detail' => $missing !== '' ? mb_substr($missing, 0, 300) : 'No drafted answer passed the checks: the facts do not answer it yet.',
                ];
            }
        }

        // Facts no source backs any more.
        Fact::query()->where('tenant_id', $tenant)->whereIn('site_id', $products)->where('agreement', 'none')->where('status', '!=', 'rejected')
            ->select(['id', 'site_id', 'attribute', 'value', 'unit', 'own_value', 'own_unit', 'status'])->orderBy('id')
            ->chunkById(1000, function ($facts) use (&$wanted, $family) {
                foreach ($facts as $fact) {
                    $wanted[self::key('no_source', $family->id, $fact->id)] = [
                        'kind' => 'no_source', 'question' => null, 'site_id' => (int) $fact->site_id, 'fact_id' => $fact->id, 'test_case_id' => null, 'asked_question_id' => null,
                        'detail' => mb_substr($fact->attribute.': '.$fact->current().'. '.(in_array($fact->status, Fact::SETTLED, true)
                            ? 'Your team relies on it, and no source says it any more.'
                            : 'No source says it any more.'), 0, 300),
                    ];
                }
            });

        // Products without a stored datasheet.
        $sheets = CatalogSource::query()->where('tenant_id', $tenant)->where('kind', 'datasheet')->whereIn('site_id', $products)
            ->get(['site_id', 'status', 'host'])->groupBy('site_id');
        foreach ($products->clone()->distinct()->orderBy('site_id')->pluck('site_id') as $siteId) {
            $mine = $sheets[$siteId] ?? collect();
            if ($mine->contains(fn ($s) => in_array($s->status, ['stored', 'waiting'], true))) {
                continue; // stored, or on its way
            }
            $detail = $mine->isEmpty()
                ? 'No datasheet is listed for this product.'
                : 'Its datasheet could not be stored: '.$mine->map(fn ($s) => $s->host.' ('.strtolower(CatalogSource::STATUSES[$s->status] ?? $s->status).')')->unique()->implode(', ').'.';
            $wanted[self::key('no_datasheet', $family->id, $siteId)] = [
                'kind' => 'no_datasheet', 'question' => null, 'site_id' => (int) $siteId, 'fact_id' => null, 'test_case_id' => null, 'asked_question_id' => null, 'detail' => mb_substr($detail, 0, 300),
            ];
        }

        // Test questions whose latest rated answer was wrong or incomplete (review app, part 3).
        TestQuestion::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->whereNull('removed_at')
            ->whereIn('rating', TestQuestion::NOT_RIGHT)->orderBy('id')->limit(1000)
            ->get(['id', 'site_id', 'question', 'rating', 'note'])
            ->each(function (TestQuestion $case) use (&$wanted, $family) {
                $detail = 'A colleague asked "'.$case->question.'" and rated the answer '.strtolower(TestQuestion::RATINGS[$case->rating]).($case->note ? ': '.$case->note : '.');
                $wanted[self::key('test', $family->id, $case->id)] = [
                    'kind' => 'test', 'question' => null, 'site_id' => $case->site_id ? (int) $case->site_id : null, 'fact_id' => null,
                    'test_case_id' => $case->id, 'asked_question_id' => null, 'detail' => mb_substr($detail, 0, 300),
                ];
            });

        // Questions colleagues sent from Ask (docs/ASK.md): open until withdrawn, or until a statement added to answer one is found true.
        AskedQuestion::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->whereNull('withdrawn_at')
            ->whereNotExists(fn ($e) => $e->from('additions')
                ->join('cards', fn ($j) => $j->on('cards.addition_id', '=', 'additions.id')->on('cards.tenant_id', '=', 'additions.tenant_id'))
                ->whereColumn('additions.asked_question_id', 'asked_questions.id')->whereColumn('additions.tenant_id', 'asked_questions.tenant_id')
                ->where('cards.kind', 'added')->where('cards.status', 'done')->whereIn('cards.outcome', self::ANSWERED))
            ->orderBy('id')->limit(1000)
            ->get(['id', 'site_id', 'question'])
            ->each(function (AskedQuestion $asked) use (&$wanted, $family) {
                $wanted[self::key('asked', $family->id, $asked->id)] = [
                    'kind' => 'asked', 'question' => null, 'site_id' => $asked->site_id ? (int) $asked->site_id : null, 'fact_id' => null,
                    'test_case_id' => null, 'asked_question_id' => $asked->id, 'detail' => mb_substr($asked->question, 0, 300),
                ];
            });

        return $wanted;
    }

    /** Not a gap (K1), with the reason. */
    public static function dismiss(Gap $gap, User $user, Tenant $company, ?string $reason): string
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why this is not a gap.']);
        }

        return DB::transaction(function () use ($gap, $user, $company, $reason) {
            $gap = Gap::query()->where('tenant_id', $company->id)->lockForUpdate()->findOrFail($gap->id);
            if ($gap->status !== 'open') {
                return 'This gap is no longer open.';
            }
            $gap->forceFill(['status' => 'dismissed', 'dismissed_by' => $user->id, 'dismissed_at' => now(), 'reason' => mb_substr($reason, 0, Gap::REASON_MAX)])->save();
            ActivityEntry::record('knowledge.gap_dismissed', $company, $gap, before: ['status' => 'open'], after: ['status' => 'dismissed', 'gap' => Gap::KINDS[$gap->kind] ?? $gap->kind]);
            self::syncTasks($gap);

            return 'Marked as not a gap. It stays that way while it holds; it closes by itself when it goes away.';
        });
    }

    /** Open a dismissed gap again (K1). */
    public static function reopen(Gap $gap, User $user, Tenant $company): string
    {
        return DB::transaction(function () use ($gap, $company) {
            $gap = Gap::query()->where('tenant_id', $company->id)->lockForUpdate()->findOrFail($gap->id);
            if ($gap->status !== 'dismissed') {
                return 'Only a gap marked as not a gap can be opened again.';
            }
            $gap->forceFill(['status' => 'open', 'dismissed_by' => null, 'dismissed_at' => null, 'reason' => null])->save();
            ActivityEntry::record('knowledge.gap_reopened', $company, $gap, before: ['status' => 'dismissed'], after: ['status' => 'open', 'gap' => Gap::KINDS[$gap->kind] ?? $gap->kind]);
            self::syncTasks($gap);

            return 'The gap is open again.';
        });
    }

    /** An open question marked as not a gap leaves the open board; opened again, it goes back. */
    private static function syncTasks(Gap $gap): void
    {
        if (in_array($gap->kind, Tasks::QUESTION_GAPS, true) && ($family = CatalogFamily::query()->where('tenant_id', $gap->tenant_id)->find($gap->catalog_family_id))) {
            Tasks::syncQuestions($family);
        }
    }

    public static function key(string $kind, int $familyId, int|string $about): string
    {
        return hash('sha256', 'gap:'.$kind.':'.$familyId.':'.$about);
    }
}
