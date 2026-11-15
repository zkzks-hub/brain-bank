<?php

namespace Tests\Feature;

use App\Jobs\WithdrawPublicFacts;
use App\Knowledge\Cards;
use App\Knowledge\CrossCheck;
use App\Knowledge\FactDesk;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Fact;
use App\Models\Notice;
use App\Models\PointsLine;
use App\Models\PointsRule;
use App\Models\ReviewSession;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserBadge;
use App\Publishing\Batches;
use App\Rewards\Badges;
use App\Rewards\Points;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * Badges and team points (S10 part 2, system plan 6.2 and 15; docs/REWARDS.md
 * "Badges", "Team points"): each badge from the result that completes it,
 * once, only from results that still stand, never for the Super Admin; the
 * bell notice; the thresholds and the ranking switch (off by default); points
 * by department for everyone and by person for managers; the profile, the
 * person page and the CEO overview; tenant isolation and fixed query counts.
 */
class BadgesTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        $this->freezeTime();
    }

    /**
     * Products 10, 11 and 12, each with a read range conflict (page against datasheet) and a colour from the page.
     *
     * @return array{0: CatalogFamily, 1: list<Fact>, 2: list<Fact>}
     */
    private function catalog(Tenant $company): array
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200'], 12 => ['MT-300 tag', 'MT-300']]);
        foreach ([10, 11, 12] as $site) {
            $page = $this->source($company, $site, 'page', "http://rfid.local/p/{$site}/");
            $sheet = $this->source($company, $site, 'datasheet', "https://maker.example/{$site}.pdf", 'outside');
            $this->said($page, 'Read range', '6', 'm');
            $this->said($sheet, 'Read range', '8', 'm');
            $this->said($page, 'Colour', 'Black');
            CrossCheck::product($company->id, $site);
        }
        Cards::family($family);
        $facts = fn (string $attribute) => Fact::query()->where('tenant_id', $company->id)->where('attribute', $attribute)->orderBy('site_id')->get()->all();

        return [$family, $facts('Read range'), $facts('Colour')];
    }

    private function desk(User $user, Fact $fact, string $action = 'approve', array $input = []): void
    {
        $this->actingAs($user);
        FactDesk::decide($fact->refresh(), $user, Tenant::query()->findOrFail($fact->tenant_id), $action, $input);
    }

    private function threshold(Tenant $company, string $badge, int $value): void
    {
        PointsRule::query()->create(['tenant_id' => $company->id, 'rule' => 'badge_'.$badge, 'value' => $value]);
    }

    /** @return list<string> the person's badges, in the order earned */
    private function badges(User $user): array
    {
        return UserBadge::query()->where('user_id', $user->id)->orderBy('id')->pluck('badge')->all();
    }

    public function test_first_session_comes_once_with_a_bell_notice_and_a_log_entry(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');

        // A session ended with nothing decided earns nothing.
        $this->actingAs($ena)->post(route('review.start'))->assertRedirect();
        $empty = ReviewSession::query()->latest('id')->firstOrFail();
        $this->post(route('review.end', $empty))->assertRedirect();
        $this->assertSame([], $this->badges($ena));

        $this->post(route('review.start'))->assertRedirect();
        $session = ReviewSession::query()->latest('id')->firstOrFail();
        $this->get(route('review.session', $session))->assertOk();
        $card = Card::query()->findOrFail($session->refresh()->card_id);
        $this->travel(5)->seconds();
        $this->post(route('review.decide', [$session, $card->id]), ['action' => 'approve'])->assertRedirect();
        $this->post(route('review.end', $session))->assertRedirect();

        $this->assertSame(['first_session'], $this->badges($ena));
        $entry = ActivityEntry::query()->where('action', 'rewards.badge_earned')->sole();
        $this->assertSame([null, 'system', 'account', $ena->id, ['badge' => 'First session', 'person' => 'Ena Engineer']],
            [$entry->user_id, $entry->actor, $entry->subject_type, (int) $entry->subject_id, $entry->after]);
        $this->assertSame($entry->id, (int) UserBadge::query()->sole()->activity_id);
        $notice = Notice::query()->where('type', 'badge')->sole();
        $this->assertSame([$ena->id, 'You earned a badge: First session', route('points', absolute: false).'#badges'],
            [(int) $notice->user_id, $notice->title, $notice->link]);

        // A second session: nothing more. The unique row refuses a second badge even when written directly.
        $this->post(route('review.start'))->assertRedirect();
        $again = ReviewSession::query()->latest('id')->firstOrFail();
        $this->get(route('review.session', $again))->assertOk();
        $next = Card::query()->findOrFail($again->refresh()->card_id);
        $this->travel(5)->seconds();
        $this->post(route('review.decide', [$again, $next->id]), ['action' => 'approve'])->assertRedirect();
        $this->post(route('review.end', $again))->assertRedirect();
        $this->assertSame(1, UserBadge::query()->count());
        $this->assertSame(1, Notice::query()->where('type', 'badge')->count());
        $this->expectException(UniqueConstraintViolationException::class);
        UserBadge::query()->create(['tenant_id' => $company->id, 'user_id' => $ena->id, 'badge' => 'first_session', 'earned_at' => now()]);
    }

    public function test_conflict_solver_counts_only_results_that_still_stand_and_the_badge_is_kept(): void
    {
        $company = $this->company();
        [, $ranges] = $this->catalog($company);
        $this->threshold($company, 'conflict_solver', 2);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $ceo = $this->ceo($company);

        // The first conflict settled, then its points taken back by the CEO: it no longer counts.
        $this->desk($ena, $ranges[0]);
        Points::takeBack($company, $ceo, (int) PointsLine::query()->where('user_id', $ena->id)->sole()->id, 'Settled without a source.');
        $this->desk($ena, $ranges[1]);
        $this->assertSame([], $this->badges($ena), 'one conflict still stands');
        $this->desk($ena, $ranges[2], 'correct', ['value' => '7', 'unit' => 'm', 'reason' => 'Measured on site.']);
        $this->assertSame(['conflict_solver'], $this->badges($ena));
        $this->assertSame('You earned a badge: Conflict solver', Notice::query()->where('type', 'badge')->sole()->title);

        // Kept once earned: a fact found wrong later takes its points back, not the badge.
        $this->desk($ceo, $ranges[1], 'reject', ['reason' => 'Not on this tag.']);
        $this->assertSame(['conflict_solver'], $this->badges($ena));
        $this->assertSame(1, Points::standing($company->id, [$ena->id], ['conflict'])[$ena->id]['conflict']);
    }

    public function test_helper_counts_answered_questions_and_a_forward_earns_nothing(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $this->threshold($company, 'helper', 1);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $eli = $this->member($company, ['name' => 'Eli Engineer'], department: 'Site Engineer');
        $next = function (User $user, array $data, ?int $cardId = null): Card {
            $this->actingAs($user);
            $session = ReviewSession::query()->where('user_id', $user->id)->where('status', 'open')->latest('id')->first();
            if (! $session) {
                $this->post(route('review.start'))->assertRedirect();
                $session = ReviewSession::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
            }
            $this->get(route('review.session', $session))->assertOk();
            $card = Card::query()->findOrFail($session->refresh()->card_id);
            if ($cardId !== null) {
                $this->assertSame($cardId, $card->id);
            }
            $this->travel(5)->seconds();
            $this->post(route('review.decide', [$session, $card->id]), $data)->assertRedirect();

            return $card;
        };

        $card = $next($ena, ['action' => 'forward', 'to' => 'p:'.$eli->id, 'note' => 'You measured this.']);
        $this->assertSame([], $this->badges($ena), 'forwarding earns nothing');
        $next($eli, ['action' => 'approve'], $card->id);
        $this->assertSame(['helper'], $this->badges($eli));
        $this->assertSame([], $this->badges($ena));
    }

    public function test_family_complete_goes_to_the_people_whose_names_are_on_enough_of_its_facts(): void
    {
        $company = $this->company();
        [, $ranges, $colours] = $this->catalog($company);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $eli = $this->member($company, ['name' => 'Eli Engineer'], department: 'Site Engineer');
        $sam = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');
        $admin = User::factory()->superAdmin()->create();

        // Six facts. Ena checks four and Sam one; the sixth waits, so nothing yet.
        foreach ([$ranges[0], $ranges[1], $colours[0], $colours[1]] as $fact) {
            $this->desk($ena, $fact);
        }
        $this->desk($sam, $colours[2]);
        $this->assertSame([], $this->badges($ena), 'a fact still waits');
        // A rejected fact does not keep the family open: the last one rejected by Eli completes it.
        $this->desk($eli, $ranges[2], 'reject', ['reason' => 'Not on this tag.']);
        $this->assertSame(['family_complete'], $this->badges($ena));
        $this->assertSame([], $this->badges($sam), 'one checked fact of five is less than a quarter (2)');
        $this->assertSame([], $this->badges($eli), 'a rejection carries no checked fact');

        // Another decision in the complete family gives nobody a second badge; the Super Admin earns none.
        $this->desk($admin, $colours[2], 'correct', ['value' => 'Grey', 'reason' => 'New batch.']);
        $this->assertSame(1, UserBadge::query()->where('badge', 'family_complete')->count());
        $this->assertSame([], $this->badges($admin));
    }

    public function test_published_counts_facts_with_the_persons_name_in_the_public_copy(): void
    {
        Queue::fake([WithdrawPublicFacts::class]);
        $company = $this->company();
        [, $ranges] = $this->catalog($company);
        $this->threshold($company, 'published', 2);
        $editor = $this->member($company, ['name' => 'Pia Prepare', 'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()],
            permissions: ['K1', 'K3', 'K4']);
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $this->signedPolicy($company);
        foreach ([$ranges[0], $ranges[1]] as $fact) {
            FactDesk::decide($fact->refresh(), $editor, $company, 'approve');
            FactDesk::visibility($fact->refresh(), $editor, $company, 'public', 'On the datasheet.');
        }
        $this->assertSame(0, Badges::published($company->id, $editor->id, 2));
        $this->actingAs($editor)->get(route('points'))->assertOk()->assertSee('Published 2')->assertSee('0 of 2');

        $batch = Batches::prepare($company, $editor);
        $this->actingAs($ceo)->post(route('publish.sign', $batch->id), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('published', $batch->refresh()->status);
        $this->assertSame(2, Badges::published($company->id, $editor->id, 2));
        $this->assertSame(['published'], $this->badges($editor));
        $this->assertSame('You earned a badge: Published 2', Notice::query()->where('type', 'badge')->where('user_id', $editor->id)->sole()->title);
        $this->assertSame([], $this->badges($ceo), 'the signer\'s name is on none of them');
    }

    public function test_thresholds_and_the_ranking_switch_are_settings_for_ceos_and_logged(): void
    {
        $company = $this->company();
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $this->assertSame(['family_complete' => 10, 'conflict_solver' => 25, 'gap_hunter' => 10, 'helper' => 20, 'published' => 100], Badges::thresholds($company));
        $this->assertFalse(Badges::ranking($company), 'off by default');

        $form = ['family_complete' => 10, 'conflict_solver' => 25, 'gap_hunter' => 10, 'helper' => 20, 'published' => 100];
        $this->actingAs($ena)->put(route('points.badges'), $form + ['ranking' => '1'])->assertNotFound();
        $this->actingAs($ceo)->get(route('points'))->assertOk()->assertSee('Badges and ranking')->assertSee('name="ranking"', false)
            ->assertDontSee('name="ranking" value="1" checked', false);
        $this->put(route('points.badges'), ['published' => 0] + $form)->assertSessionHasErrors(['published' => 'Give Published N a whole number from 1 to 1,000.']);
        $this->put(route('points.badges'), ['helper' => '2.5'] + $form)->assertSessionHasErrors('helper');
        $this->put(route('points.badges'), ['helper' => ['9']] + $form)->assertSessionHasErrors('helper');
        $this->put(route('points.badges'), $form)->assertSessionHas('status', 'Nothing changed.');
        $this->assertSame(0, ActivityEntry::query()->where('action', 'rewards.badges_updated')->count());

        $this->put(route('points.badges'), ['published' => 50, 'ranking' => '1'] + $form)->assertRedirect(route('points').'#badge-settings');
        $this->assertSame(50, Badges::thresholds($company)['published']);
        $this->assertTrue(Badges::ranking($company));
        $entry = ActivityEntry::query()->where('action', 'rewards.badges_updated')->sole();
        $this->assertSame([['published' => 100, 'ranking' => false], ['published' => 50, 'ranking' => true], $ceo->id],
            [$entry->before, $entry->after, (int) $entry->user_id]);
        $this->get(route('activity'))->assertOk()->assertSee('changed the badge thresholds or the ranking switch')->assertSee('Ranking of people shown to everyone');

        // Unticked: the ranking goes off again.
        $this->put(route('points.badges'), ['published' => 50] + $form)->assertRedirect();
        $this->assertFalse(Badges::ranking($company));
    }

    public function test_points_by_department_for_everyone_by_person_for_managers_and_the_ranking_only_when_on(): void
    {
        $company = $this->company();
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $eli = $this->member($company, ['name' => 'Eli Engineer'], department: 'Site Engineer');
        $sam = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');
        $zoe = $this->member($company, ['name' => 'Zoe Zero'], department: 'Sales');
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $line = fn (User $u, int $points, ?string $at = null) => PointsLine::query()->create(['tenant_id' => $company->id, 'user_id' => $u->id,
            'rule' => 'correction', 'points' => $points, 'activity_id' => 1, 'created_at' => $at ?? now()]);
        $line($ena, 10);
        $line($eli, 10);
        $line($sam, 15);
        $line($sam, 8, now()->subMonths(2)->toDateTimeString());
        UserBadge::query()->create(['tenant_id' => $company->id, 'user_id' => $sam->id, 'badge' => 'helper', 'earned_at' => now()]);
        // Another company's points never show here.
        $other = $this->company('Other Co');
        $stranger = $this->member($other, ['name' => 'Stranger Danger'], department: 'Sales');
        PointsLine::query()->create(['tenant_id' => $other->id, 'user_id' => $stranger->id, 'rule' => 'correction', 'points' => 99, 'activity_id' => 1, 'created_at' => now()]);

        // A member: department totals, not the people, no ranking while it is off.
        $this->actingAs($zoe)->get(route('points'))->assertOk()
            ->assertSee('Points by department')->assertSeeInOrder(['Site Engineer', '20', 'Sales', '15', '23'])
            ->assertDontSee('By person')->assertDontSee('Ranking this month')->assertDontSee('Ena Engineer')->assertDontSee('Stranger')
            ->assertSee('My badges');

        // The CEO: by person too, in order of department and name, with badges; the team totals on the overview.
        $this->actingAs($ceo)->get(route('points'))->assertOk()->assertSee('By person')
            ->assertSeeInOrder(['Sam Sales', 'Helper', 'Zoe Zero', 'None yet', 'Eli Engineer', 'Ena Engineer'])->assertDontSee('Stranger')
            ->assertDontSee('My badges');
        $this->get('/')->assertOk()->assertSee('Points this month')->assertSeeInOrder(['Site Engineer', '20', 'Sales', '15'])
            ->assertSee('35 points this month, 1 badge earned in all');

        // Ranking on: everyone sees people with points this month, equal points share a place, nobody with none.
        PointsRule::query()->create(['tenant_id' => $company->id, 'rule' => Badges::RANKING, 'value' => 1]);
        $this->actingAs($zoe)->get(route('points'))->assertOk()->assertSee('Ranking this month')
            ->assertSeeInOrder(['1.</span> Sam Sales', '15 points', '2.</span> Eli Engineer', '10 points', '2.</span> Ena Engineer', '10 points'], false)
            ->assertDontSee('ranking-place">4.', false)->assertDontSee('By person');
    }

    public function test_profile_person_page_and_points_page_show_badges_with_the_next_within_reach(): void
    {
        $company = $this->company();
        [, $ranges] = $this->catalog($company);
        $this->threshold($company, 'conflict_solver', 3);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $admin = User::factory()->superAdmin()->create();
        $this->desk($ena, $ranges[0]);
        $this->desk($ena, $ranges[1]);
        UserBadge::query()->create(['tenant_id' => $company->id, 'user_id' => $ena->id, 'badge' => 'first_session', 'earned_at' => now()]);

        $this->actingAs($ena)->get(route('profile'))->assertOk()->assertSee('My points and badges')->assertSee('1 of 6')
            ->assertSeeInOrder(['First session', 'Earned', 'Conflict solver', 'Next within reach', '2 of 3'])
            ->assertDontSee('Gap hunter');
        $this->get(route('points'))->assertOk()->assertSeeInOrder(['My badges', 'First session', 'Family complete', 'Conflict solver', '2 of 3', 'Gap hunter', '0 of 10', 'Helper', 'Published 100']);

        // The CEO on Ena's page and on Points for Ena; a member never on someone else's.
        $membership = $this->membershipOf($ena, $company);
        $this->actingAs($ceo)->get(route('people.show', $membership->id))->assertOk()->assertSee('Points and badges')
            ->assertSee('20')->assertSee('Next within reach')->assertSee(route('points', ['person' => $ena->id]), false);
        $this->get(route('points', ['person' => $ena->id]))->assertOk()->assertSee('Badges of Ena Engineer')->assertDontSee('Points by department');
        $this->actingAs($admin)->get(route('profile'))->assertOk()->assertDontSee('My points and badges');
    }

    public function test_the_points_page_and_overview_keep_a_fixed_number_of_queries(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $add = function (int $n) use ($company) {
            foreach (range(1, $n) as $i) {
                $user = $this->member($company, ['name' => 'Person '.uniqid()], department: $i % 2 ? 'Sales' : 'Site Engineer');
                PointsLine::query()->create(['tenant_id' => $company->id, 'user_id' => $user->id, 'rule' => 'approval', 'points' => 1, 'activity_id' => 1, 'created_at' => now()]);
                UserBadge::query()->create(['tenant_id' => $company->id, 'user_id' => $user->id, 'badge' => 'first_session', 'earned_at' => now()]);
            }
        };
        $count = function (string $url) use ($ceo) {
            $this->actingAs($ceo);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $add(2);
        $count(route('points')); // the first request of a test warms what every request then reuses
        [$points, $dashboard] = [$count(route('points')), $count('/')];
        $add(12);
        $this->assertSame($points, $count(route('points')));
        $this->assertSame($dashboard, $count('/'));
    }
}
