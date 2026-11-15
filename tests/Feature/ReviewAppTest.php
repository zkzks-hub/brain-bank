<?php

namespace Tests\Feature;

use App\Knowledge\Cards;
use App\Knowledge\CrossCheck;
use App\Knowledge\FactDesk;
use App\Knowledge\Review;
use App\Knowledge\Routing;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Fact;
use App\Models\FactEvent;
use App\Models\Review as Decision;
use App\Models\ReviewSession;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * The review app, part 1 (S7, docs/KNOWLEDGE.md "Review app, part 1"): who
 * opens it, the home, sessions with their limits, every decision on fact
 * cards and drafted answers, undo, two reviewers on one topic, the company's
 * behalf, tenant isolation and the phone markup.
 */
class ReviewAppTest extends TestCase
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
     * MT-100: page says read range 6 m, datasheet 8 m (a conflict, T1, lane 2), only the page says the colour
     * is black (a claim, T1, lane 4). A drafted answer for T2 and one for T4.
     *
     * @return array{0: CatalogFamily, 1: array<string, Card>}
     */
    protected function catalog(Tenant $company, string $slug = 'tags'): array
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']], $slug);
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/');
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100-'.$slug.'.pdf', 'outside');
        $this->said($page, 'Read range', '6', 'm');
        $this->said($sheet, 'Read range', '8', 'm');
        $this->said($page, 'Colour', 'Black');
        CrossCheck::product($company->id, 10);
        Cards::family($family);
        $cards = Card::query()->where('tenant_id', $company->id)->where('catalog_family_id', $family->id)->get();

        return [$family, [
            'conflict' => $cards->firstWhere('kind', 'conflict'),
            'claim' => $cards->firstWhere('kind', 'claim'),
            'applications' => $this->draftCard($family, 'T2', 'Made for metal shelving in warehouses.', ['question' => 'applications']),
            'buyers' => $this->draftCard($family, 'T4', 'Logistics firms buy it.', ['question' => 'buyers']),
        ]];
    }

    protected function engineer(Tenant $company, string $name = 'Ena Engineer'): User
    {
        return $this->member($company, ['name' => $name], department: 'Site Engineer');
    }

    /** Start a session as $user and open it; returns the session. */
    protected function beginReview(User $user, array $data = []): ReviewSession
    {
        $this->actingAs($user)->post(route('review.start'), $data)->assertRedirect();

        return ReviewSession::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    protected function onScreen(ReviewSession $session): ?int
    {
        $this->get(route('review.session', $session))->assertOk();

        return $session->refresh()->card_id;
    }

    protected function decide(ReviewSession $session, array $data)
    {
        return $this->post(route('review.decide', [$session, $session->refresh()->card_id]), $data);
    }

    public function test_only_reviewers_of_the_company_open_the_review_app(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $engineer = $this->engineer($company);

        $this->get(route('review'))->assertRedirect('/');
        $this->post(route('review.start'))->assertRedirect('/');

        // No R1: a website admin, a member without a department.
        foreach ([$this->member($company, department: 'Website Admin'), $this->member($company)] as $user) {
            $this->actingAs($user)->get(route('review'))->assertNotFound();
            $this->actingAs($user)->post(route('review.start'))->assertNotFound();
            $this->get(route('profile'))->assertOk()->assertDontSee(route('review'), false);
        }
        // A CEO without R1 opens the home to test the advisor (R3, part 3), but starts no session.
        $this->actingAs($this->ceo($company))->get(route('review'))->assertOk()->assertSee('Test the advisor')->assertDontSee('This week');
        $this->post(route('review.start'))->assertNotFound();

        // A reviewer: the home, and Review in the side rail and the tab bar.
        $page = $this->actingAs($engineer)->get(route('review'))->assertOk()->assertSee('Waiting for you: 4 cards')->getContent(); // T1, T2, and T4 that nobody holds here
        $this->assertSame(2, substr_count($page, 'href="'.route('review').'"'));

        // A paused membership: no workspace at all.
        $this->membershipOf($engineer, $company)->update(['status' => 'disabled']);
        $this->actingAs($engineer->refresh())->get(route('review'))->assertForbidden();
        $this->membershipOf($engineer, $company)->update(['status' => 'active']);

        // The Super Admin reviews inside a company only.
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get(route('review'))->assertNotFound();
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->get(route('review'))->assertOk()
            ->assertSee('Waiting: 4 cards')->assertSee("on Acme Sensors's behalf", false);

        // Someone else's session is not found, even for another reviewer of the same company.
        $session = $this->beginReview($engineer);
        $other = $this->engineer($company, 'Otto Other');
        $this->actingAs($other)->get(route('review.session', $session))->assertNotFound();
        $this->post(route('review.decide', [$session, $cards['conflict']]), ['action' => 'approve'])->assertNotFound();
        $this->post(route('review.end', $session))->assertNotFound();
        $this->assertTrue($session->refresh()->isOpen());
    }

    public function test_the_home_suggests_families_conflicts_first_and_shows_the_week(): void
    {
        $company = $this->company();
        [$tags] = $this->catalog($company);
        $readers = $this->family($company, [20 => ['RD-1 reader', 'RD-1']], 'readers');
        foreach (range(1, 4) as $i) {
            $this->draftCard($readers, 'T3', "Limit {$i}.", ['question' => 'field_limits']);
        }
        $engineer = $this->engineer($company);

        $page = $this->actingAs($engineer)->get(route('review'))->assertOk()
            ->assertSee('Waiting for you: 8 cards')->assertSee('About 6 min in all')
            ->assertSee('Or pick a family')->assertSee('1 where sources disagree')->getContent();
        // Tags (a conflict) comes before Readers (more cards).
        $this->assertLessThan(strpos($page, '>Readers<'), strpos($page, '>Tags<'));
        $this->assertStringContainsString('name="family" value="'.$readers->id.'"', $page);

        // The dashboard says what waits too.
        $this->get('/')->assertOk()->assertSee('Waiting for you: 8 cards')->assertSee(route('review'), false);

        // A session over one family takes only its cards.
        $session = $this->beginReview($engineer, ['family' => $readers->id]);
        $this->assertSame($readers->id, $session->catalog_family_id);
        $this->get(route('review.session', $session))->assertOk()->assertSee('Readers')->assertSee('Limit 1.')->assertSee('Card 1 of 4');
        $this->decide($session, ['action' => 'approve']);
        $this->get(route('review'))->assertSee('Your session is still open')->assertSee('1 card so far in Readers');
        $this->get('/')->assertSee('Your review session is still open');

        // A family of another company, or one that does not exist: not found.
        $other = $this->company('Other Co');
        [$theirs] = $this->catalog($other);
        $this->post(route('review.start'), ['family' => $theirs->id])->assertNotFound();
        $this->post(route('review.start'), ['family' => 999999])->assertNotFound();

        // The week counts the session and the decision.
        $this->actingAs($engineer)->get(route('review'))->assertSee('Cards decided');
        $this->assertMatchesRegularExpression('#Cards decided</span><span class="stat-value">1<#', $this->get(route('review'))->getContent());

        // Nothing waits for a seller here (T4 only, one draft): after it, the empty state.
        $seller = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');
        $session = $this->beginReview($seller);
        $this->onScreen($session);
        $this->decide($session, ['action' => 'approve']);
        $this->get(route('review.session', $session))->assertSee('Session done')->assertSee('Nothing left to review');
        $this->get(route('review'))->assertSee('Nothing waits for you')->assertDontSee('Your session is still open');
        $this->get('/')->assertSee('Nothing waits for you');
    }

    public function test_approving_a_conflict_decides_its_fact_and_undo_puts_everything_back(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $engineer = $this->engineer($company);
        $session = $this->beginReview($engineer);
        $this->assertSame(['family' => 'Everything waiting'], ActivityEntry::query()->where('action', 'review.session_started')->sole()->after);

        // Conflicts first: the read range, with both sources and what each says.
        $this->get(route('review.session', $session))->assertOk()
            ->assertSee('Card 1 of 4')->assertSee('Read range: 8 m')->assertSee('Sources disagree')
            ->assertSee('Says 6 m')->assertSee('Says 8 m')->assertSee('Disagrees')->assertSee('Datasheet · maker.example')
            ->assertSee('It reaches you for topic T1')->assertSee('value="approve"', false)->assertSee('step=correct', false)
            ->assertSee('Forward or send to the board')->assertSee('True, keep internal')->assertSee('Not true')
            ->assertDontSee('<script', false)->assertDontSee('style="', false);
        $this->assertSame($cards['conflict']->id, $session->refresh()->card_id);

        $this->decide($session, ['action' => 'approve'])->assertRedirect(route('review.session', $session))
            ->assertSessionHas('status', 'Approved: Read range is 8 m.');
        $fact = Fact::query()->find($cards['conflict']->fact_id);
        $this->assertSame(['approved', $engineer->id], [$fact->status, (int) $fact->reviewed_by]);
        $card = $cards['conflict']->refresh();
        $this->assertSame(['done', 'approved', $engineer->id], [$card->status, $card->outcome, (int) $card->reviewed_by]);
        $decision = Decision::query()->sole();
        $this->assertSame(['approve', 'topic', true, $fact->id], [$decision->action, $decision->reach, $decision->fast, (int) $decision->fact_id]);
        $this->assertSame(FactDesk::lastEvent($fact), (int) $decision->fact_event_id);
        $entry = ActivityEntry::query()->where('action', 'knowledge.fact_approved')->sole();
        $this->assertSame(['card' => $card->id, 'session' => $session->id], array_intersect_key($entry->after, ['card' => 0, 'session' => 0]));
        $this->assertSame([1, null], [$session->refresh()->decided, $session->card_id]);

        // Next: the drafted answers (lane 3), with the notice and its Undo.
        $this->get(route('review.session', $session))->assertOk()->assertSee('Card 2 of 4')->assertSee('Made for metal shelving in warehouses.')
            ->assertSee('Draft')->assertSee('Approved: Read range is 8 m.')
            ->assertSee(route('review.undo', [$session, $decision]), false);

        $this->post(route('review.undo', [$session, $decision]))->assertRedirect(route('review.session', $session))
            ->assertSessionHas('status', 'Undone: the card waits for a decision again.');
        $this->assertSame(['draft', null], [$fact->refresh()->status, $fact->reviewed_by]);
        $this->assertSame(['open', null, null], [$card->refresh()->status, $card->outcome, $card->reviewed_at]);
        $this->assertNotNull($decision->refresh()->undone_at);
        $this->assertSame('review_undone', FactEvent::query()->where('fact_id', $fact->id)->latest('id')->value('action'));
        $this->assertSame(['decision' => 'Approved'], ActivityEntry::query()->where('action', 'knowledge.card_decision_undone')->sole()->before);
        // The card is back on the screen, and undoing twice says so.
        $this->get(route('review.session', $session))->assertSee('Card 1 of 4')->assertSee('Read range: 8 m');
        $this->post(route('review.undo', [$session, $decision]))->assertSessionHas('status', 'This decision was undone already.');

        // The CEO finds the session and the decisions in the activity log, by area.
        $this->actingAs($this->ceo($company));
        $this->get(route('activity', ['area' => 'review']))->assertOk()->assertSee('started a review session')->assertDontSee('approved a fact');
        $this->get(route('activity', ['area' => 'knowledge']))->assertOk()->assertSee('approved a fact')->assertSee('undid a review decision')
            ->assertDontSee('started a review session');
    }

    public function test_correcting_a_fact_picks_a_sources_value_or_takes_a_typed_one(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        Card::query()->where('kind', 'draft')->update(['status' => 'done']);
        $engineer = $this->engineer($company);
        $session = $this->beginReview($engineer);
        $this->onScreen($session);
        $fact = Fact::query()->find($cards['conflict']->fact_id);
        $page = $this->get(route('review.session', ['session' => $session, 'step' => 'correct']))->assertOk()
            ->assertSee('Which value is true')->assertSee('Another value, typed below')->getContent();
        $pageValue = $fact->factSources()->where('source_kind', 'page')->value('statement_id');
        $this->assertStringContainsString('value="s'.$pageValue.'"', $page);

        // Typed, without saying why: refused, nothing changes.
        $this->from(route('review.session', ['session' => $session, 'step' => 'correct']))
            ->decide($session, ['action' => 'correct', 'pick' => 'other', 'value' => '7', 'unit' => 'm'])
            ->assertRedirect(route('review.session', ['session' => $session, 'step' => 'correct']))->assertSessionHasErrors('why');
        $this->assertSame('draft', $fact->refresh()->status);
        $this->assertSame(0, Decision::query()->count());

        // The page's 6 m is right: corrected, the pick says why.
        $this->decide($session, ['action' => 'correct', 'pick' => 's'.$pageValue])->assertSessionHas('status', 'Corrected: Read range is now 6 m.');
        $this->assertSame(['corrected', '6', 'm'], [$fact->refresh()->status, $fact->own_value, $fact->own_unit]);
        $this->assertSame('Product page has the true value.', FactEvent::query()->where('fact_id', $fact->id)->latest('id')->value('reason'));
        $this->assertSame(['correct', 'corrected'], [Decision::query()->sole()->action, $cards['conflict']->refresh()->outcome]);

        // Undo, then pick the datasheet's own value: that is an approval.
        $this->post(route('review.undo', [$session, Decision::query()->sole()]));
        $sheetValue = $fact->factSources()->where('source_kind', 'datasheet')->value('statement_id');
        $this->decide($session, ['action' => 'correct', 'pick' => 's'.$sheetValue])->assertSessionHas('status', 'Approved: Read range is 8 m.');
        $this->assertSame(['approved', null], [$fact->refresh()->status, $fact->own_value]);
        $this->assertSame('approve', Decision::query()->latest('id')->first()->action);

        // A typed value with the reason (the claim): corrected; a value picked from elsewhere is refused.
        $this->onScreen($session);
        $this->decide($session, ['action' => 'correct', 'pick' => 's999999'])->assertSessionHasErrors('pick');
        $this->decide($session, ['action' => 'correct', 'pick' => 'other', 'value' => '', 'why' => 'x'])->assertSessionHasErrors('value');
        $this->decide($session, ['action' => 'correct', 'pick' => 'other', 'value' => 'Grey', 'why' => 'We changed the colour in 2026.'])
            ->assertSessionHas('status', 'Corrected: Colour is now Grey.');
        $this->assertSame('Grey', Fact::query()->find($cards['claim']->fact_id)->own_value);
    }

    public function test_drafted_answers_are_approved_corrected_rejected_or_kept_internal(): void
    {
        $company = $this->company();
        [$family] = $this->catalog($company);
        $engineer = $this->engineer($company);
        foreach (['Answer one.', 'Answer two.', 'Answer three.', 'Answer four.', 'Answer five.'] as $text) {
            $this->draftCard($family, 'T2', $text);
        }
        Card::query()->where('kind', '!=', 'draft')->update(['status' => 'done']);
        Card::query()->whereIn('statement', ['Made for metal shelving in warehouses.', 'Logistics firms buy it.'])->update(['status' => 'done']);
        $session = $this->beginReview($engineer);

        $this->get(route('review.session', $session))->assertOk()->assertSee('Answer one.')->assertSee('Draft')
            ->assertSee('Where should this family not be offered?')->assertSee('No quote is left behind this card.');
        $this->decide($session, ['action' => 'approve'])->assertSessionHas('status', 'Approved. It carries your name.');
        $this->assertSame(['done', 'approved'], [Card::query()->where('statement', 'Answer one.')->value('status'), Card::query()->where('statement', 'Answer one.')->value('outcome')]);
        $entry = ActivityEntry::query()->where('action', 'knowledge.card_approved')->sole();
        $this->assertSame(['status' => 'open'], $entry->before);

        // Correct: the words are needed and must differ.
        $this->onScreen($session);
        $this->decide($session, ['action' => 'correct', 'statement' => ''])->assertSessionHasErrors('statement');
        $this->decide($session, ['action' => 'correct', 'statement' => ' Answer two. '])->assertSessionHasErrors('statement');
        $this->decide($session, ['action' => 'correct', 'statement' => str_repeat('a', Review::STATEMENT_MAX + 1)])->assertSessionHasErrors('statement');
        $this->decide($session, ['action' => 'correct', 'statement' => 'Answer two, for cold rooms too.'])
            ->assertSessionHas('status', 'Corrected. Your words replace the draft, with your name.');
        $two = Card::query()->where('statement', 'Answer two.')->first();
        $this->assertSame(['corrected', 'Answer two, for cold rooms too.'], [$two->outcome, $two->final_statement]);

        // Not true needs a reason.
        $this->onScreen($session);
        $this->decide($session, ['action' => 'reject'])->assertSessionHasErrors('why');
        $this->decide($session, ['action' => 'reject', 'why' => 'Not on metal.'])->assertSessionHas('status', 'Marked as not true. The answer is not used.');
        $this->assertSame('rejected', Card::query()->where('statement', 'Answer three.')->value('outcome'));

        // Keep internal needs a reason from the list, and words for "another reason".
        $this->onScreen($session);
        $this->decide($session, ['action' => 'internal'])->assertSessionHasErrors('reason');
        $this->decide($session, ['action' => 'internal', 'reason' => 'nope'])->assertSessionHasErrors('reason');
        $this->decide($session, ['action' => 'internal', 'reason' => 'other'])->assertSessionHasErrors('why');
        $this->decide($session, ['action' => 'internal', 'reason' => 'customer'])->assertSessionHas('status', fn ($s) => str_starts_with($s, 'Kept internal'));
        $four = Decision::query()->latest('id')->first();
        $this->assertSame(['internal', 'Names a customer or a project'], [$four->action, $four->reason]);

        // An unknown action, or none: refused.
        $this->onScreen($session);
        $this->decide($session, ['action' => 'shred'])->assertSessionHasErrors('action');
        $this->decide($session, [])->assertSessionHasErrors('action');

        // The end: every decision listed with Undo.
        $this->post(route('review.end', $session))->assertRedirect(route('review.session', $session));
        $this->get(route('review.session', $session))->assertOk()->assertSee('Session done')->assertSee('4 cards decided')
            ->assertSee('Answer two, for cold rooms too.')->assertSee('Not true: Not on metal.')
            ->assertSee(route('review.undo', [$session, $four]), false)->assertDontSee('style="', false);
        $this->assertSame(['cards' => 4, 'minutes' => 0, 'ended' => 'Ended by the reviewer'], ActivityEntry::query()->where('action', 'review.session_ended')->sole()->after);

        // Undo from the summary: the card waits again.
        $this->post(route('review.undo', [$session, $four]))->assertSessionHas('status', 'Undone: the card waits for a decision again.');
        $this->assertSame(['open', null], [Card::query()->where('statement', 'Answer four.')->value('status'), Card::query()->where('statement', 'Answer four.')->value('outcome')]);
    }

    public function test_keeping_a_fact_internal_approves_it_and_holds_it_for_the_desk(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $engineer = $this->engineer($company);
        $session = $this->beginReview($engineer);
        $this->onScreen($session);

        $this->decide($session, ['action' => 'internal', 'reason' => 'commercial']);
        $fact = Fact::query()->find($cards['conflict']->fact_id);
        $this->assertSame(['approved', 'internal', $engineer->id], [$fact->status, $fact->visibility, (int) $fact->held_internal_by]);
        $this->assertSame(['approved', 'held_internal'], FactEvent::query()->where('fact_id', $fact->id)->orderBy('id')->pluck('action')->slice(-2)->values()->all());

        // The desk warns before anyone makes it public; doing so lifts the hold and says so.
        $desk = $this->deskUser($company);
        $this->signedPolicy($company);
        $this->actingAs($desk)->get(route('knowledge.facts.show', $fact->id))->assertOk()->assertSee('Ena Engineer asked to keep this internal');
        $this->put(route('knowledge.facts.visibility', $fact->id), ['visibility' => 'public', 'reason' => 'Printed in the catalogue.']);
        $this->assertSame(['public', null], [$fact->refresh()->visibility, $fact->held_internal_by]);
        $this->assertStringStartsWith('Lifts a reviewer\'s request to keep it internal.', FactEvent::query()->where('fact_id', $fact->id)->latest('id')->value('reason'));

        // The engineer's undo is refused now: the fact moved on.
        $this->actingAs($engineer);
        $this->post(route('review.undo', [$session, Decision::query()->sole()]))
            ->assertSessionHas('status', 'The fact changed since, so the decision stays. It can be changed on the knowledge desk.');
        $this->assertSame('public', $fact->refresh()->visibility);
    }

    public function test_forward_gives_the_card_to_one_reviewer_and_skip_keeps_it_for_later(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $engineer = $this->engineer($company);
        $seller = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');
        $web = $this->member($company, ['name' => 'Wes Web'], department: 'Website Admin');
        $stranger = $this->engineer($this->company('Other Co'), 'Olga Other');
        $session = $this->beginReview($engineer);
        $this->onScreen($session);

        $this->get(route('review.session', ['session' => $session, 'step' => 'forward']))->assertOk()
            ->assertSee('Sam Sales')->assertDontSee('Wes Web')->assertDontSee('Olga Other')->assertDontSee('>Ena Engineer', false);
        foreach ([$engineer->id, $web->id, $stranger->id, 'x'] as $to) {
            $this->decide($session, ['action' => 'forward', 'to' => (string) $to])->assertSessionHasErrors('to');
        }
        $this->decide($session, ['action' => 'forward', 'to' => (string) $seller->id, 'note' => str_repeat('n', 256)])->assertSessionHasErrors('note');
        $this->decide($session, ['action' => 'forward', 'to' => (string) $seller->id, 'note' => 'You sold this tag.'])
            ->assertSessionHas('status', 'Forwarded to Sam Sales. It waits for them now.');
        $card = $cards['conflict']->refresh();
        $this->assertSame(['open', $seller->id, $engineer->id, 'You sold this tag.'], [$card->status, (int) $card->assignee_id, (int) $card->assigned_by, $card->assign_note]);
        $this->assertContains($card->id, Routing::queue($this->membershipOf($seller, $company))->pluck('id')->all());
        $this->assertNotContains($card->id, Routing::queue($this->membershipOf($engineer, $company))->pluck('id')->all());
        // A forwarded card is a task now, held by the seller (docs/WORK.md).
        $this->assertSame(['owner' => 'Sam Sales', 'kind' => 'Review card', 'card' => $card->id, 'with_note' => true, 'session' => $session->id],
            ActivityEntry::query()->where('action', 'task.forwarded')->sole()->after);

        // Skip the drafted answer: it stays waiting and in the queue, not again in this session.
        $this->onScreen($session);
        $claim = $session->card_id;
        $this->assertSame($cards['applications']->id, $claim);
        $this->decide($session, ['action' => 'skip'])->assertSessionHas('status', 'Skipped. It stays in your queue for another session.');
        $this->assertSame('open', Card::query()->find($claim)->status);
        $this->assertContains($claim, Routing::queue($this->membershipOf($engineer, $company))->pluck('id')->all());
        $this->get(route('review.session', $session))->assertDontSee('Made for metal shelving');
        $this->assertNotSame($claim, $session->refresh()->card_id);

        // Undo the skip: back in the session. Undo the forward: back with the topic's people.
        $this->post(route('review.undo', [$session, Decision::query()->where('action', 'skip')->sole()]))->assertSessionHas('status', 'Undone: the card is back in this session.');
        $this->assertSame($claim, $session->refresh()->card_id);
        $this->post(route('review.undo', [$session, Decision::query()->where('action', 'forward')->sole()]));
        $this->assertNull($card->refresh()->assignee_id);
        $this->assertSame($cards['conflict']->id, $session->refresh()->card_id); // back on the screen

        // The seller sees the card given to them, with who gave it.
        $this->decide($session, ['action' => 'forward', 'to' => (string) $seller->id]);
        $this->assertSame((int) Decision::query()->latest('id')->value('forwarded_to'), $seller->id);
        $this->engineer($company, 'Extra'); // nothing changes for the seller
        $sellerSession = $this->beginReview($seller);
        $this->get(route('review.session', $sellerSession))->assertSee('Read range: 8 m')->assertSee('Given to you by Ena Engineer.');
        $this->decide($sellerSession, ['action' => 'approve']);
        $this->assertSame('given', Decision::query()->latest('id')->value('reach'));
    }

    public function test_two_reviewers_of_one_topic_never_decide_the_same_card(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $ena = $this->engineer($company);
        $eli = $this->engineer($company, 'Eli Engineer');
        $first = $this->beginReview($ena);
        $this->assertSame($cards['conflict']->id, $this->onScreen($first));

        // Eli is shown the next card, not the one on Ena's screen.
        $second = $this->beginReview($eli);
        $this->assertSame($cards['applications']->id, $this->onScreen($second));

        // A decision for a card that is not on one's screen (a second press, an old page) does nothing.
        $this->post(route('review.decide', [$second, $cards['conflict']]), ['action' => 'approve'])
            ->assertSessionHas('status', 'That card is no longer on your screen. Here is the next one.');
        $this->assertSame('open', $cards['conflict']->refresh()->status);

        // The desk decides Ena's card meanwhile: her press is told so, and she moves on.
        FactDesk::decide(Fact::query()->find($cards['conflict']->fact_id), $this->deskUser($company), $company, 'approve');
        $this->actingAs($ena);
        $this->decide($first, ['action' => 'reject', 'why' => 'x'])
            ->assertSessionHas('status', 'Someone else decided this card a moment ago, or it went to another person. Here is the next one.');
        $this->assertSame(0, Decision::query()->where('user_id', $ena->id)->count());

        // After HOLD_SECONDS a card left on a screen is free again.
        $this->travel(Review::HOLD_SECONDS + 1)->seconds();
        $this->assertSame($cards['applications']->id, $this->onScreen($first));
    }

    public function test_a_session_stops_after_twenty_cards_ten_minutes_or_when_left(): void
    {
        $company = $this->company();
        [$family] = $this->catalog($company);
        foreach (range(1, Review::MAX_CARDS + 3) as $i) {
            $this->draftCard($family, 'T2', "Answer {$i}.");
        }
        $engineer = $this->engineer($company);
        $session = $this->beginReview($engineer);
        foreach (range(1, Review::MAX_CARDS) as $i) {
            $this->onScreen($session);
            $this->decide($session, ['action' => $i % 2 ? 'approve' : 'skip']);
        }
        $this->get(route('review.session', $session))->assertOk()->assertSee('Session done')->assertSee('Enough cards for one session')
            ->assertSee('10 cards decided, 10 skipped')->assertSee('Another session');
        $this->assertSame(['ended', 'cards'], [$session->refresh()->status, $session->end_reason]);

        // Ten minutes: the time on each card counts (at most CARD_SECONDS_CAP per card).
        $session = $this->beginReview($engineer);
        $this->onScreen($session);
        $this->travel(Review::CARD_SECONDS_CAP + 100)->seconds();
        $this->decide($session, ['action' => 'approve']);
        $this->assertSame(Review::CARD_SECONDS_CAP, $session->refresh()->seconds);
        $this->onScreen($session);
        $this->travel(Review::MAX_SECONDS - Review::CARD_SECONDS_CAP)->seconds();
        $this->decide($session, ['action' => 'skip']);
        $this->assertFalse(Decision::query()->latest('id')->first()->fast);
        $this->get(route('review.session', $session))->assertSee('Ten minutes of work');

        // Left for half an hour: it ends by itself; the home offers a new one, not the old one.
        $session = $this->beginReview($engineer);
        $this->onScreen($session);
        $this->travel(Review::IDLE_MINUTES + 1)->minutes();
        $this->get(route('review'))->assertOk()->assertDontSee('Your session is still open');
        $this->assertSame(['ended', 'idle'], [$session->refresh()->status, $session->end_reason]);

        // A new session ends the one still open.
        $open = $this->beginReview($engineer);
        $this->beginReview($engineer);
        $this->assertSame('stopped', $open->refresh()->end_reason);
        $this->assertSame(1, ReviewSession::query()->where('user_id', $engineer->id)->where('status', 'open')->count());

        // Deciding in an ended session does nothing.
        $this->post(route('review.decide', [$open, $cards = Card::query()->where('status', 'open')->value('id')]), ['action' => 'approve'])
            ->assertSessionHas('status', 'This session has ended.');
    }

    public function test_undo_is_refused_once_the_card_changed(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $engineer = $this->engineer($company);
        $session = $this->beginReview($engineer);
        $this->onScreen($session);
        $this->decide($session, ['action' => 'approve']);
        $decision = Decision::query()->sole();

        // The cards are built again and the reviewed card is opened as changed.
        $cards['conflict']->refresh()->forceFill(['status' => 'changed', 'note' => 'A source changed.'])->save();
        $this->post(route('review.undo', [$session, $decision]))
            ->assertSessionHas('status', 'This card changed since, so the decision stays. It can be changed on the knowledge desk.');
        $this->assertNull($decision->refresh()->undone_at);
        $this->assertSame('approved', Fact::query()->find($cards['conflict']->fact_id)->status);

        // A decision of another session, or none: nothing to undo.
        $other = $this->beginReview($engineer);
        $this->post(route('review.undo', [$other, $decision]))->assertSessionHas('status', 'There is no such decision in this session.');
    }

    public function test_the_super_admin_reviews_on_the_companys_behalf_with_a_reason(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id]);

        $this->post(route('review.start'))->assertSessionHasErrors('reason');
        $this->post(route('review.start'), ['reason' => str_repeat('r', Review::BEHALF_MAX + 1)])->assertSessionHasErrors('reason');
        $this->assertSame(0, ReviewSession::query()->count());
        $this->post(route('review.start'), ['reason' => 'Clearing conflicts before the pilot.']);
        $session = ReviewSession::query()->sole();
        $this->assertSame([true, 'Clearing conflicts before the pilot.'], [$session->on_behalf, $session->on_behalf_reason]);

        $this->get(route('review.session', $session))->assertSee('Card 1 of 4')->assertSee("You review on the company's behalf: Clearing conflicts", false);
        $this->decide($session, ['action' => 'approve']);
        $fact = Fact::query()->find($cards['conflict']->fact_id);
        $this->assertSame('On the company\'s behalf: Clearing conflicts before the pilot.', FactEvent::query()->where('fact_id', $fact->id)->latest('id')->value('reason'));
        $this->assertSame(['behalf', 'Reviewed on the company\'s behalf.'], [Decision::query()->sole()->reach, $cards['conflict']->refresh()->note]);
        $this->assertTrue(ActivityEntry::query()->where('action', 'knowledge.fact_approved')->sole()->after['on_behalf']);

        // T4 reaches the Super Admin too (every topic); the summary starts another session with the same reason.
        $this->post(route('review.end', $session));
        $this->get(route('review.session', $session))->assertSee('name="reason" value="Clearing conflicts before the pilot."', false);
    }

    public function test_companies_never_see_or_decide_each_others_cards_and_sessions(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $other = $this->company('Other Co');
        [, $theirCards] = $this->catalog($other, 'their-tags');
        $engineer = $this->engineer($company);
        $this->membershipOf($this->engineer($other, 'Twin'), $other); // a reviewer there too

        $session = $this->beginReview($engineer);
        $this->get(route('review.session', $session))->assertOk()->assertDontSee('their-tags');
        foreach ($theirCards as $card) {
            $this->post(route('review.decide', [$session, $card]), ['action' => 'approve'])->assertSessionHas('status', 'That card is no longer on your screen. Here is the next one.');
            $this->assertSame('open', $card->refresh()->status);
        }

        // A member of both companies working in the other one cannot open this session.
        $both = $this->engineer($company, 'Bo Both');
        \App\Models\Membership::create(['tenant_id' => $other->id, 'user_id' => $both->id, 'level' => 'member',
            'department_id' => $other->departments()->where('name', 'Site Engineer')->value('id'), 'permissions' => ['R1', 'T1', 'T2', 'T3']]);
        $mine = $this->beginReview($both);
        $this->assertSame($company->id, $mine->tenant_id);
        $this->actingAs($both)->withSession([Workspace::SESSION_KEY => $other->id])->get(route('review.session', $mine))->assertNotFound();
        $this->post(route('review.undo', [$mine, 1]))->assertNotFound();
    }

    public function test_the_card_screen_takes_the_same_number_of_queries_whatever_it_rests_on(): void
    {
        $company = $this->company();
        [$family] = $this->catalog($company);
        Card::query()->update(['status' => 'done']);
        $draft = $this->draftCard($family, 'T2', 'Rests on facts.');
        $facts = Fact::query()->orderBy('id')->get();
        \App\Models\CardFact::query()->forceCreate(['tenant_id' => $company->id, 'card_id' => $draft->id, 'fact_id' => $facts[0]->id]);
        $engineer = $this->engineer($company);
        $session = $this->beginReview($engineer);
        $count = function () use ($session) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('review.session', $session))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count();
        $few = $count();
        \App\Models\CardFact::query()->forceCreate(['tenant_id' => $company->id, 'card_id' => $draft->id, 'fact_id' => $facts[1]->id]);
        $this->get(route('review.session', $session))->assertSee('What the answer rests on')->assertSee('Read range: 8 m')->assertSee('Colour: Black');
        $this->assertSame($few, $count());
        $this->assertLessThan(45, $few);
    }

    protected function deskUser(Tenant $company): User
    {
        return $this->member($company, ['name' => 'Kai Desk', 'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()],
            permissions: ['K1', 'K3']);
    }
}
