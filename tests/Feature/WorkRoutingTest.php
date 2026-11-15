<?php

namespace Tests\Feature;

use App\Knowledge\Cards;
use App\Knowledge\CrossCheck;
use App\Knowledge\Gaps;
use App\Knowledge\Queue;
use App\Knowledge\Routing;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Gap;
use App\Models\Review as Decision;
use App\Models\ReviewSession;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use App\Work\Tasks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * Work routing (S8 part 1, system plan 13; docs/WORK.md): a forwarded card
 * reaches the right person or department, a card nobody answers lands on the
 * open board, open questions go there by themselves, claims, assignment with
 * due dates, the 3 and 7 day rules, undo, who sees what, and tenant isolation.
 */
class WorkRoutingTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
    }

    /**
     * MT-100: a conflict on read range (T1), a claim on the colour (T1), and a drafted answer for T4.
     *
     * @return array{0: CatalogFamily, 1: array<string, Card>}
     */
    protected function catalog(Tenant $company): array
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']]);
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/');
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100-'.$company->id.'.pdf', 'outside');
        $this->said($page, 'Read range', '6', 'm');
        $this->said($sheet, 'Read range', '8', 'm');
        $this->said($page, 'Colour', 'Black');
        CrossCheck::product($company->id, 10);
        Cards::family($family);
        $cards = Card::query()->where('tenant_id', $company->id)->where('catalog_family_id', $family->id)->get();

        return [$family, [
            'conflict' => $cards->firstWhere('kind', 'conflict'),
            'claim' => $cards->firstWhere('kind', 'claim'),
            'buyers' => $this->draftCard($family, 'T4', 'Logistics firms buy it.', ['question' => 'buyers']),
        ]];
    }

    protected function engineer(Tenant $company, string $name): User
    {
        return $this->member($company, ['name' => $name], department: 'Site Engineer');
    }

    /** Start a session as $user and decide the card on the screen. */
    protected function forwardInSession(User $user, array $data): ReviewSession
    {
        $this->actingAs($user)->post(route('review.start'))->assertRedirect();
        $session = ReviewSession::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
        $this->get(route('review.session', $session))->assertOk();
        $this->post(route('review.decide', [$session, $session->refresh()->card_id]), ['action' => 'forward'] + $data);

        return $session;
    }

    protected function taskOf(Card $card): Task
    {
        return Task::query()->where('card_id', $card->id)->latest('id')->firstOrFail();
    }

    protected function queueIds(User $user, Tenant $company): array
    {
        return Routing::queue($this->membershipOf($user, $company))->pluck('id')->all();
    }

    public function test_a_card_forwarded_to_a_department_waits_for_the_first_of_its_people_to_claim_it(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $ena = $this->engineer($company, 'Ena Engineer');
        $eli = $this->engineer($company, 'Eli Engineer');
        $sam = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');
        $engineers = $company->departments()->where('name', 'Site Engineer')->value('id');
        $sales = $company->departments()->where('name', 'Sales')->value('id');

        // The forward step offers the people who review cards, and the departments with someone who holds T1 besides Ena.
        $session = ReviewSession::query()->create(['tenant_id' => $company->id, 'user_id' => $ena->id, 'started_at' => now(), 'last_at' => now()]);
        $this->actingAs($ena)->get(route('review.session', $session))->assertOk();
        $this->get(route('review.session', ['session' => $session, 'step' => 'forward']))->assertOk()
            ->assertSee('value="d:'.$engineers.'"', false)->assertDontSee('value="d:'.$sales.'"', false)
            ->assertSee('value="board"', false)->assertSee('value="p:'.$sam->id.'"', false)->assertDontSee('value="p:'.$ena->id.'"', false);
        $this->assertSame($cards['conflict']->id, $session->refresh()->card_id);

        // A department nobody there may answer, or another company's, is refused.
        $other = $this->company('Other Co');
        foreach (['d:'.$sales, 'd:'.$other->departments()->value('id'), 'd:x', 'nowhere'] as $to) {
            $this->post(route('review.decide', [$session, $cards['conflict']]), ['action' => 'forward', 'to' => $to])->assertSessionHasErrors('to');
        }
        $this->assertSame(0, Task::query()->count());

        $this->post(route('review.decide', [$session, $cards['conflict']]), ['action' => 'forward', 'to' => 'd:'.$engineers, 'note' => 'You set this up.'])
            ->assertSessionHas('status', 'Forwarded to Site Engineer. The first of them to claim it has it.');
        $task = $this->taskOf($cards['conflict']);
        $this->assertSame(['open', 'department', $engineers, 1, 'You set this up.'],
            [$task->state, $task->owner_type, (int) $task->owner_department_id, $task->forwards, $task->note]);
        $this->assertNull($cards['conflict']->refresh()->assignee_id);

        // It is in nobody's review queue now: on the board of the department's people who hold T1.
        foreach ([$ena, $eli] as $user) {
            $this->assertNotContains($cards['conflict']->id, $this->queueIds($user, $company));
        }
        $this->assertContains($cards['claim']->id, $this->queueIds($eli, $company));
        $this->assertSame([$task->id], Tasks::board($this->membershipOf($eli, $company))->pluck('id')->all());
        $this->assertSame([], Tasks::board($this->membershipOf($sam, $company))->pluck('id')->all());
        $this->actingAs($eli)->get(route('board'))->assertOk()->assertSee('Read range: 8 m')->assertSee('Site Engineer')
            ->assertSee('You set this up.')->assertSee(route('tasks.claim', $task), false);
        $this->actingAs($sam)->get(route('board'))->assertOk()->assertDontSee('Read range: 8 m');
        $this->actingAs($sam)->get(route('tasks.show', $task))->assertNotFound();
        $this->actingAs($sam)->post(route('tasks.claim', $task))->assertSessionHasErrors('task');

        // Eli claims it first; Ena is too late.
        $this->actingAs($eli)->post(route('tasks.claim', $task))->assertRedirect(route('tasks.show', $task))
            ->assertSessionHas('status', 'Claimed. The card is in your review queue now: review it within 3 days, or it goes back to the board.');
        $this->actingAs($ena)->post(route('tasks.claim', $task))->assertRedirect(route('board'))->assertSessionHas('status', 'Someone claimed it a moment ago.');
        $task->refresh();
        $this->assertSame(['held', 'person', $eli->id, 'claim', 0], [$task->state, $task->owner_type, (int) $task->owner_user_id, $task->held_via, $task->forwards]);
        $this->assertSame($eli->id, (int) $cards['conflict']->refresh()->assignee_id);
        $this->assertContains($cards['conflict']->id, $this->queueIds($eli, $company));
        $this->assertNotContains($cards['conflict']->id, $this->queueIds($ena, $company));

        // "Review it now" opens a session with that card first; deciding it finishes the task, with the credit to Eli.
        $this->actingAs($eli)->get(route('tasks.show', $task))->assertOk()->assertSee('Review it now')->assertSee('Give back to the board');
        $this->post(route('review.start'), ['card' => $cards['conflict']->id])->assertRedirect();
        $session = ReviewSession::query()->where('user_id', $eli->id)->latest('id')->firstOrFail();
        $this->assertSame($cards['conflict']->id, $session->card_id);
        $this->post(route('review.decide', [$session, $cards['conflict']]), ['action' => 'approve'])->assertRedirect();
        $task->refresh();
        $this->assertSame(['done', 'answered', $eli->id, null], [$task->state, $task->end_reason, (int) $task->done_by, $task->active_key]);

        // The task's history, from the activity log.
        $this->assertSame(['task.forwarded', 'task.claimed', 'task.done'],
            ActivityEntry::query()->where('subject_type', 'task')->where('subject_id', $task->id)->orderBy('id')->pluck('action')->all());
        $this->actingAs($eli)->get(route('tasks.show', $task))->assertNotFound(); // ended: only the task desk sees it now
        $this->actingAs($this->ceo($company))->get(route('tasks.show', $task))->assertOk()
            ->assertSee('forwarded a task')->assertSee('claimed a task')->assertSee('finished a task')->assertSee('Answered');
    }

    public function test_two_forwards_without_an_answer_send_the_card_to_the_open_board_and_the_ceo_sees_it(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $ena = $this->engineer($company, 'Ena Engineer');
        $eli = $this->engineer($company, 'Eli Engineer');
        $sam = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');
        $ceo = $this->ceo($company);

        $this->forwardInSession($ena, ['to' => 'p:'.$eli->id]);
        $task = $this->taskOf($cards['conflict']);
        $this->assertSame(['held', $eli->id, 'forward', 1], [$task->state, (int) $task->owner_user_id, $task->held_via, $task->forwards]);

        // Eli passes it on from the task page: the page warns, and the second forward lands on the open board.
        $this->actingAs($eli)->get(route('tasks.show', ['task' => $task, 'step' => 'forward']))->assertOk()
            ->assertSee('Forwarding it to a person or a department now sends it to the open board instead');
        $this->post(route('tasks.forward', $task), ['to' => 'p:'.$eli->id])->assertSessionHasErrors('to');
        $this->post(route('tasks.forward', $task), ['to' => 'p:'.$sam->id])
            ->assertSessionHas('status', 'This was forwarded twice without an answer, so it went to the open board instead of to Sam Sales. Anyone who may answer it can claim it there, and the CEO sees it.');
        $task->refresh();
        $this->assertSame(['open', 'board', 2], [$task->state, $task->owner_type, $task->forwards]);
        $this->assertNotNull($task->escalated_at);
        $this->assertNull($cards['conflict']->refresh()->assignee_id);
        $this->assertSame(['owner' => 'The open board', 'kind' => 'Review card', 'card' => $cards['conflict']->id, 'forwards' => 2, 'asked_for' => 'Sam Sales'],
            ActivityEntry::query()->where('action', 'task.escalated')->sole()->after);

        // Everyone who holds T1 sees it on the board (Ena too); Sam does not hold T1.
        $this->assertContains($task->id, Tasks::board($this->membershipOf($ena, $company))->pluck('id')->all());
        $this->assertSame([], Tasks::board($this->membershipOf($sam, $company))->pluck('id')->all());

        // The CEO's task desk counts it and lists it under "Forwarded twice".
        $this->assertSame(1, Tasks::counts($company)['escalated']);
        $this->actingAs($ceo)->get(route('tasks', ['flag' => 'escalated']))->assertOk()->assertSee('Read range: 8 m')->assertSee('Forwarded twice');

        // A claim starts the count again: one more forward is a forward.
        $this->actingAs($ena)->post(route('tasks.claim', $task));
        $this->post(route('tasks.forward', $task), ['to' => 'p:'.$eli->id])->assertSessionHas('status', 'Forwarded to Eli Engineer. It waits for them now.');
        $this->assertSame(['held', $eli->id, 1], [$task->refresh()->state, (int) $task->owner_user_id, $task->forwards]);

        // Sending to the board is not a forward, and the holder can give it back.
        $this->actingAs($eli)->post(route('tasks.forward', $task), ['to' => 'board'])
            ->assertSessionHas('status', 'Sent to the open board. Anyone who may answer it can claim it there.');
        $this->assertSame(['open', 'board', 1], [$task->refresh()->state, $task->owner_type, $task->forwards]);
        $this->post(route('tasks.forward', $task), ['to' => 'board'])->assertSessionHas('status', 'You no longer have this task.');
        $this->post(route('tasks.claim', $task));
        $this->post(route('tasks.give-back', $task))->assertSessionHas('status', 'Given back to the open board.');
        $this->assertSame(['open', 'board'], [$task->refresh()->state, $task->owner_type]);
    }

    public function test_an_open_question_lands_on_the_board_and_is_done_when_an_answer_is_found_true(): void
    {
        $company = $this->company();
        [$family] = $this->catalog($company);
        $sam = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');    // R2, T4
        $ena = $this->engineer($company, 'Ena Engineer');                                  // R2, not T4
        $web = $this->member($company, ['name' => 'Wes Web'], department: 'Website Admin'); // no R1 or R2
        $gap = Gap::query()->create(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'gap_key' => Gaps::key('question', $family->id, 'buyers'),
            'kind' => 'question', 'question' => 'buyers', 'detail' => 'Which industries buy it.', 'status' => 'open', 'found_at' => now()]);

        Tasks::syncQuestions($family);
        Tasks::syncQuestions($family); // once only
        $task = Task::query()->where('gap_id', $gap->id)->sole();
        $this->assertSame(['question', 'open', 'board', 'T4', null], [$task->kind, $task->state, $task->owner_type, $task->topic, $task->created_by]);
        $this->assertSame(['owner' => 'The open board', 'kind' => 'Open question', 'family' => 'Tags', 'question' => 'Who typically buys this family, and in which industries?'],
            ActivityEntry::query()->where('action', 'task.opened')->sole()->after);
        $this->assertSame('system', ActivityEntry::query()->where('action', 'task.opened')->value('actor'));

        // Sam holds T4 and adds knowledge: it is on his board. Ena does not hold T4; Wes has no board at all.
        $this->assertSame([$task->id], Tasks::board($this->membershipOf($sam, $company))->pluck('id')->all());
        $this->assertSame([], Tasks::board($this->membershipOf($ena, $company))->pluck('id')->all());
        $this->actingAs($web)->get(route('board'))->assertNotFound();
        $page = $this->actingAs($sam)->get(route('board'))->assertOk()->assertSee('Who typically buys this family')->assertSee('about 5 min')->getContent();
        $this->assertStringContainsString('href="'.route('board').'"', $page); // Board in the navigation

        $this->post(route('tasks.claim', $task))->assertSessionHas('status', 'Claimed. Answer it in your own words within 3 days, or it goes back to the board.');
        $this->get(route('tasks.show', $task))->assertOk()->assertSee('Answer it in your words')
            ->assertSee(route('review.add', ['family' => $family->id, 'question' => 'buyers']), false)->assertSee('Which industries buy it.');

        // Adding an answer counts as working on it: the 3 days start again.
        $this->travel(2)->days();
        Tasks::answered($company, $sam, $family, 'buyers');
        $this->assertTrue($task->refresh()->owned_at->isSameMinute(now()));

        // A colleague finds Sam's answer true: the gap closes and the task is done, with Sam's name.
        Card::query()->forceCreate(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'card_key' => hash('sha256', 'added-buyers'),
            'kind' => 'added', 'topic' => 'T4', 'lane' => 3, 'question' => 'buyers', 'statement' => 'Logistics and retail buy it.', 'status' => 'done',
            'outcome' => 'approved', 'added_by' => $sam->id, 'reviewed_by' => $ena->id, 'reviewed_at' => now(), 'signature' => str_repeat('c', 64), 'opened_at' => now()]);
        $gap->update(['status' => 'closed', 'closed_at' => now()]);
        Tasks::syncQuestions($family);
        $task->refresh();
        $this->assertSame(['done', 'gap_closed', $sam->id], [$task->state, $task->end_reason, (int) $task->done_by]);

        // The gap opens again: a new task on the board. Dismissed: that one is cancelled.
        $gap->update(['status' => 'open', 'closed_at' => null]);
        Tasks::syncQuestions($family);
        $again = Task::query()->where('gap_id', $gap->id)->active()->sole();
        $this->assertNotSame($task->id, $again->id);
        Gaps::dismiss($gap, $this->ceo($company), $company, 'Not asked for this family');
        $this->assertSame(['cancelled', 'gap_dismissed'], [$again->refresh()->state, $again->end_reason]);
        Gaps::reopen($gap->refresh(), User::factory()->superAdmin()->create(), $company);
        $this->assertSame(1, Task::query()->where('gap_id', $gap->id)->active()->count());
    }

    public function test_the_sweep_returns_old_claims_and_lost_holders_and_flags_long_waits_once(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $ena = $this->engineer($company, 'Ena Engineer');
        $eli = $this->engineer($company, 'Eli Engineer');
        $this->forwardInSession($ena, ['to' => 'board']);
        $board = $this->taskOf($cards['conflict']);
        $this->actingAs($eli)->post(route('tasks.claim', $board));

        // Two days: nothing. Three days: back to the board, and the card leaves Eli's queue.
        $this->travel(2)->days();
        $this->assertSame(['ended' => 0, 'returned' => 0, 'flagged' => 0], Tasks::sweep());
        $this->travel(1)->days();
        $this->assertSame(['ended' => 0, 'returned' => 1, 'flagged' => 0], Tasks::sweep());
        $this->assertSame(['open', 'board'], [$board->refresh()->state, $board->owner_type]);
        $this->assertNull($cards['conflict']->refresh()->assignee_id);
        $entry = ActivityEntry::query()->where('action', 'task.expired')->sole();
        $this->assertSame(['system', null, 3], [$entry->actor, $entry->user_id, $entry->after['days']]);

        // A forwarded card whose person loses R1 goes to the board at the next sweep.
        $this->travel(-3)->days();
        $this->forwardInSession($ena, ['to' => 'p:'.$eli->id]); // the drafted answer (T4, nobody holds it, so it reaches Ena)
        $claim = $this->taskOf($cards['buyers']);
        $this->membershipOf($eli, $company)->update(['permissions' => ['R2', 'T1']]);
        $this->travel(3)->days();
        Tasks::sweep();
        $this->assertSame(['open', 'board'], [$claim->refresh()->state, $claim->owner_type]);
        $this->assertSame('can no longer answer it', ActivityEntry::query()->where('action', 'task.returned')->sole()->after['why']);

        // Seven days with one owner: flagged once, and the CEO sees it.
        $this->travel(7)->days();
        $this->assertSame(2, Tasks::sweep()['flagged']);
        $this->assertSame(0, Tasks::sweep()['flagged']);
        $this->assertSame(2, ActivityEntry::query()->where('action', 'task.flagged')->count());
        $this->flushSession(); // a new sign-in after the days passed
        $this->actingAs($this->ceo($company))->get(route('tasks', ['flag' => 'flagged']))->assertOk()->assertSee('Waiting long');

        // A card decided on the desk, or retired, ends its task at the next sweep.
        Card::query()->whereKey($cards['conflict']->id)->update(['status' => 'done', 'reviewed_by' => $ena->id, 'reviewed_at' => now()]);
        Card::query()->whereKey($cards['buyers']->id)->update(['status' => 'retired']);
        $this->assertSame(2, Tasks::sweep()['ended']);
        $this->assertSame(['done', 'decided_elsewhere', $ena->id], [$board->refresh()->state, $board->end_reason, (int) $board->done_by]);
        $this->assertSame(['cancelled', 'card_gone'], [$claim->refresh()->state, $claim->end_reason]);
        $this->assertSame(0, Task::query()->active()->count());
    }

    public function test_managers_assign_tasks_with_a_due_date_and_others_cannot(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $ena = $this->engineer($company, 'Ena Engineer');
        $eli = $this->engineer($company, 'Eli Engineer');
        $ceo = $this->ceo($company);
        $lead = $this->member($company, ['name' => 'Lea Lead'], permissions: ['C4']);
        $this->forwardInSession($ena, ['to' => 'p:'.$eli->id]);
        $task = $this->taskOf($cards['conflict']);

        // Only the Super Admin, CEOs and C4 open the task desk and assign.
        $this->actingAs($ena)->get(route('tasks'))->assertNotFound();
        $this->actingAs($ena)->post(route('tasks.assign', $task), ['to' => 'board'])->assertNotFound();
        $this->actingAs($lead)->get(route('tasks'))->assertOk()->assertSee('Read range: 8 m')->assertSee('Eli Engineer');
        $this->actingAs($ceo)->get(route('tasks'))->assertOk()->assertSee('Who has what');
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get(route('tasks'))->assertNotFound(); // on the platform
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->get(route('tasks.show', $task))->assertOk()->assertSee('Give it to someone');

        // A due date in the past, a bad date, or a person who may not review cards is refused.
        $this->actingAs($ceo)->get(route('tasks.show', ['task' => $task, 'step' => 'assign']))->assertOk()->assertSee('Back to the topic\'s people', false);
        foreach ([['due' => today()->subDay()->toDateString()], ['due' => '2026-02-31'], ['due' => 'soon']] as $bad) {
            $this->post(route('tasks.assign', $task), ['to' => 'p:'.$ena->id] + $bad)->assertSessionHasErrors('due');
        }
        $this->post(route('tasks.assign', $task), ['to' => 'p:'.$ceo->id])->assertSessionHasErrors('to');

        // Given to Ena with a due date: not a forward, so the count starts again.
        $due = today()->addDays(2)->toDateString();
        $this->post(route('tasks.assign', $task), ['to' => 'p:'.$ena->id, 'due' => $due, 'note' => 'Before the pilot.'])
            ->assertSessionHas('status', 'Given to Ena Engineer, due '.today()->addDays(2)->format('j M Y').'.');
        $task->refresh();
        $this->assertSame(['held', $ena->id, 'assign', 0, $due], [$task->state, (int) $task->owner_user_id, $task->held_via, $task->forwards, $task->due_on->toDateString()]);
        $this->assertSame($ena->id, (int) $cards['conflict']->refresh()->assignee_id);
        $this->post(route('tasks.assign', $task), ['to' => 'p:'.$ena->id, 'due' => $due])->assertSessionHas('status', 'Nothing changed.');
        $this->post(route('tasks.assign', $task), ['to' => 'p:'.$ena->id])->assertSessionHas('status', 'Due date removed.');
        $this->assertSame(1, ActivityEntry::query()->where('action', 'task.due_changed')->count());

        // Past its due date: flagged, and shown as past due.
        $this->post(route('tasks.assign', $task), ['to' => 'p:'.$ena->id, 'due' => $due]);
        $this->travel(3)->days();
        $this->assertSame(1, Tasks::sweep()['flagged']);
        $this->assertSame(['why' => 'past its due date', 'due_on' => $due], array_intersect_key(ActivityEntry::query()->where('action', 'task.flagged')->sole()->after, ['why' => 1, 'due_on' => 1]));
        $this->flushSession(); // a new sign-in after the days passed
        $this->actingAs($ceo)->get(route('tasks', ['flag' => 'overdue']))->assertOk()->assertSee('Past due');

        // Back to the topic's people: the task ends and the card is in their queues again.
        $this->post(route('tasks.assign', $task), ['to' => 'queue'])->assertSessionHas('status', 'Given back to the topic\'s people: the card is in their review queues again.');
        $this->assertSame(['cancelled', 'given_back'], [$task->refresh()->state, $task->end_reason]);
        $this->assertContains($cards['conflict']->id, $this->queueIds($eli, $company));
    }

    public function test_undo_puts_the_task_back_as_it_was(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $ena = $this->engineer($company, 'Ena Engineer');
        $eli = $this->engineer($company, 'Eli Engineer');

        // Undo a send to the board: the task ends and the card is back on Ena's screen.
        $session = $this->forwardInSession($ena, ['to' => 'board']);
        $task = $this->taskOf($cards['conflict']);
        $this->assertSame('open', $task->state);
        $this->post(route('review.undo', [$session, Decision::query()->where('action', 'forward')->sole()]))
            ->assertSessionHas('status', 'Undone: the card waits for a decision again.');
        $this->assertSame(['cancelled', 'undone', null], [$task->refresh()->state, $task->end_reason, $task->active_key]);
        $this->assertContains($cards['conflict']->id, $this->queueIds($ena, $company));

        // Undo the decision that finished a claimed task: the task is held again.
        $session = $this->forwardInSession($ena, ['to' => 'board']);
        $task = $this->taskOf($cards['conflict']);
        $this->actingAs($eli)->post(route('tasks.claim', $task));
        $this->post(route('review.start'), ['card' => $cards['conflict']->id]);
        $eliSession = ReviewSession::query()->where('user_id', $eli->id)->latest('id')->firstOrFail();
        $this->post(route('review.decide', [$eliSession, $cards['conflict']]), ['action' => 'approve']);
        $this->assertSame('done', $task->refresh()->state);
        $this->post(route('review.undo', [$eliSession, Decision::query()->where('user_id', $eli->id)->sole()]))
            ->assertSessionHas('status', 'Undone: the card waits for a decision again.');
        $this->assertSame(['held', $eli->id, null], [$task->refresh()->state, (int) $task->owner_user_id, $task->done_by]);

        // A task that moved since keeps the decision.
        $this->post(route('review.decide', [$eliSession->refresh(), $cards['conflict']]), ['action' => 'approve']);
        Task::query()->whereKey($task->id)->update(['note' => 'changed']);
        $this->post(route('review.undo', [$eliSession, Decision::query()->where('user_id', $eli->id)->whereNull('undone_at')->sole()]))
            ->assertSessionHas('status', 'The task of this card changed since, so the decision stays.');
        $this->assertSame('done', $cards['conflict']->refresh()->status);
    }

    public function test_giving_cards_on_the_review_queue_moves_their_tasks(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $ena = $this->engineer($company, 'Ena Engineer');
        $eli = $this->engineer($company, 'Eli Engineer');
        $ceo = $this->ceo($company);
        $this->forwardInSession($ena, ['to' => 'board']);
        $task = $this->taskOf($cards['conflict']);

        Queue::assign($company, $ceo, Card::query()->whereKey($cards['conflict']->id), $eli->id, null);
        $this->assertSame(['held', $eli->id, 'assign'], [$task->refresh()->state, (int) $task->owner_user_id, $task->held_via]);
        $this->assertContains($cards['conflict']->id, $this->queueIds($eli, $company));

        Queue::assign($company, $ceo, Card::query()->whereKey($cards['conflict']->id), null, null);
        $this->assertSame(['cancelled', 'given_back'], [$task->refresh()->state, $task->end_reason]);
        $this->assertContains($cards['conflict']->id, $this->queueIds($ena, $company));
    }

    public function test_companies_never_see_or_change_each_others_tasks(): void
    {
        $company = $this->company();
        [, $cards] = $this->catalog($company);
        $ena = $this->engineer($company, 'Ena Engineer');
        $this->engineer($company, 'Eli Engineer');
        $this->forwardInSession($ena, ['to' => 'board']);
        $task = $this->taskOf($cards['conflict']);

        $other = $this->company('Other Co');
        $this->catalog($other);
        $olga = $this->engineer($other, 'Olga Other');
        $boss = $this->ceo($other);
        $this->assertSame([], Tasks::board($this->membershipOf($olga, $other))->pluck('id')->all());
        $this->actingAs($olga)->get(route('board'))->assertOk()->assertDontSee('Read range: 8 m');
        foreach ([$olga, $boss] as $user) {
            $this->actingAs($user)->get(route('tasks.show', $task))->assertNotFound();
            $this->post(route('tasks.claim', $task))->assertNotFound();
            $this->post(route('tasks.forward', $task), ['to' => 'board'])->assertNotFound();
            $this->post(route('tasks.give-back', $task))->assertNotFound();
        }
        $this->actingAs($boss)->post(route('tasks.assign', $task), ['to' => 'board'])->assertNotFound();
        $this->actingAs($boss)->get(route('tasks'))->assertOk()->assertDontSee('Read range: 8 m');
        $this->assertSame(['open', 'board'], [$task->refresh()->state, $task->owner_type]);
        $this->assertSame(0, Tasks::counts($other)['board']);
    }

    public function test_the_board_and_the_task_desk_take_the_same_number_of_queries_however_many_tasks(): void
    {
        $company = $this->company();
        [$family] = $this->catalog($company);
        $sam = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');
        $ceo = $this->ceo($company);
        $count = function (User $user, string $url) {
            $this->actingAs($user)->get($url)->assertOk(); // warm up
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $gap = fn (string $q) => Gap::query()->create(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'gap_key' => Gaps::key('question', $family->id, $q),
            'kind' => 'question', 'question' => $q, 'detail' => 'Missing.', 'status' => 'open', 'found_at' => now()]);

        $gap('buyers');
        Tasks::syncQuestions($family);
        [$board, $desk] = [$count($sam, route('board')), $count($ceo, route('tasks'))];
        foreach (['customer_questions', 'misunderstandings', 'competitors'] as $q) {
            $gap($q);
        }
        Tasks::syncQuestions($family);
        $this->assertSame(4, Tasks::board($this->membershipOf($sam, $company))->count());
        $this->assertSame($board, $count($sam, route('board')));
        $this->assertSame($desk, $count($ceo, route('tasks')));
    }
}
