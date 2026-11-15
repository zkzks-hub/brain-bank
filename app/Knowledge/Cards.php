<?php

namespace App\Knowledge;

use App\Models\Card;
use App\Models\CardFact;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Fact;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The review cards of a family that come from its facts, without AI
 * (architecture doc section 6, step 7; docs/KNOWLEDGE.md, part 3):
 *
 * - conflict (topic T1): sources disagree about a fact. Lane 1 when sources
 *   of the same rank disagree (nobody outranks the other), else lane 2;
 * - claim (T1 for specs, T2 applications, T3 limits, T7 compatibility and
 *   other): only the site's own product page says it, no datasheet or
 *   manufacturer backs it. Lane 4.
 *
 * Drafted answers (lane 3) are made by Drafter; here they are only checked:
 * when a fact one rests on changed after the card was made, or is gone, the
 * card is marked "changed" for a person to look at again.
 *
 * Built after each round of the cross-check (BuildCards), for every family of
 * the company. A build that changes nothing writes nothing.
 */
final class Cards
{
    public const JOB_TIMEOUT = 50;

    /**
     * Build the cards of every family of a company that has a complete export.
     *
     * @return array{families: int, written: int}
     */
    public static function tenant(int $tenant): array
    {
        $lock = Cache::lock('cards:'.$tenant, self::JOB_TIMEOUT + 30);
        if (! $lock->get()) {
            return ['families' => 0, 'written' => 0]; // another worker builds them now
        }
        try {
            $families = CatalogFamily::query()->where('tenant_id', $tenant)->whereNotNull('current_export_id')->orderBy('id')->get();
            $written = 0;
            foreach ($families as $family) {
                $written += self::family($family);
            }

            return ['families' => $families->count(), 'written' => $written];
        } finally {
            $lock->release();
        }
    }

    /** Build one family's cards now (the button). Null when another build of the company is running. */
    public static function rebuild(CatalogFamily $family): ?int
    {
        $lock = Cache::lock('cards:'.$family->tenant_id, self::JOB_TIMEOUT + 30);
        if (! $lock->get()) {
            return null;
        }
        try {
            return self::family($family);
        } finally {
            $lock->release();
        }
    }

