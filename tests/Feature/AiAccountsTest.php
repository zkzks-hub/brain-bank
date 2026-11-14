<?php

namespace Tests\Feature;

use App\Ai\AccountAi;
use App\Ai\TaskRunner;
use App\Ai\Tasks;
use App\Models\ActivityEntry;
use App\Models\AiBoost;
use App\Models\AiCall;
use App\Models\AiConsent;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiRoute;
use App\Models\Membership;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Tests\TestCase;

class AiAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-account-0123456789abcdefWXYZ';

    private const ANSWER = ['answer' => 'Yes.', 'answered' => true, 'fact_ids' => ['f2'], 'missing' => null];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        Setting::forget();
    }

    /** A model at $5 in and $25 out per million tokens: each faked answer (1000 in, 200 out) costs $0.01. */
    private function model(string $name, string $url, bool $internal = true): AiModel
    {
        $provider = new AiProvider(['name' => $name, 'kind' => 'openai_compatible', 'base_url' => $url, 'internal_knowledge' => $internal,
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => 'reasoning_effort', 'json_mode' => 'json_object', 'timeout' => 60]]);
        $provider->setKey(self::KEY);
        $provider->save();

        return $provider->models()->create(['model' => strtolower($name).'-1', 'label' => $name.' One', 'input_price' => 5, 'output_price' => 25,
            'max_output_tokens' => 8000, 'effort' => ['light' => 'low', 'standard' => 'medium', 'deep' => 'high', 'maximum' => 'max']]);
    }

    private function fakeAnswers(): void
    {
        Http::fake(['*' => Http::response(['model' => 'served', 'choices' => [['message' => ['content' => json_encode(self::ANSWER)], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200]])]);
    }

    private function allow(Tenant $company, AiModel $model): void
    {
        AiConsent::create(['tenant_id' => $company->id, 'ai_provider_id' => $model->ai_provider_id]);
    }

    /** A Sales member of a company where $routed answers the task, with the given own settings. */
    private function person(?Tenant $company = null, array $own = []): Membership
    {
        $user = $this->member($company, department: 'Sales');
        $membership = Membership::where('user_id', $user->id)->sole();
        if ($own) {
            $membership->forceFill(['ai_custom' => true] + $own)->save();
        }

        return $membership->fresh();
    }

    private function personal(Membership $membership, ?string $effort = null)
    {
        return app(TaskRunner::class)->personal($membership, 'answer', Tasks::sample('answer'), $effort);
    }

    public function test_department_defaults_apply_until_the_person_gets_their_own(): void
    {
        $company = $this->company();
        $model = $this->model('OpenAI', 'https://api.openai.com/v1');
        $sales = $company->departments()->where('name', 'Sales')->sole();
        $sales->forceFill(['ai_model_id' => $model->id, 'ai_effort' => 'light', 'ai_effort_ceiling' => 'standard', 'ai_monthly_usd' => 5])->save();
        $membership = $this->person($company);

        $settings = AccountAi::settings($membership);
        $this->assertSame('department', $settings['source']);
        $this->assertSame($model->id, $settings['model']->id);
        $this->assertSame(['light', 'standard', 5.0], [$settings['effort'], $settings['ceiling'], $settings['budget']]);

        $membership->forceFill(['ai_custom' => true, 'ai_model_id' => null, 'ai_effort' => 'deep', 'ai_effort_ceiling' => null, 'ai_monthly_usd' => null])->save();
        $settings = AccountAi::settings($membership->fresh());
        $this->assertSame('own', $settings['source']);
        $this->assertNull($settings['model']);
        $this->assertSame(['deep', null, null], [$settings['effort'], $settings['ceiling'], $settings['budget']]);
    }

    public function test_a_personal_run_tries_the_persons_model_first_and_holds_effort_to_the_ceiling(): void
    {
        $company = $this->company();
        $routed = $this->model('DeepSeek', 'https://api.deepseek.com');
        $own = $this->model('OpenAI', 'https://api.openai.com/v1');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $routed->id, 'effort' => 'standard']);
        $this->allow($company, $own);
        $this->fakeAnswers();
        $membership = $this->person($company, ['ai_model_id' => $own->id, 'ai_effort_ceiling' => 'standard']);

        $run = $this->personal($membership, 'maximum');

        $this->assertTrue($run->ok);
        $call = $run->last();
        $this->assertSame(['account', $own->id, 'standard', true, $membership->user_id, $company->id],
            [$call->route, $call->ai_model_id, $call->effort, $call->personal, $call->user_id, $call->tenant_id]);
        $this->assertStringContainsString('limited to Standard', $run->notice);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://api.openai.com') && $request['reasoning_effort'] === 'medium');
        $this->assertEqualsWithDelta(0.01, AccountAi::spent($membership), 1e-9);
    }

    public function test_a_used_budget_pauses_the_persons_ai_features_and_is_logged_once(): void
    {
        $company = $this->company();
        $model = $this->model('OpenAI', 'https://api.openai.com/v1');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $model->id, 'effort' => 'standard']);
        $this->fakeAnswers();
        $membership = $this->person($company, ['ai_monthly_usd' => 0.02]);

        $this->assertTrue($this->personal($membership)->ok);
        $this->assertTrue($this->personal($membership)->ok); // this one uses up the budget
        Http::assertSentCount(2);
        $this->assertSame(1, ActivityEntry::where('action', 'ai.budget_reached')->where('tenant_id', $company->id)->count());

        $run = $this->personal($membership);

        $this->assertFalse($run->ok);
        $this->assertTrue($run->paused);
        $this->assertStringContainsString('budget of $0.02 is used', $run->error);
        Http::assertSentCount(2); // no request sent
        $this->assertSame('blocked', $run->last()->outcome);
        $this->assertSame(1, ActivityEntry::where('action', 'ai.budget_reached')->count());

        // Pipeline work by the same person keeps the routing and does not count toward the budget.
        $pipeline = app(TaskRunner::class)->run('answer', Tasks::sample('answer'), $company, user: $membership->user);
        $this->assertTrue($pipeline->ok);
        $this->assertFalse($pipeline->last()->personal);
        $this->assertEqualsWithDelta(0.02, AccountAi::spent($membership), 1e-9);
        $this->assertEqualsWithDelta(0.03, (float) DB::table('ai_spend')->where(['scope' => 'company', 'ref' => (string) $company->id])->value('cost'), 1e-9);
    }

    public function test_in_light_mode_a_used_budget_drops_to_light_effort_and_says_so(): void
    {
        Setting::put(AccountAi::SETTING, 'light');
        $company = $this->company();
        $model = $this->model('OpenAI', 'https://api.openai.com/v1');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $model->id, 'effort' => 'deep']);
        $this->fakeAnswers();
        $membership = $this->person($company, ['ai_monthly_usd' => 0.01]);

        $this->assertSame('deep', $this->personal($membership)->last()->effort);
        $run = $this->personal($membership);

        $this->assertTrue($run->ok);
        $this->assertSame('light', $run->last()->effort);
        $this->assertStringContainsString('ran at Light effort', $run->notice);
    }

    public function test_a_boost_raises_effort_above_the_ceiling_outside_the_budget_until_its_limit(): void
    {
        $company = $this->company();
        $model = $this->model('OpenAI', 'https://api.openai.com/v1');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $model->id, 'effort' => 'standard']);
        $this->fakeAnswers();
        $membership = $this->person($company, ['ai_effort_ceiling' => 'light', 'ai_monthly_usd' => 0.01]);
        $this->personal($membership); // budget used
        $this->assertTrue($this->personal($membership)->paused);

        $boost = AiBoost::create(['tenant_id' => $company->id, 'membership_id' => $membership->id, 'task' => 'answer', 'effort' => 'deep',
            'cost_limit' => 0.02, 'expires_at' => now()->addHour(), 'status' => 'granted', 'reason' => 'Big quote']);

        $run = $this->personal($membership);
        $this->assertTrue($run->ok);
        $this->assertSame(['deep', $boost->id], [$run->last()->effort, $run->last()->ai_boost_id]);
        $this->assertStringContainsString('Running on a boost', $run->notice);
        $this->assertTrue($this->personal($membership)->ok);
        $this->assertEqualsWithDelta(0.01, AccountAi::spent($membership), 1e-9); // boosts are not in the budget
        $this->assertEqualsWithDelta(0.02, $boost->spent(), 1e-9);

        // Its limit is used: the person's own rules apply again, and their budget is used.
        $run = $this->personal($membership);
        $this->assertTrue($run->paused);
        $this->assertNull($run->last()->ai_boost_id);

        // An expired or ended boost does nothing.
        $boost->forceFill(['cost_limit' => 10])->save();
        $this->assertNotNull(AccountAi::boost($membership, 'answer'));
        $boost->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->assertNull(AccountAi::boost($membership, 'answer'));
    }

    public function test_only_tasks_people_use_directly_run_as_a_person(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(TaskRunner::class)->personal($this->person(), 'extract_statements', Tasks::sample('extract_statements'));
    }

    public function test_the_super_admin_sets_a_persons_ai_and_the_data_rule_limits_the_model(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $company = $this->company();
        $allowed = $this->model('OpenAI', 'https://api.openai.com/v1');
        $public = $this->model('DeepSeek', 'https://api.deepseek.com', internal: false);
        $this->allow($company, $allowed);
        $membership = $this->person($company);

        $this->actingAs($admin)->get(route('platform.ai.accounts', ['company' => $company->id]))
            ->assertOk()->assertSee($membership->user->name)->assertSee('Department defaults');
        $this->actingAs($admin)->get(route('platform.ai.accounts.show', $membership))
            ->assertOk()->assertSee('OpenAI One')->assertDontSee('DeepSeek One')->assertDontSee(self::KEY);

        $this->actingAs($admin)->put(route('platform.ai.accounts.update', $membership), ['source' => 'own', 'ai_model_id' => $public->id])
            ->assertSessionHasErrors(['ai_model_id' => 'DeepSeek may not receive internal knowledge, and a person\'s AI features read it.']);
        $this->actingAs($admin)->put(route('platform.ai.accounts.update', $membership), ['source' => 'own', 'ai_effort' => 'deep', 'ai_effort_ceiling' => 'light'])
            ->assertSessionHasErrors('ai_effort');

        $this->actingAs($admin)->put(route('platform.ai.accounts.update', $membership), [
            'source' => 'own', 'ai_model_id' => $allowed->id, 'ai_effort' => 'standard', 'ai_effort_ceiling' => 'deep', 'ai_monthly_usd' => '7.5',
        ])->assertSessionHasNoErrors();

        $membership->refresh();
        $this->assertTrue($membership->ai_custom);
        $this->assertSame([$allowed->id, 'standard', 'deep', '7.50'], [$membership->ai_model_id, $membership->ai_effort, $membership->ai_effort_ceiling, $membership->ai_monthly_usd]);
        $entry = ActivityEntry::where('action', 'ai.account_updated')->sole();
        $this->assertSame($company->id, $entry->tenant_id);
        $this->assertSame('$7.50', $entry->after['budget']);

        // Back to the department: own values are cleared.
        $this->actingAs($admin)->put(route('platform.ai.accounts.update', $membership), ['source' => 'department'])->assertSessionHasNoErrors();
        $this->assertSame([false, null], [$membership->fresh()->ai_custom, $membership->fresh()->ai_monthly_usd]);

        // Department defaults and the budget mode.
        $sales = $company->departments()->where('name', 'Sales')->sole();
        $this->actingAs($admin)->put(route('platform.ai.departments.update', $sales), ['ai_monthly_usd' => '3'])->assertRedirect();
        $this->assertSame('3.00', $sales->fresh()->ai_monthly_usd);
        $this->actingAs($admin)->put(route('platform.ai.accounts.mode'), ['mode' => 'light'])->assertRedirect();
        Setting::forget();
        $this->assertSame('light', AccountAi::mode());
        $this->assertSame(1, ActivityEntry::where('action', 'ai.budget_mode_updated')->count());
    }

    public function test_platform_ai_account_screens_are_super_admin_only(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $membership = $this->person($company);

        $this->actingAs($ceo)->get(route('platform.ai.accounts'))->assertNotFound();
        $this->actingAs($ceo)->get(route('platform.ai.accounts.show', $membership))->assertNotFound();
        $this->actingAs($ceo)->put(route('platform.ai.accounts.update', $membership), ['source' => 'own', 'ai_monthly_usd' => 100])->assertNotFound();
        $this->assertNull($membership->fresh()->ai_monthly_usd);
    }

    public function test_a_member_asks_for_a_boost_and_the_ceo_grants_it_without_changing_the_model(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $membership = $this->person($company);
        $model = $this->model('OpenAI', 'https://api.openai.com/v1');
        $this->allow($company, $model);

        $this->actingAs($membership->user)->get(route('profile'))->assertOk()->assertSee('My AI')->assertSee('Ask for more effort');
        $this->actingAs($membership->user)->post(route('boosts.ask'), ['effort' => 'deep', 'task' => 'answer', 'request_reason' => 'Tender for a hospital'])
            ->assertSessionHasNoErrors();
        $this->actingAs($membership->user)->post(route('boosts.ask'), ['effort' => 'maximum', 'request_reason' => 'Again'])
            ->assertSessionHasErrors('boost');
        $request = AiBoost::sole();
        $this->assertSame(['requested', 'answer', $membership->user_id], [$request->status, $request->task, $request->requested_by]);
        $this->assertSame(1, ActivityEntry::where('action', 'ai.boost_requested')->where('tenant_id', $company->id)->count());

        // The Super Admin's page for the person offers a new boost, not the answer to the request.
        $this->actingAs(User::factory()->superAdmin()->create())->get(route('platform.ai.accounts.show', $membership))
            ->assertSee('action="'.route('boosts.store').'"', false)->assertDontSee(route('boosts.grant', $request));

        $this->actingAs($membership->user)->get(route('boosts'))->assertNotFound();
        $this->actingAs($membership->user)->post(route('boosts.grant', $request), ['effort' => 'maximum', 'cost_limit' => 5, 'hours' => 8, 'reason' => 'Me'])
            ->assertNotFound();

        $this->actingAs($ceo)->get(route('boosts'))->assertOk()->assertSee('Tender for a hospital');
        $this->actingAs($ceo)->post(route('boosts.grant', $request), ['effort' => 'deep', 'task' => 'answer', 'ai_model_id' => $model->id,
            'cost_limit' => 2, 'hours' => 8, 'reason' => 'Approved'])->assertSessionHasErrors('ai_model_id');
        $this->actingAs($ceo)->post(route('boosts.grant', $request), ['effort' => 'deep', 'task' => 'answer', 'cost_limit' => 2, 'hours' => 8, 'reason' => 'Approved'])
            ->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertSame(['granted', $ceo->id, null, '2.00'], [$request->status, $request->decided_by, $request->ai_model_id, $request->cost_limit]);
        $this->assertTrue($request->expires_at->between(now()->addHours(8)->subMinute(), now()->addHours(8)->addMinute()));
        $this->assertSame('Approved', ActivityEntry::where('action', 'ai.boost_granted')->sole()->after['reason']);
        $this->assertSame($request->id, AccountAi::boost($membership, 'answer')?->id);
        $this->assertNull(AccountAi::boost($membership, 'restate_correction'));

        $this->actingAs($ceo)->post(route('boosts.revoke', $request))->assertSessionHasNoErrors();
        $this->assertSame('revoked', $request->fresh()->status);
        $this->assertNull(AccountAi::boost($membership, 'answer'));
    }

    public function test_who_may_grant_a_boost(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $membership = $this->person($company);
        $other = $this->company('Other Co');
        $otherCeo = $this->ceo($other);
        $admin = User::factory()->superAdmin()->create();
        $model = $this->model('OpenAI', 'https://api.openai.com/v1');
        $this->allow($company, $model);
        $grant = ['effort' => 'maximum', 'cost_limit' => 3, 'hours' => 2, 'reason' => 'Busy week'];

        // A CEO of another company, and a CEO for themselves: no.
        $this->actingAs($otherCeo)->post(route('boosts.store'), $grant + ['membership_id' => $membership->id])->assertNotFound();
        $this->actingAs($ceo)->post(route('boosts.store'), $grant + ['membership_id' => $this->membershipOf($ceo, $company)->id])
            ->assertSessionHasErrors('boost');
        // Reason and cost limit are required.
        $this->actingAs($ceo)->post(route('boosts.store'), ['membership_id' => $membership->id, 'effort' => 'deep', 'hours' => 2])
            ->assertSessionHasErrors(['reason', 'cost_limit']);
        $this->assertSame(0, AiBoost::count());

        // The Super Admin can boost anyone, the CEO included, and set a model.
        $this->actingAs($admin)->post(route('boosts.store'), $grant + ['membership_id' => $this->membershipOf($ceo, $company)->id, 'ai_model_id' => $model->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($model->id, AiBoost::sole()->ai_model_id);
        $this->actingAs($admin)->get(route('platform.ai.accounts.show', $membership))->assertOk()->assertSee('Grant a boost');
    }

    public function test_the_try_runs_as_the_person(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $company = $this->company();
        $model = $this->model('OpenAI', 'https://api.openai.com/v1');
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $model->id, 'effort' => 'deep']);
        $this->fakeAnswers();
        $membership = $this->person($company, ['ai_effort_ceiling' => 'standard']);

        $this->actingAs($admin)->from(route('platform.ai.accounts.show', $membership))
            ->post(route('platform.ai.accounts.try', $membership))->assertRedirect(route('platform.ai.accounts.show', $membership));
        $call = AiCall::sole();
        $this->assertSame([true, $membership->user_id, 'standard'], [$call->personal, $call->user_id, $call->effort]);
        $this->actingAs($admin)->get(route('platform.ai.accounts.show', $membership))->assertSee('Your effort is limited to Standard');
    }
}
