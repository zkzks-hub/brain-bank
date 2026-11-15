<?php

namespace Tests\Feature;

use App\Jobs\AnswerTestQuestion;
use App\Knowledge\CrossCheck;
use App\Knowledge\Gaps;
use App\Knowledge\Testing;
use App\Models\ActivityEntry;
use App\Models\AiCall;
use App\Models\AiConsent;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiRoute;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Fact;
use App\Models\Gap;
use App\Models\Tenant;
use App\Models\TestQuestion;
use App\Models\TestRun;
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
 * The review app, part 3 (S7, docs/KNOWLEDGE.md "Review app, part 3"): Test
 * (B6, switch R3). Who asks, sees and rates; retrieval of checked knowledge
 * only; the answer checked in code (sources, figures); rating, the gap it
 * opens and closes; asking again; waiting for AI, retries, limits; tenant
 * isolation and query counts.
 */
class ReviewTestingTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    private const KEY = 'sk-test-answer-000000000000000';

    private const QUESTION = 'Will the MT-100 read on a steel container outside in a -30 °C winter?';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        Sleep::fake();
    }

    /**
     * MT-100 (site 10): read range 6 m and operating temperature -40 to 85 °C approved (the temperature public),
     * colour rejected; MT-200 (site 11): read range 3 m not reviewed. Answers: one approved, one kept internal,
     * one rejected, one waiting.
     */
    private function catalog(Tenant $company, string $slug = 'tags'): CatalogFamily
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']], $slug);
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/'.$slug);
        $this->said($page, 'Read range', '6', 'm');
        $this->said($page, 'Operating temperature', '-40 to 85', '°C');
        $this->said($page, 'Colour', 'Black');
        $other = $this->source($company, 11, 'page', 'http://rfid.local/p/11/'.$slug);
        $this->said($other, 'Read range', '3', 'm');
        CrossCheck::product($company->id, 10);
        CrossCheck::product($company->id, 11);
        $fact = fn (int $site, string $attribute) => Fact::query()->where('tenant_id', $company->id)->where('site_id', $site)->where('attribute', $attribute)->firstOrFail();
        $fact(10, 'Read range')->forceFill(['status' => 'approved'])->save();
        $fact(10, 'Operating temperature')->forceFill(['status' => 'corrected', 'visibility' => 'public'])->save();
        $fact(10, 'Colour')->forceFill(['status' => 'rejected'])->save();

        $done = fn (string $statement, string $outcome, string $question) => $this->draftCard($family, 'T2', $statement, ['question' => $question])
            ->forceFill(['status' => 'done', 'outcome' => $outcome, 'reviewed_at' => now()])->save();
        $done('Made for steel containers and racks.', 'approved', 'applications');
        $done('Sold to one big carmaker in Ontario.', 'internal', 'buyers');
        $done('Reads at 20 m through walls.', 'rejected', 'field_limits');
        $this->draftCard($family, 'T5', 'Customers ask about freezers.', ['question' => 'customer_questions']);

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
        AiRoute::create(['task' => 'test_answer', 'ai_model_id' => $model->id, 'effort' => 'standard']);
        if ($consent && $company) {
            AiConsent::query()->create(['tenant_id' => $company->id, 'ai_provider_id' => $provider->id]);
        }

        return $model;
    }

    /** @var ?callable what the fake model answers now */
    private $reply = null;

    /** Each request answers with $answer(prompt) as the model's JSON. 1000 tokens in, 200 out: $0.01. A later call changes the answer. */
    private function fakeModel(callable $answer): void
    {
        if ($this->reply === null) {
            Http::fake(['https://api.deepseek.com/*' => fn (HttpRequest $request) => Http::response([
                'model' => 'deepseek-1', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200],
                'choices' => [['message' => ['content' => json_encode(($this->reply)($request['messages'][1]['content'] ?? ''))], 'finish_reason' => 'stop']],
            ])]);
        }
        $this->reply = $answer;
    }

    /** The id the prompt gives the source whose text holds $needle. */
    private static function ref(string $prompt, string $needle): string
    {
        preg_match_all('/"id": "(s\d+)",\s+"kind": "[a-z]+",\s+"text": "([^"]*)"/', $prompt, $m, PREG_SET_ORDER);
        foreach ($m as [, $id, $text]) {
            if (str_contains(json_decode('"'.$text.'"'), $needle)) {
                return $id;
            }
        }

        return 's0';
    }

    /** Three sentences that pass and three the check removes. */
    private function answer(string $prompt): array
    {
        $range = self::ref($prompt, 'Read range');
        $cold = self::ref($prompt, 'Operating temperature');
        $steel = self::ref($prompt, 'steel containers');

        return ['answered' => true, 'handoff' => false, 'missing' => null, 'sentences' => [
            ['text' => 'Yes: the MT-100 reads up to 6 m.', 'sources' => [$range]],
            ['text' => 'It works from -40 to 85 °C, so a -30 °C winter is fine.', 'sources' => [$cold]],
            ['text' => 'It is made for steel containers.', 'sources' => [$steel, 'nope']],
            ['text' => 'It lasts 10 years outside.', 'sources' => [$range]],
            ['text' => 'Most customers love it.', 'sources' => []],
            ['text' => 'It is rated IP68.', 'sources' => ['s99']],
        ]];
    }

    private function ask(User $user, CatalogFamily $family, array $data = []): TestQuestion
    {
        $this->actingAs($user)->post(route('review.test.store', $family), $data + ['question' => self::QUESTION])->assertRedirect();

        return TestQuestion::query()->where('asked_by', $user->id)->latest('id')->firstOrFail();
    }

    public function test_who_asks_sees_and_rates_test_questions(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $ena = $this->engineer($company);
        Queue::fake();

        $this->get(route('review.test', $family))->assertRedirect('/');
        $this->get(route('review.tests'))->assertRedirect('/');

        // Without R3: a website admin, a member without a department, a person who only adds (R2) or reviews (R1).
        foreach ([$this->member($company, department: 'Website Admin'), $this->member($company),
            $this->member($company, permissions: ['R2']), $this->member($company, permissions: ['R1', 'T1'])] as $user) {
            $this->actingAs($user)->get(route('review.test', $family))->assertNotFound();
            $this->post(route('review.test.store', $family), ['question' => self::QUESTION])->assertNotFound();
            $this->get(route('review.tests'))->assertNotFound();
        }
        $this->assertSame(0, TestQuestion::query()->count());

        // R3 only (a CEO): the home, the summary with Test, the form, the list.
        $ceo = $this->ceo($company);
        $this->actingAs($ceo)->get(route('review'))->assertOk()->assertSee('Test the advisor')->assertSee('Your questions');
        $this->get(route('review.families.show', $family))->assertOk()->assertSee(route('review.test', $family), false)->assertDontSee('Add what you know');
        $this->get(route('review.test', $family))->assertOk()->assertSee("The customer's question", false)->assertSee('MT-100 tag · MT-100')->assertSee('None yet.');
        $this->get(route('review.tests'))->assertOk()->assertSee('You have not asked a test question yet.');

        // An engineer asks; the CEO sees it under Everyone's, not Yours, and cannot rate Ena's answer.
        $case = $this->ask($ena, $family);
        $run = TestRun::query()->sole();
        $this->assertSame(['queued', $ena->id, $case->id, 1], [$run->status, (int) $run->user_id, (int) $run->test_case_id, $case->runs]);
        $run->forceFill(['status' => 'done', 'answered' => false, 'sentences' => [], 'removed' => [], 'sources' => [], 'done_at' => now()])->save();
        $this->actingAs($ceo)->get(route('review.tests'))->assertDontSee(self::QUESTION);
        $this->get(route('review.tests', ['who' => 'all']))->assertSee(self::QUESTION)->assertSee('Ena Engineer');
        $this->get(route('review.tests.show', $case->id))->assertOk()->assertSee('Not rated yet. Ena Engineer asked for this answer and rates it.')
            ->assertDontSee('Save the rating')->assertSee('Ask again')->assertDontSee('Take it out');
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'right'])->assertNotFound();
        $this->post(route('review.answers.retry', $run->id))->assertNotFound();
        $this->post(route('review.tests.remove', $case->id))->assertNotFound();
        $this->actingAs($ena)->get(route('review.tests.show', $case->id))->assertOk()->assertSee('Save the rating')->assertSee('Take it out');

        // The Super Admin looks inside the company, never asks or rates.
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get(route('review.tests'))->assertNotFound();
        $inside = $this->withSession([Workspace::SESSION_KEY => $company->id]);
        $inside->get(route('review.tests'))->assertOk()->assertSee(self::QUESTION)->assertDontSee('Yours');
        $inside->get(route('review.tests.show', $case->id))->assertOk()->assertDontSee('Save the rating')->assertDontSee('Ask again');
        $inside->get(route('review.test', $family))->assertOk()->assertSee("Test questions come from Acme Sensors's own people", false)
            ->assertDontSee('name="question"', false);
        $inside->get(route('review.families.show', $family))->assertOk()->assertSee('1 test question');
        $inside->post(route('review.test.store', $family), ['question' => self::QUESTION])->assertNotFound();
        $inside->post(route('review.tests.again', $case->id))->assertNotFound();
        $inside->post(route('review.answers.rate', $run->id), ['rating' => 'right'])->assertNotFound();

        // Another company: its people see nothing of this one.
        $other = $this->company('Other Co');
        $theirs = $this->catalog($other, 'theirs');
        $olga = $this->engineer($other, 'Olga Other');
        $this->actingAs($olga)->get(route('review.tests.show', $case->id))->assertNotFound();
        $this->post(route('review.tests.again', $case->id))->assertNotFound();
        $this->post(route('review.tests.remove', $case->id))->assertNotFound();
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'right'])->assertNotFound();
        $this->get(route('review.tests', ['who' => 'all']))->assertOk()->assertDontSee(self::QUESTION);
        $this->get(route('review.test', $family))->assertNotFound();
        $this->actingAs($ena)->get(route('review.test', $theirs))->assertNotFound();
        $this->post(route('review.test.store', $theirs), ['question' => self::QUESTION])->assertNotFound();
        $empty = CatalogFamily::query()->create(['tenant_id' => $company->id, 'slug' => 'empty', 'name' => 'Empty']);
        $this->get(route('review.test', $empty))->assertNotFound();
    }

    public function test_the_answer_uses_checked_knowledge_only_and_every_sentence_must_rest_on_its_sources(): void
    {
        $company = $this->company();
        $this->model(company: $company);
        $family = $this->catalog($company);
        $other = $this->company('Other Co');
        $this->catalog($other, 'theirs');
        $ena = $this->engineer($company);
        $prompts = [];
        $this->fakeModel(function (string $prompt) use (&$prompts) {
            $prompts[] = $prompt;

            return $this->answer($prompt);
        });

        Queue::fake();
        $case = $this->ask($ena, $family);
        Queue::assertPushed(AnswerTestQuestion::class, fn ($job) => $job->tenantId === $company->id);
        $this->assertSame(['family' => 'Tags', 'question' => self::QUESTION], ActivityEntry::query()->where('action', 'review.test_asked')->sole()->after);

        // While it is answered: the page checks again by itself for a while, and can be told to stop.
        $this->get(route('review.tests.show', $case->id))->assertOk()->assertSee('Brain Bank is answering')
            ->assertSee('<meta http-equiv="refresh" content="4">', false)->assertSee('Stop checking by itself');
        $this->get(route('review.tests.show', [$case->id, 'wait' => 'off']))->assertOk()->assertDontSee('http-equiv="refresh"', false);

        $this->assertFalse(Testing::work($company->id));
        $this->assertCount(1, $prompts);
        $prompt = $prompts[0];
        // Approved and corrected specs, answers found true (internal too); never what is unchecked, rejected or another company's.
        foreach (['Read range: 6 m', 'Operating temperature: -40 to 85 °C', 'Made for steel containers and racks.', 'Sold to one big carmaker in Ontario.', self::QUESTION] as $seen) {
            $this->assertStringContainsString($seen, $prompt);
        }
        foreach (['Black', 'Read range: 3 m', 'Reads at 20 m', 'freezers', 'Theirs'] as $unseen) {
            $this->assertStringNotContainsString($unseen, $prompt);
        }
        $call = AiCall::query()->sole();
        $this->assertSame(['test_answer', 'v1', $ena->id, 1, 'ok'], [$call->task, $call->prompt_version, $call->user_id, (int) $call->personal, $call->outcome]);

        $run = TestRun::query()->sole();
        $this->assertSame(['done', true, false], [$run->status, $run->answered, $run->handoff]);
        $this->assertSame(['Yes: the MT-100 reads up to 6 m.', 'It works from -40 to 85 °C, so a -30 °C winter is fine.', 'It is made for steel containers.'],
            array_column($run->sentences, 'text'));
        $this->assertCount(1, $run->sentences[2]['sources'], 'a reference it was not given is dropped');
        $this->assertSame(['figure', 'no_source', 'no_source'], array_column($run->removed, 'reason'));
        $this->assertEqualsWithDelta(0.01, (float) $run->cost, 0.0001);
        $sources = collect($run->sources)->keyBy('text');
        $this->assertTrue($sources['MT-100 tag: Operating temperature: -40 to 85 °C']['public']);
        $this->assertFalse($sources['MT-100 tag: Read range: 6 m']['public']);
        $this->assertSame(4, $sources->count());

        $page = $this->get(route('review.tests.show', $case->id))->assertOk()->assertDontSee('http-equiv="refresh"', false)
            ->assertSee('The customer asks')->assertSee(self::QUESTION)
            ->assertSee('Yes: the MT-100 reads up to 6 m.')->assertSee('href="#src-', false)->assertSee('Staff only')->assertSee('Public')
            ->assertSee('Uses staff-only knowledge')->assertSee('Removed by the check (3)')->assertSee('It lasts 10 years outside.')
            ->assertSee('Has a figure its sources do not have')->assertSee('Names no source it was given')
            ->assertSee('Also given, not used (1)')->assertSee('Sold to one big carmaker in Ontario.')
            ->assertSee('Answer found true')->assertSee('Specification')->assertSee('Save the rating')
            ->assertDontSee('<script', false)->assertDontSee('style="', false)->getContent();
        $this->assertSame(3, substr_count($page, 'class="source-number"'));
        $this->assertStringNotContainsString(route('knowledge.facts.show', $sources['MT-100 tag: Read range: 6 m']['id']), $page, 'no desk switch, no fact link');

        // Someone with the knowledge desk gets links to the facts.
        $ceo = $this->ceo($company);
        $this->actingAs($ceo)->get(route('review.tests.show', $case->id))->assertSee(route('knowledge.facts.show', $sources['MT-100 tag: Read range: 6 m']['id']), false);

        // A handoff question that the knowledge answers only in part.
        $this->fakeModel(fn (string $prompt) => ['answered' => false, 'handoff' => true, 'missing' => 'A price list.', 'sentences' => [
            ['text' => 'The MT-100 reads up to 6 m.', 'sources' => [self::ref($prompt, 'Read range')]],
        ]]);
        $quote = $this->ask($ena, $family, ['question' => 'How much is the MT-100 for 5,000 pieces?', 'product' => 10]);
        Testing::work($company->id);
        $this->get(route('review.tests.show', $quote->id))->assertSee('answers only part of this question')->assertSee('What would be needed:</strong> A price list.', false)
            ->assertSee('The advisor would hand this to an engineer')->assertSee('MT-100 tag · MT-100');
        // Only the chosen product's specifications were given.
        $this->assertSame([10], collect(TestRun::query()->where('test_case_id', $quote->id)->sole()->sources)->where('type', 'spec')->pluck('site_id')->unique()->values()->all());

        // An answer whose every sentence fails is not answered.
        $this->fakeModel(fn () => ['answered' => true, 'handoff' => false, 'missing' => null, 'sentences' => [['text' => 'Great in 99 cases.', 'sources' => []]]]);
        $bad = $this->ask($ena, $family, ['question' => 'Is the MT-100 any good for pallets?']);
        Testing::work($company->id);
        $badRun = TestRun::query()->where('test_case_id', $bad->id)->sole();
        $this->assertSame([false, []], [$badRun->answered, $badRun->sentences]);
        $this->assertSame('No sentence of the answer passed the check, so it would not be shown to a customer.', $badRun->missing);
        $this->actingAs($ena)->get(route('review.tests.show', $bad->id))->assertSee('does not answer this question');
    }

    public function test_a_family_with_nothing_checked_is_answered_without_ai(): void
    {
        $company = $this->company();
        $this->model(company: $company);
        $family = $this->family($company, [20 => ['Plain tag', 'PT-1']], 'plain');
        $ena = $this->engineer($company);
        Http::fake();

        $case = $this->ask($ena, $family, ['question' => 'Does the PT-1 work on metal shelves?']);
        Http::assertNothingSent();
        $run = TestRun::query()->sole();
        $this->assertSame(['done', false, 0.0], [$run->status, $run->answered, (float) $run->cost]);
        $this->assertSame('Nobody has checked a specification or an answer of this family yet.', $run->missing);
        $this->get(route('review.tests.show', $case->id))->assertSee('does not answer this question')
            ->assertSee('no specification of this family is approved');
        $this->assertSame(0, AiCall::query()->count());
    }

    public function test_rating_keeps_the_verdict_opens_a_gap_and_asking_again_closes_it(): void
    {
        $company = $this->company();
        $this->model(company: $company);
        $family = $this->catalog($company);
        $ena = $this->engineer($company);
        $otto = $this->engineer($company, 'Otto Other');
        $this->fakeModel(fn (string $prompt) => $this->answer($prompt));
        $case = $this->ask($ena, $family); // answered at once (the job runs in the request)
        $run = TestRun::query()->sole();
        $this->assertSame('done', $run->status);

        // Checked first: a rating, and a note for wrong and incomplete.
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'maybe'])->assertSessionHasErrors('rating');
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'wrong'])->assertSessionHasErrors(['note' => 'Say what is wrong, and what a right answer would say.']);
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'incomplete', 'note' => ' '])->assertSessionHasErrors(['note' => 'Say what is missing from the answer.']);
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'wrong', 'note' => str_repeat('x', Testing::NOTE_MAX + 1)])->assertSessionHasErrors('note');
        $this->assertNull($run->refresh()->rating);

        // Incomplete: the case's verdict, a gap of the family, in the log.
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'incomplete', 'note' => 'It should say it needs a spacer on curved steel.'])
            ->assertRedirect(route('review.tests.show', [$case->id, 'run' => $run->id]))
            ->assertSessionHas('status', 'Rated incomplete. It shows as a gap of the family until an answer to it is rated right.');
        $this->assertSame(['incomplete', 'It should say it needs a spacer on curved steel.', $ena->id], [$run->refresh()->rating, $run->note, (int) $run->rated_by]);
        $this->assertSame(['incomplete', $run->id], [$case->refresh()->rating, (int) $case->rated_run_id]);
        $gap = Gap::query()->where('kind', 'test')->sole();
        $this->assertSame(['open', $case->id], [$gap->status, (int) $gap->test_case_id]);
        $this->assertStringContainsString('rated the answer incomplete: It should say it needs a spacer', $gap->detail);
        $entry = ActivityEntry::query()->where('action', 'review.test_rated')->sole();
        $this->assertSame(['question' => self::QUESTION, 'rating' => 'Incomplete', 'wrong_or_missing' => 'It should say it needs a spacer on curved steel.'], $entry->after);
        $this->assertSame([], $entry->before ?? []);

        // Shown on the family summary and the knowledge desk.
        $this->get(route('review.families.show', $family))->assertSee('Test question not answered right')->assertSee('0 right, 1 incomplete, 0 wrong');
        $ceo = $this->ceo($company);
        $this->actingAs($ceo)->get(route('knowledge.gaps', ['kind' => 'test']))->assertOk()->assertSee('a test of the advisor on')
            ->assertSee(route('review.tests.show', $case->id), false);

        // A rebuild of the family's gaps keeps it.
        Gaps::family($family);
        $this->assertSame('open', $gap->refresh()->status);

        // Someone else asks again; the new answer is theirs to rate. Rated right, the gap closes.
        $this->actingAs($otto)->post(route('review.tests.again', $case->id))->assertRedirect();
        $again = TestRun::query()->latest('id')->first();
        $this->assertSame([2, $again->id, $otto->id], [$case->refresh()->runs, (int) $case->last_run_id, (int) $again->user_id]);
        $this->actingAs($ena)->post(route('review.answers.rate', $again->id), ['rating' => 'right'])->assertNotFound();
        $this->actingAs($otto)->post(route('review.answers.rate', $again->id), ['rating' => 'right'])->assertRedirect()
            ->assertSessionHas('status', 'Rated right. The question stays in the test set, so the advisor must keep answering it this well.');
        $this->assertSame(['right', null], [$case->refresh()->rating, $case->note]);
        $this->assertSame('closed', $gap->refresh()->status);
        $this->get(route('review.tests.show', $case->id))->assertSee('All answers to this question')->assertSee('This answer');

        // Changing the rating of the older answer keeps the newer verdict.
        $this->actingAs($ena)->post(route('review.answers.rate', $run->id), ['rating' => 'wrong', 'note' => 'The range is on flat steel only.'])->assertRedirect();
        $this->assertSame('right', $case->refresh()->rating);
        $this->assertSame(['rating' => 'Incomplete'], ActivityEntry::query()->where('action', 'review.test_rated')->latest('id')->first()->before);
        $this->assertSame('closed', $gap->refresh()->status);

        // Taken out by the person who asked: no more answers, ratings or gaps.
        $this->actingAs($otto)->post(route('review.tests.remove', $case->id))->assertNotFound();
        $this->actingAs($ena)->post(route('review.tests.remove', $case->id))->assertRedirect()
            ->assertSessionHas('status', 'Taken out of the test set. Its answers stay for the record.');
        $this->assertNotNull($case->refresh()->removed_at);
        $this->assertSame(1, ActivityEntry::query()->where('action', 'review.test_removed')->count());
        $this->get(route('review.tests.show', $case->id))->assertOk()->assertSee('Taken out of the test set')->assertDontSee('Ask again')->assertDontSee('Save the rating');
        $this->post(route('review.tests.again', $case->id))->assertSessionHasErrors('question');
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'right'])->assertSessionHasErrors('rating');
        $this->get(route('review.tests'))->assertDontSee(self::QUESTION);
        $this->assertSame(0, Testing::counts($company->id, $family->id)['total']);
    }

    public function test_answers_wait_for_ai_retry_fail_and_keep_their_limits(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $ena = $this->engineer($company);
        Queue::fake();

        // Checked before anything is kept.
        $this->actingAs($ena)->post(route('review.test.store', $family), ['question' => 'Range?'])->assertSessionHasErrors('question');
        $this->post(route('review.test.store', $family), ['question' => str_repeat('Long question ', 60)])->assertSessionHasErrors('question');
        $this->post(route('review.test.store', $family), ['question' => self::QUESTION, 'product' => 99])->assertSessionHasErrors('product');
        $this->post(route('review.test.store', $family), [])->assertSessionHasErrors(['question' => 'Write the question as a customer would ask it.']);
        $this->assertSame(0, TestQuestion::query()->count());

        // Not routed: waits, costs nothing; the person can try again once it is.
        $case = $this->ask($ena, $family);
        $run = TestRun::query()->sole();
        $this->assertFalse(Testing::work($company->id));
        $this->assertSame('waiting', $run->refresh()->status);
        $this->assertStringStartsWith('No model may take this task.', $run->error);
        $this->get(route('review.tests.show', $case->id))->assertSee('It waits for AI')->assertSee('Try again')->assertDontSee('http-equiv', false);

        // Routed, no consent from the company: still waits (the task reads internal knowledge).
        $this->model(consent: false);
        $this->post(route('review.answers.retry', $run->id))->assertRedirect()->assertSessionHas('status', 'It is being answered again.');
        Queue::assertPushed(AnswerTestQuestion::class);
        Testing::work($company->id);
        $this->assertSame('waiting', $run->refresh()->status);
        $this->assertStringContainsString('has not allowed', $run->error);

        // Allowed; the provider fails: tried again a minute later, three times, then it fails.
        AiConsent::query()->create(['tenant_id' => $company->id, 'ai_provider_id' => AiProvider::query()->value('id')]);
        Http::fake(['https://api.deepseek.com/*' => Http::response(['error' => ['message' => 'Bad request']], 400)]);
        Testing::retry($run, $ena, $company);
        Testing::work($company->id);
        $this->assertSame('queued', $run->refresh()->status);
        $this->assertTrue($run->next_at->isFuture());
        $this->assertNull(Testing::next($company->id));
        foreach ([1, 2] as $_) {
            $this->travel(TestRun::RETRY_MINUTES + 1)->minutes();
            Testing::work($company->id);
        }
        $this->assertSame('failed', $run->refresh()->status);
        $this->get(route('review.tests.show', $case->id))->assertSee('It could not be answered')->assertSee('Bad request');
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'right'])->assertSessionHasErrors('rating');
        $this->post(route('review.tests.again', $case->id))->assertRedirect();
        $this->post(route('review.tests.again', $case->id))->assertSessionHasErrors(['question' => 'This question is being answered already. Wait for that answer first.']);

        // Three being answered at once at most; forty a day.
        $this->ask($ena, $family, ['question' => 'Does the MT-100 work on aluminium?']);
        $this->ask($ena, $family, ['question' => 'Does the MT-200 work on aluminium?']);
        $this->post(route('review.test.store', $family), ['question' => self::QUESTION])
            ->assertSessionHasErrors(['question' => 'You have '.Testing::OPEN_MAX.' questions being answered. Wait for one of them first.']);
        TestRun::query()->update(['status' => 'done']);
        DB::table('test_runs')->insert(array_fill(0, Testing::DAY_MAX - TestRun::query()->count(), [
            'tenant_id' => $company->id, 'test_case_id' => $case->id, 'user_id' => $ena->id, 'status' => 'done', 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->post(route('review.test.store', $family), ['question' => self::QUESTION])
            ->assertSessionHasErrors(['question' => 'You asked for '.Testing::DAY_MAX.' answers in the last 24 hours, the most for a day. Try again tomorrow.']);

        // Losing R3 stops an answer that waits, and Test is no longer shown.
        $this->travel(2)->days();
        $this->ask($ena, $family, ['question' => 'Can the MT-100 be painted over?']);
        $waiting = TestRun::query()->latest('id')->first();
        $this->membershipOf($ena, $company)->update(['permissions' => ['R1', 'T1']]);
        Testing::work($company->id);
        $this->assertSame(['failed', 'You can no longer test the advisor in this company.'], [$waiting->refresh()->status, $waiting->error]);
        $this->actingAs(User::query()->find($ena->id))->get(route('review.tests'))->assertNotFound();
        $this->get(route('review.families.show', $family))->assertOk()->assertDontSee(route('review.test', $family), false);
    }

    public function test_an_answer_whose_job_was_lost_is_picked_up_within_a_minute(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $ena = $this->engineer($company);
        Queue::fake();
        $this->ask($ena, $family);
        Queue::assertPushed(AnswerTestQuestion::class, 1);
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => $e->description === 'testing-resume');
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);

        $event->run(app());
        Queue::assertPushed(AnswerTestQuestion::class, 1);
        $this->travel(61)->seconds();
        $event->run(app());
        Queue::assertPushed(AnswerTestQuestion::class, 2);

        TestRun::query()->update(['status' => 'done']);
        $this->travel(2)->minutes();
        $event->run(app());
        Queue::assertPushed(AnswerTestQuestion::class, 2);
    }

    public function test_retrieval_prefers_the_named_product_and_the_words_of_the_question_and_stays_bounded(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        // Many approved specs of the other product: only matching ones come, and never more than MAX_FACTS.
        $page = $this->source($company, 11, 'datasheet', 'https://maker.example/mt200.pdf', 'outside');
        foreach (range(1, 40) as $i) {
            $this->said($page, "Option {$i}", (string) $i);
        }
        CrossCheck::product($company->id, 11);
        Fact::query()->where('tenant_id', $company->id)->where('site_id', 11)->update(['status' => 'approved']);

        $named = Testing::sources($family, 'What is the read range of the MT-100?', null);
        $this->assertSame('MT-100 tag: Read range: 6 m', $named[0]['text']);
        $this->assertNotContains('MT-200 MT-200 tag: Read range: 3 m', array_column($named, 'text'), 'another product of the same attribute waits behind the named one');
        $this->assertSame('s1', $named[0]['ref']);

        $options = Testing::sources($family, 'Which option does the MT-200 have?', null);
        $specs = array_values(array_filter($options, fn ($s) => $s['type'] === 'spec'));
        $this->assertCount(Testing::MAX_FACTS, $specs);
        $this->assertSame([11], array_values(array_unique(array_column($specs, 'site_id'))));
        $this->assertLessThanOrEqual(Testing::MAX_FACTS + Testing::MAX_ANSWERS, count($options));
        // Answers come even when no word matches: they hold the family's selection knowledge.
        $this->assertCount(2, array_filter($options, fn ($s) => $s['type'] === 'answer'));

        // A sentence may repeat the customer's figure, never invent one.
        $sources = [['ref' => 's1', 'type' => 'spec', 'id' => 1, 'site_id' => 10, 'label' => 'MT-100 tag', 'text' => 'MT-100: Operating temperature: -40 to 85 °C', 'public' => true]];
        $checked = Testing::check([
            ['text' => 'It works at -30 °C, inside -40 to 85 °C.', 'sources' => ['s1']],
            ['text' => 'It works at -45 °C.', 'sources' => ['s1']],
            ['text' => 'It works at -30 °C, inside -40 to 85 °C.', 'sources' => ['s1']],
            ['text' => '', 'sources' => ['s1']],
            'not a sentence',
        ], $sources, 'Does it work at -30 °C?');
        $this->assertSame(['It works at -30 °C, inside -40 to 85 °C.'], array_column($checked['sentences'], 'text'));
        $this->assertSame(['figure', 'repeat', 'empty', 'empty'], array_column($checked['removed'], 'reason'));
    }

    public function test_pages_stay_in_a_fixed_number_of_queries(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $ena = $this->engineer($company);
        Queue::fake();
        $case = $this->ask($ena, $family);
        $count = function (string $url) {
            $this->get($url)->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $few = [$count(route('review.test', $family)), $count(route('review.tests')), $count(route('review.tests.show', $case->id))];
        foreach (range(1, 8) as $i) {
            $more = TestQuestion::query()->create(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'question' => "Question number {$i}?", 'asked_by' => $ena->id]);
            $run = TestRun::query()->create(['tenant_id' => $company->id, 'test_case_id' => $more->id, 'user_id' => $ena->id, 'status' => 'done']);
            $more->forceFill(['last_run_id' => $run->id, 'runs' => 1, 'rating' => $i % 2 ? 'right' : 'wrong'])->save();
            TestRun::query()->create(['tenant_id' => $company->id, 'test_case_id' => $case->id, 'user_id' => $ena->id, 'status' => 'done']);
        }
        $this->assertSame($few, [$count(route('review.test', $family)), $count(route('review.tests')), $count(route('review.tests.show', $case->id))]);
        $this->get(route('review.test', $family))->assertSee('9 in the test set: 4 right, 0 incomplete, 4 wrong, 1 not rated yet.');
        foreach ($few as $n) {
            $this->assertLessThan(30, $n);
        }
    }

    public function test_a_test_question_that_finds_a_gap_earns_points_once_within_the_daily_limit(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $ena = $this->engineer($company);
        Queue::fake();
        $done = fn (TestQuestion $case) => tap(TestRun::query()->where('test_case_id', $case->id)->latest('id')->firstOrFail(),
            fn (TestRun $run) => $run->forceFill(['status' => 'done', 'answered' => false, 'sentences' => [], 'removed' => [], 'sources' => [], 'done_at' => now()])->save());
        $lines = fn () => \App\Models\PointsLine::query()->where('user_id', $ena->id)->orderBy('id')->get()->map(fn ($l) => [$l->rule, $l->points, $l->reason])->all();

        // Gap hunter at one question here (docs/REWARDS.md "Badges"): it comes with the first gap found.
        \App\Models\PointsRule::query()->create(['tenant_id' => $company->id, 'rule' => 'badge_gap_hunter', 'value' => 1]);

        // Rated right: nothing. Rated incomplete: 5, once for this question, however often it is rated or asked again.
        $first = $this->ask($ena, $family);
        $run = $done($first);
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'right'])->assertRedirect();
        $this->assertSame([], $lines());
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'incomplete', 'note' => 'It should mention the spacer.'])->assertRedirect();
        $this->assertSame([['test', 5, null]], $lines());
        $this->assertSame('test:'.$first->id, \App\Models\PointsLine::query()->sole()->ref);
        $this->assertSame(['gap_hunter'], \App\Models\UserBadge::query()->where('user_id', $ena->id)->pluck('badge')->all());
        $this->post(route('review.answers.rate', $run->id), ['rating' => 'wrong', 'note' => 'It is wrong about the cold.'])->assertRedirect();
        $this->post(route('review.tests.again', $first->id))->assertRedirect();
        $again = $done($first->refresh());
        $this->post(route('review.answers.rate', $again->id), ['rating' => 'wrong', 'note' => 'Still wrong.'])->assertRedirect();
        $this->assertCount(1, $lines());

        // The daily limit (a setting): a second question the same day earns nothing at a limit of 5.
        \App\Models\PointsRule::query()->create(['tenant_id' => $company->id, 'rule' => 'test_daily', 'value' => 5]);
        $second = $this->ask($ena, $family, ['question' => 'Does the MT-200 work on curved steel pipes?']);
        $this->post(route('review.answers.rate', $done($second)->id), ['rating' => 'wrong', 'note' => 'It says yes; it does not.'])->assertRedirect();
        $this->assertCount(1, $lines());

        // Taking the first question out of the test set takes its points back.
        $this->post(route('review.tests.remove', $first->id))->assertRedirect();
        $this->assertSame([['test', 5, null], ['test', -5, 'removed']], $lines());
        $this->assertSame(0, \App\Rewards\Points::totals($ena, $company)['total']);
    }
}