    /** Build one family's fact cards and check its drafted ones (under the company's lock). Returns the cards written. */
    public static function family(CatalogFamily $family): int
    {
        $tenant = $family->tenant_id;
        $items = CatalogItem::query()->select('site_id')->where('tenant_id', $tenant)->where('catalog_export_id', $family->current_export_id);

        // The facts that need a person: conflicts, and what only the product page says.
        $wanted = [];
        Fact::query()->where('tenant_id', $tenant)->whereIn('site_id', $items)
            ->where(fn ($q) => $q->where('agreement', 'conflict')
                ->orWhere(fn ($q) => $q->whereIn('agreement', ['single', 'agree'])->where('top_rank', 1)))
            ->orderBy('id')->select(['id', 'site_id', 'kind', 'value', 'unit', 'agreement', 'basis', 'top_rank', 'sources'])
            ->chunkById(1000, function ($facts) use (&$wanted) {
                foreach ($facts as $fact) {
                    $conflict = $fact->agreement === 'conflict';
                    $wanted[self::key($fact->id)] = [
                        'kind' => $conflict ? 'conflict' : 'claim',
                        'topic' => $conflict ? 'T1' : (Card::CLAIM_TOPICS[$fact->kind] ?? 'T7'),
                        'lane' => $conflict ? ($fact->basis === 'tie' ? 1 : 2) : 4,
                        'site_id' => $fact->site_id, 'fact_id' => $fact->id,
                        'signature' => hash('sha256', json_encode([$fact->kind, $fact->value, $fact->unit, $fact->agreement, $fact->basis, $fact->top_rank, $fact->sources])),
                    ];
                }
            });

        $written = DB::transaction(function () use ($family, $tenant, $wanted, $items) {
            $now = now();
            $written = 0;
            $existing = Card::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)
                ->whereIn('kind', ['conflict', 'claim'])->lockForUpdate()->get()->keyBy('card_key');

            // A fact of a product that sits in two families has one card: in the family that made it,
            // unless that family no longer holds the product.
            $elsewhere = collect();
            foreach (array_chunk(array_keys(array_diff_key($wanted, $existing->all())), 500) as $keys) {
                $elsewhere = $elsewhere->merge(Card::query()->where('tenant_id', $tenant)->whereIn('card_key', $keys)->lockForUpdate()->get()->keyBy('card_key'));
            }
            $taken = self::stillHeld($tenant, $elsewhere);

            $new = [];
            foreach ($wanted as $key => $card) {
                $old = $existing[$key] ?? $elsewhere[$key] ?? null;
                if ($old && (int) $old->catalog_family_id !== $family->id && isset($taken[$old->id])) {
                    continue;
                }
                if (! $old) {
                    $new[] = $card + ['tenant_id' => $tenant, 'catalog_family_id' => $family->id, 'card_key' => $key, 'status' => 'open',
                        'opened_at' => $now, 'created_at' => $now, 'updated_at' => $now];

                    continue;
                }
                $moved = (int) $old->catalog_family_id !== $family->id;
                if (! $moved && $old->signature === $card['signature'] && $old->kind === $card['kind'] && $old->status !== 'retired') {
                    continue;
                }
                $reviewed = $old->reviewed_at !== null;
                $old->forceFill($card + ['catalog_family_id' => $family->id]
                    + ($reviewed ? ['status' => 'changed', 'opened_at' => $now, 'note' => 'What the sources say changed after it was reviewed.']
                        : ['status' => 'open', 'note' => $old->signature !== $card['signature'] ? 'Updated: what the sources say changed.' : $old->note]))->save();
                $written++;
            }
            foreach (array_chunk($new, 500) as $chunk) {
                Card::query()->insert($chunk);
                $written += count($chunk);
            }
            if ($new !== []) {
                $made = Card::query()->where('tenant_id', $tenant)->whereIn('card_key', array_column($new, 'card_key'))->get(['id', 'fact_id']);
                foreach (array_chunk($made->map(fn ($c) => ['tenant_id' => $tenant, 'card_id' => $c->id, 'fact_id' => $c->fact_id])->all(), 500) as $chunk) {
                    CardFact::query()->insertOrIgnore($chunk);
                }
            }

            // Fact cards no longer needed: the conflict was settled, a datasheet now backs the claim, or the fact is gone.
            $gone = $existing->diffKeys($wanted);
            $drop = $gone->whereNull('reviewed_at')->pluck('id')->all();
            if ($drop !== []) {
                CardFact::query()->where('tenant_id', $tenant)->whereIn('card_id', $drop)->delete();
                Card::query()->where('tenant_id', $tenant)->whereIn('id', $drop)->delete();
                $written += count($drop);
            }
            // A reviewed card put back in the queue whose question went away leaves it again.
            $settled = $gone->whereNotNull('reviewed_at')->where('status', 'changed')->pluck('id')->all();
            if ($settled !== []) {
                $written += Card::query()->where('tenant_id', $tenant)->whereIn('id', $settled)
                    ->update(['status' => 'retired', 'note' => 'No longer needed: the sources no longer raise it.', 'updated_at' => $now]);
            }

            return $written + self::checkDrafts($family, $now);
        });

        $family->forceFill(['cards_at' => now()])->save();
        Gaps::family($family); // the gaps follow the cards (part 3)

