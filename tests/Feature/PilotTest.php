<?php

namespace Tests\Feature;

use App\Models\ActivityEntry;
use App\Models\AiConsent;
use App\Models\AiProvider;
use App\Models\AiRoute;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Fact;
use App\Models\Pilot;
use App\Models\Review as Decision;
use App\Models\ReviewSession;
use App\Models\Tenant;
use App\Models\User;
use App\Pilot\Pilots;
use App\Pilot\Readiness;
use App\Pilot\Results;
use App\Pilot\Targets;
use App\Tenancy\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * The pilot (S12 part 1; docs/PILOT.md): who opens it, planning and its
 * checks, the results counted from the review tables against the targets,
 * the readiness list, changing, ending and cancelling, the company calendar,
 * tenant isolation, escaping and a fixed number of queries.
 */
class PilotTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    private int $cards = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        config(['brainbank.timezone' => 'America/Toronto']);
        // Monday 16 Nov 2026, 15:00 in Toronto.
        $this->travelTo(CarbonImmutable::parse('2026-11-16 20:00:00', 'UTC'));
    }

    /** @return array{0: Tenant, 1: CatalogFamily, 2: User, 3: User, 4: User} company, family, CEO, Ena (R1, T2), Sam (R1, T2) */
    private function setUpCompany(string $name = 'Acme Sensors'): array
    {
        $company = $this->company($name);
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']], 'tags-'.$company->id);
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $ena = $this->member($company, ['name' => 'Ena Engineer', 'last_sign_in_at' => now()], permissions: ['R1', 'R3', 'T2']);
        $sam = $this->member($company, ['name' => 'Sam Sales', 'last_sign_in_at' => now()], permissions: ['R1', 'R3', 'T2']);

        return [$company, $family, $ceo, $ena, $sam];
    }

    /** A pilot saved directly, from $start for $days days. */
    private function pilot(Tenant $company, CatalogFamily $family, User $by, array $people, string $start = '2026-11-09', int $days = 14, array $targets = []): Pilot
    {
        $pilot = Pilot::query()->create(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'starts_on' => $start,
            'ends_on' => CarbonImmutable::parse($start)->addDays($days - 1)->toDateString(), 'timezone' => 'America/Toronto',
            'targets' => $targets + Targets::defaults(), 'created_by' => $by->id]);
        foreach ($people as $person) {
            DB::table('pilot_people')->insert(['tenant_id' => $company->id, 'pilot_id' => $pilot->id, 'user_id' => $person->id, 'created_at' => now()]);
        }

        return $pilot->refresh();
    }

    /**
     * Decisions of $user on cards of $family, at $at (UTC), each [action, seconds, fast, undone], in one session.
     *
     * @param  list<array{0: string, 1: int, 2?: bool, 3?: bool}>  $decisions
     */
    private function decided(CatalogFamily $family, User $user, string $at, array $decisions): void
    {
        $session = ReviewSession::query()->create(['tenant_id' => $family->tenant_id, 'user_id' => $user->id, 'status' => 'ended',
            'started_at' => $at, 'last_at' => $at, 'ended_at' => $at, 'decided' => count($decisions), 'seconds' => 0]);
        foreach ($decisions as $d) {
            $card = $this->draftCard($family, 'T2', 'Card '.(++$this->cards), ['status' => 'done']);
            Decision::query()->create(['tenant_id' => $family->tenant_id, 'review_session_id' => $session->id, 'card_id' => $card->id,
                'user_id' => $user->id, 'action' => $d[0], 'reach' => 'topic', 'seconds' => $d[1], 'fast' => $d[2] ?? false,
                'created_at' => $at, 'undone_at' => ($d[3] ?? false) ? $at : null]);
        }
    }

    private function fact(Tenant $company, int $site, string $key, string $status, string $agreement = 'single'): Fact
    {
        return Fact::query()->forceCreate(['tenant_id' => $company->id, 'site_id' => $site, 'fact_key' => hash('sha256', $site.$key),
            'kind' => 'spec', 'attribute_key' => $key, 'attribute' => ucfirst($key), 'value' => '1', 'agreement' => $agreement,
            'basis' => 'only', 'sources' => 1, 'status' => $status, 'signature' => str_repeat('c', 64)]);
    }

    private function valid(CatalogFamily $family, array $people, array $over = []): array
    {
        return $over + ['family' => $family->id, 'people' => array_map(fn (User $u) => $u->id, $people), 'starts_on' => '2026-11-23',
            'days' => 14, 'targets' => Targets::defaults(), 'note' => 'Can sales check tag specifications in ten minutes a week?'];
    }

    // Who opens it

    public function test_only_the_companys_ceos_and_the_super_admin_inside_it_open_the_pilot(): void
    {
        [$company, $family, $ceo, $ena] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena]);
        [$other, , $otherCeo] = $this->setUpCompany('Other Co');

        foreach (['/pilot', '/pilot/new', '/pilot/'.$pilot->id, '/pilot/'.$pilot->id.'/edit'] as $url) {
            $this->actingAs($ena)->get($url)->assertNotFound();
        }
        $this->actingAs($ena)->post('/pilot', $this->valid($family, [$ena]))->assertNotFound();
        $this->actingAs($ena)->post('/pilot/'.$pilot->id.'/end')->assertNotFound();
        $this->actingAs($ena)->get('/')->assertDontSee('href="'.route('pilot').'"', false);

        // Another company's CEO: their own screen opens, this company's pilot is not found.
        $this->actingAs($otherCeo)->get('/pilot')->assertOk()->assertDontSee($pilot->title());
        $this->actingAs($otherCeo)->get('/pilot/'.$pilot->id)->assertNotFound();
        $this->actingAs($otherCeo)->put('/pilot/'.$pilot->id, $this->valid($family, [$ena]))->assertNotFound();
        $this->actingAs($otherCeo)->post('/pilot/'.$pilot->id.'/end')->assertNotFound();

        $this->actingAs($ceo)->get('/')->assertSee('href="'.route('pilot').'"', false);
        $this->actingAs($ceo)->get('/pilot')->assertOk()->assertSee($pilot->title())->assertSee('Running');
        $this->actingAs($ceo)->get('/pilot/'.$pilot->id)->assertOk()->assertSee('Targets');

        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->get('/pilot/'.$pilot->id)->assertOk();
        // On the platform, outside a company: not found.
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => null])->get('/pilot')->assertNotFound();
    }

    // Planning

    public function test_a_ceo_plans_a_pilot_and_the_log_says_who_what_and_when(): void
    {
        [$company, $family, $ceo, $ena, $sam] = $this->setUpCompany();
        $this->actingAs($ceo)->get('/pilot')->assertOk()->assertSee('No pilot yet')->assertSee('Plan a pilot');
        $this->actingAs($ceo)->get('/pilot/new')->assertOk()->assertSee('Ena Engineer')->assertSee('Sam Sales')
            ->assertSee('value="2026-11-16"', false)->assertDontSee('Cleo Ceo</label>', false);

        $targets = ['seconds_card' => 45] + Targets::defaults();
        $response = $this->actingAs($ceo)->post('/pilot', $this->valid($family, [$sam, $ena], ['targets' => $targets]));
        $pilot = Pilot::query()->sole();
        $response->assertRedirect('/pilot/'.$pilot->id)->assertSessionHasNoErrors();

        $this->assertSame([$company->id, $family->id, '2026-11-23', '2026-12-06', 'America/Toronto', 45, $ceo->id],
            [$pilot->tenant_id, $pilot->catalog_family_id, $pilot->starts_on->toDateString(), $pilot->ends_on->toDateString(), $pilot->timezone, $pilot->targets['seconds_card'], $pilot->created_by]);
        $this->assertEqualsCanonicalizing([$ena->id, $sam->id], $pilot->people()->pluck('users.id')->all());
        $this->assertSame('planned', $pilot->state());

        $entry = ActivityEntry::query()->where('action', 'pilot.planned')->sole();
        $this->assertSame([$company->id, $ceo->id, 'pilot', $pilot->id], [$entry->tenant_id, $entry->user_id, $entry->subject_type, $entry->subject_id]);
        $this->assertSame('Ena Engineer, Sam Sales', $entry->after['people']);
        $this->assertSame(['2026-11-23', '2026-12-06', 'Written'], [$entry->after['from'], $entry->after['to'], $entry->after['aim']]);
        $this->assertStringContainsString('Time on a card, the middle value: At most 45 seconds', $entry->after['targets']);
        $this->actingAs($ceo)->get('/activity?area=pilot')->assertOk()->assertSee('planned a pilot')->assertSee('First day');

        $this->actingAs($ceo)->get('/pilot/'.$pilot->id)->assertOk()->assertSee('Planned')->assertSee('Starts Monday 23 Nov 2026')
            ->assertSee('Before the first day')->assertSee('Can sales check tag specifications');
    }

    public function test_planning_refuses_what_does_not_belong_to_the_company_or_fit_the_rules(): void
    {
        [$company, $family, $ceo, $ena, $sam] = $this->setUpCompany();
        [$other, $otherFamily, , $olga] = $this->setUpCompany('Other Co');
        $viewer = $this->member($company, ['name' => 'Vic Viewer'], permissions: ['T2']);
        $gone = $this->member($company, ['name' => 'Gil Gone'], permissions: ['R1', 'T2']);
        $this->membershipOf($gone, $company)->update(['status' => 'disabled']);
        $many = collect(range(1, 6))->map(fn ($i) => $this->member($company, ['name' => "Rev {$i}"], permissions: ['R1', 'T2']))->all();

        $cases = [
            'family' => [$this->valid($otherFamily, [$ena]), ['family' => 'Choose one of the company\'s families.']],
            'other company' => [$this->valid($family, [$olga]), ['people' => 'Choose people who are active members of the company and may review cards.']],
            'no R1' => [$this->valid($family, [$viewer]), ['people' => 'Choose people who are active members of the company and may review cards.']],
            'disabled' => [$this->valid($family, [$gone]), ['people' => 'Choose people who are active members of the company and may review cards.']],
            'nobody' => [$this->valid($family, [], ['people' => []]), ['people' => 'Choose one to 5 people.']],
            'six' => [$this->valid($family, $many), ['people' => 'Choose one to 5 people.']],
            'past' => [$this->valid($family, [$ena], ['starts_on' => '2026-11-15']), ['starts_on' => 'Choose a first day from today to 14 Feb 2027.']],
            'far' => [$this->valid($family, [$ena], ['starts_on' => '2027-02-15']), ['starts_on' => 'Choose a first day from today to 14 Feb 2027.']],
            'not a date' => [$this->valid($family, [$ena], ['starts_on' => '23/11/2026']), ['starts_on' => 'Enter the first day as a date.']],
            'short' => [$this->valid($family, [$ena], ['days' => 6]), ['days' => 'Enter a length of 7 to 42 days.']],
            'long' => [$this->valid($family, [$ena], ['days' => 43]), ['days' => 'Enter a length of 7 to 42 days.']],
            'target' => [$this->valid($family, [$ena], ['targets' => ['accuracy' => 101] + Targets::defaults()]),
                ['targets.accuracy' => 'Cards right as the pipeline gave them: enter a whole number from 50 to 100.']],
            'note' => [$this->valid($family, [$ena], ['note' => str_repeat('a', 501)]), ['note' => 'Keep the note to 500 characters.']],
        ];
        foreach ($cases as $why => [$input, $errors]) {
            $this->actingAs($ceo)->from('/pilot/new')->post('/pilot', $input)->assertRedirect('/pilot/new')->assertSessionHasErrors($errors);
            $this->assertSame(0, Pilot::query()->count(), $why);
        }

        // Today is a valid first day; then the company has an open pilot and no second one is planned.
        $this->actingAs($ceo)->post('/pilot', $this->valid($family, [$ena], ['starts_on' => '2026-11-16']))->assertSessionHasNoErrors();
        $pilot = Pilot::query()->sole();
        $this->assertSame('running', $pilot->state());
        $this->actingAs($ceo)->from('/pilot/new')->post('/pilot', $this->valid($family, [$sam]))
            ->assertSessionHasErrors(['family' => 'This company already has a planned or running pilot. End or cancel it first.']);
        $this->actingAs($ceo)->get('/pilot/new')->assertRedirect('/pilot/'.$pilot->id);
        $this->actingAs($ceo)->get('/pilot')->assertSee('A pilot is running')->assertDontSee('href="'.route('pilot.create').'"', false);
        // Another company plans its own at the same time.
        $this->assertSame(1, Pilot::query()->count());
        $this->assertNull(Pilots::open($other));
    }

    // Results

    public function test_results_count_only_the_pilots_people_on_its_family_during_its_days(): void
    {
        [$company, $family, $ceo, $ena, $sam] = $this->setUpCompany();
        $kim = $this->member($company, ['name' => 'Kim Outside'], permissions: ['R1', 'T2']);
        $readers = $this->family($company, [20 => ['Reader', 'RD-1']], 'readers');
        // Mon 9 Nov to Sun 22 Nov (Toronto); today is day 8.
        $pilot = $this->pilot($company, $family, $ceo, [$ena, $sam]);

        // Week 1 (Toronto 9 to 15 Nov): Ena 3 approvals (one fast), a correction, a not true, a skip and an undone approval.
        $this->decided($family, $ena, '2026-11-10 15:00:00', [['approve', 40], ['approve', 50], ['approve', 2, true], ['correct', 90], ['reject', 70],
            ['skip', 30], ['approve', 20, false, true]]);
        // Sam in week 1 and week 2.
        $this->decided($family, $sam, '2026-11-12 15:00:00', [['approve', 60], ['internal', 30]]);
        $this->decided($family, $sam, '2026-11-16 14:00:00', [['forward', 120]]);
        // Not counted: before the first day in Toronto (04:00 UTC on 9 Nov is 23:00 on 8 Nov), another family, someone outside the pilot.
        $this->decided($family, $ena, '2026-11-09 04:00:00', [['approve', 600]]);
        $this->decided($readers, $ena, '2026-11-10 15:00:00', [['approve', 600]]);
        $this->decided($family, $kim, '2026-11-10 15:00:00', [['approve', 600]]);
        // Another company's work never counts.
        [$other, $otherFamily, , $olga] = $this->setUpCompany('Other Co');
        $this->decided($otherFamily, $olga, '2026-11-10 15:00:00', [['approve', 600]]);

        $r = Results::for($pilot);
        $this->assertSame(['running', 8, 1], [$r['state'], $r['day'], $r['full_weeks']]);
        [$enaRow, $samRow] = $r['people'];
        $this->assertSame(['Ena Engineer', 1, 5, 5, 3, 1, 1, 1, 1], [$enaRow['name'], $enaRow['sessions'], $enaRow['minutes'], $enaRow['decided'],
            $enaRow['approved'], $enaRow['fast'], $enaRow['corrected'], $enaRow['rejected'], $enaRow['skipped']]);
        // Ena's cards decided: 2, 40, 50, 70, 90 seconds. Minutes: 302 seconds with the skip and the undone card.
        $this->assertSame(50, $enaRow['median']);
        $this->assertSame([1 => 5, 2 => 0], $enaRow['week_minutes']);
        $this->assertSame(['Sam Sales', 2, 4, 3, 1, 1], [$samRow['name'], $samRow['sessions'], $samRow['minutes'], $samRow['decided'], $samRow['internal'], $samRow['forwarded']]);
        $this->assertSame([1 => 2, 2 => 2], $samRow['week_minutes']);
        $this->assertSame([8, 4, 1, 3], [$r['totals']['decided'], $r['totals']['approved'], $r['totals']['fast'], $r['totals']['sessions']]);
        $this->assertSame([['week' => 1, 'minutes' => 7, 'decided' => 7, 'people' => 2], ['week' => 2, 'minutes' => 2, 'decided' => 1, 'people' => 1]], $r['weeks']);

        // Minutes a week: Sam gave 2 minutes in week 1, so the target is missed and cannot be made up.
        $this->assertSame(['missed', 2.0], [$r['targets']['minutes_week']['verdict'], $r['targets']['minutes_week']['measured']]);
        // Fewer than 20 decisions: the rates are not judged yet.
        foreach (['seconds_card', 'fast_share', 'accuracy'] as $key) {
            $this->assertSame('few', $r['targets'][$key]['verdict'], $key);
        }
        // Right as given: 4 approved of 4 approved, 1 corrected and 1 not true.
        $this->assertSame([66.7, 6], [$r['targets']['accuracy']['measured'], $r['targets']['accuracy']['sample']]);
        // 1 of 4 approvals in under 3 seconds; the middle of 2, 30, 40, 50, 60, 70, 90 and 120 seconds.
        $this->assertSame([25.0, 55], [$r['targets']['fast_share']['measured'], $r['targets']['seconds_card']['measured']]);

        $page = $this->actingAs($ceo)->get('/pilot/'.$pilot->id)->assertOk();
        $page->assertSee('Day 8 of 14')->assertSee('By person')->assertSee('Week 2')->assertSee('<strong>1 of 7 targets met</strong>, 1 missed.', false)
            ->assertSee('Too few to judge')->assertDontSee('Kim Outside');
    }

    public function test_each_target_is_met_open_or_missed_once_enough_is_counted(): void
    {
        [$company, $family, $ceo, $ena] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena]);
        // 24 decisions in week 1 (12 minutes): 20 approvals in 30 s, one in 2 s (fast), 2 corrected, 1 not true.
        $this->decided($family, $ena, '2026-11-11 15:00:00', array_merge(array_fill(0, 20, ['approve', 30]), [['approve', 2, true], ['correct', 40], ['correct', 40], ['reject', 40]]));
        // The family: 10 facts not rejected (7 checked), 2 conflicts (1 settled), 1 rejected fact with a conflict (settled).
        foreach (range(1, 7) as $i) {
            $this->fact($company, 10, "checked {$i}", $i % 2 ? 'approved' : 'corrected');
        }
        $this->fact($company, 10, 'open one', 'draft');
        $this->fact($company, 10, 'open two', 'draft');
        $this->fact($company, 11, 'open conflict', 'draft', 'conflict');
        $this->fact($company, 11, 'settled conflict', 'approved', 'conflict');
        $this->fact($company, 11, 'rejected conflict', 'rejected', 'conflict');
        // Products of another family never count.
        $readers = $this->family($company, [20 => ['Reader', 'RD-1']], 'readers');
        $this->fact($company, 20, 'reader fact', 'draft', 'conflict');
        // Test questions: 6 rated during the pilot by Ena (5 right), 1 not rated, 1 asked before the pilot.
        foreach (['right', 'right', 'right', 'right', 'right', 'wrong', null] as $i => $rating) {
            DB::table('test_cases')->insert(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'question' => "Question {$i}?",
                'asked_by' => $ena->id, 'rating' => $rating, 'created_at' => '2026-11-12 15:00:00', 'updated_at' => '2026-11-12 15:00:00']);
        }
        DB::table('test_cases')->insert(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'question' => 'Before?',
            'asked_by' => $ena->id, 'rating' => 'wrong', 'created_at' => '2026-11-01 15:00:00', 'updated_at' => '2026-11-01 15:00:00']);

        $r = Results::for($pilot);
        $verdicts = array_map(fn (array $t) => $t['verdict'], $r['targets']);
        $this->assertSame([
            'minutes_week' => 'met',     // 12 minutes in the only full week
            'seconds_card' => 'met',     // middle value 30 s
            'fast_share' => 'met',       // 1 of 21 approvals: 4.8%
            'accuracy' => 'met',         // 21 of 24: 87.5%
            'coverage' => 'open',        // 8 of the 11 not rejected: 72.7%, still running
            'conflicts' => 'open',       // 2 of 3: 66.7%
            'test_right' => 'met',       // 5 of 6: 83.3%
        ], $verdicts);
        $this->assertSame([12.0, 30.0, 4.8, 87.5, 72.7, 66.7, 83.3], array_map(fn (array $t) => (float) $t['measured'], array_values($r['targets'])));
        $this->assertSame(['asked' => 7, 'rated' => 6, 'right' => 5], $r['tests']);
        $this->assertSame([2, 11, 8, 3, 2], [$r['family']['products'], $r['family']['facts'], $r['family']['checked'], $r['family']['conflicts'], $r['family']['settled']]);
        $this->assertSame(['met' => 5, 'missed' => 0, 'total' => 7], $r['summary']);

        // After the last day the open ones are missed; a stricter target saved on the pilot is what counts.
        $this->travelTo(CarbonImmutable::parse('2026-11-23 06:00:00', 'UTC'));
        $pilot->update(['targets' => ['seconds_card' => 20] + $pilot->targets]);
        $r = Results::for($pilot->refresh());
        $this->assertSame(['ended', 14, 2], [$r['state'], $r['day'], $r['full_weeks']]);
        $this->assertSame(['missed', 'missed', 'missed', 'missed'], [$r['targets']['seconds_card']['verdict'], $r['targets']['coverage']['verdict'],
            $r['targets']['conflicts']['verdict'], $r['targets']['minutes_week']['verdict']]); // week 2: no minutes
        $this->actingAs($ceo)->get('/pilot/'.$pilot->id)->assertOk()->assertSee('Ended on 22 Nov 2026')->assertSee('Final: counted up to the end')
            ->assertDontSee('Before the first day')->assertDontSee('href="'.route('pilot.edit', $pilot->id).'"', false);
    }

    public function test_a_family_without_conflicts_meets_that_target_and_a_planned_pilot_judges_nothing(): void
    {
        [$company, $family, $ceo, $ena] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena], '2026-11-20');
        $this->fact($company, 10, 'checked', 'approved');
        $this->decided($family, $ena, '2026-11-16 15:00:00', [['approve', 30]]);

        $r = Results::for($pilot);
        $this->assertSame('planned', $r['state']);
        $this->assertSame([], array_values(array_filter($r['targets'], fn ($t) => $t['verdict'] !== 'waiting')));
        $this->assertSame(0, $r['totals']['decided']);

        $this->travelTo(CarbonImmutable::parse('2026-11-21 15:00:00', 'UTC'));
        $r = Results::for($pilot);
        $this->assertSame(['running', 'met', 'waiting', 'met'], [$r['state'], $r['targets']['conflicts']['verdict'], $r['targets']['minutes_week']['verdict'], $r['targets']['coverage']['verdict']]);
        $this->actingAs($ceo)->get('/pilot/'.$pilot->id)->assertSee('No conflict in this family')->assertSee('After the first week');
    }

    // The company calendar

    public function test_a_pilot_starts_and_ends_on_the_companys_calendar_days(): void
    {
        [$company, $family, $ceo, $ena] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena], '2026-11-17', 7);
        // 03:00 UTC on 17 Nov is 22:00 on 16 Nov in Toronto.
        $this->assertSame('planned', $pilot->state(CarbonImmutable::parse('2026-11-17 03:00:00', 'UTC')));
        $this->assertSame('running', $pilot->state(CarbonImmutable::parse('2026-11-17 05:30:00', 'UTC')));
        $this->assertSame('running', $pilot->state(CarbonImmutable::parse('2026-11-24 04:30:00', 'UTC'))); // 23:30 on 23 Nov
        $this->assertSame('ended', $pilot->state(CarbonImmutable::parse('2026-11-24 05:30:00', 'UTC')));
        [$from, $to] = $pilot->window();
        $this->assertSame(['2026-11-17 05:00:00', '2026-11-24 05:00:00'], [$from->toDateTimeString(), $to->toDateTimeString()]);
    }

    // Readiness

    public function test_the_readiness_list_says_what_is_missing_and_where_it_is_fixed(): void
    {
        [$company, $family, $ceo, $ena] = $this->setUpCompany();
        $newcomer = $this->member($company, ['name' => 'Nia New', 'last_sign_in_at' => null], permissions: ['R1', 'T4']);
        // T5 is held only by someone outside the pilot, so its cards wait for her.
        $this->member($company, ['name' => 'Tess Topic'], permissions: ['R1', 'T5']);
        $pilot = $this->pilot($company, $family, $ceo, [$ena, $newcomer], '2026-11-20');
        $this->draftCard($family, 'T2', 'Waiting T2');
        $this->draftCard($family, 'T5', 'Waiting T5 one');
        $this->draftCard($family, 'T5', 'Waiting T5 two');
        $this->draftCard($family, 'T5', 'Given to Ceo', ['assignee_id' => $ceo->id]);

        $items = collect(Readiness::for($pilot, $company))->keyBy('key');
        $this->assertSame(['products' => true, 'facts' => false, 'cards' => true, 'review' => true, 'signed_in' => false, 'topics' => false, 'ai' => false],
            $items->map(fn ($i) => $i['ok'])->all());
        $this->assertSame('Nia New: not signed in yet. An invitation may still be waiting.', $items['signed_in']['detail']);
        $this->assertSame('2 waiting cards in T5, which nobody in the pilot holds. Add the topic on People, or give the cards to someone in the Queue.', $items['topics']['detail']);
        $this->assertSame('"Restate a correction", "Split added text", "Answer a test question": no model this company may use. The Super Admin routes them under AI > Task routing.', $items['ai']['detail']);
        $this->assertSame('4 cards in the family\'s queue.', $items['cards']['detail']);

        // A member who loses R1 shows up here; then everything is put in place.
        $this->membershipOf($newcomer, $company)->update(['permissions' => ['T4']]);
        $this->assertStringStartsWith('Nia New: not an active member who may review cards', collect(Readiness::for($pilot, $company))->firstWhere('key', 'review')['detail']);
        $this->membershipOf($newcomer, $company)->update(['permissions' => ['R1', 'T5']]);
        $newcomer->forceFill(['last_sign_in_at' => now()])->save();
        $this->fact($company, 10, 'read range', 'draft');
        $provider = new AiProvider(['name' => 'Inside', 'kind' => 'openai_compatible', 'base_url' => 'https://ai.example', 'internal_knowledge' => true,
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => '', 'json_mode' => 'json_object', 'timeout' => 60]]);
        $provider->setKey('sk-pilot-0000000000000000000000');
        $provider->save();
        $model = $provider->models()->create(['model' => 'inside-1', 'label' => 'Inside One', 'input_price' => 1, 'output_price' => 2,
            'max_output_tokens' => 4000, 'effort' => ['light' => '', 'standard' => '', 'deep' => '', 'maximum' => '']]);
        foreach (Readiness::TASKS as $task) {
            AiRoute::query()->updateOrCreate(['task' => $task], ['ai_model_id' => $model->id, 'effort' => 'light']);
        }
        // Routed, but the company has not allowed the provider its internal knowledge yet.
        $this->assertFalse(collect(Readiness::for($pilot, $company))->firstWhere('key', 'ai')['ok']);
        AiConsent::query()->create(['tenant_id' => $company->id, 'ai_provider_id' => $provider->id]);

        $this->assertSame([], collect(Readiness::for($pilot, $company))->where('ok', false)->pluck('key')->all());
        $this->actingAs($ceo)->get('/pilot/'.$pilot->id)->assertSee('Everything is in place.');
    }

    // Changing, ending and cancelling

    public function test_an_open_pilot_changes_with_its_first_day_kept_once_it_started(): void
    {
        [$company, $family, $ceo, $ena, $sam] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena]);
        $this->actingAs($ceo)->get('/pilot/'.$pilot->id.'/edit')->assertOk()->assertSee('The pilot has started, so its first day stays.')->assertSee('checked', false);

        // Running: the first day stays whatever is sent; people and length change, logged before and after.
        $this->actingAs($ceo)->put('/pilot/'.$pilot->id, ['people' => [$ena->id, $sam->id], 'starts_on' => '2026-11-20', 'days' => 21,
            'targets' => Targets::defaults(), 'note' => ''])->assertRedirect('/pilot/'.$pilot->id)->assertSessionHas('status', 'Pilot changed.');
        $pilot->refresh();
        $this->assertSame(['2026-11-09', '2026-11-29', 2], [$pilot->starts_on->toDateString(), $pilot->ends_on->toDateString(), $pilot->people()->count()]);
        $entry = ActivityEntry::query()->where('action', 'pilot.changed')->sole();
        $this->assertSame(['to' => '2026-11-22', 'people' => 'Ena Engineer'], $entry->before);
        $this->assertSame(['to' => '2026-11-29', 'people' => 'Ena Engineer, Sam Sales'], $entry->after);

        // The same values again: nothing changed, nothing logged.
        $this->actingAs($ceo)->put('/pilot/'.$pilot->id, ['people' => [$sam->id, $ena->id], 'days' => 21, 'targets' => Targets::defaults()])
            ->assertSessionHas('status', 'Nothing changed.');
        $this->assertSame(1, ActivityEntry::query()->where('action', 'pilot.changed')->count());

        // The last day cannot move before today (day 8).
        $this->actingAs($ceo)->from('/pilot/'.$pilot->id.'/edit')->put('/pilot/'.$pilot->id, ['people' => [$ena->id], 'days' => 7, 'targets' => Targets::defaults()])
            ->assertSessionHasErrors(['days' => 'The last day cannot be before today. To stop the pilot now, use End the pilot now.']);

        // Planned: the first day moves.
        $planned = $this->pilot($company, $family, $ceo, [$sam], '2026-12-01');
        $pilot->forceFill(['ended_at' => now()])->save();
        $this->actingAs($ceo)->put('/pilot/'.$planned->id, ['people' => [$sam->id], 'starts_on' => '2026-12-07', 'days' => 14, 'targets' => Targets::defaults()])
            ->assertSessionHasNoErrors();
        $this->assertSame(['2026-12-07', '2026-12-20'], [$planned->refresh()->starts_on->toDateString(), $planned->ends_on->toDateString()]);
        $this->actingAs($ceo)->put('/pilot/'.$planned->id, ['people' => [$sam->id], 'starts_on' => '2026-11-01', 'days' => 14, 'targets' => Targets::defaults()])
            ->assertSessionHasErrors('starts_on');

        // An ended pilot is no longer changed.
        $this->actingAs($ceo)->get('/pilot/'.$pilot->id.'/edit')->assertRedirect('/pilot/'.$pilot->id);
        $this->actingAs($ceo)->put('/pilot/'.$pilot->id, ['people' => [$ena->id], 'days' => 21, 'targets' => Targets::defaults()])
            ->assertSessionHasErrors(['days' => 'This pilot has ended, so it can no longer be changed.']);
    }

    public function test_a_running_pilot_ends_early_and_a_planned_one_is_cancelled(): void
    {
        [$company, $family, $ceo, $ena] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena]);
        $this->decided($family, $ena, '2026-11-16 15:00:00', [['approve', 30]]);

        $this->actingAs($ceo)->post('/pilot/'.$pilot->id.'/cancel')->assertSessionHasErrors(['pilot' => 'Only a pilot that has not started can be cancelled. End a running pilot instead.']);
        $this->actingAs($ceo)->post('/pilot/'.$pilot->id.'/end')->assertRedirect('/pilot/'.$pilot->id)->assertSessionHas('status');
        $pilot->refresh();
        $this->assertSame(['ended', $ceo->id], [$pilot->state(), $pilot->ended_by]);
        $this->assertSame('Early, on day 8 of 14', ActivityEntry::query()->where('action', 'pilot.ended')->sole()->after['ended']);
        // Work after the end does not count.
        $this->travel(1)->hours();
        $this->decided($family, $ena, now()->toDateTimeString(), [['approve', 30]]);
        $this->assertSame(1, Results::for($pilot)['totals']['decided']);
        $this->actingAs($ceo)->post('/pilot/'.$pilot->id.'/end')->assertSessionHasErrors('pilot');
        $this->actingAs($ceo)->get('/pilot/'.$pilot->id)->assertSee('Ended early on 16 Nov 2026');

        // With that one ended, a new one can be planned, and cancelled before it starts.
        $this->actingAs($ceo)->post('/pilot', $this->valid($family, [$ena]))->assertSessionHasNoErrors();
        $next = Pilot::query()->latest('id')->first();
        $this->actingAs($ceo)->post('/pilot/'.$next->id.'/cancel')->assertRedirect('/pilot');
        $this->assertSame(['cancelled', $ceo->id], [$next->refresh()->state(), $next->cancelled_by]);
        $this->assertSame(1, ActivityEntry::query()->where('action', 'pilot.cancelled')->count());
        $this->actingAs($ceo)->get('/pilot/'.$next->id)->assertSee('Cancelled before it started')->assertSee('nothing was measured');
        $this->actingAs($ceo)->post('/pilot/'.$next->id.'/end')->assertSessionHasErrors('pilot');
        $this->assertNull(Pilots::open($company));
    }

    // Escaping and queries

    public function test_names_and_notes_are_escaped(): void
    {
        [$company, $family, $ceo, $ena] = $this->setUpCompany();
        $family->update(['name' => '<script>alert(1)</script> Tags']);
        $ena->update(['name' => '<b>Ena</b>']);
        $pilot = $this->pilot($company, $family, $ceo, [$ena]);
        $pilot->update(['note' => '<img src=x onerror=alert(2)>']);

        $this->actingAs($ceo)->get('/pilot/'.$pilot->id)->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; Tags', false)
            ->assertDontSee('<b>Ena</b>', false)->assertDontSee('<img src=x', false);
        $this->actingAs($ceo)->get('/pilot')->assertOk()->assertDontSee('<script>alert(1)</script>', false);
        $this->actingAs($ceo)->get('/pilot/'.$pilot->id.'/edit')->assertOk()->assertDontSee('<b>Ena</b>', false);
    }

    public function test_the_results_take_the_same_number_of_queries_whatever_the_pilots_size(): void
    {
        [$company, $family, $ceo, $ena, $sam] = $this->setUpCompany();
        $small = $this->pilot($company, $family, $ceo, [$ena]);
        $this->decided($family, $ena, '2026-11-10 15:00:00', [['approve', 30]]);
        $count = function (Pilot $pilot) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Results::for($pilot->refresh());
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $few = $count($small);

        $others = collect(range(1, 3))->map(fn ($i) => $this->member($company, ['name' => "Rev {$i}"], permissions: ['R1', 'T2']));
        foreach ($others->push($sam) as $person) {
            DB::table('pilot_people')->insert(['tenant_id' => $company->id, 'pilot_id' => $small->id, 'user_id' => $person->id, 'created_at' => now()]);
            $this->decided($family, $person, '2026-11-12 15:00:00', array_fill(0, 15, ['approve', 20]));
        }
        foreach (range(1, 12) as $i) {
            $this->fact($company, 10 + $i % 2, "fact {$i}", 'approved');
        }
        $this->assertSame($few, $count($small));
        $this->assertLessThanOrEqual(10, $few);
    }
}
