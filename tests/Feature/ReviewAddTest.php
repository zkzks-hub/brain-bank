<?php

namespace Tests\Feature;

use App\Jobs\SplitAddedText;
use App\Knowledge\Adding;
use App\Knowledge\Cards;
use App\Knowledge\CrossCheck;
use App\Knowledge\Gaps;
use App\Knowledge\Queue as CardQueue;
use App\Knowledge\Review;
use App\Models\ActivityEntry;
use App\Models\Addition;
use App\Models\AdditionStatement;
use App\Models\AiCall;
use App\Models\AiConsent;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiRoute;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Draft;
use App\Models\Gap;
use App\Models\ReviewSession;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * The review app, part 2 (S7, docs/KNOWLEDGE.md "Review app, part 2"): the
 * family summary (B3) and Add (B5): who opens them, what the summary counts,
 * the split checked against the person's own words, sending as cards that
 * never reach their author, decisions on them closing a question's gap,
 * waiting for AI, retries, limits, tenant isolation and query counts.
 */
class ReviewAddTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    private const KEY = 'sk-test-split-0000000000000000';

    private const TEXT = "The MT-100 reads at 4 m on painted steel in our tests. Customers mount it with two M3 screws.\n\nWe usually quote it at \$2.10 each. Great tag overall!";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        Sleep::fake();
    }

    /** MT-100 (site 10) with a read range conflict (6 m page, 8 m datasheet) and a colour only the page gives; MT-200 (site 11). */
    private function catalog(Tenant $company, string $slug = 'tags'): CatalogFamily
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']], $slug);
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/');
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100-'.$slug.'.pdf', 'outside');
        $this->said($page, 'Read range', '6', 'm');
        $this->said($sheet, 'Read range', '8', 'm');
        $this->said($page, 'Colour', 'Black');
        CrossCheck::product($company->id, 10);
        Cards::family($family);

        return $family;
    }

    private function engineer(Tenant $company, string $name = 'Ena Engineer'): User
    {
        return $this->member($company, ['name' => $name], department: 'Site Engineer');
    }

    private function model(bool $consent = true, ?Tenant $company = null): AiModel
    {
        $provider = new AiProvider(['name' => 'DeepSeek', 'kind' => 'openai_compatible', 'base_url' => 'https://api.deepseek.com', 'internal_knowledge' => true,
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => '', 'json_mode' => 'json_object', 'timeout' => 60]]);
        $provider->setKey(self::KEY);
        $provider->save();
        $model = $provider->models()->create(['model' => 'deepseek-1', 'label' => 'DeepSeek One', 'input_price' => 5, 'output_price' => 25,
            'max_output_tokens' => 8000, 'effort' => ['light' => '', 'standard' => '', 'deep' => '', 'maximum' => '']]);
        AiRoute::create(['task' => 'split_added_text', 'ai_model_id' => $model->id, 'effort' => 'light']);
        if ($consent && $company) {
            AiConsent::query()->create(['tenant_id' => $company->id, 'ai_provider_id' => $provider->id]);
        }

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

    /** What the split of TEXT returns: two good statements and one of each kind the check drops. */
    private function split(): array
    {
        $s = fn (string $statement, string $quote, ?string $product = 'MT-100', string $class = 'fact', string $topic = 'T3') => compact('statement', 'quote', 'product', 'topic', 'class');

        return ['statements' => [
            $s('The MT-100 reads at 4 m on painted steel.', 'The MT-100 reads at 4 m on painted steel in our tests'),
            $s('The MT-100 mounts with two M3 screws.', 'Customers mount it with two M3 screws'),
            $s('The MT-100 costs $2.10 each.', 'We usually quote it at $2.10 each', class: 'pricing'),
            $s('The MT-100 reads at 6 m on metal.', 'The MT-100 reads at 4 m on painted steel in our tests'),
            $s('The MT-100 works in freezers.', 'It works in freezers'),
            $s('The MT-100 is certified for hazardous areas and explosive atmospheres.', 'Great tag overall'),
            $s('The MT-100 reads at 4 m on painted steel.', 'reads at 4 m on painted steel'),
        ], 'skipped' => ['Great tag overall!']];
    }

    /** Add TEXT as $user (about field limits) and split it with the fake model; returns the text. */
    private function added(User $user, CatalogFamily $family, array $data = []): Addition
    {
        $this->actingAs($user)->post(route('review.add.store', $family), $data + ['text' => self::TEXT, 'question' => 'field_limits'])->assertRedirect();
        $addition = Addition::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
        Adding::work($addition->tenant_id);

        return $addition->refresh();
    }

    private function sendAll(Addition $addition): void
    {
        $ids = AdditionStatement::query()->where('addition_id', $addition->id)->where('result', 'kept')->pluck('id')->all();
        $this->post(route('review.added.send', $addition), ['keep' => $ids])->assertRedirect(route('review.added.show', $addition));
    }

    public function test_who_opens_the_family_summary_and_add(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $engineer = $this->engineer($company);

        $this->get(route('review.families'))->assertRedirect('/');
        $this->get(route('review.families.show', $family))->assertRedirect('/');

        // None of R1, R2, R3: a website admin, a member without a department.
        foreach ([$this->member($company, department: 'Website Admin'), $this->member($company)] as $user) {
            $this->actingAs($user)->get(route('review'))->assertNotFound();
            $this->get(route('review.families'))->assertNotFound();
            $this->get(route('review.families.show', $family))->assertNotFound();
            $this->get(route('review.add', $family))->assertNotFound();
            $this->post(route('review.add.store', $family), ['text' => self::TEXT])->assertNotFound();
        }
        // A CEO (R3 only, part 3) opens the summary to test, but does not add.
        $this->actingAs($this->ceo($company))->get(route('review.families.show', $family))->assertOk()->assertDontSee('Add what you know');
        $this->get(route('review.add', $family))->assertNotFound();
        $this->post(route('review.add.store', $family), ['text' => self::TEXT])->assertNotFound();

        // R2 only: the home says how to add, the families, the summary and Add, but no review.
        $adder = $this->member($company, ['name' => 'Ada Adder'], permissions: ['R2']);
        $this->actingAs($adder)->get(route('review'))->assertOk()->assertSee('Add what you know')->assertDontSee('This week')
            ->assertDontSee('Nothing waits for you');
        $this->get(route('review.families'))->assertOk()->assertSee('Tags')->assertDontSee('waits for you');
        $this->get(route('review.families.show', $family))->assertOk()->assertSee('Add what you know')->assertDontSee('value="'.$family->id.'"', false);
        $this->get(route('review.add', $family))->assertOk()->assertSee('Split into statements');
        $this->get('/')->assertOk()->assertSee('href="'.route('review').'"', false);

        // R1 only: the summary with Review, no Add.
        $reviewer = $this->member($company, ['name' => 'Rex Reviewer'], permissions: ['R1', 'T1']);
        $this->actingAs($reviewer)->get(route('review.families.show', $family))->assertOk()
            ->assertSee('Waiting for you here')->assertSee('name="family" value="'.$family->id.'"', false)->assertDontSee('Add what you know');
        $this->get(route('review.add', $family))->assertNotFound();
        $this->get(route('review.added'))->assertNotFound();

        // The Super Admin sees the summary inside the company, reviews on its behalf, and never adds.
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get(route('review.families.show', $family))->assertNotFound();
        $this->withSession([Workspace::SESSION_KEY => $company->id])->get(route('review.families.show', $family))->assertOk()
            ->assertSee("Review on the company's behalf", false)->assertDontSee('Add what you know');
        $this->withSession([Workspace::SESSION_KEY => $company->id])->get(route('review.add', $family))->assertNotFound();

        // Another company's family, or one without products: not found.
        $other = $this->company('Other Co');
        $theirs = $this->catalog($other, 'theirs');
        $this->actingAs($engineer)->get(route('review.families.show', $theirs))->assertNotFound();
        $this->get(route('review.add', $theirs))->assertNotFound();
        $this->post(route('review.add.store', $theirs), ['text' => self::TEXT])->assertNotFound();
        $empty = CatalogFamily::query()->create(['tenant_id' => $company->id, 'slug' => 'empty', 'name' => 'Empty']);
        $this->get(route('review.families.show', $empty))->assertNotFound();
        $this->get(route('review.families'))->assertOk()->assertSee('Tags')->assertDontSee('Empty')->assertDontSee('Theirs');
        $this->get(route('review.families', ['find' => 'zz']))->assertOk()->assertSee('No family matches');
        $this->get(route('review.families', ['find' => 'ta']))->assertOk()->assertSee('Tags');
    }

    public function test_the_summary_shows_what_is_known_waiting_and_missing_in_a_fixed_number_of_queries(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $engineer = $this->engineer($company);
        $known = $this->draftCard($family, 'T2', 'Made for metal shelving in warehouses.', ['question' => 'applications']);
        $known->forceFill(['status' => 'done', 'outcome' => 'approved', 'reviewed_at' => now(), 'reviewed_by' => $engineer->id])->save();
        $inside = $this->draftCard($family, 'T2', 'Sold to one big carmaker.', ['question' => 'applications']);
        $inside->forceFill(['status' => 'done', 'outcome' => 'internal', 'reviewed_at' => now(), 'reviewed_by' => $engineer->id])->save();
        $this->draftCard($family, 'T3', 'Weak on liquids.', ['question' => 'field_limits']);
        $wrong = $this->draftCard($family, 'T3', 'Reads at 20 m.', ['question' => 'field_limits']);
        $wrong->forceFill(['status' => 'done', 'outcome' => 'rejected'])->save();
        Draft::query()->create(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'catalog_export_id' => $family->current_export_id,
            'status' => 'done', 'plan' => ['applications', 'competitors'], 'questions_done' => 2,
            'notes' => ['applications' => ['missing' => null, 'dropped' => []], 'competitors' => ['missing' => 'No competitor facts.', 'dropped' => []]]]);
        Gaps::family($family);

        $page = $this->actingAs($engineer)->get(route('review.families.show', $family))->assertOk()
            ->assertSee('2 products')
            ->assertSee('Specifications checked')->assertSee('1 where sources disagree')
            ->assertSee('Questions answered')
            ->assertSee('Made for metal shelving in warehouses.')->assertSee('Sold to one big carmaker.')->assertSee('Internal')
            ->assertDontSee('Reads at 20 m.')->assertSee('1 waiting for review')
            ->assertSee('Missing: No competitor facts.')->assertSee('Not drafted yet')
            ->assertSee('Waiting for you here: <strong>3 cards</strong>', false)
            ->assertDontSee('<script', false)->assertDontSee('style="', false)->getContent();
        $this->assertMatchesRegularExpression('#Questions answered</span>\s*<span class="stat-value">1<#', $page);
        $this->assertStringContainsString('2 answers', $page);
        // Gaps: the competitor question, and the datasheet MT-200 lacks.
        $this->assertMatchesRegularExpression('#Open gaps</span>\s*<span class="stat-value">2<#', $page);
        $this->assertStringContainsString('Product without a datasheet', $page);

        $count = function () use ($family) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('review.families.show', $family))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count();
        $few = $count();
        foreach (range(1, 6) as $i) {
            $card = $this->draftCard($family, 'T5', "Answer {$i}.", ['question' => 'customer_questions']);
            $card->forceFill(['status' => 'done', 'outcome' => 'approved', 'reviewed_at' => now()->addSeconds($i)])->save();
            $this->draftCard($family, 'T7', "Waiting {$i}.", ['question' => 'compatibility']);
        }
        $page = $this->get(route('review.families.show', $family))->assertSee('Answer 6.')->assertDontSee('Answer 3.')->assertSee('And 3 more.')->getContent();
        $this->assertSame($few, $count());
        $this->assertLessThan(40, $few);

        // The families list: what waits for me, the gaps, in a fixed number of queries too.
        $this->get(route('review.families'))->assertOk()->assertSee('9 cards wait for you')->assertSee('2 open gaps');
    }

    public function test_added_text_is_split_checked_against_the_persons_own_words_and_sent_as_cards(): void
    {
        $company = $this->company();
        $this->model(company: $company);
        $family = $this->catalog($company);
        $ena = $this->engineer($company);
        $prompts = [];
        $this->fakeModel(function (string $prompt) use (&$prompts) {
            $prompts[] = $prompt;

            return $this->split();
        });

        Queue::fake();
        $this->actingAs($ena)->get(route('review.add', [$family, 'question' => 'field_limits']))->assertOk()
            ->assertSee('<option value="field_limits" selected', false)->assertSee('MT-100 tag · MT-100');
        $this->post(route('review.add.store', $family), ['text' => self::TEXT, 'question' => 'field_limits'])->assertRedirect();
        Queue::assertPushed(SplitAddedText::class, fn ($job) => $job->tenantId === $company->id);
        $addition = Addition::query()->sole();
        $this->assertSame(['queued', 'field_limits', $ena->id], [$addition->status, $addition->question, $addition->user_id]);
        $this->assertSame(['family' => 'Tags', 'characters' => mb_strlen(self::TEXT), 'question' => 'What limits show up in the field?'],
            ActivityEntry::query()->where('action', 'knowledge.text_added')->sole()->after);

        // While it is read: the page checks again by itself for a while, and can be told to stop.
        $this->get(route('review.added.show', $addition))->assertOk()->assertSee('Brain Bank is reading your text')
            ->assertSee('<meta http-equiv="refresh" content="5">', false)->assertSee('Stop checking by itself');
        $this->get(route('review.added.show', [$addition, 'wait' => 'off']))->assertOk()->assertDontSee('http-equiv="refresh"', false);
        $this->travel(4)->minutes();
        $this->get(route('review.added.show', $addition))->assertOk()->assertDontSee('http-equiv="refresh"', false)->assertSee('Check now');
        $this->travelBack();

        // The split, on the person's own AI settings, then the check in code.
        $this->assertSame('ready', Adding::step($addition));
        $this->assertCount(1, $prompts);
        $this->assertStringContainsString('Product family: Tags', $prompts[0]);
        $this->assertStringContainsString('Question it answers: What limits show up in the field?', $prompts[0]);
        $this->assertStringContainsString('MT-200 MT-200 tag', $prompts[0]);
        $this->assertStringContainsString('T3 Limits and field notes', $prompts[0]);
        $this->assertStringContainsString('reads at 4 m on painted steel', $prompts[0]);
        $call = AiCall::query()->sole();
        $this->assertSame(['split_added_text', $ena->id, 1], [$call->task, $call->user_id, (int) $call->personal]);
        $this->assertSame(['ready', 7, 2, 5], [$addition->refresh()->status, $addition->found, $addition->kept, $addition->dropped]);
        $this->assertEqualsWithDelta(0.01, (float) $addition->cost, 0.0001);

        $rows = AdditionStatement::query()->orderBy('position')->get();
        $this->assertSame([null, null, 'not_collected', 'number_missing', 'quote_missing', 'words_missing', 'repeat'], $rows->pluck('reason')->all());
        $this->assertSame([10], $rows->pluck('site_id')->unique()->values()->all());
        $this->assertSame(['T3'], $rows->pluck('topic')->unique()->values()->all()); // the question's topic

        $this->get(route('review.added.show', $addition))->assertOk()->assertDontSee('http-equiv="refresh"', false)
            ->assertSee('Check the statements')->assertSee('MT-100 tag · MT-100')->assertDontSee('Product #10')->assertSee('The MT-100 reads at 4 m on painted steel.')
            ->assertSee('From your words: </span>Customers mount it with two M3 screws', false)
            ->assertSee('Not taken')->assertSee('Pricing, a customer&#039;s settings or a system design: not collected', false)
            ->assertSee('Has a figure your words do not have')->assertSee('Its words are not in your text')->assertSee('Says more than your words')
            ->assertSee('Says the same as another statement')
            ->assertSee('T3</strong>: Nobody else in Acme Sensors reviews cards yet, so it waits until someone does.', false)
            ->assertDontSee('<script', false)->assertDontSee('style="', false);

        // Once a colleague holds the topic, it goes to their department.
        $otto = $this->engineer($company, 'Otto Other');
        $this->get(route('review.added.show', $addition))->assertSee('T3</strong>: Goes to Site Engineer, never back to you.', false);

        // Send one of the two: a card of kind "added", with the author, routed by the question's topic.
        $this->post(route('review.added.send', $addition), ['keep' => []])->assertSessionHasErrors('keep');
        $other = $this->added($otto, $family);
        $this->actingAs($ena)->post(route('review.added.send', $addition), ['keep' => [$rows[1]->id, $rows[2]->id, AdditionStatement::query()->where('addition_id', $other->id)->value('id')]])
            ->assertRedirect()->assertSessionHas('status', 'Sent: 1 card waits for a colleague to review it.');
        $card = Card::query()->where('kind', 'added')->sole();
        $this->assertSame(['added', 'T3', 3, 10, 'field_limits', 'The MT-100 mounts with two M3 screws.', 'open', $addition->id, $ena->id],
            [$card->kind, $card->topic, $card->lane, (int) $card->site_id, $card->question, $card->statement, $card->status, (int) $card->addition_id, (int) $card->added_by]);
        $this->assertSame(['sent', 1], [$addition->refresh()->status, $addition->sent]);
        $this->assertSame([false, true], [$rows[0]->refresh()->keep, $rows[1]->refresh()->keep]);
        $this->assertSame($card->id, (int) $rows[1]->card_id);
        $this->assertSame(['family' => 'Tags', 'cards' => 1], ActivityEntry::query()->where('action', 'knowledge.text_sent')->sole()->after);
        $this->get(route('review.added.show', $addition))->assertSee('Sent for review')->assertSee('Not sent');

        // Sent once only; another person's text is not found.
        $this->post(route('review.added.send', $addition), ['keep' => [$rows[1]->id]])->assertSessionHasErrors('keep');
        $this->assertSame(1, Card::query()->where('kind', 'added')->count());
        $this->get(route('review.added.show', $other))->assertNotFound();
        $this->post(route('review.added.send', $other), ['keep' => []])->assertNotFound();
        $this->post(route('review.added.discard', $other))->assertNotFound();

        // The family's other cards are built again: the added card stays.
        Cards::family($family);
        $this->assertTrue(Card::query()->whereKey($card->id)->exists());

        // Your texts, and the family page.
        $this->get(route('review.added'))->assertOk()->assertSee('Tags')->assertSee('Sent for review');
        $this->get(route('review.families.show', $family))->assertSee('Your texts about this family')->assertSee('1 sent');
    }

    public function test_an_added_statement_never_reaches_its_author_and_closes_the_questions_gap_once_found_true(): void
    {
        $company = $this->company();
        $this->model(company: $company);
        $family = $this->catalog($company);
        Card::query()->update(['status' => 'done']); // only the added card waits
        Draft::query()->create(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'catalog_export_id' => $family->current_export_id,
            'status' => 'done', 'plan' => ['field_limits'], 'questions_done' => 1, 'notes' => ['field_limits' => ['missing' => 'No field notes.', 'dropped' => []]]]);
        Gaps::family($family);
        $gap = Gap::query()->where('kind', 'question')->sole();
        $ena = $this->engineer($company);
        $otto = $this->engineer($company, 'Otto Other');
        $sam = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');
        $this->fakeModel(fn () => $this->split());
        $addition = $this->added($ena, $family);
        $this->sendAll($addition);
        $card = Card::query()->where('kind', 'added')->orderBy('id')->firstOrFail();

        // Ena holds T3 but wrote it; Otto holds T3; Sam does not.
        $this->assertSame(0, Review::waiting($ena, $company)->where('kind', 'added')->count());
        $this->assertSame(2, Review::waiting($otto, $company)->where('kind', 'added')->count());
        $this->assertSame(0, Review::waiting($sam, $company)->where('kind', 'added')->count());

        // Given to its author on the queue: skipped. Forwarded to the author: refused.
        $ceo = $this->ceo($company);
        $given = CardQueue::assign($company, $ceo, Card::query()->whereKey($card->id), $ena->id, null);
        $this->assertSame(0, $given['given']);
        $session = ReviewSession::query()->create(['tenant_id' => $company->id, 'user_id' => $otto->id, 'started_at' => now(), 'last_at' => now()]);
        $this->actingAs($otto)->get(route('review.session', $session))->assertOk()
            ->assertSee('Added by Ena Engineer')->assertSee('What limits show up in the field?')
            ->assertSee('What it rests on')->assertSee('The MT-100 reads at 4 m on painted steel in our tests')
            ->assertSee("In Ena Engineer's own words", false)->assertSee('MT-100 tag · MT-100');
        $this->assertSame($card->id, (int) $session->refresh()->card_id);
        $this->post(route('review.decide', [$session, $card]), ['action' => 'forward', 'to' => (string) $ena->id])
            ->assertSessionHasErrors(['to' => 'Ena Engineer added this statement. Choose someone else to check it.']);

        // Otto finds it true: the question's gap closes; undone, it opens again.
        $this->post(route('review.decide', [$session, $card]), ['action' => 'approve'])->assertRedirect();
        $this->assertSame(['done', 'approved', $otto->id], [$card->refresh()->status, $card->outcome, (int) $card->reviewed_by]);
        $this->assertSame('closed', $gap->refresh()->status);
        $entry = ActivityEntry::query()->where('action', 'knowledge.added_approved')->sole();
        $this->assertSame($otto->id, (int) $entry->user_id);
        $review = \App\Models\Review::query()->where('card_id', $card->id)->sole();
        $this->post(route('review.undo', [$session, $review]))->assertRedirect();
        $this->assertSame('open', $gap->refresh()->status);
        $this->assertSame('open', $card->refresh()->status);

        // Corrected: the colleague's words replace it; the gap closes again.
        $this->post(route('review.decide', [$session, $card]), ['action' => 'correct', 'statement' => 'The MT-100 mounts with two M3 screws'])
            ->assertRedirect();
        $this->assertSame('closed', $gap->refresh()->status);

        // Otto leaves: Ena is the only one holding T3, so every other reviewer gets her statements.
        $this->membershipOf($otto, $company)->update(['status' => 'disabled']);
        $this->assertSame(1, Review::waiting($sam->refresh(), $company)->where('kind', 'added')->count());
        $this->assertSame(0, Review::waiting($ena->refresh(), $company)->where('kind', 'added')->count());
        $this->actingAs($ena)->get(route('review.added.show', $this->added($ena, $family)))
            ->assertSee('You are the only one who holds T3, so every other reviewer gets it.');

        // Nobody else reviews: it waits, and the author is told.
        $this->membershipOf($sam, $company)->update(['status' => 'disabled']);
        $last = Addition::query()->where('user_id', $ena->id)->latest('id')->first();
        $this->get(route('review.added.show', $last))->assertSee('Nobody else in Acme Sensors reviews cards yet, so it waits until someone does.');
    }

    public function test_adding_waits_for_ai_retries_fails_and_keeps_its_limits(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $ena = $this->engineer($company);
        Queue::fake();

        // Checked before anything is kept.
        $this->actingAs($ena)->post(route('review.add.store', $family), ['text' => 'Too short.'])->assertSessionHasErrors('text');
        $this->post(route('review.add.store', $family), ['text' => str_repeat('Long text. ', 400)])->assertSessionHasErrors('text');
        $this->post(route('review.add.store', $family), ['text' => self::TEXT, 'question' => 'nope'])->assertSessionHasErrors('question');
        $this->post(route('review.add.store', $family), ['text' => self::TEXT, 'product' => 99])->assertSessionHasErrors('product');
        $this->assertSame(0, Addition::query()->count());

        // Not routed: waits, costs nothing; the person can try again once it is.
        $this->post(route('review.add.store', $family), ['text' => self::TEXT, 'product' => 11])->assertRedirect();
        $addition = Addition::query()->sole();
        $this->assertSame(11, (int) $addition->site_id);
        $this->assertFalse(Adding::work($company->id));
        $this->assertSame('waiting', $addition->refresh()->status);
        $this->assertStringStartsWith('No model may take this task.', $addition->error);
        $this->get(route('review.added.show', $addition))->assertSee('It waits for AI')->assertSee('Try again')->assertDontSee('http-equiv', false);

        // Routed, no consent from the company: still waits.
        $this->model(consent: false);
        $this->post(route('review.added.again', $addition))->assertRedirect()->assertSessionHas('status', 'It is being read again.');
        Queue::assertPushed(SplitAddedText::class);
        Adding::work($company->id);
        $this->assertSame('waiting', $addition->refresh()->status);
        $this->assertStringContainsString('has not allowed', $addition->error);

        // Allowed; the provider fails: tried again a minute later, three times, then it fails.
        AiConsent::query()->create(['tenant_id' => $company->id, 'ai_provider_id' => AiProvider::query()->value('id')]);
        $failing = true;
        Http::fake(['https://api.deepseek.com/*' => function () use (&$failing) {
            return $failing ? Http::response(['error' => ['message' => 'Bad request']], 400) : Http::response([
                'model' => 'deepseek-1', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200],
                'choices' => [['message' => ['content' => json_encode(['statements' => [], 'skipped' => []])], 'finish_reason' => 'stop']],
            ]);
        }]);
        Adding::again($addition, $ena, $company);
        Adding::work($company->id);
        $this->assertSame('queued', $addition->refresh()->status);
        $this->assertTrue($addition->next_at->isFuture());
        $this->assertNull(Adding::next($company->id));
        foreach ([1, 2] as $_) {
            $this->travel(Addition::RETRY_MINUTES + 1)->minutes();
            Adding::work($company->id);
        }
        $this->assertSame('failed', $addition->refresh()->status);
        $this->get(route('review.added.show', $addition))->assertSee('It could not be read')->assertSee('Bad request');

        // Again, the provider answers with nothing usable: ready, with nothing to send.
        $failing = false;
        Adding::again($addition, $ena, $company);
        Adding::work($company->id);
        $this->assertSame(['ready', 0], [$addition->refresh()->status, $addition->kept]);
        $this->get(route('review.added.show', $addition))->assertSee('No statement could be taken from your text')->assertDontSee('Send for review');
        $this->post(route('review.added.discard', $addition))->assertRedirect()->assertSessionHas('status', 'Discarded. Nothing of this text goes for review.');
        $this->assertSame('discarded', $addition->refresh()->status);
        $this->post(route('review.added.again', $addition))->assertSessionHas('status', 'This text is not waiting to be read again.');

        // Five open texts at most; thirty a day.
        foreach (range(1, Adding::OPEN_MAX) as $i) {
            $this->post(route('review.add.store', $family), ['text' => self::TEXT.' '.$i])->assertRedirect();
        }
        $this->post(route('review.add.store', $family), ['text' => self::TEXT])->assertSessionHasErrors('text');
        Addition::query()->update(['status' => 'discarded']);
        Addition::query()->limit(1)->get()->each(fn ($a) => $a->forceFill(['created_at' => now()])->save());
        DB::table('additions')->insert(array_fill(0, Adding::DAY_MAX - Addition::query()->count(), [
            'tenant_id' => $company->id, 'user_id' => $ena->id, 'catalog_family_id' => $family->id, 'text' => 'x', 'status' => 'discarded',
            'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->post(route('review.add.store', $family), ['text' => self::TEXT])->assertSessionHasErrors(['text' => 'You added '.Adding::DAY_MAX.' texts in the last 24 hours, the most for a day. Try again tomorrow.']);

        // Losing R2 stops the reading of a text that waits.
        $this->travel(2)->days();
        $this->post(route('review.add.store', $family), ['text' => self::TEXT])->assertRedirect();
        $waiting = Addition::query()->latest('id')->first();
        $this->membershipOf($ena, $company)->update(['permissions' => ['R1', 'T1', 'T2', 'T3']]);
        Adding::work($company->id);
        $this->assertSame(['failed', 'You can no longer add knowledge in this company.'], [$waiting->refresh()->status, $waiting->error]);
        $this->actingAs(User::query()->find($ena->id))->get(route('review.added.show', $waiting))->assertNotFound();
    }

    public function test_added_texts_and_their_cards_stay_inside_their_company(): void
    {
        $acme = $this->company();
        $other = $this->company('Other Co');
        $this->model(company: $acme);
        AiConsent::query()->create(['tenant_id' => $other->id, 'ai_provider_id' => AiProvider::query()->value('id')]);
        $tags = $this->catalog($acme);
        $theirs = $this->catalog($other, 'theirs');
        $ena = $this->engineer($acme);
        $olga = $this->engineer($other, 'Olga Other');
        $oscar = $this->engineer($other, 'Oscar Other');
        $this->fakeModel(fn () => $this->split());

        $mine = $this->added($ena, $tags);
        $this->sendAll($mine);
        $hers = $this->added($olga, $theirs);
        $this->actingAs($olga)->get(route('review.added.show', $mine))->assertNotFound();
        $this->post(route('review.added.send', $mine), ['keep' => []])->assertNotFound();
        $this->post(route('review.added.again', $mine))->assertNotFound();
        $this->post(route('review.added.send', $hers), ['keep' => AdditionStatement::query()->where('addition_id', $mine->id)->pluck('id')->all()])
            ->assertSessionHasErrors('keep');
        $this->assertSame(0, Card::query()->where('tenant_id', $other->id)->where('kind', 'added')->count());
        $this->assertSame(0, Review::waiting($oscar, $other)->where('kind', 'added')->count());
        $this->actingAs($oscar)->get(route('review.families.show', $theirs))->assertOk()->assertDontSee('mounts with two M3 screws');
        $this->assertSame([$acme->id], AdditionStatement::query()->where('addition_id', $mine->id)->distinct()->pluck('tenant_id')->all());
        $this->assertSame([$other->id], AdditionStatement::query()->where('addition_id', $hers->id)->distinct()->pluck('tenant_id')->all());
    }

    public function test_a_text_whose_job_was_lost_is_picked_up_within_a_minute(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $ena = $this->engineer($company);
        Queue::fake();
        $this->actingAs($ena)->post(route('review.add.store', $family), ['text' => self::TEXT])->assertRedirect();
        Queue::assertPushed(SplitAddedText::class, 1);
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => $e->description === 'adding-resume');
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);

        // A fresh text is the dispatched job's; one left for a minute is dispatched again.
        $event->run(app());
        Queue::assertPushed(SplitAddedText::class, 1);
        $this->travel(61)->seconds();
        $event->run(app());
        Queue::assertPushed(SplitAddedText::class, 2);

        // Sent, discarded and failed texts are left alone.
        Addition::query()->update(['status' => 'failed']);
        $this->travel(2)->minutes();
        $event->run(app());
        Queue::assertPushed(SplitAddedText::class, 2);
    }

    public function test_the_check_reads_quotes_like_sources_and_ignores_what_the_model_cannot_know(): void
    {
        $products = collect([10 => (object) ['sku' => 'MT-100', 'title' => 'MT-100 tag'], 11 => (object) ['sku' => 'MT-200', 'title' => 'MT-200 tag']]);
        $text = "Range drops to 2,5 m near water\u{00AD}.\nUse the “long” antenna  for IP68 housings.";
        $checked = Adding::check([
            ['statement' => 'MT-200 range drops to 2.5 m near water.', 'quote' => 'Range drops to 2,5 m near water', 'product' => 'mt-200', 'topic' => 'T9', 'class' => 'fact'],
            ['statement' => 'Use the long antenna for IP68 housings.', 'quote' => 'Use the "long" antenna for IP68 housings', 'product' => 'XX-1', 'topic' => 'T7', 'class' => 'fact'],
            ['statement' => '', 'quote' => 'x', 'product' => null, 'topic' => 'T1', 'class' => 'fact'],
            ['statement' => 'Water.', 'quote' => 'w', 'product' => null, 'topic' => 'T1', 'class' => 'fact'],
            ['statement' => 'A setting.', 'quote' => 'Use the', 'product' => null, 'topic' => 'T1', 'class' => 'settings'],
        ], $text, $products, null, null);
        $this->assertSame([[11, 'T5'], [null, 'T7']], array_map(fn ($s) => [$s['site_id'], $s['topic']], $checked['kept']));
        $this->assertSame(['empty', 'quote_short', 'not_collected'], array_column($checked['dropped'], 'reason'));

        // Twelve at most from one text; a product chosen on the form wins over the model's.
        $words = ['alpha', 'bravo', 'charlie', 'delta', 'echo', 'foxtrot', 'golf', 'hotel', 'india', 'juliet', 'kilo', 'lima', 'mike', 'november', 'oscar'];
        $many = array_map(fn ($w) => ['statement' => "Range drops near water ({$w}).", 'quote' => 'Range drops to 2,5 m near water', 'product' => 'MT-200', 'topic' => 'T1', 'class' => 'fact'], $words);
        $checked = Adding::check($many, $text, $products, 10, 'field_limits');
        $this->assertCount(Adding::MAX_STATEMENTS, $checked['kept']);
        $this->assertSame(['extra'], array_values(array_unique(array_column($checked['dropped'], 'reason'))));
        $this->assertSame([10], array_values(array_unique(array_column($checked['kept'], 'site_id'))));
        $this->assertSame(['T3'], array_values(array_unique(array_column($checked['kept'], 'topic'))));
    }
}
