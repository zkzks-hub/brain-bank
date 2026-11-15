<?php

namespace Tests\Feature;

use App\Catalog\Sources;
use App\Jobs\BuildCards;
use App\Jobs\CrossCheckFacts;
use App\Jobs\DraftAnswers;
use App\Knowledge\Cards;
use App\Knowledge\CrossCheck;
use App\Knowledge\Drafter;
use App\Knowledge\Questions;
use App\Knowledge\Routing;
use App\Models\ActivityEntry;
use App\Models\AiConsent;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiRoute;
use App\Models\Card;
use App\Models\CardFact;
use App\Models\CatalogExport;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Draft;
use App\Models\Extraction;
use App\Models\Fact;
use App\Models\Membership;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Drafts and review cards (S5 part 3, docs/KNOWLEDGE.md): cards from
 * conflicts and claims of the product page, drafted answers kept only with
 * verified facts behind every word that matters, the queue order, and cards
 * reaching the department that holds their topic.
 */
class CardsTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-draft-0123456789abcdefWXYZ';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        Sleep::fake();
    }

    private function admin(): User
    {
        return User::factory()->superAdmin()->create(['name' => 'Platform Owner']);
    }

    /** A family with one complete export of the given products (site_id => [title, sku]). */
    private function family(Tenant $company, array $products, string $slug = 'tags'): CatalogFamily
    {
        $export = CatalogExport::query()->create([
            'tenant_id' => $company->id, 'export_key' => 'key-'.$slug.'-'.$company->id, 'family_slug' => $slug, 'family_name' => ucfirst($slug),
            'status' => 'complete', 'chunks_expected' => 1, 'chunks_received' => 1, 'items_expected' => count($products), 'items_received' => count($products),
            'completed_at' => now(),
        ]);
        foreach ($products as $siteId => [$title, $sku]) {
            CatalogItem::query()->create(['tenant_id' => $company->id, 'catalog_export_id' => $export->id, 'chunk' => 1, 'site_id' => $siteId,
                'kind' => 'product', 'sku' => $sku, 'title' => $title, 'status' => 'publish', 'url' => "http://rfid.local/p/{$siteId}/", 'fields_sha256' => str_repeat('a', 64)]);
        }

        return CatalogFamily::query()->create(['tenant_id' => $company->id, 'slug' => $slug, 'name' => ucfirst($slug),
            'current_export_id' => $export->id, 'latest_export_id' => $export->id]);
    }

    private function source(Tenant $company, int $siteId, string $kind, string $url): CatalogSource
    {
        $source = CatalogSource::query()->create(['tenant_id' => $company->id, 'site_id' => $siteId, 'kind' => $kind, 'origin' => 'site',
            'url' => $url, 'url_hash' => hash('sha256', $url), 'host' => (string) parse_url($url, PHP_URL_HOST), 'status' => 'waiting']);
        Sources::store($source, "copy of {$url}", 'text/plain', 'site');

        return $source->refresh();
    }

    private function said(CatalogSource $source, string $attribute, string $value, ?string $unit = null, string $kind = 'spec'): Statement
    {
        $reading = Extraction::query()->firstOrCreate(
            ['tenant_id' => $source->tenant_id, 'catalog_source_id' => $source->id, 'catalog_snapshot_id' => $source->latest_snapshot_id],
            ['site_id' => $source->site_id, 'status' => 'done'],
        );

        return Statement::query()->create([
            'tenant_id' => $source->tenant_id, 'extraction_id' => $reading->id, 'site_id' => $source->site_id,
            'catalog_source_id' => $source->id, 'catalog_snapshot_id' => $source->latest_snapshot_id, 'part' => 1,
            'kind' => $kind, 'attribute' => $attribute, 'value' => $value, 'unit' => $unit,
            'quote' => trim("{$attribute}: {$value} ".($unit ?? '')), 'result' => 'verified', 'match_kind' => 'exact',
        ]);
    }

    private function fact(Tenant $company, int $siteId, string $attributeKey, string $kind = 'spec'): Fact
    {
        return Fact::query()->where('tenant_id', $company->id)->where('site_id', $siteId)->where('attribute_key', $attributeKey)->where('kind', $kind)->firstOrFail();
    }

    /**
     * Product 10: a datasheet and the product page. Read range: same-rank tie between two datasheets;
     * temperature: the datasheet outranks the page; IP rating: both agree; frequency: only the page;
     * an application only the page claims; a limit the datasheet gives.
     */
    private function catalog(Tenant $company): CatalogFamily
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']]);
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/');
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100.pdf');
        $sheet2 = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100-v2.pdf');
        $this->said($sheet, 'Read range', '6', 'm');
        $this->said($sheet2, 'Read range', '8', 'm');
        $this->said($sheet, 'Operating temperature', '-40 to 85', '°C');
        $this->said($page, 'Operating temperature', '-20 to 70', '°C');
        $this->said($sheet, 'IP rating', 'IP68');
        $this->said($page, 'IP rating', 'IP68');
        $this->said($page, 'Frequency', '902-928', 'MHz');
        $this->said($page, 'Mounting surface', 'metal containers', null, 'application');
        $this->said($sheet, 'Not suitable for', 'autoclave', null, 'limitation');
        CrossCheck::product($company->id, 10);

        return $family;
    }

    // Routing

    public function test_cards_reach_the_department_that_holds_their_topic_and_fall_back_outside_it(): void
    {
        $company = $this->company();
        $engineer = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $seller = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');
        $support = $this->member($company, ['name' => 'Tia Support'], department: 'Tech Support');
        $this->member($company, ['name' => 'Wes Web'], department: 'Website Admin'); // no R1: never a reviewer
        $this->ceo($company);

        $map = Routing::map($company->id);
        $this->assertSame(3, $map['reviewers']);
        $this->assertSame(['Site Engineer'], $map['topics']['T1']['departments']);
        $this->assertSame(['Site Engineer'], $map['topics']['T2']['departments']);
        $this->assertSame(['Site Engineer', 'Tech Support'], $map['topics']['T3']['departments']);
        $this->assertSame(['Sales'], $map['topics']['T4']['departments']);
        $this->assertSame(['Sales', 'Tech Support'], $map['topics']['T5']['departments']);
        $this->assertSame(['Sales'], $map['topics']['T6']['departments']);
        $this->assertSame(['Tech Support'], $map['topics']['T7']['departments']);
        $this->assertFalse(collect($map['topics'])->contains('outside', true));

        $this->assertSame(['T1', 'T2', 'T3'], Routing::topicsFor($this->membershipOf($engineer, $company)));
        $this->assertSame(['T4', 'T5', 'T6'], Routing::topicsFor($this->membershipOf($seller, $company)));
        $this->assertSame(['T3', 'T5', 'T7'], Routing::topicsFor($this->membershipOf($support, $company)));

        // Sales leaves: T4 and T6 are held by nobody, so every reviewer gets them, marked outside department.
        $this->membershipOf($seller, $company)->update(['status' => 'disabled']);
        $map = Routing::map($company->id);
        $this->assertTrue($map['topics']['T4']['outside']);
        $this->assertTrue($map['topics']['T6']['outside']);
        $this->assertSame(2, $map['topics']['T4']['people']);
        $this->assertSame(['Tech Support'], $map['topics']['T5']['departments'], 'Tech Support still holds T5');
        $this->assertSame(['T1', 'T2', 'T3', 'T4', 'T6'], Routing::topicsFor($this->membershipOf($engineer, $company)));
        $this->assertSame([], Routing::topicsFor($this->membershipOf($seller, $company)), 'a disabled person gets nothing');

        // A person's own topics count, whatever the department's defaults.
        $this->membershipOf($support, $company)->update(['permissions' => ['R1', 'T4']]);
        $this->assertSame(['T4', 'T5', 'T6', 'T7'], Routing::topicsFor($this->membershipOf($support, $company)), 'T4 its own, T5 to T7 held by nobody now');
        $this->assertSame(['Tech Support'], Routing::map($company->id)['topics']['T4']['departments']);

        // Nobody may review: every topic waits.
        Membership::query()->where('tenant_id', $company->id)->update(['status' => 'disabled']);
        $map = Routing::map($company->id);
        $this->assertSame(0, $map['reviewers']);
        $this->assertTrue($map['topics']['T1']['nobody']);
        $this->assertFalse($map['topics']['T1']['outside']);
    }

    // Cards from facts

    public function test_conflicts_and_claims_of_the_product_page_become_cards_in_queue_order(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);

        $this->assertGreaterThan(0, Cards::family($family));
        $cards = Card::query()->where('tenant_id', $company->id)->queued()->get();
        $by = $cards->keyBy(fn (Card $c) => Fact::query()->find($c->fact_id)->attribute_key);

        $this->assertSame(['read range', 'operating temperature', 'frequency', 'mounting surface'], $cards->map(fn ($c) => Fact::query()->find($c->fact_id)->attribute_key)->all(),
            'a tie first, then a conflict the rank decided, then claims');
        $this->assertSame([1, 'conflict', 'T1'], [$by['read range']->lane, $by['read range']->kind, $by['read range']->topic]);
        $this->assertSame([2, 'conflict', 'T1'], [$by['operating temperature']->lane, $by['operating temperature']->kind, $by['operating temperature']->topic]);
        $this->assertSame([4, 'claim', 'T1'], [$by['frequency']->lane, $by['frequency']->kind, $by['frequency']->topic]);
        $this->assertSame([4, 'claim', 'T2'], [$by['mounting surface']->lane, $by['mounting surface']->kind, $by['mounting surface']->topic]);
        $this->assertFalse($by->has('ip rating'), 'sources agree: nothing to review');
        $this->assertFalse($by->has('not suitable for'), 'the datasheet backs it: no claim card');
        $this->assertSame($cards->count(), CardFact::query()->count(), 'every fact card rests on its fact');
        $this->assertTrue($cards->every(fn ($c) => $c->status === 'open' && $c->catalog_family_id === $family->id));

        // A build that changes nothing writes nothing.
        $this->assertSame(0, Cards::family($family));
        $this->assertNotNull($family->refresh()->cards_at);
    }

    public function test_a_settled_conflict_leaves_the_queue_and_a_reviewed_card_whose_fact_changes_comes_back(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        Cards::family($family);
        $temperature = Card::query()->where('fact_id', $this->fact($company, 10, 'operating temperature')->id)->firstOrFail();
        $frequency = Card::query()->where('fact_id', $this->fact($company, 10, 'frequency')->id)->firstOrFail();
        $frequency->forceFill(['status' => 'done', 'reviewed_at' => now()])->save();

        // The page now agrees with the datasheet; the frequency changes on the page.
        $page = CatalogSource::query()->where('kind', 'page')->firstOrFail();
        Statement::query()->where('catalog_source_id', $page->id)->where('attribute', 'Operating temperature')->update(['value' => '-40 to 85']);
        Statement::query()->where('catalog_source_id', $page->id)->where('attribute', 'Frequency')->update(['value' => '865-868']);
        $this->travel(1)->minutes();
        CrossCheck::product($company->id, 10);
        Cards::family($family);

        $this->assertNull(Card::query()->find($temperature->id), 'the conflict is settled: its open card goes');
        $this->assertSame(0, CardFact::query()->where('card_id', $temperature->id)->count());
        $frequency->refresh();
        $this->assertSame('changed', $frequency->status);
        $this->assertSame('What the sources say changed after it was reviewed.', $frequency->note);
        $this->assertContains($frequency->id, Card::query()->waiting()->pluck('id')->all(), 'back in the queue');
    }

    public function test_a_product_in_two_families_has_one_card_per_fact(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $other = $this->family($company, [10 => ['MT-100 tag', 'MT-100']], 'metal');
        Cards::tenant($company->id);
        $this->assertSame(4, Card::query()->count());
        $this->assertSame([$family->id], Card::query()->distinct()->pluck('catalog_family_id')->all());

        // The first family no longer holds the product: the other takes its cards over.
        CatalogItem::query()->where('catalog_export_id', $family->current_export_id)->where('site_id', 10)->delete();
        Cards::tenant($company->id);
        $this->assertSame(4, Card::query()->count());
        $this->assertSame([$other->id], Card::query()->distinct()->pluck('catalog_family_id')->all());
    }

    // Drafts

    private function model(): AiModel
    {
        $provider = new AiProvider(['name' => 'DeepSeek', 'kind' => 'openai_compatible', 'base_url' => 'https://api.deepseek.com', 'internal_knowledge' => true,
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => '', 'json_mode' => 'json_object', 'timeout' => 60]]);
        $provider->setKey(self::KEY);
        $provider->save();
        $model = $provider->models()->create(['model' => 'deepseek-1', 'label' => 'DeepSeek One', 'input_price' => 5, 'output_price' => 25,
            'max_output_tokens' => 8000, 'effort' => ['light' => '', 'standard' => '', 'deep' => '', 'maximum' => '']]);
        AiRoute::create(['task' => 'draft_selection_knowledge', 'ai_model_id' => $model->id, 'effort' => 'standard']);

        return $model;
    }

    /** Each request answers with $answer(prompt) as the model's JSON. 1000 tokens in, 200 out: $0.01. */
    private function fakeModel(callable $answer): void
    {
        Http::fake(['https://api.deepseek.com/*' => fn (HttpRequest $request) => Http::response([
            'model' => 'deepseek-1', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200],
            'choices' => [['message' => ['content' => json_encode($answer($request['messages'][1]['content'] ?? ''))], 'finish_reason' => 'stop']],
        ])]);
    }

    /** The fact id the model sees for an attribute of product 10. */
    private function seen(Tenant $company, string $attributeKey, string $kind = 'spec'): string
    {
        return 'F'.$this->fact($company, 10, $attributeKey, $kind)->id;
    }

    public function test_drafted_answers_are_kept_only_with_given_facts_and_their_figures_and_reach_the_question_topic(): void
    {
        $this->model();
        $company = $this->company();
        AiConsent::query()->create(['tenant_id' => $company->id, 'ai_provider_id' => AiProvider::query()->value('id')]);
        $family = $this->catalog($company);
        $ip = $this->seen($company, 'ip rating');
        $limit = $this->seen($company, 'not suitable for', 'limitation');
        $conflict = $this->seen($company, 'read range');
        $prompts = [];
        $again = false;
        $this->fakeModel(function (string $prompt) use (&$prompts, &$again, $ip, $limit) {
            if ($again) {
                return ['answers' => [['statement' => 'Buyers keep it for tracking metal assets rated IP68.', 'fact_ids' => [$ip]]], 'missing' => null];
            }
            $prompts[] = $prompt;

            return str_contains($prompt, 'Where should this family not be offered?')
                ? ['answers' => [
                    ['statement' => 'Do not offer it for items that go through autoclave sterilisation.', 'fact_ids' => [$limit]],
                    ['statement' => 'Do not offer it for autoclave items.', 'fact_ids' => []],
                    ['statement' => 'Do not offer it where it must read beyond 12 m.', 'fact_ids' => [$ip]],
                    ['statement' => 'Avoid it near water.', 'fact_ids' => ['F999999']],
                    ['statement' => 'Do not offer it for items that go through autoclave  sterilisation!', 'fact_ids' => [$limit]],
                ], 'missing' => 'Which chemicals the housing resists.']
                : ['answers' => [['statement' => 'The housing is rated IP68, so it suits outdoor assets.', 'fact_ids' => [strtolower($ip)]]], 'missing' => null];
        });

        $this->assertSame('queued', Drafter::queue($family, null));
        Drafter::$window = 60;
        $this->assertFalse(Drafter::work($company->id));
        Drafter::$window = Drafter::WINDOW;

        $draft = Draft::query()->firstOrFail();
        $this->assertSame('done', $draft->status, (string) $draft->error);
        $this->assertCount(count(Questions::ALL), $prompts, 'one request per question');
        $this->assertSame(8, $draft->questions_done);
        $this->assertSame(1 + 7, $draft->kept);
        $this->assertSame(4, $draft->dropped);
        $this->assertEqualsWithDelta(0.08, (float) $draft->cost, 0.0001);
        $this->assertSame('v2', $draft->prompt_version);
        $this->assertSame('Which chemicals the housing resists.', $draft->notes['not_for']['missing']);
        $this->assertSame(['no_fact', 'number_missing', 'unknown_fact', 'repeat'], array_column($draft->notes['not_for']['dropped'], 'reason'));
        // What the facts cannot answer is a gap (S6 part 3), found as each question is drafted.
        $this->assertSame(['not_for' => 'Which chemicals the housing resists.'],
            \App\Models\Gap::query()->where('kind', 'question')->where('status', 'open')->pluck('detail', 'question')->all());

        // Facts whose sources disagree are never sent; each fact goes with its verified quote.
        $this->assertStringNotContainsString($conflict.' ', $prompts[0]);
        $this->assertStringContainsString($limit.' | MT-100 | Limit | Not suitable for: autoclave | "Not suitable for: autoclave"', $prompts[0]);
        $this->assertStringContainsString('MT-200 MT-200 tag', $prompts[0]);

        $cards = Card::query()->where('kind', 'draft')->get();
        $this->assertCount(8, $cards);
        $this->assertTrue($cards->every(fn ($c) => $c->lane === 3 && $c->status === 'open' && $c->topic === Questions::topic($c->question)));
        $notFor = $cards->firstWhere('question', 'not_for');
        $this->assertSame('T2', $notFor->topic);
        $this->assertSame([(int) substr($limit, 1)], CardFact::query()->where('card_id', $notFor->id)->pluck('fact_id')->all());
        $this->assertSame('T4', $cards->firstWhere('question', 'buyers')->topic);
        $this->assertSame('T7', $cards->firstWhere('question', 'compatibility')->topic);

        // Every kept answer rests on facts that each have a verified statement giving their value.
        foreach (CardFact::query()->whereIn('card_id', $cards->pluck('id'))->pluck('fact_id') as $factId) {
            $this->assertTrue(\App\Models\FactSource::query()->where('fact_id', $factId)->where('agrees', true)
                ->whereIn('statement_id', Statement::query()->where('result', 'verified')->select('id'))->exists());
        }

        // Drafting again replaces the answers nobody reviewed and keeps a reviewed one.
        $reviewed = $cards->firstWhere('question', 'buyers');
        $reviewed->forceFill(['status' => 'done', 'reviewed_at' => now()])->save();
        $again = true;
        $this->assertSame('queued', Drafter::queue($family, null));
        Drafter::$window = 60;
        Drafter::work($company->id);
        Drafter::$window = Drafter::WINDOW;
        $this->assertSame(9, Card::query()->where('kind', 'draft')->count(), '8 new answers and the reviewed one');
        $this->assertSame('done', $reviewed->refresh()->status);
        $this->assertSame(0, Card::query()->where('kind', 'draft')->whereNull('reviewed_at')->where('statement', 'like', 'The housing%')->count());
    }

    public function test_a_drafted_answer_whose_fact_changes_is_marked_changed_and_goes_when_no_fact_is_left(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $ip = $this->fact($company, 10, 'ip rating');
        $card = Card::query()->forceCreate(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'card_key' => str_repeat('d', 64),
            'kind' => 'draft', 'topic' => 'T2', 'lane' => 3, 'question' => 'applications', 'statement' => 'Rated IP68 for outdoor assets.',
            'status' => 'open', 'signature' => str_repeat('s', 64), 'opened_at' => now()]);
        CardFact::query()->create(['tenant_id' => $company->id, 'card_id' => $card->id, 'fact_id' => $ip->id]);
        Cards::family($family);
        $this->assertSame('open', $card->refresh()->status, 'nothing changed');

        $this->travel(1)->minutes();
        Statement::query()->where('attribute', 'IP rating')->where('catalog_source_id', CatalogSource::query()->where('kind', 'page')->value('id'))->update(['value' => 'IP67']);
        CrossCheck::product($company->id, 10);
        Cards::family($family);
        $card->refresh();
        $this->assertSame('changed', $card->status);
        $this->assertSame('A fact it rests on changed.', $card->note);
        $this->assertSame(0, Cards::family($family), 'marked once, not on every build');

        // No source says it any more: the fact is deleted, and an answer without evidence is removed.
        Statement::query()->where('attribute', 'IP rating')->delete();
        CrossCheck::product($company->id, 10);
        Cards::family($family);
        $this->assertNull(Card::query()->find($card->id));
    }

    public function test_drafting_waits_for_ai_retries_a_failed_question_and_goes_on_where_it_stopped(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        Queue::fake();

        // Not routed: waits, costs nothing.
        Drafter::queue($family, null);
        $this->assertFalse(Drafter::work($company->id));
        $draft = Draft::query()->firstOrFail();
        $this->assertSame('waiting', $draft->status);
        $this->assertStringStartsWith('No model may take this task.', $draft->error);

        // Routed, but the company has not allowed the provider its internal knowledge: still waits.
        $this->model();
        $this->assertSame('queued', Drafter::queue($family, null));
        Drafter::work($company->id);
        $this->assertSame('waiting', $draft->refresh()->status);
        $this->assertStringContainsString('has not allowed', $draft->error);

        // Allowed; the provider fails: tried again later, then the drafting fails at that question.
        AiConsent::query()->create(['tenant_id' => $company->id, 'ai_provider_id' => AiProvider::query()->value('id')]);
        $failing = true;
        Http::fake(['https://api.deepseek.com/*' => function () use (&$failing) {
            return $failing ? Http::response(['error' => ['message' => 'Bad request']], 400) : Http::response([
                'model' => 'deepseek-1', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200],
                'choices' => [['message' => ['content' => json_encode(['answers' => [], 'missing' => null])], 'finish_reason' => 'stop']],
            ]);
        }]);
        Drafter::queue($family, null);
        Drafter::work($company->id);
        $this->assertSame('queued', $draft->refresh()->status);
        $this->assertTrue($draft->next_at->isFuture());
        $this->assertNull(Drafter::next($company->id));
        $this->travel(Draft::RETRY_MINUTES + 1)->minutes();
        Drafter::work($company->id);
        $this->travel(Draft::RETRY_MINUTES + 1)->minutes();
        Drafter::work($company->id);
        $this->assertSame('failed', $draft->refresh()->status);
        $this->assertSame(0, $draft->questions_done);

        // Pressed again: goes on from that question.
        $failing = false;
        $this->assertSame('queued', Drafter::queue($family, null));
        Drafter::$window = 60;
        Drafter::work($company->id);
        Drafter::$window = Drafter::WINDOW;
        $this->assertSame('done', $draft->refresh()->status);
        $this->assertSame(8, $draft->questions_done);
        $this->assertSame(0, Card::query()->where('kind', 'draft')->count());
    }

    public function test_nothing_is_drafted_without_facts_the_sources_agree_on(): void
    {
        $company = $this->company();
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);
        $this->assertSame('no_facts', Drafter::queue($family, null));
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/a.pdf');
        $sheet2 = $this->source($company, 10, 'datasheet', 'https://maker.example/b.pdf');
        $this->said($sheet, 'Read range', '6', 'm');
        $this->said($sheet2, 'Read range', '8', 'm');
        CrossCheck::product($company->id, 10);
        $this->assertSame('no_facts', Drafter::queue($family, null), 'a conflict is a card of its own, never a basis for a draft');
        $this->assertSame(0, Draft::query()->count());
    }

    // Jobs

    public function test_the_cards_follow_the_cross_check_and_a_lost_job_is_picked_up(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        Queue::fake();
        CrossCheck::markFamily($family);
        (new CrossCheckFacts($company->id))->handle();
        Queue::assertPushed(BuildCards::class, fn ($job) => $job->tenantId === $company->id);
        (new BuildCards($company->id))->handle();
        $this->assertSame(4, Card::query()->count());
        $this->assertSame([], Cards::behind()->all());

        $this->travel(1)->minutes();
        CrossCheck::markFamily($family);
        CrossCheck::work($company->id);
        $this->assertSame([$company->id], Cards::behind()->all(), 'facts checked after the cards were built');
    }

    public function test_each_drafting_round_stays_inside_the_job_time_limit(): void
    {
        $this->assertLessThan(Drafter::JOB_TIMEOUT, Drafter::WINDOW + Drafter::AI_BUDGET + 4);
        $this->model();
        $company = $this->company();
        AiConsent::query()->create(['tenant_id' => $company->id, 'ai_provider_id' => AiProvider::query()->value('id')]);
        $family = $this->catalog($company);
        $this->fakeModel(fn () => ['answers' => [], 'missing' => null]);
        Queue::fake();
        Drafter::queue($family, null);
        Drafter::$window = 0;
        (new DraftAnswers($company->id))->handle();
        Drafter::$window = Drafter::WINDOW;
        $this->assertSame(1, Draft::query()->value('questions_done'), 'one question per round with no window left');
        Queue::assertPushed(DraftAnswers::class);
    }

    // Screens

    public function test_the_cards_page_shows_the_queue_its_evidence_and_where_each_topic_goes(): void
    {
        $company = $this->company();
        $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $family = $this->catalog($company);
        Cards::family($family);

        $admin = $this->admin();
        $this->actingAs($admin)->get("/platform/companies/{$company->id}/families/{$family->id}")->assertOk()
            ->assertSee('6. Review cards')->assertSee('2 where sources disagree')->assertSee('Open the cards');

        $response = $this->get("/platform/companies/{$company->id}/families/{$family->id}/cards")->assertOk()
            ->assertSee('Review cards')->assertSee('Where cards go')
            ->assertSeeInOrder(['Read range: 6 m', 'Operating temperature: -40 to 85 °C', 'Frequency: 902-928 MHz', 'Mounting surface: metal containers'])
            ->assertSee('Says something else')->assertSee('Sources of the same rank disagree: no source outranks the other.')
            ->assertSee('Goes to Site Engineer.')
            ->assertSee('Outside department'); // T4 to T7: nobody in Sales or Tech Support
        $response->assertSee('Draft the answers');

        $this->get("/platform/companies/{$company->id}/families/{$family->id}/cards?topic=T2")->assertOk()
            ->assertSee('Mounting surface: metal containers')->assertDontSee('Frequency: 902-928 MHz');
        $this->get("/platform/companies/{$company->id}/families/{$family->id}/cards?kind=claim")->assertOk()
            ->assertDontSee('Read range: 6 m');
    }

    public function test_draft_and_build_buttons_queue_the_work_and_are_logged(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        Queue::fake();
        $this->actingAs($this->admin());

        $this->post("/platform/companies/{$company->id}/families/{$family->id}/cards/draft")
            ->assertRedirect("/platform/companies/{$company->id}/families/{$family->id}/cards")->assertSessionHas('status');
        Queue::assertPushed(DraftAnswers::class, fn ($job) => $job->tenantId === $company->id);
        $this->assertSame('queued', Draft::query()->value('status'));
        $this->assertTrue(ActivityEntry::query()->where('action', 'knowledge.drafting_requested')->exists());
        $this->post("/platform/companies/{$company->id}/families/{$family->id}/cards/draft")->assertSessionHas('status', 'The questions are already being drafted.');

        $this->post("/platform/companies/{$company->id}/families/{$family->id}/cards/build")->assertSessionHas('status', 'Cards built: 4 cards added, updated or removed.');
        $this->assertTrue(ActivityEntry::query()->where('action', 'knowledge.cards_built')->exists());
        $this->get("/platform/companies/{$company->id}/families/{$family->id}/cards")->assertOk()->assertSee('Waiting to be drafted');
    }

    public function test_companies_never_see_or_change_each_others_cards(): void
    {
        $company = $this->company();
        $other = $this->company('Other Co');
        $family = $this->catalog($company);
        Cards::family($family);
        $theirs = $this->family($other, [20 => ['Other tag', 'OT-1']], 'other');
        $this->actingAs($this->admin());

        $this->get("/platform/companies/{$other->id}/families/{$family->id}/cards")->assertNotFound();
        $this->post("/platform/companies/{$other->id}/families/{$family->id}/cards/draft")->assertNotFound();
        $this->post("/platform/companies/{$other->id}/families/{$family->id}/cards/build")->assertNotFound();
        $this->get("/platform/companies/{$other->id}/families/{$theirs->id}/cards")->assertOk()->assertDontSee('Read range');
        $this->assertSame(0, Card::query()->where('tenant_id', $other->id)->count());
        $this->assertSame(0, Routing::map($other->id)['reviewers']);
        Cards::tenant($other->id);
        $this->assertSame(4, Card::query()->where('tenant_id', $company->id)->count(), 'another company\'s build touches nothing here');
    }

    public function test_only_the_super_admin_sees_the_cards_screen(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $this->get("/platform/companies/{$company->id}/families/{$family->id}/cards")->assertRedirect();
        foreach ([$this->ceo($company), $this->member($company, department: 'Site Engineer')] as $person) {
            $this->actingAs($person)->get("/platform/companies/{$company->id}/families/{$family->id}/cards")->assertNotFound();
            $this->post("/platform/companies/{$company->id}/families/{$family->id}/cards/draft")->assertNotFound();
            $this->post("/platform/companies/{$company->id}/families/{$family->id}/cards/build")->assertNotFound();
        }
        $this->assertSame(0, Draft::query()->count());
        $this->assertSame(0, Card::query()->count());
    }
}
