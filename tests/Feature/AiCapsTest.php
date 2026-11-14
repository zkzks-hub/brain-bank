<?php

namespace Tests\Feature;

use App\Ai\Caps;
use App\Ai\TaskRunner;
use App\Ai\Tasks;
use App\Models\ActivityEntry;
use App\Models\AiCall;
use App\Models\AiCap;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiRoute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class AiCapsTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-caps-0123456789abcdefWXYZ';

    private const ANSWER = ['answer' => 'Yes.', 'answered' => true, 'fact_ids' => ['f2'], 'missing' => null];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    /** A model at $5 in and $25 out per million tokens: each faked answer (1000 in, 200 out) costs $0.01. */
    private function model(string $name, string $url): AiModel
    {
        $provider = new AiProvider(['name' => $name, 'kind' => 'openai_compatible', 'base_url' => $url,
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => '', 'json_mode' => 'json_object', 'timeout' => 60]]);
        $provider->setKey(self::KEY);
        $provider->save();

        return $provider->models()->create(['model' => strtolower($name).'-1', 'label' => $name.' One', 'input_price' => 5, 'output_price' => 25,
            'max_output_tokens' => 8000, 'effort' => ['light' => '', 'standard' => '', 'deep' => '', 'maximum' => '']]);
    }

    private function fakeAnswers(): void
    {
        Http::fake(['*' => Http::response(['model' => 'served', 'choices' => [['message' => ['content' => json_encode(self::ANSWER)], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200]])]);
    }

    private function cap(string $scope, string $ref, float $usd): AiCap
    {
        return AiCap::create(['scope' => $scope, 'ref' => $ref, 'monthly_usd' => $usd]);
    }

    private function spent(string $scope, string $ref = ''): float
    {
        return (float) DB::table('ai_spend')->where(['month' => now()->format('Y-m'), 'scope' => $scope, 'ref' => $ref])->value('cost');
    }

    private function answer(?\App\Models\Tenant $company = null)
    {
        return app(TaskRunner::class)->run('answer', Tasks::sample('answer'), $company);
    }

    public function test_every_paid_call_adds_to_this_months_spend_in_each_scope(): void
    {
        $model = $this->model('DeepSeek', 'https://api.deepseek.com');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $model->id, 'effort' => 'standard']);
        $this->fakeAnswers();
        $company = $this->company();

        $this->answer($company);
        $this->answer($company);
        $this->answer(); // platform work: no company row

        $this->assertEqualsWithDelta(0.03, $this->spent('overall'), 1e-9);
        $this->assertEqualsWithDelta(0.03, $this->spent('provider', (string) $model->ai_provider_id), 1e-9);
        $this->assertEqualsWithDelta(0.03, $this->spent('task', 'answer'), 1e-9);
        $this->assertEqualsWithDelta(0.02, $this->spent('company', (string) $company->id), 1e-9);
        $this->assertSame(3, (int) DB::table('ai_spend')->where('scope', 'overall')->value('calls'));
        $this->assertEqualsWithDelta((float) AiCall::sum('cost'), $this->spent('overall'), 1e-9);
    }

    public function test_an_overall_cap_stops_every_request_without_calling_a_provider(): void
    {
        $main = $this->model('DeepSeek', 'https://api.deepseek.com');
        $fallback = $this->model('OpenAI', 'https://api.openai.com/v1');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $main->id, 'fallback_model_id' => $fallback->id, 'effort' => 'standard']);
        $this->fakeAnswers();
        $this->cap('overall', '', 0.01);

        $this->assertTrue($this->answer()->ok); // spends exactly the cap
        $run = $this->answer();

        $this->assertFalse($run->ok);
        $this->assertTrue($run->capped);
        $this->assertStringContainsString('The monthly cap of All AI work ($0.01) is reached', $run->error);
        $this->assertSame(['ok', 'blocked'], AiCall::orderBy('id')->pluck('outcome')->all()); // one row: the fallback is not tried
        Http::assertSentCount(1);
    }

    public function test_a_provider_cap_moves_the_task_to_its_fallback_on_another_provider(): void
    {
        $main = $this->model('DeepSeek', 'https://api.deepseek.com');
        $fallback = $this->model('OpenAI', 'https://api.openai.com/v1');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $main->id, 'fallback_model_id' => $fallback->id, 'effort' => 'standard']);
        $this->fakeAnswers();
        $this->cap('provider', (string) $main->ai_provider_id, 0);

        $run = $this->answer();

        $this->assertTrue($run->ok);
        $this->assertFalse($run->capped);
        $this->assertSame([['main', 'blocked', $main->id], ['fallback', 'ok', $fallback->id]],
            AiCall::orderBy('id')->get()->map(fn ($c) => [$c->route, $c->outcome, $c->ai_model_id])->all());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'openai'));
    }

    public function test_a_company_cap_stops_only_that_companys_work(): void
    {
        $model = $this->model('DeepSeek', 'https://api.deepseek.com');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $model->id, 'effort' => 'standard']);
        $this->fakeAnswers();
        $capped = $this->company('Capped Co');
        $other = $this->company('Other Co');
        $this->cap('company', (string) $capped->id, 0);

        $this->assertTrue($this->answer($capped)->capped);
        $this->assertTrue($this->answer($other)->ok);
        $this->assertTrue($this->answer()->ok);
        $this->assertSame(1, AiCall::where('outcome', 'blocked')->where('tenant_id', $capped->id)->count());
    }

    public function test_crossing_the_alert_line_and_the_cap_is_logged_once_each_and_the_task_cap_then_stops(): void
    {
        $model = $this->model('DeepSeek', 'https://api.deepseek.com');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $model->id, 'effort' => 'standard']);
        $this->fakeAnswers();
        $this->cap('task', 'answer', 0.05); // alert at $0.04: after the 4th call; reached after the 5th

        foreach (range(1, 6) as $i) {
            $runs[] = $this->answer();
        }

        $this->assertSame([true, true, true, true, true, false], array_map(fn ($run) => $run->ok, $runs));
        $this->assertSame(['ai.cap_alert', 'ai.cap_reached'], ActivityEntry::where('action', 'like', 'ai.cap_%')->orderBy('id')->pluck('action')->all());
        $entry = ActivityEntry::where('action', 'ai.cap_reached')->sole();
        $this->assertSame(['cap' => 'Answer a question', 'month' => now()->format('Y-m'), 'spent' => '$0.05', 'limit' => '$0.05'], $entry->after);
        $this->assertSame('system', $entry->actor);
        $this->assertNull($entry->tenant_id);
        $this->assertStringContainsString('Answer a question', $runs[5]->error);
    }

    public function test_last_months_spend_does_not_count(): void
    {
        $model = $this->model('DeepSeek', 'https://api.deepseek.com');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $model->id, 'effort' => 'standard']);
        $this->fakeAnswers();
        $this->cap('overall', '', 0.01);

        $this->travelTo(now()->subMonth());
        $this->assertTrue($this->answer()->ok);
        $this->assertFalse($this->answer()->ok);
        $this->travelBack();

        $this->assertTrue($this->answer()->ok);
    }

    private function admin(): User
    {
        return User::factory()->superAdmin()->create();
    }

    public function test_only_the_super_admin_reaches_caps_and_usage(): void
    {
        $company = $this->company();
        $this->actingAs($this->ceo($company));
        $this->get('/platform/ai/caps')->assertNotFound();
        $this->get('/platform/ai/usage')->assertNotFound();
        $this->put('/platform/ai/caps', ['caps' => ['overall' => ['all' => 5]]])->assertNotFound();
        $this->assertSame(0, AiCap::count());
    }

    public function test_the_caps_screen_saves_caps_logs_the_change_and_refuses_bad_amounts(): void
    {
        $model = $this->model('DeepSeek', 'https://api.deepseek.com');
        $company = $this->company('RFID Canada');
        $this->actingAs($this->admin());

        $this->get('/platform/ai/caps')->assertOk()->assertSee('Spending caps')->assertSee('DeepSeek')->assertSee('RFID Canada')
            ->assertSee('Answer a question')->assertSee('No cap')->assertDontSee(self::KEY);

        $this->put('/platform/ai/caps', ['caps' => ['overall' => ['all' => 'lots'], 'task' => ['answer' => -1]]])
            ->assertSessionHasErrors(['caps.overall.all', 'caps.task.answer']);
        $this->assertSame(0, AiCap::count());

        $provider = (string) $model->ai_provider_id;
        $this->put('/platform/ai/caps', ['caps' => ['overall' => ['all' => '100'], 'provider' => [$provider => '40.5'], 'company' => [(string) $company->id => '0']]])
            ->assertRedirect('/platform/ai/caps')->assertSessionHas('status', 'Caps saved.');
        $this->assertSame(['company:'.$company->id => '0.00', 'overall:' => '100.00', 'provider:'.$provider => '40.50'],
            AiCap::orderBy('scope')->get()->mapWithKeys(fn ($c) => [$c->scope.':'.$c->ref => $c->monthly_usd])->all());
        $entry = ActivityEntry::where('action', 'ai.caps_updated')->sole();
        $this->assertSame(['All AI work' => '$100.00', 'Providers: DeepSeek' => '$40.50', 'Companies: RFID Canada' => '$0.00'], $entry->after);
        $this->assertSame('No cap', $entry->before['All AI work']);

        // Clearing one removes it; sending the same again changes nothing.
        $this->put('/platform/ai/caps', ['caps' => ['overall' => ['all' => '100'], 'provider' => [$provider => ''], 'company' => [(string) $company->id => '0']]]);
        $this->assertSame(2, AiCap::count());
        $this->put('/platform/ai/caps', ['caps' => ['overall' => ['all' => '100.00'], 'company' => [(string) $company->id => '0']]])
            ->assertSessionHas('status', 'Nothing changed.');
        $this->assertSame(2, ActivityEntry::where('action', 'ai.caps_updated')->count());

        // A cap of 0 is reached at once: every AI screen warns.
        $this->get('/platform/ai/tasks')->assertSee('A spending cap is reached.')->assertSee('RFID Canada: $0.00 of $0.00 (100 %), new requests stopped');
        $this->get('/platform/ai/caps')->assertSee('Stopped · 100 %');
    }

    public function test_the_alert_banner_shows_from_eighty_percent(): void
    {
        $this->cap('overall', '', 10);
        DB::table('ai_spend')->insert(['month' => now()->format('Y-m'), 'scope' => 'overall', 'ref' => '', 'cost' => 7.99, 'calls' => 3]);
        $this->actingAs($this->admin());
        $this->get('/platform/ai')->assertOk()->assertDontSee('spending cap is');

        DB::table('ai_spend')->update(['cost' => 8.5]);
        $this->get('/platform/ai')->assertSee('A spending cap is nearly used.')->assertSee('All AI work: $8.50 of $10.00 (85 %)');
        $this->get('/platform/ai/caps')->assertSee('85 % used');
        $this->get('/platform/ai/tasks/answer')->assertSee('No monthly cap');
    }

    public function test_the_usage_screen_groups_a_month_by_day_task_provider_and_company(): void
    {
        $deepseek = $this->model('DeepSeek', 'https://api.deepseek.com');
        $openai = $this->model('OpenAI', 'https://api.openai.com/v1');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $deepseek->id, 'effort' => 'standard']);
        AiRoute::create(['task' => 'extract_statements', 'ai_model_id' => $openai->id, 'effort' => 'standard']);
        $this->fakeAnswers();
        $company = $this->company('RFID Canada');

        $this->travelTo(now()->startOfMonth()->addDays(2)->setTime(10, 0));
        $this->answer($company);
        $this->travel(1)->days();
        $this->answer();
        app(TaskRunner::class)->run('extract_statements', Tasks::sample('extract_statements'), $company); // invalid twice: two rows
        $this->actingAs($this->admin());

        $month = now()->format('Y-m');
        $page = $this->get('/platform/ai/usage')->assertOk();
        $page->assertSee('Usage and cost')->assertSee(now()->format('F Y'))->assertSee('By day')->assertSee('By task')
            ->assertSee('Answer a question')->assertSee('Extract statements')->assertSee('DeepSeek')->assertSee('OpenAI')
            ->assertSee('RFID Canada')->assertSee('Platform (tries)')->assertSee(now()->subDay()->format('D j M'))->assertDontSee(self::KEY);
        $this->assertSame(4, (int) $page->viewData('totals')->calls);
        $this->assertSame(2, $page->viewData('days')->count());
        $this->assertEqualsWithDelta(0.04, (float) $page->viewData('totals')->cost, 1e-9);

        $mine = $this->get('/platform/ai/usage?company='.$company->id.'&month='.$month)->assertOk();
        $this->assertSame(3, (int) $mine->viewData('totals')->calls);
        $this->assertTrue($mine->viewData('byCompany')->isEmpty());

        $this->get('/platform/ai/usage?month='.now()->subMonth()->format('Y-m'))->assertOk()->assertSee('No calls in');
        $this->get('/platform/ai/usage?month=2026-13')->assertOk()->assertSee(now()->format('F Y'));
        $this->travelBack();
    }
}
