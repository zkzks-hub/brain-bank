<?php

namespace Tests\Feature;

use App\Knowledge\Cards;
use App\Knowledge\CrossCheck;
use App\Knowledge\FactDesk;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Fact;
use App\Models\PointsLine;
use App\Models\PointsRule;
use App\Models\ReviewSession;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Rewards\Points;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * Points (S10 part 1, system plan 15; docs/REWARDS.md): each rule from the
 * logged result that earns it, what earns nothing (fast approvals, the Super
 * Admin, the company's behalf, repeats), the daily limit, reversals (undo, a
 * fact found wrong later, a manager taking a line back), the values screen,
 * who sees which lines, tenant isolation, and totals that match the ledger.
 */
class PointsTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        $this->freezeTime(); // seconds on a card count only when a test moves the clock
    }

    /**
     * MT-100: page 6 m, datasheet 8 m read range (a conflict, T1), only the page says colour, weight and size (claims, T1).
     *
     * @return array{0: CatalogFamily, 1: array<string, Fact>}
     */
    protected function catalog(Tenant $company, string $slug = 'tags'): array
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']], $slug);
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/'.$slug);
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100-'.$slug.'.pdf', 'outside');
        $this->said($page, 'Read range', '6', 'm');
        $this->said($sheet, 'Read range', '8', 'm');
        $this->said($page, 'Colour', 'Black');
        $this->said($page, 'Weight', '12', 'g');
        $this->said($page, 'Size', '50 x 20', 'mm');
        CrossCheck::product($company->id, 10);
        Cards::family($family);
        $fact = fn (string $attribute) => Fact::query()->where('tenant_id', $company->id)->where('attribute', $attribute)->firstOrFail();

        return [$family, ['range' => $fact('Read range'), 'colour' => $fact('Colour'), 'weight' => $fact('Weight'), 'size' => $fact('Size')]];
    }

    protected function engineer(Tenant $company, string $name = 'Ena Engineer'): User
    {
        return $this->member($company, ['name' => $name], department: 'Site Engineer');
    }

    protected function begin(User $user): ReviewSession
    {
        $this->actingAs($user)->post(route('review.start'))->assertRedirect();

        return ReviewSession::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    /** Show the next card, wait $seconds, decide it. Returns the card decided. */
    protected function decideNext(ReviewSession $session, array $data, int $seconds = 5, ?int $cardId = null): Card
    {
        $this->get(route('review.session', $session))->assertOk();
        $card = Card::query()->findOrFail($session->refresh()->card_id);
        if ($cardId !== null) {
            $this->assertSame($cardId, $card->id, 'the card on the screen');
        }
        $this->travel($seconds)->seconds();
        $this->post(route('review.decide', [$session, $card->id]), $data)->assertRedirect();

        return $card;
    }

    /** Move the cards of $keep's facts to the front: the others wait (done for this test). */
    protected function only(Tenant $company, array $facts): void
    {
        Card::query()->where('tenant_id', $company->id)->whereNotIn('fact_id', array_map(fn (Fact $f) => $f->id, $facts))
            ->update(['status' => 'done', 'note' => 'Not in this test.']);
    }

    /** A decision on the knowledge desk, as $user signed in (the log entry carries the person on the request). */
    protected function desk(User $user, Fact $fact, string $action, array $input = [], array $context = []): string
    {
        $this->actingAs($user);

        return FactDesk::decide($fact, $user, Tenant::query()->findOrFail($fact->tenant_id), $action, $input, $context);
    }

    /** @return list<array{0: string, 1: int, 2: ?string}> [rule, points, reason] of a person's lines, oldest first */
    protected function lines(User $user): array
    {
        return PointsLine::query()->where('user_id', $user->id)->orderBy('id')->get()
            ->map(fn (PointsLine $l) => [$l->rule, $l->points, $l->reason])->all();
    }

    protected function assertTotalsMatchTheLedger(Tenant $company, User ...$people): void
    {
        foreach ($people as $person) {
            $sum = (int) PointsLine::query()->where('tenant_id', $company->id)->where('user_id', $person->id)->sum('points');
            $this->assertSame($sum, Points::totals($person, $company)['total'], "{$person->name}'s total");
        }
    }

    public function test_review_decisions_earn_their_rule_once_and_fast_approvals_earn_nothing(): void
    {
        $company = $this->company();
        [, $facts] = $this->catalog($company);
        $this->only($company, [$facts['range'], $facts['colour'], $facts['weight']]);
        $ena = $this->engineer($company);
        $session = $this->begin($ena);

        // The conflict first (lane 2): settling it is "conflict resolved", not an approval.
        $conflict = $this->decideNext($session, ['action' => 'approve'], 5, Card::query()->where('fact_id', $facts['range']->id)->value('id'));
        $line = PointsLine::query()->sole();
        $entry = ActivityEntry::query()->where('action', 'knowledge.fact_approved')->sole();
        $this->assertSame(['conflict', 10, $entry->id, $facts['range']->id, $conflict->id, "session:{$session->id}:card:{$conflict->id}", null],
            [$line->rule, $line->points, (int) $line->activity_id, (int) $line->fact_id, (int) $line->card_id, $line->ref, $line->reverses_id]);

        // A claim approved after 5 seconds: 1 point. One approved in under 3 seconds: none, and the log says why.
        $this->decideNext($session, ['action' => 'approve'], 5);
        $this->decideNext($session, ['action' => 'approve'], 2);
        $this->assertSame([['conflict', 10, null], ['approval', 1, null]], $this->lines($ena));
        $this->assertTrue(ActivityEntry::query()->where('action', 'knowledge.fact_approved')->latest('id')->first()->after['fast']);
        $this->assertSame(['month' => 11, 'total' => 11], Points::totals($ena, $company));

        // Sent back on the desk and approved again: one decision's points per person and fact.
        $ceo = $this->ceo($company);
        $this->desk($ceo, $facts['colour']->refresh(), 'draft', ['reason' => 'Look again.']);
        $this->desk($ena, $facts['colour']->refresh(), 'approve');
        $this->assertSame([['conflict', 10, null], ['approval', 1, null]], $this->lines($ena));
        // Sending back is not "found wrong": nothing was taken back, and the CEO earned nothing for it.
        $this->assertSame([], $this->lines($ceo));
        $this->assertTotalsMatchTheLedger($company, $ena, $ceo);
    }

    public function test_undo_takes_back_exactly_the_points_of_that_decision(): void
    {
        $company = $this->company();
        [, $facts] = $this->catalog($company);
        $this->only($company, [$facts['range']]);
        $ena = $this->engineer($company);
        $session = $this->begin($ena);

        $card = $this->decideNext($session, ['action' => 'approve']);
        $review = \App\Models\Review::query()->sole();
        $this->post(route('review.undo', [$session, $review->id]))->assertRedirect();
        $this->assertSame([['conflict', 10, null], ['conflict', -10, 'undone']], $this->lines($ena));
        $reversal = PointsLine::query()->latest('id')->first();
        $this->assertSame([PointsLine::query()->oldest('id')->value('id'), null], [(int) $reversal->reverses_id, $reversal->ref]);
        $this->assertSame(0, Points::totals($ena, $company)['total']);

        // Decided again in the same session and undone again: only the new line goes.
        $this->decideNext($session, ['action' => 'correct', 'value' => '7', 'unit' => 'm', 'why' => 'Measured on site.'], 5, $card->id);
        $this->assertSame(['conflict', 10, null], $this->lines($ena)[2]);
        $second = \App\Models\Review::query()->whereNull('undone_at')->sole();
        $this->post(route('review.undo', [$session, $second->id]))->assertRedirect();
        $this->assertSame([['conflict', 10, null], ['conflict', -10, 'undone'], ['conflict', 10, null], ['conflict', -10, 'undone']], $this->lines($ena));
        $this->assertSame(2, PointsLine::query()->whereNotNull('reverses_id')->distinct()->count('reverses_id'));
        $this->assertTotalsMatchTheLedger($company, $ena);
    }

    public function test_a_fact_found_wrong_later_loses_what_it_earned_and_undo_gives_it_back(): void
    {
        $company = $this->company();
        [, $facts] = $this->catalog($company);
        $this->only($company, [$facts['colour']]);
        $ena = $this->engineer($company);
        $eli = $this->engineer($company, 'Eli Engineer');
        $ceo = $this->ceo($company);

        // Ena approves black.
        $this->decideNext($this->begin($ena), ['action' => 'approve']);
        $this->assertSame([['approval', 1, null]], $this->lines($ena));

        // The CEO corrects it on the desk: Ena's point goes, the correction earns 10.
        $this->desk($ceo, $facts['colour']->refresh(), 'correct', ['value' => 'White', 'unit' => null, 'reason' => 'The datasheet photo is white.']);
        $this->assertSame([['approval', 1, null], ['approval', -1, 'found_wrong']], $this->lines($ena));
        $this->assertSame([['correction', 10, null]], $this->lines($ceo));

        // Eli puts back the sources' value: the CEO's correction was wrong, so its 10 go too; Eli's approval earns 1.
        $this->desk($eli, $facts['colour']->refresh(), 'approve');
        $this->assertSame([['correction', 10, null], ['correction', -10, 'found_wrong']], $this->lines($ceo));
        $this->assertSame([['approval', 1, null]], $this->lines($eli));

        // Rejected later: Eli's point goes. Rejecting earns nothing.
        $this->desk($ceo, $facts['colour']->refresh(), 'reject', ['reason' => 'This tag has no colour option.']);
        $this->assertSame([['approval', 1, null], ['approval', -1, 'found_wrong']], $this->lines($eli));
        $this->assertCount(2, $this->lines($ceo));
        $this->assertTotalsMatchTheLedger($company, $ena, $eli, $ceo);
    }

    public function test_undoing_a_correction_gives_back_what_it_took_from_others(): void
    {
        $company = $this->company();
        [, $facts] = $this->catalog($company);
        $this->only($company, [$facts['colour']]);
        $ena = $this->engineer($company);
        $eli = $this->engineer($company, 'Eli Engineer');
        $this->desk($ena, $facts['colour'], 'approve');
        Card::query()->where('fact_id', $facts['colour']->id)->update(['status' => 'open', 'reviewed_at' => null]); // asked again

        $session = $this->begin($eli);
        $this->decideNext($session, ['action' => 'correct', 'value' => 'White', 'why' => 'The datasheet photo is white.']);
        $this->assertSame([['approval', 1, null], ['approval', -1, 'found_wrong']], $this->lines($ena));
        $this->assertSame([['correction', 10, null]], $this->lines($eli));

        $this->post(route('review.undo', [$session, \App\Models\Review::query()->sole()->id]))->assertRedirect();
        $this->assertSame([['approval', 1, null], ['approval', -1, 'found_wrong'], ['approval', 1, 'undone']], $this->lines($ena));
        $this->assertSame([['correction', 10, null], ['correction', -10, 'undone']], $this->lines($eli));
        $this->assertSame([1, 0], [Points::totals($ena, $company)['total'], Points::totals($eli, $company)['total']]);
        $this->assertTotalsMatchTheLedger($company, $ena, $eli);
    }

    public function test_the_daily_approval_limit_is_a_setting_and_resets_the_next_day(): void
    {
        $company = $this->company();
        [, $facts] = $this->catalog($company);
        $ena = $this->engineer($company);
        PointsRule::query()->create(['tenant_id' => $company->id, 'rule' => 'approval_daily', 'value' => 2]);

        foreach (['colour', 'weight', 'size'] as $key) {
            $this->desk($ena, $facts[$key], 'approve');
        }
        $this->assertSame([['approval', 1, null], ['approval', 1, null]], $this->lines($ena));

        // Undoing does not reset the day's count.
        $this->desk($ena, $facts['size']->refresh(), 'draft');
        $this->desk($ena, $facts['size']->refresh(), 'approve');
        $this->assertCount(2, $this->lines($ena));

        $this->travel(1)->days();
        $this->desk($ena, $facts['size']->refresh(), 'draft');
        $this->desk($ena, $facts['size']->refresh(), 'approve');
        $this->assertSame(['approval', 1, null], $this->lines($ena)[2]);
        $this->assertSame(3, Points::totals($ena, $company)['total']);
    }

    public function test_a_forwarded_card_answered_earns_the_answer_points_and_a_fast_one_nothing(): void
    {
        $company = $this->company();
        [, $facts] = $this->catalog($company);
        $this->only($company, [$facts['colour'], $facts['weight']]);
        $ena = $this->engineer($company);
        $eli = $this->engineer($company, 'Eli Engineer');

        // Ena forwards both cards to Eli: forwarding earns nothing.
        $session = $this->begin($ena);
        $first = $this->decideNext($session, ['action' => 'forward', 'to' => 'p:'.$eli->id, 'note' => 'You measured these.']);
        $second = $this->decideNext($session, ['action' => 'forward', 'to' => 'p:'.$eli->id]);
        $this->assertSame([], $this->lines($ena));

        // Eli answers the first after 5 seconds: 15 for the answer, 1 for the approval. The second in a second: nothing.
        $theirs = $this->begin($eli);
        $this->decideNext($theirs, ['action' => 'approve'], 5, $first->id);
        $task = Task::query()->where('card_id', $first->id)->sole();
        $this->assertSame(['done', 'answered'], [$task->state, $task->end_reason]);
        $this->assertSame([['approval', 1, null], ['answered', 15, null]], $this->lines($eli));
        $answer = PointsLine::query()->where('rule', 'answered')->sole();
        $this->assertSame([$task->id, $first->id, $facts['colour']->id, "session:{$theirs->id}:card:{$first->id}"],
            [(int) $answer->task_id, (int) $answer->card_id, (int) $answer->fact_id, $answer->ref]);
        $this->decideNext($theirs, ['action' => 'approve'], 1, $second->id);
        $this->assertCount(2, $this->lines($eli));

        // The answered fact found wrong later: both lines go.
        $this->desk($ena, $facts['colour']->refresh(), 'reject', ['reason' => 'No colour option.']);
        $this->assertSame([['approval', 1, null], ['answered', 15, null], ['approval', -1, 'found_wrong'], ['answered', -15, 'found_wrong']], $this->lines($eli));
        $this->assertTotalsMatchTheLedger($company, $ena, $eli);
    }

    public function test_added_statements_and_drafted_answers(): void
    {
        $company = $this->company();
        [$family] = $this->catalog($company);
        $this->only($company, []);
        $ena = $this->engineer($company);
        $sam = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');
        $added = fn (string $statement) => $this->draftCard($family, 'T2', $statement, ['kind' => 'added', 'added_by' => $sam->id, 'question' => 'applications']);
        $true = $added('Works on steel racks.');
        $fixed = $added('Works on all metal.');
        $draft = $this->draftCard($family, 'T2', 'Made for metal shelving in warehouses.', ['question' => 'applications', 'lane' => 5]);

        $session = $this->begin($ena);
        $decided = [];
        for ($i = 0; $i < 3; $i++) {
            $this->get(route('review.session', $session))->assertOk();
            $decided[] = $id = (int) $session->refresh()->card_id;
            $this->travel(5)->seconds();
            $this->post(route('review.decide', [$session, $id]), $id === $fixed->id
                ? ['action' => 'correct', 'statement' => 'Works on flat steel.', 'why' => 'Not on curved metal.'] : ['action' => 'approve'])->assertRedirect();
        }
        sort($decided);
        $this->assertSame(collect([$true->id, $fixed->id, $draft->id])->sort()->values()->all(), $decided);

        // The reviewer: an approval each for the true statement and the drafted answer, a correction for the other.
        $this->assertEqualsCanonicalizing([['approval', 1, null], ['correction', 10, null], ['approval', 1, null]], $this->lines($ena));
        // The person who added them: 8 for the one found true, nothing for the corrected one.
        $this->assertSame([['added', 8, null]], $this->lines($sam));
        $this->assertSame($true->id, (int) PointsLine::query()->where('rule', 'added')->value('card_id'));
        $this->assertTotalsMatchTheLedger($company, $ena, $sam);
    }

    public function test_who_earns_nothing_the_super_admin_the_companys_behalf_and_a_disabled_member(): void
    {
        $company = $this->company();
        [, $facts] = $this->catalog($company);
        $admin = User::factory()->superAdmin()->create();
        $this->desk($admin, $facts['colour'], 'approve');
        $this->assertSame(0, PointsLine::query()->count());

        // A decision with on_behalf in its context (the company's behalf) earns nothing.
        $ena = $this->engineer($company);
        $this->desk($ena, $facts['weight'], 'approve', [], ['on_behalf' => true]);
        $this->assertSame(0, PointsLine::query()->count());

        // A member whose membership is disabled.
        $this->membershipOf($ena, $company)->forceFill(['status' => 'disabled'])->save();
        $this->desk($ena, $facts['size'], 'approve');
        $this->assertSame(0, PointsLine::query()->count());
    }

    public function test_the_ledger_is_append_only_and_a_line_is_taken_back_once(): void
    {
        $company = $this->company();
        [, $facts] = $this->catalog($company);
        $ena = $this->engineer($company);
        $this->desk($ena, $facts['colour'], 'approve');
        $line = PointsLine::query()->sole();

        $this->expectException(LogicException::class);
        $line->forceFill(['points' => 99])->save();
    }

    public function test_managers_see_every_line_take_one_back_and_change_the_values(): void
    {
        $company = $this->company();
        [, $facts] = $this->catalog($company);
        $ena = $this->engineer($company);
        $eli = $this->engineer($company, 'Eli Engineer');
        $ceo = $this->ceo($company);
        $this->desk($ena, $facts['range'], 'correct', ['value' => '7', 'unit' => 'm', 'reason' => 'Measured on site.']);
        $this->desk($eli, $facts['colour'], 'approve');
        $enaLine = PointsLine::query()->where('user_id', $ena->id)->sole();

        // A member: only their own lines, no values, no take back.
        $this->actingAs($ena)->get(route('points'))->assertOk()->assertSee('My points')->assertSee('Spec conflict resolved')
            ->assertSee('Read range: 7 m')->assertDontSee('Colour: Black')->assertDontSee('Point values')->assertDontSee('Take back');
        $this->get(route('points', ['person' => $eli->id]))->assertOk()->assertDontSee('Colour: Black'); // the filter is for managers only
        $this->put(route('points.values'), ['approval' => 5])->assertNotFound();
        $this->post(route('points.take-back', $enaLine->id), ['reason' => 'x'])->assertNotFound();
        $this->get(route('profile'))->assertOk()->assertSee('My points')->assertSee(route('points'), false);

        // The CEO: every line, one person's, the values; the navigation has Points.
        $this->actingAs($ceo)->get(route('points'))->assertOk()->assertSee('Every line')->assertSee('Ena Engineer')->assertSee('Eli Engineer')
            ->assertSee('Point values')->assertSee('name="approval_daily"', false)->assertSee('href="'.route('points').'"', false);
        $this->get(route('points', ['person' => $eli->id]))->assertOk()->assertSee('Lines of Eli Engineer')->assertSee('Colour: Black')->assertDontSee('Read range: 7 m');

        // Taking back needs a reason; it is logged, the line stays, and a second time is refused.
        $this->post(route('points.take-back', $enaLine->id), ['reason' => ' '])->assertSessionHasErrors('reason');
        $this->post(route('points.take-back', $enaLine->id), ['reason' => str_repeat('x', Points::REASON_MAX + 1)])->assertSessionHasErrors('reason');
        $this->post(route('points.take-back', $enaLine->id), ['reason' => 'Agreed with the supplier beforehand.'])
            ->assertSessionHas('status', 'Taken back: 10 points from Ena Engineer.');
        $this->assertSame([['conflict', 10, null], ['conflict', -10, 'manual']], $this->lines($ena));
        $entry = ActivityEntry::query()->where('action', 'rewards.points_taken_back')->sole();
        $this->assertSame([$ceo->id, 'account', $ena->id, 'Agreed with the supplier beforehand.', -10],
            [(int) $entry->user_id, $entry->subject_type, (int) $entry->subject_id, $entry->after['reason'], $entry->after['points']]);
        $this->post(route('points.take-back', $enaLine->id), ['reason' => 'Again.'])->assertSessionHasErrors(['reason' => 'These points were taken back already.']);
        $reversal = PointsLine::query()->whereNotNull('reverses_id')->sole();
        $this->post(route('points.take-back', $reversal->id), ['reason' => 'A reversal.'])->assertNotFound();
        $this->post(route('points.take-back', 999999), ['reason' => 'Nothing.'])->assertNotFound();
        $this->actingAs($ena)->get(route('points'))->assertSee('Taken back by a manager');

        // The values: whole numbers in range, logged with what changed.
        $values = Points::values($company);
        $this->actingAs($ceo)->put(route('points.values'), ['approval' => 101] + $values)->assertSessionHasErrors('approval');
        $this->put(route('points.values'), ['answered' => 'ten'] + $values)->assertSessionHasErrors('answered');
        $this->put(route('points.values'), ['test' => '-1'] + $values)->assertSessionHasErrors('test');
        $this->put(route('points.values'), ['test' => ['5']] + $values)->assertSessionHasErrors('test');
        $this->put(route('points.values'), $values)->assertSessionHas('status', 'Nothing changed.');
        $this->assertSame(0, ActivityEntry::query()->where('action', 'rewards.values_updated')->count());
        $this->put(route('points.values'), ['approval' => 2, 'approval_daily' => 40] + $values)
            ->assertRedirect(route('points').'#values');
        $this->assertSame([2, 40, 15], [Points::values($company)['approval'], Points::values($company)['approval_daily'], Points::values($company)['answered']]);
        $logged = ActivityEntry::query()->where('action', 'rewards.values_updated')->sole();
        $this->assertSame([['approval' => 1, 'approval_daily' => 30], ['approval' => 2, 'approval_daily' => 40]], [$logged->before, $logged->after]);
        $this->get(route('activity'))->assertOk()->assertSee('changed the point values')->assertSee('Approval points a day, at most');

        // New values count from now on; earlier lines stay.
        $this->desk($eli, $facts['weight'], 'approve');
        $this->assertSame([['approval', 1, null], ['approval', 2, null]], $this->lines($eli));
        $this->assertTotalsMatchTheLedger($company, $ena, $eli);
    }

    public function test_the_super_admin_inside_the_company_manages_points_and_other_companies_see_nothing(): void
    {
        $company = $this->company();
        [, $facts] = $this->catalog($company);
        $ena = $this->engineer($company);
        $this->desk($ena, $facts['colour'], 'approve');
        $line = PointsLine::query()->sole();

        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get(route('points'))->assertNotFound(); // on the platform, no company
        $inside = $this->withSession([Workspace::SESSION_KEY => $company->id]);
        $inside->get(route('points'))->assertOk()->assertSee('Every line')->assertSee('Ena Engineer');
        $inside->get(route('profile'))->assertOk()->assertDontSee('id="my-points"', false);

        // Another company's CEO and member: their own empty page, no way to this company's line.
        $other = $this->company('Other Co');
        $this->catalog($other, 'theirs');
        $theirCeo = $this->ceo($other);
        $this->actingAs($theirCeo)->get(route('points'))->assertOk()->assertDontSee('Ena Engineer')->assertSee('No points yet.');
        $this->post(route('points.take-back', $line->id), ['reason' => 'Not ours.'])->assertNotFound();
        $this->get(route('points', ['person' => $ena->id]))->assertOk()->assertDontSee('Ena Engineer');
        $this->assertSame(1, PointsLine::query()->count());

        // A guest: the sign-in page.
        auth()->logout();
        $this->get(route('points'))->assertRedirect('/');
    }
}
