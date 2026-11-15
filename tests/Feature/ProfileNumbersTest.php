<?php

namespace Tests\Feature;

use App\Knowledge\Numbers;
use App\Models\Addition;
use App\Models\AdditionStatement;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Review as Decision;
use App\Models\ReviewSession;
use App\Models\Tenant;
use App\Models\TestQuestion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * Profile numbers (S7 part 4, system plan 6.1; docs/KNOWLEDGE.md "Review
 * app, part 4"): Waiting for me, and My numbers this week, this month and all
 * time in the person's time zone, counted from the review tables, per
 * company and per person.
 */
class ProfileNumbersTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['brainbank.timezone' => 'America/Toronto']);
        // Wednesday 18 November 2026, noon in Toronto.
        $this->travelTo(CarbonImmutable::parse('2026-11-18 17:00:00', 'UTC'));
    }

    protected function card(CatalogFamily $family, string $kind, int $n): Card
    {
        return $this->draftCard($family, 'T2', "Card {$n} of {$family->id}", ['kind' => $kind, 'lane' => $kind === 'conflict' ? 2 : 3]);
    }

    /** A session of $user at $utc with these decisions [action, card kind], $seconds long. */
    protected function reviewed(User $user, Tenant $company, CatalogFamily $family, string $utc, array $decisions, int $seconds = 120): ReviewSession
    {
        static $n = 0;
        $at = CarbonImmutable::parse($utc, 'UTC');
        $session = ReviewSession::query()->create(['tenant_id' => $company->id, 'user_id' => $user->id, 'status' => 'ended',
            'started_at' => $at, 'last_at' => $at, 'ended_at' => $at, 'decided' => count($decisions), 'seconds' => $seconds]);
        foreach ($decisions as [$action, $kind, $undone]) {
            $card = $this->card($family, $kind, ++$n);
            Decision::query()->create(['tenant_id' => $company->id, 'review_session_id' => $session->id, 'card_id' => $card->id,
                'user_id' => $user->id, 'action' => $action, 'reach' => 'topic', 'created_at' => $at, 'undone_at' => $undone ? $at : null]);
        }

        return $session;
    }

    public function test_numbers_count_by_week_month_and_all_time_in_the_persons_time_zone(): void
    {
        $company = $this->company();
        $user = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);

        // This week (from Monday 16 Nov, 00:00 Toronto = 05:00 UTC).
        $this->reviewed($user, $company, $family, '2026-11-16 05:00:00', [
            ['approve', 'conflict', false], ['correct', 'draft', false], ['skip', 'draft', false], ['approve', 'draft', true],
        ], 150);
        // Sunday 15 Nov 23:30 Toronto (Monday 04:30 UTC): last week, this month.
        $this->reviewed($user, $company, $family, '2026-11-16 04:30:00', [['reject', 'conflict', false], ['internal', 'claim', false]], 90);
        // October: all time only.
        $this->reviewed($user, $company, $family, '2026-10-20 15:00:00', [['forward', 'draft', false], ['correct', 'conflict', false]], 60);
        // An opened session with nothing done does not count.
        ReviewSession::query()->create(['tenant_id' => $company->id, 'user_id' => $user->id, 'status' => 'ended',
            'started_at' => now(), 'last_at' => now(), 'decided' => 0, 'seconds' => 0]);

        // Statements added: only those sent for review count. Test questions asked.
        $addition = Addition::query()->create(['tenant_id' => $company->id, 'user_id' => $user->id, 'catalog_family_id' => $family->id,
            'text' => 'They work on metal.', 'status' => 'sent', 'sent_at' => now()]);
        foreach ([true, true, false] as $i => $sent) {
            AdditionStatement::query()->create(['tenant_id' => $company->id, 'addition_id' => $addition->id, 'position' => $i + 1,
                'statement' => "Statement {$i}", 'result' => $sent ? 'kept' : 'dropped', 'card_id' => $sent ? $this->card($family, 'added', 100 + $i)->id : null]);
        }
        TestQuestion::query()->create(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'question' => 'Does it read on metal?', 'asked_by' => $user->id]);
        TestQuestion::query()->forceCreate(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'question' => 'And in water?', 'asked_by' => $user->id,
            'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00']);

        $n = Numbers::for($user, $company)['numbers'];
        $this->assertSame(['week' => 1, 'month' => 2, 'all' => 3], $n['sessions']);
        $this->assertSame(['week' => 3, 'month' => 4, 'all' => 5], $n['minutes'], '150 s, 240 s, 300 s');
        $this->assertSame(['week' => 2, 'month' => 4, 'all' => 6], $n['decided']);
        $this->assertSame(['week' => 1, 'month' => 1, 'all' => 1], $n['approved'], 'the undone approval does not count');
        $this->assertSame(['week' => 1, 'month' => 1, 'all' => 2], $n['corrected']);
        $this->assertSame(['week' => 1, 'month' => 2, 'all' => 3], $n['conflicts']);
        $this->assertSame(['week' => 0, 'month' => 1, 'all' => 1], $n['rejected']);
        $this->assertSame(['week' => 0, 'month' => 1, 'all' => 1], $n['internal']);
        $this->assertSame(['week' => 0, 'month' => 0, 'all' => 1], $n['forwarded']);
        $this->assertSame(['week' => 1, 'month' => 1, 'all' => 1], $n['skipped']);
        $this->assertSame(['week' => 2, 'month' => 2, 'all' => 2], $n['added']);
        $this->assertSame(['week' => 1, 'month' => 1, 'all' => 2], $n['tests']);

        // In Tokyo the Sunday-night session is on Monday: this week.
        $user->forceFill(['timezone' => 'Asia/Tokyo'])->save();
        $tokyo = Numbers::for($user, $company)['numbers'];
        $this->assertSame(2, $tokyo['sessions']['week']);
    }

    public function test_numbers_belong_to_one_person_in_one_company(): void
    {
        $north = $this->company('North');
        $south = $this->company('South');
        $user = $this->member($north, [], department: 'Site Engineer');
        $colleague = $this->member($north, ['email' => 'c@example.com'], department: 'Site Engineer');
        \App\Models\Membership::create(['tenant_id' => $south->id, 'user_id' => $user->id, 'level' => 'member', 'permissions' => ['R1', 'T2']]);
        $this->reviewed($user, $north, $this->family($north, [10 => ['A', 'A-1']]), '2026-11-17 15:00:00', [['approve', 'draft', false]]);
        $southFamily = $this->family($south, [20 => ['B', 'B-1']], 'readers');
        $this->reviewed($user, $south, $southFamily, '2026-11-17 15:00:00', [['approve', 'draft', false], ['approve', 'draft', false]]);
        $this->reviewed($colleague, $north, CatalogFamily::query()->where('tenant_id', $north->id)->first(), '2026-11-17 15:00:00', [['correct', 'draft', false]]);

        $this->assertSame(1, Numbers::for($user, $north)['numbers']['decided']['all']);
        $this->assertSame(2, Numbers::for($user, $south)['numbers']['decided']['all']);
        $this->assertSame(0, Numbers::for($user, $north)['numbers']['corrected']['all']);
        $this->assertSame(1, Numbers::for($colleague, $north)['numbers']['corrected']['all']);
    }

    public function test_the_profile_shows_waiting_for_me_and_my_numbers(): void
    {
        $company = $this->company('RFID North');
        $user = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);

        $this->actingAs($user)->get(route('profile'))->assertOk()
            ->assertSee('Waiting for me')->assertSee('No cards wait for you in RFID North now.')
            ->assertSee('My numbers')->assertSee('Nothing yet in RFID North.')
            ->assertDontSee('My work');

        foreach (range(1, 3) as $i) {
            $this->card($family, $i === 1 ? 'conflict' : 'draft', $i);
        }
        $this->reviewed($user, $company, $family, '2026-11-17 15:00:00', [['approve', 'draft', false]], 600);
        $response = $this->get(route('profile'))->assertOk();
        // The three new cards wait; the decided one is not "done" here, so it waits too.
        $response->assertSeeInOrder(['Waiting for me', '4', 'cards, about 3 min', 'Tags', '4 cards, 1 where sources disagree', 'Start a session'])
            ->assertSee('action="'.route('review.start').'"', false)
            ->assertSeeInOrder(['My numbers', 'This week', 'This month', 'All time', 'Sessions', '1', 'Minutes', '10', 'Cards decided', '1', 'Approved'])
            ->assertSee('<th scope="row">Test questions asked</th>', false)
            ->assertSee('This week began on Monday 16 Nov');

        // Without R1 (a person who only tests): numbers, but no Waiting for me.
        $tester = $this->member($company, ['email' => 't@example.com'], permissions: ['R3']);
        $this->actingAs($tester)->get(route('profile'))->assertOk()->assertDontSee('Waiting for me')->assertSee('My numbers');
    }

    public function test_a_ceo_sees_a_persons_numbers_on_their_page_and_the_super_admin_opens_review_on_behalf(): void
    {
        $company = $this->company('RFID North');
        $user = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);
        $this->reviewed($user, $company, $family, '2026-11-17 15:00:00', [['correct', 'draft', false]]);
        $ceo = $this->ceo($company);

        $this->actingAs($ceo)->get(route('people.show', $this->membershipOf($user, $company)))->assertOk()
            ->assertSeeInOrder(['Numbers', 'Corrected', '1', '1', '1']);

        $admin = User::factory()->create(['is_super_admin' => true, 'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($admin)->withSession([\App\Tenancy\Workspace::SESSION_KEY => $company->id])->get(route('profile'))->assertOk()
            ->assertSee('Waiting for me')->assertSee('Open Review')->assertDontSee('Start a session');
    }
}