        return $written;
    }

    /**
     * Drafted answers whose facts changed after the card was made, or lost
     * one, are marked "changed"; one with no fact left is removed (no answer
     * without its evidence), unless a person reviewed it: then it waits as
     * changed for them.
     */
    private static function checkDrafts(CatalogFamily $family, $now): int
    {
        $tenant = $family->tenant_id;
        $written = 0;
        Card::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->where('kind', 'draft')
            ->where('status', '!=', 'retired')->orderBy('id')
            ->chunkById(500, function ($cards) use ($tenant, $now, &$written) {
                $links = CardFact::query()->where('tenant_id', $tenant)->whereIn('card_id', $cards->pluck('id'))->get(['card_id', 'fact_id'])->groupBy('card_id');
                $facts = Fact::query()->where('tenant_id', $tenant)->whereIn('id', $links->flatten()->pluck('fact_id')->unique())
                    ->get(['id', 'changed_at', 'agreement'])->keyBy('id');
                $remove = [];
                foreach ($cards as $card) {
                    $ids = ($links[$card->id] ?? collect())->pluck('fact_id');
                    $left = $ids->filter(fn ($id) => isset($facts[$id]) && $facts[$id]->agreement !== 'none');
                    $newer = $left->contains(fn ($id) => $facts[$id]->changed_at && $card->opened_at && $facts[$id]->changed_at->gt($card->opened_at));
                    if ($left->isEmpty()) {
                        if (! $card->reviewed_at) {
                            $remove[] = $card->id; // no answer without its evidence

                            continue;
                        }
                        $note = 'No fact it rested on is left.';
                    } elseif ($newer) {
                        $note = 'A fact it rests on changed.';
                    } elseif ($left->count() < $ids->count()) {
                        $note = 'A fact it rested on is gone.';
                    } else {
                        continue;
                    }
                    if ($card->status === 'changed' && $card->note === $note && ! $newer) {
                        continue;
                    }
                    $card->forceFill(['status' => 'changed', 'opened_at' => $now, 'note' => $note])->save();
                    $written++;
                }
                if ($remove !== []) {
                    CardFact::query()->where('tenant_id', $tenant)->whereIn('card_id', $remove)->delete();
                    Card::query()->where('tenant_id', $tenant)->whereIn('id', $remove)->delete();
                    $written += count($remove);
                }
            });

        return $written;
    }

    /** @return array<int, true> cards (by id) whose family still holds their product */
    private static function stillHeld(int $tenant, $cards): array
    {
        if ($cards->isEmpty()) {
            return [];
        }
        $exports = CatalogFamily::query()->where('tenant_id', $tenant)->whereIn('id', $cards->pluck('catalog_family_id')->unique())
            ->pluck('current_export_id', 'id');
        $held = [];
        foreach ($cards as $card) {
            $export = $exports[$card->catalog_family_id] ?? null;
            if ($export && CatalogItem::query()->where('tenant_id', $tenant)->where('catalog_export_id', $export)->where('site_id', $card->site_id)->exists()) {
                $held[$card->id] = true;
            }
        }

        return $held;
    }

    /**
     * Companies with a family whose cards are older than its last cross-check
     * (or never built while facts exist).
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    public static function behind()
    {
        return DB::table('catalog_families as f')->whereNotNull('f.current_export_id')
            ->whereExists(fn ($q) => $q->from('fact_checks as c')->whereColumn('c.tenant_id', 'f.tenant_id')->where('c.status', 'done')
                ->where(fn ($q) => $q->whereNull('f.cards_at')->orWhereColumn('c.checked_at', '>', 'f.cards_at')))
            ->distinct()->pluck('f.tenant_id')->map(fn ($id) => (int) $id);
    }

    public static function key(int $factId): string
    {
        return hash('sha256', 'fact:'.$factId);
    }

    /**
     * The cards of a family: waiting ones by lane and by topic, and the rest by state.
     *
     * @return array{lanes: array<int, int>, topics: array<string, int>, statuses: array<string, int>, waiting: int}
     */
    public static function summary(int $tenant, int $familyId): array
    {
        $rows = Card::query()->where('tenant_id', $tenant)->where('catalog_family_id', $familyId)
            ->selectRaw('status, lane, topic, count(*) as n')->groupBy('status', 'lane', 'topic')->get();
        $waiting = $rows->whereIn('status', Card::WAITING);

        return [
            'lanes' => $waiting->groupBy('lane')->map(fn ($g) => (int) $g->sum('n'))->sortKeys()->all(),
            'topics' => $waiting->groupBy('topic')->map(fn ($g) => (int) $g->sum('n'))->sortKeys()->all(),
            'statuses' => $rows->groupBy('status')->map(fn ($g) => (int) $g->sum('n'))->all(),
            'waiting' => (int) $waiting->sum('n'),
        ];
    }
}
