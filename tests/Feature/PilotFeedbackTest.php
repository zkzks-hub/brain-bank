<?php

namespace Tests\Feature;

use App\Models\ActivityEntry;
use App\Models\CatalogFamily;
use App\Models\Notice;
use App\Models\Pilot;
use App\Models\PilotFeedback;
use App\Models\Review as Decision;
use App\Models\ReviewSession;
use App\Models\Tenant;
use App\Models\User;
use App\Pilot\Decisions;
use App\Pilot\Feedback;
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
 * The pilot, part 2 (S12; docs/PILOT.md): the bell notice when people are put
 * in a pilot, the feedback of its people (who, when, changing it, closing),
 * the go / extend / no-go decision with its reason in the log, and the
 * printable report. Tenant isolation and escaping throughout.
 */
class PilotFeedbackTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        config(['brainbank.timezone' => 'America/Toronto']);
        // Monday 16 Nov 2026, 15:00 in Toronto.
        $this->travelTo(CarbonImmutable::parse('2026-11-16 20:00:00', 'UTC'));
    }

    /** @return array{0: Tenant, 1: CatalogFamily, 2: User, 3: User, 4: User} company, family, CEO, Ena (R1), Sam (R1) */
    private function setUpCompany(string $name = 'Acme Sensors'): array
    {
        $company = $this->company($name);
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']], 'tags-'.$company->id);
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $ena = $this->member($company, ['name' => 'Ena Engineer', 'last_sign_in_at' => now()], permissions: ['R1', 'R3', 'T2']);
        $sam = $this->member($company, ['name' => 'Sam Sales', 'last_sign_in_at' => now()], permissions: ['R1', 'R3', 'T2']);

        return [$company, $family, $ceo, $ena, $sam];
    }

    /** A pilot saved directly: by default 9 to 22 Nov 2026, running on day 8. */
    private function pilot(Tenant $company, CatalogFamily $family, User $by, array $people, string $start = '2026-11-09', int $days = 14): Pilot
    {
        $pilot = Pilot::query()->create(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'starts_on' => $start,
            'ends_on' => CarbonImmutable::parse($start)->addDays($days - 1)->toDateString(), 'timezone' => 'America/Toronto',
            'targets' => Targets::defaults(), 'created_by' => $by->id]);
        foreach ($people as $person) {
            DB::table('pilot_people')->insert(['tenant_id' => $company->id, 'pilot_id' => $pilot->id, 'user_id' => $person->id, 'created_at' => now()]);
        }

        return $pilot->refresh();
    }

    /** @return array<string, string> */
    private function answers(array $over = []): array
    {
        return $over + ['phone' => 'alone', 'ease' => 'easy', 'worth' => 'yes', 'note' => 'The sources open slowly on the phone.'];
    }

    private function notices(User $user): \Illuminate\Support\Collection
    {
        return Notice::query()->where('user_id', $user->id)->where('type', 'pilot')->orderBy('id')->get();
    }

    // The bell

    public function test_people_are_told_once_when_they_are_put_in_a_pilot_and_when_it_is_cancelled(): void
    {
        [$company, $family, $ceo, $ena, $sam] = $this->setUpCompany();
        $off = $this->member($company, ['name' => 'Otto Off', 'last_sign_in_at' => now(), 'notify_off' => ['pilot']], permissions: ['R1', 'T2']);
        $plan = ['family' => $family->id, 'people' => [$ena->id, $off->id], 'starts_on' => '2026-11-23', 'days' => 14, 'targets' => Targets::defaults(), 'note' => null];

        $this->actingAs($ceo)->post('/pilot', $plan)->assertSessionHasNoErrors();
        $pilot = Pilot::query()->sole();
        $told = $this->notices($ena)->sole();
        $this->assertSame(['You are in a pilot: '.$family->name, '/pilot/'.$pilot->id.'/feedback', $company->id],
            [$told->title, $told->link, $told->tenant_id]);
        $this->assertStringContainsString('From 23 Nov to 6 Dec 2026', $told->body);
        $this->assertCount(0, $this->notices($off), 'The kind was switched off.');
        $this->assertCount(0, $this->notices($ceo), 'Never the person who acted.');
        $this->assertCount(0, $this->notices($sam), 'Not in the pilot.');

        // Adding Sam tells Sam; Ena, told already, is not told again; a change of the length tells nobody.
        $this->actingAs($ceo)->put('/pilot/'.$pilot->id, ['people' => [$ena->id, $sam->id], 'days' => 14, 'targets' => Targets::defaults()])->assertSessionHasNoErrors();
        $this->actingAs($ceo)->put('/pilot/'.$pilot->id, ['people' => [$ena->id, $sam->id], 'days' => 21, 'targets' => Targets::defaults()])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->notices($sam));
        $this->assertCount(1, $this->notices($ena));

        // The bell opens the pilot page of the person.
        $this->actingAs($sam)->get('/notifications/'.$this->notices($sam)->sole()->id.'/open')->assertRedirect('/pilot/'.$pilot->id.'/feedback');

        $this->actingAs($ceo)->post('/pilot/'.$pilot->id.'/cancel')->assertRedirect('/pilot');
        $this->assertSame('A pilot you were in is cancelled: '.$family->name, $this->notices($ena)->last()->title);
        $this->assertCount(2, $this->notices($sam));
        $this->actingAs($ena)->get('/pilot/'.$pilot->id.'/feedback')->assertOk()->assertSee('This pilot was cancelled');
    }

    // Who gives feedback

    public function test_only_the_pilots_people_who_still_work_in_the_company_open_its_page(): void
    {
        [$company, $family, $ceo, $ena, $sam] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena]);
        [, , $otherCeo, $otherEna] = $this->setUpCompany('Other Co');
        $url = '/pilot/'.$pilot->id.'/feedback';

        $this->get($url)->assertRedirect('/');
        $this->actingAs($ena)->get($url)->assertOk()->assertSee('Your pilot: '.$family->name)->assertSee('Your CEO sees your time');
        foreach ([$sam, $ceo, $otherCeo, $otherEna] as $outsider) {
            $this->actingAs($outsider)->get($url)->assertNotFound();
            $this->actingAs($outsider)->post($url, $this->answers())->assertNotFound();
        }
        // Not the CEO's pilot screens either.
        $this->actingAs($ena)->post('/pilot/'.$pilot->id.'/decision', ['decision' => 'go', 'reason' => 'All targets met.'])->assertNotFound();
        $this->actingAs($ena)->get('/pilot/'.$pilot->id.'/report')->assertNotFound();

        // A person who left the company no longer opens it.
        $this->membershipOf($ena, $company)->update(['status' => 'disabled']);
        $this->actingAs($ena)->get($url)->assertForbidden();
        $this->assertFalse(Feedback::takesPart($pilot, $ena));

        // The Super Admin reads the answers on the pilot page, not on this one.
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->get($url)->assertNotFound();
    }

    public function test_the_feedback_opens_in_the_last_days_can_be_changed_and_closes_with_the_decision(): void
    {
        [$company, $family, $ceo, $ena] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena]);
        $url = '/pilot/'.$pilot->id.'/feedback';

        // Day 8 of 14: it opens on Friday 20 Nov, the last 3 days.
        $this->assertSame(['2026-11-20', 'waiting'], [Feedback::opensOn($pilot)->toDateString(), Feedback::status($pilot)]);
        $this->actingAs($ena)->get($url)->assertOk()->assertSee('Three short questions open on Friday 20 Nov 2026')->assertDontSee('Send my answers');
        $this->actingAs($ena)->post($url, $this->answers())->assertSessionHasErrors(['feedback' => 'The feedback opens on Friday 20 Nov 2026.']);

        // Friday 20 Nov, 00:30 in Toronto (05:30 UTC): open.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 05:30:00', 'UTC'));
        $this->flushSession(); // a new sign-in: days later, the old session has ended
        $this->actingAs($ena)->get($url)->assertOk()->assertSee('How did it go?')->assertSee('Did you finish a review session on a phone without anyone')->assertSee('Send my answers');
        $this->actingAs($ena)->post($url, ['phone' => 'maybe', 'ease' => '', 'note' => str_repeat('x', 1001)])
            ->assertSessionHasErrors(['phone' => 'Choose one answer.', 'ease' => 'Choose one answer.', 'worth' => 'Choose one answer.', 'note']);
        $this->assertSame(0, PilotFeedback::query()->count());

        $this->actingAs($ena)->post($url, $this->answers())->assertRedirect($url)->assertSessionHas('status', 'Thank you. Your answers are saved.');
        $row = PilotFeedback::query()->sole();
        $this->assertSame([$company->id, 'alone', 'easy', 'yes', 'The sources open slowly on the phone.'], [$row->tenant_id, $row->phone, $row->ease, $row->worth, $row->note]);
        $entry = ActivityEntry::query()->where('action', 'pilot.feedback_given')->sole();
        $this->assertSame([$ena->id, 'pilot', $pilot->id], [$entry->user_id, $entry->subject_type, (int) $entry->subject_id]);
        $this->assertArrayNotHasKey('note', (array) $entry->after, 'The log says that feedback was given, not what it says.');

        $this->actingAs($ena)->post($url, $this->answers())->assertSessionHas('status', 'Nothing changed.');
        $this->actingAs($ena)->post($url, $this->answers(['phone' => 'helped', 'note' => '  ']))->assertSessionHas('status', 'Thank you. Your answers are saved.');
        $this->assertSame(['helped', null], [$row->refresh()->phone, $row->note]);
        $this->assertSame(1, ActivityEntry::query()->where('action', 'pilot.feedback_changed')->count());
        $this->actingAs($ena)->get($url)->assertSee('Your answers')->assertSee('Save my answers');

        // After the last day it stays open until the decision; then it closes.
        $this->travelTo(CarbonImmutable::parse('2026-11-24 15:00:00', 'UTC'));
        $this->flushSession(); // a new sign-in: days later, the old session has ended
        $this->assertSame(['ended', 'open'], [$pilot->refresh()->state(), Feedback::status($pilot)]);
        Decisions::decide($pilot, $company, $ceo, 'go', 'Every target met; the team wants to go on.');
        $this->actingAs($ena)->post($url, $this->answers(['ease' => 'hard']))->assertSessionHasErrors(['feedback' => 'The decision on this pilot is taken, so its feedback is closed.']);
        $this->assertSame('easy', $row->refresh()->ease);
        $this->actingAs($ena)->get($url)->assertOk()->assertSee('The decision')->assertSee('The next families follow')->assertSee('Phone: Yes, but I needed help');
    }

    public function test_the_hourly_check_tells_each_person_once_when_the_feedback_opens(): void
    {
        [$company, $family, $ceo, $ena, $sam] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena, $sam]);
        $cancelled = $this->pilot($company, $family, $ceo, [$ena], '2026-11-04', 14);
        $cancelled->forceFill(['cancelled_at' => now()])->save();

        $this->assertSame(0, Feedback::askDue(), 'Not open yet.');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC'));
        $this->flushSession(); // a new sign-in: days later, the old session has ended
        PilotFeedback::query()->create(['tenant_id' => $company->id, 'pilot_id' => $pilot->id, 'user_id' => $sam->id] + $this->answers());

        $this->assertSame(1, Feedback::askDue(), 'Ena only: Sam answered already.');
        $this->assertSame(0, Feedback::askDue(), 'Once.');
        $told = $this->notices($ena)->sole();
        $this->assertSame(['Tell how the pilot went: three short questions', '/pilot/'.$pilot->id.'/feedback', 'pilot:'.$pilot->id.':feedback'],
            [$told->title, $told->link, $told->key]);
        $this->assertCount(0, $this->notices($sam));

        // A decided pilot asks nobody.
        $other = $this->pilot($company, $family, $ceo, [$sam], '2026-11-01', 14);
        $other->forceFill(['decision' => 'go', 'decision_reason' => 'Done and fine.', 'decided_by' => $ceo->id, 'decided_at' => now()])->save();
        $this->assertSame(0, Feedback::askDue());
    }

    // The decision

    public function test_a_ceo_decides_once_the_pilot_ended_and_the_log_keeps_every_decision(): void
    {
        [$company, $family, $ceo, $ena, $sam] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena, $sam]);
        $decide = '/pilot/'.$pilot->id.'/decision';

        $this->actingAs($ceo)->get('/pilot/'.$pilot->id)->assertOk()->assertDontSee('Decide: go, extend or no-go')
            ->assertSee('Three short questions open for the pilot')->assertSee('Report so far');
        $this->actingAs($ceo)->post($decide, ['decision' => 'go', 'reason' => 'Looks good so far.'])
            ->assertSessionHasErrors(['decision' => 'Decide once the pilot has ended. To stop it now, use End the pilot now.']);

        $this->travelTo(CarbonImmutable::parse('2026-11-23 15:00:00', 'UTC'));

        $this->flushSession(); // a new sign-in: days later, the old session has ended
        PilotFeedback::query()->create(['tenant_id' => $company->id, 'pilot_id' => $pilot->id, 'user_id' => $ena->id] + $this->answers());
        $this->actingAs($ceo)->get('/pilot/'.$pilot->id)->assertOk()->assertSee('Decide: go, extend or no-go')
            ->assertSee('Feedback: 1 of 2 people answered.')->assertSee('Not yet: Sam Sales')->assertSee('Final report')
            ->assertSee('Ena Engineer')->assertSee('The sources open slowly on the phone.');
        $this->actingAs($ceo)->post($decide, ['decision' => 'maybe', 'reason' => 'short'])
            ->assertSessionHasErrors(['decision' => 'Choose go, extend or no-go.', 'reason' => 'Write the reason in 10 to 1,000 characters.']);
        $this->actingAs($ceo)->post($decide, ['decision' => 'go', 'reason' => str_repeat('a', 1001)])->assertSessionHasErrors('reason');
        $this->assertNull($pilot->refresh()->decision);

        $this->actingAs($ceo)->post($decide, ['decision' => 'extend', 'reason' => "Cards were right, but Sam had no time.\nTry a second round."])
            ->assertRedirect('/pilot/'.$pilot->id)->assertSessionHas('status');
        $pilot->refresh();
        $this->assertSame(['extend', $ceo->id], [$pilot->decision, $pilot->decided_by]);
        $entry = ActivityEntry::query()->where('action', 'pilot.decided')->sole();
        $this->assertSame(['Extend', "Cards were right, but Sam had no time.\nTry a second round.", '1 of 2 people answered'],
            [$entry->after['decision'], $entry->after['reason'], $entry->after['feedback']]);
        $this->assertSame('The pilot you took part in is decided: Extend', $this->notices($ena)->last()->title);
        $this->assertSame('The pilot you took part in is decided: Extend', $this->notices($sam)->last()->title);
        $this->assertCount(0, $this->notices($ceo));

        // The page shows it, and offers the next pilot of the family with the same people and targets.
        $this->actingAs($ceo)->get('/pilot/'.$pilot->id)->assertOk()->assertSee('Decided by Cleo Ceo')->assertSee('Change the decision')
            ->assertSee('href="'.route('pilot.create', ['from' => $pilot->id]).'"', false);
        $this->actingAs($ceo)->get('/pilot/new?from='.$pilot->id)->assertOk()
            ->assertSee('<option value="'.$family->id.'" selected', false)
            ->assertSee('value="'.$ena->id.'" checked', false)->assertSee('value="'.$sam->id.'" checked', false);

        // The same again changes nothing; a new decision is logged with what it replaced.
        $this->actingAs($ceo)->post($decide, ['decision' => 'extend', 'reason' => "Cards were right, but Sam had no time.\nTry a second round."])->assertSessionHas('status', 'Nothing changed.');
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->post($decide, ['decision' => 'go', 'reason' => 'Talked with Sam: the time is there now.'])->assertSessionHasNoErrors();
        $changed = ActivityEntry::query()->where('action', 'pilot.decision_changed')->sole();
        $this->assertSame([$admin->id, 'Extend', 'Go'], [$changed->user_id, $changed->before['decision'], $changed->after['decision']]);
        $this->assertSame(['go', $admin->id], [$pilot->refresh()->decision, $pilot->decided_by]);

        // The activity log names the decision for people.
        $this->actingAs($ceo)->get('/activity?area=pilot')->assertOk()->assertSee('Talked with Sam: the time is there now.');
    }

    public function test_a_cancelled_or_other_companys_pilot_cannot_be_decided(): void
    {
        [$company, $family, $ceo, $ena] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena], '2026-11-20');
        $pilot->forceFill(['cancelled_at' => now()])->save();
        [, , $otherCeo] = $this->setUpCompany('Other Co');

        $this->actingAs($ceo)->post('/pilot/'.$pilot->id.'/decision', ['decision' => 'go', 'reason' => 'Nothing to say here.'])
            ->assertSessionHasErrors(['decision' => 'This pilot was cancelled, so there is nothing to decide.']);
        $this->actingAs($otherCeo)->post('/pilot/'.$pilot->id.'/decision', ['decision' => 'go', 'reason' => 'Nothing to say here.'])->assertNotFound();
        $this->assertNull($pilot->refresh()->decision);
    }

    // The report

    public function test_the_report_is_made_for_paper_with_the_decision_results_and_feedback(): void
    {
        [$company, $family, $ceo, $ena, $sam] = $this->setUpCompany();
        $pilot = $this->pilot($company, $family, $ceo, [$ena, $sam]);
        $pilot->update(['note' => 'Can sales check tag specifications?']);
        $session = ReviewSession::query()->create(['tenant_id' => $company->id, 'user_id' => $ena->id, 'status' => 'ended',
            'started_at' => '2026-11-10 15:00:00', 'last_at' => '2026-11-10 15:00:00', 'ended_at' => '2026-11-10 15:00:00', 'decided' => 1, 'seconds' => 40]);
        $card = $this->draftCard($family, 'T2', 'Card 1', ['status' => 'done']);
        Decision::query()->create(['tenant_id' => $company->id, 'review_session_id' => $session->id, 'card_id' => $card->id,
            'user_id' => $ena->id, 'action' => 'approve', 'reach' => 'topic', 'seconds' => 40, 'fast' => false, 'created_at' => '2026-11-10 15:00:00']);
        $url = '/pilot/'.$pilot->id.'/report';

        $this->actingAs($ceo)->get($url)->assertOk()->assertSee('data-theme="light"', false)->assertSee('Report so far')
            ->assertSee('Running: day 8 of 14')->assertSee('Taken once the pilot has ended.');

        $this->travelTo(CarbonImmutable::parse('2026-11-23 15:00:00', 'UTC'));

        $this->flushSession(); // a new sign-in: days later, the old session has ended
        PilotFeedback::query()->create(['tenant_id' => $company->id, 'pilot_id' => $pilot->id, 'user_id' => $ena->id] + $this->answers());
        Decisions::decide($pilot, $company, $ceo, 'go', 'Every target that could be judged was met.');
        $this->actingAs($ceo)->get($url)->assertOk()
            ->assertSee('Final report')->assertSee('Acme Sensors')->assertSee($pilot->title())->assertSee('Ended on 22 Nov 2026')
            ->assertSee('Every target that could be judged was met.')->assertSee('By Cleo Ceo')
            ->assertSee('Ena Engineer, Sam Sales')->assertSee('Can sales check tag specifications?')
            ->assertSee(Targets::DEFAULTS['accuracy'][3])->assertSee('Feedback from 1 of 2 people')
            ->assertSee('Phone: Yes, on my own')->assertSee('Not answered: Sam Sales')
            ->assertSee('Printed 23 Nov 2026, 10:00, Toronto')->assertSee('Cmd+P');
        // A person's dark theme does not reach the paper.
        $ceo->forceFill(['theme' => 'dark'])->save();
        $this->actingAs($ceo)->get($url)->assertSee('data-theme="light"', false);

        // Not before the first day.
        $planned = $this->pilot($company, $family, $ceo, [$ena], '2026-11-30');
        $this->actingAs($ceo)->get('/pilot/'.$planned->id.'/report')->assertRedirect('/pilot/'.$planned->id);
    }

    public function test_answers_reasons_and_names_are_escaped(): void
    {
        [$company, $family, $ceo, $ena] = $this->setUpCompany();
        $ena->update(['name' => '<b>Ena</b>']);
        $pilot = $this->pilot($company, $family, $ceo, [$ena]);
        $this->travelTo(CarbonImmutable::parse('2026-11-23 15:00:00', 'UTC'));
        $this->flushSession(); // a new sign-in: days later, the old session has ended
        $this->actingAs($ena)->post('/pilot/'.$pilot->id.'/feedback', $this->answers(['note' => '<script>alert(1)</script>']))->assertSessionHasNoErrors();
        Decisions::decide($pilot, $company, $ceo, 'no_go', '<img src=x onerror=alert(2)> not now');

        foreach (['/pilot/'.$pilot->id, '/pilot/'.$pilot->id.'/report'] as $url) {
            $this->actingAs($ceo)->get($url)->assertOk()->assertDontSee('<script>alert(1)</script>', false)
                ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<img src=x', false)->assertDontSee('<b>Ena</b>', false);
        }
    }
}
