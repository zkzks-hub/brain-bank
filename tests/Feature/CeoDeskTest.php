<?php

namespace Tests\Feature;

use App\Desk\Overview;
use App\Jobs\WithdrawPublicFacts;
use App\Knowledge\CrossCheck;
use App\Knowledge\FactDesk;
use App\Models\ActivityEntry;
use App\Models\CatalogFamily;
use App\Models\Department;
use App\Models\Fact;
use App\Models\FactEvent;
use App\Models\Review as Decision;
use App\Models\ReviewSession;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Publishing\Batches;
use App\Publishing\Preview;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * The CEO desk (S9 part 3, system plan 6.2; docs/DESK.md): the overview on the
 * dashboard, the public preview with one-tap keep internal, and the task
 * desk's "who has what" by person and department. Who may open each, tenant
 * isolation, escaping, and a fixed number of queries.
 */
class CeoDeskTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
    }

    /** Products 10 and 11 of the family "Tags": five facts in all (read range, IP rating, mounting surface, colour; chip). */
    private function catalog(Tenant $company, array $titles = [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']]): CatalogFamily
    {
        $family = $this->family($company, $titles);
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100.pdf');
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/');
        $this->said($sheet, 'Read range', '6', 'm');
        $this->said($sheet, 'IP rating', 'IP68');
        $this->said($page, 'Mounting surface', 'metal containers', null, 'application');
        $this->said($page, 'Colour', 'black', null, 'other');
        $sheet11 = $this->source($company, 11, 'datasheet', 'https://maker.example/mt200.pdf');
        $this->said($sheet11, 'Chip', 'Monza R6');
        foreach ([10, 11] as $site) {
            CrossCheck::product($company->id, $site);
        }

        return $family;
    }

    private function fact(Tenant $company, int $siteId, string $key): Fact
    {
        return Fact::query()->where('tenant_id', $company->id)->where('site_id', $siteId)->where('attribute_key', $key)->firstOrFail();
    }

    private function editor(Tenant $company): User
    {
        return $this->member($company, ['name' => 'Pia Prepare'], permissions: ['K1', 'K3', 'K4']);
    }

    /** Approve and make public the facts, then a batch prepared by $editor and signed by $ceo puts them in the public copy. */
    private function publish(Tenant $company, User $editor, User $ceo, array $facts): void
    {
        $this->signedPolicy($company);
        foreach ($facts as [$site, $key]) {
            $fact = $this->fact($company, $site, $key);
            FactDesk::decide($fact, $editor, $company, 'approve');
            FactDesk::visibility($fact->refresh(), $editor, $company, 'public', 'On the datasheet.');
        }
        $batch = Batches::prepare($company, $editor);
        $this->actingAs($ceo)->post(route('publish.sign', $batch->id), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('published', $batch->refresh()->status);
    }

    private function reviewed(Tenant $company, User $user, CatalogFamily $family, array $decisions, $at): void
    {
        $session = ReviewSession::query()->create(['tenant_id' => $company->id, 'user_id' => $user->id, 'status' => 'ended',
            'started_at' => $at, 'last_at' => $at, 'ended_at' => $at, 'decided' => count($decisions), 'seconds' => 300]);
        foreach ($decisions as $i => [$action, $undone]) {
            Decision::query()->create(['tenant_id' => $company->id, 'review_session_id' => $session->id,
                'card_id' => $this->draftCard($family, 'T2', "Done card {$session->id}-{$i}", ['status' => 'done'])->id,
                'user_id' => $user->id, 'action' => $action, 'reach' => 'topic', 'seconds' => 20, 'fast' => false,
                'created_at' => $at, 'undone_at' => $undone ? $at : null]);
        }
    }

    private function task(Tenant $company, array $fields): Task
    {
        return Task::query()->forceCreate($fields + ['tenant_id' => $company->id, 'kind' => 'question', 'state' => 'open',
            'owner_type' => 'board', 'owned_at' => now()->subDay()]);
    }

    // The overview

    public function test_the_ceo_dashboard_is_the_overview_of_coverage_activity_waiting_cards_publishing_and_tasks(): void
    {
        Queue::fake([WithdrawPublicFacts::class]);
        $company = $this->company('Acme Sensors');
        $family = $this->catalog($company);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer', permissions: ['R1', 'T2']);
        $sam = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales', permissions: ['R1', 'T4']);
        $this->publish($company, $editor, $ceo, [[10, 'read range'], [10, 'ip rating']]);

        // Two cards decided this week by Ena (one more undone, one skip: not counted); one by Sam ten days ago (not counted).
        $this->reviewed($company, $ena, $family, [['approve', false], ['correct', false], ['approve', true], ['skip', false]], now()->subDays(2));
        $this->reviewed($company, $sam, $family, [['approve', false]], now()->subDays(10));
        // Waiting: two T2 cards nobody holds, one card given to Sam.
        $this->draftCard($family, 'T2', 'Waiting one');
        $this->draftCard($family, 'T2', 'Waiting two');
        $this->draftCard($family, 'T4', 'Given to Sam', ['assignee_id' => $sam->id]);
        // Tasks: one held by Ena past its due date and flagged, one with the Sales department, one forwarded twice on the board.
        $this->task($company, ['state' => 'held', 'owner_type' => 'person', 'owner_user_id' => $ena->id, 'due_on' => today()->subDay(), 'flagged_at' => now()]);
        $sales = Department::query()->where('tenant_id', $company->id)->where('name', 'Sales')->value('id');
        $this->task($company, ['owner_type' => 'department', 'owner_department_id' => $sales]);
        $this->task($company, ['escalated_at' => now()]);

        // Another company's work never shows.
        $other = $this->company('Other Co');
        $this->family($other, [77 => ['Secret reader', 'SR-1']], 'readers');
        $this->member($other, ['name' => 'Olga Other'], permissions: ['R1', 'T2']);

        $n = Overview::for($company);
        $this->assertSame(['facts' => 5, 'checked' => 2, 'conflicts' => 0, 'waiting' => 3, 'gaps' => 0], $n['coverage']['totals']);
        $this->assertSame([2, 5, 2], [$n['coverage']['families'][0]['products'], $n['coverage']['families'][0]['facts'], $n['coverage']['families'][0]['checked']]);
        $this->assertSame(['Ena Engineer'], $n['activity']['people']->pluck('name')->all());
        $this->assertSame([1, 5, 2, 'Site Engineer'], [$n['activity']['people'][0]['sessions'], $n['activity']['people'][0]['minutes'], $n['activity']['people'][0]['decided'], $n['activity']['people'][0]['department']]);
        $this->assertSame(['Site Engineer'], $n['activity']['departments']->pluck('name')->all());
        $this->assertSame([['Sam Sales', 1, 0], ['Ena Engineer', 0, 2]], $n['waiting']['people']->map(fn ($r) => [$r['name'], $r['given'], $r['topics']])->all());
        $this->assertSame([2, 1], [$n['public']['added'], $n['public']['batches']->count()]);
        $this->assertSame([1, 1, 1, 1], [$n['tasks']['flagged'], $n['tasks']['escalated'], $n['tasks']['overdue'], $n['tasks']['departments']]);

        $this->actingAs($ceo)->get('/')->assertOk()
            ->assertSee('Coverage by family')->assertSee('Tags')->assertSee('2 of 5 facts checked')->assertSee('40%')
            ->assertSee('By department')->assertSee('Site Engineer')->assertSee('Ena Engineer')
            ->assertSee('Cards waiting per person')->assertSee('1 given to them, 0 in their topics')
            ->assertSee('Public, last 7 days')->assertSee('Batch 1')->assertSee('signed by Cleo Ceo')
            ->assertSee('Tasks needing a look')->assertSee('1 waiting too long, 1 forwarded twice')
            ->assertSee('href="'.route('publish.preview').'"', false)
            ->assertSee('href="'.route('people.show', $this->membershipOf($ena, $company)->id).'"', false)
            ->assertDontSee('Sample numbers.')->assertDontSee('Secret reader')->assertDontSee('Olga Other')
            ->assertDontSee('Sam Sales</a></th>', false) // Sam's session was ten days ago
            ->assertDontSee('style="', false)->assertDontSee('<script', false);

        // Every link of the overview opens for the CEO.
        foreach (['knowledge.queue', 'knowledge.facts', 'publish.preview', 'tasks', 'activity.summary', 'knowledge.families'] as $name) {
            $this->get(route($name))->assertOk();
        }

        // The Super Admin inside the company sees it too; a reviewer and a K3 person keep their own dashboard.
        $this->actingAs(User::factory()->superAdmin()->create())->withSession([Workspace::SESSION_KEY => $company->id])
            ->get('/')->assertOk()->assertSee('Coverage by family')->assertSee('Ena Engineer');
        $this->actingAs($ena)->get('/')->assertOk()->assertDontSee('Coverage by family')->assertSee('Waiting for you');
        $this->actingAs($editor)->get('/')->assertOk()->assertDontSee('Coverage by family');
        $this->assertFalse(Overview::canSee($ena, $company));
    }

    public function test_the_overview_opens_on_an_empty_company_and_in_a_fixed_number_of_queries(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $this->actingAs($ceo)->get('/')->assertOk()
            ->assertSee('No product family has an export from the site yet')
            ->assertSee('Nobody decided a review card in the last 7 days')
            ->assertSee('No card waits for anyone')
            ->assertSee('No publish batch went out in the last 7 days');

        $count = function () use ($ceo) {
            DB::connection('core')->flushQueryLog();
            DB::connection('core')->enableQueryLog();
            $this->actingAs($ceo)->get('/')->assertOk();
            $n = count(DB::connection('core')->getQueryLog());
            DB::connection('core')->disableQueryLog();

            return $n;
        };
        $family = $this->catalog($company);
        $this->reviewed($company, $this->member($company, ['name' => 'Rev 0'], department: 'Sales', permissions: ['R1', 'T2']), $family, [['approve', false]], now()->subDay());
        $this->draftCard($family, 'T2', 'Waiting');
        $few = $count();
        $more = $this->family($company, [20 => ['Reader A', 'RA'], 21 => ['Reader B', 'RB']], 'readers');
        $this->draftCard($more, 'T2', 'One more');
        foreach (range(1, 3) as $i) {
            $this->reviewed($company, $this->member($company, ['name' => "Rev {$i}"], department: 'Site Engineer', permissions: ['R1', 'T2']), $more, [['approve', false]], now()->subDay());
        }
        $this->assertSame($few, $count(), 'The overview runs more queries as the company grows.');
        $this->assertLessThan(60, $few);
    }

    // The public preview

    public function test_the_public_preview_shows_the_public_copy_by_product_and_searches_it(): void
    {
        Queue::fake([WithdrawPublicFacts::class]);
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company);
        $this->publish($company, $editor, $ceo, [[10, 'read range'], [10, 'ip rating'], [10, 'mounting surface'], [11, 'chip']]);
        // Approved and public but not in a batch yet: not in the preview.
        $colour = $this->fact($company, 10, 'color');
        FactDesk::decide($colour, $editor, $company, 'approve');

        $this->actingAs($ceo)->get(route('publish.preview'))->assertOk()
            ->assertSee('4 facts on 2 products, from batch 1')
            ->assertSee('MT-100 tag')->assertSee('MT-200 tag')->assertSee('Monza R6')->assertSee('6 m')
            ->assertSee('Keep internal: Read range of MT-100 tag')->assertDontSee('black')
            ->assertSee('href="'.route('knowledge.facts.show', $this->fact($company, 11, 'chip')->id).'"', false)
            ->assertSee('href="http://rfid.local/p/10/"', false)
            ->assertSee('<nav class="subnav subnav-wrap" aria-label="Publish">', false)
            ->assertDontSee('style="', false);

        // Search by value, attribute or code; matches are marked; kind and family narrow it.
        $this->get(route('publish.preview', ['q' => 'ip68']))->assertOk()->assertSee('MT-100 tag')->assertDontSee('MT-200 tag')
            ->assertSee('<mark>IP68</mark>', false);
        $this->get(route('publish.preview', ['q' => 'MT-200']))->assertOk()->assertSee('MT-200 tag')->assertDontSee('MT-100 tag');
        $this->get(route('publish.preview', ['kind' => 'application']))->assertOk()->assertSee('metal containers')->assertDontSee('IP68')
            ->assertDontSee('MT-200 tag')->assertSee('Showing its application facts only.');
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->sole();
        $this->get(route('publish.preview', ['family' => $family->id]))->assertOk()->assertSee('MT-200 tag');
        $this->get(route('publish.preview', ['q' => 'nothing like this']))->assertOk()->assertSee('Nothing in the public copy matches');
        // Odd input is ignored or bounded, never an error.
        $this->get(route('publish.preview', ['q' => ['x'], 'kind' => 'secret', 'family' => '999999']))->assertOk()->assertSee('MT-200 tag');
        $this->get(route('publish.preview', ['q' => str_repeat('a', 500)]))->assertOk();
        $this->get(route('publish.preview', ['q' => '%']))->assertOk()->assertSee('Nothing in the public copy matches');

        // Pages of products, by name.
        $this->assertSame(['MT-100 tag', 'MT-200 tag'], Preview::products($company->id)->pluck('title')->all());
    }

    public function test_keep_internal_takes_a_fact_out_of_the_public_copy_in_one_tap(): void
    {
        Queue::fake([WithdrawPublicFacts::class]);
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $this->publish($company, $editor, $ceo, [[10, 'read range'], [10, 'ip rating']]);
        $range = $this->fact($company, 10, 'read range');

        $this->actingAs($ceo)->post(route('publish.preview.internal'), ['fact' => $range->id, 'q' => 'MT', 'kind' => 'spec', 'cursor' => 'javascript:alert(1)'])
            ->assertRedirect(route('publish.preview', ['q' => 'MT', 'kind' => 'spec']))
            ->assertSessionHas('status', fn ($s) => str_starts_with($s, '"Read range" of MT-100 tag is internal now and left the public copy.'));
        $this->assertSame('internal', $range->refresh()->visibility);
        $this->assertNull(Preview::row($company->id, $range->id));
        $this->assertNotNull(Preview::row($company->id, $this->fact($company, 10, 'ip rating')->id));
        $event = FactEvent::query()->where('fact_id', $range->id)->where('action', 'made_internal')->sole();
        $this->assertSame([$ceo->id, 'Kept internal from the public preview.'], [(int) $event->user_id, $event->reason]);
        $this->assertSame(1, ActivityEntry::query()->where('action', 'knowledge.fact_made_internal')->where('user_id', $ceo->id)->count());
        $this->get(route('publish.preview'))->assertOk()->assertDontSee('Keep internal: Read range');

        // A second tap, or a fact that is not in this company's public copy: nothing changes.
        $this->post(route('publish.preview.internal'), ['fact' => $range->id])->assertSessionHas('status', 'That fact is not in the public copy any more.');
        $other = $this->company('Other Co');
        $this->catalog($other, [10 => ['Their tag', 'TT-1'], 11 => ['Their reader', 'TR-1']]);
        $theirs = $this->fact($other, 10, 'read range');
        FactDesk::decide($theirs, User::factory()->superAdmin()->create(), $other, 'approve');
        $this->post(route('publish.preview.internal'), ['fact' => $theirs->id])->assertSessionHas('status', 'That fact is not in the public copy any more.');
        $this->post(route('publish.preview.internal'), ['fact' => 'abc'])->assertSessionHasErrors('fact');
        $this->assertSame(1, FactEvent::query()->where('action', 'made_internal')->count());

        // A fact made internal elsewhere whose withdrawal did not run yet: the tap runs it.
        $ip = $this->fact($company, 10, 'ip rating');
        DB::table('facts')->where('id', $ip->id)->update(['visibility' => 'internal']);
        $this->post(route('publish.preview.internal'), ['fact' => $ip->id])->assertSessionHas('status', fn ($s) => str_contains($s, 'left the public copy'));
        $this->assertNull(Preview::row($company->id, $ip->id));
    }

    public function test_who_opens_the_preview_and_what_it_escapes(): void
    {
        Queue::fake([WithdrawPublicFacts::class]);
        $company = $this->company();
        $this->catalog($company, [10 => ['<b>Bold</b> tag', '<i>X</i>'], 11 => ['MT-200 tag', 'MT-200']]);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company);
        $this->publish($company, $editor, $ceo, [[10, 'read range']]);
        $fact = $this->fact($company, 10, 'read range');
        $reviewer = $this->member($company, permissions: ['R1', 'T2']);
        $signer = $this->member($company, permissions: ['K5']);

        $this->actingAs($ceo)->get(route('publish.preview', ['q' => '<b>']))->assertOk()
            ->assertDontSee('<b>Bold</b>', false)->assertSee('<mark>&lt;b&gt;</mark>Bold&lt;/b&gt; tag', false)
            ->assertDontSee('<i>X</i>', false)->assertSee('value="&lt;b&gt;"', false);

        // Publish people open it; anyone who opens it may keep a fact internal. A reviewer gets "not found".
        $this->actingAs($signer)->get(route('publish.preview'))->assertOk()->assertSee('Keep internal');
        $this->actingAs($editor)->get(route('publish.preview'))->assertOk();
        $this->actingAs($reviewer)->get(route('publish.preview'))->assertNotFound();
        $this->post(route('publish.preview.internal'), ['fact' => $fact->id])->assertNotFound();
        $this->assertSame('public', $fact->refresh()->visibility);
        $this->actingAs(User::factory()->superAdmin()->create())->get(route('publish.preview'))->assertNotFound(); // not inside a company
        $this->actingAs($signer)->post(route('publish.preview.internal'), ['fact' => $fact->id])->assertRedirect(route('publish.preview'));
        $this->assertSame('internal', $fact->refresh()->visibility);
    }

    public function test_the_preview_and_the_overview_open_when_the_public_database_is_down(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $public = config('database.connections.public');
        try {
            config(['database.connections.public.port' => 1, 'database.connections.public.host' => '127.0.0.1']);
            DB::purge('public');
            $this->actingAs($ceo)->get(route('publish.preview'))->assertOk()->assertSee('The public database cannot be reached right now');
            $this->post(route('publish.preview.internal'), ['fact' => 1])->assertSessionHasErrors(['fact' => 'The public database cannot be reached right now. Try again in a moment.']);
            $this->get('/')->assertOk()->assertSee('the public database cannot be reached');
        } finally {
            config(['database.connections.public' => $public]);
            DB::purge('public');
        }
    }

    // Tasks: who has what

    public function test_the_task_desk_shows_who_has_what_by_person_and_by_department(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $ena = $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer', permissions: ['R1', 'T2']);
        $nodep = $this->member($company, ['name' => 'Ned Nodept'], permissions: ['R1', 'T2']);
        $sales = Department::query()->where('tenant_id', $company->id)->where('name', 'Sales')->value('id');
        $engineers = Department::query()->where('tenant_id', $company->id)->where('name', 'Site Engineer')->value('id');
        $this->task($company, ['state' => 'held', 'owner_type' => 'person', 'owner_user_id' => $ena->id, 'due_on' => today()->subDay(), 'owned_at' => now()->subDays(5)]);
        $this->task($company, ['state' => 'held', 'owner_type' => 'person', 'owner_user_id' => $ena->id, 'flagged_at' => now()]);
        $this->task($company, ['state' => 'held', 'owner_type' => 'person', 'owner_user_id' => $nodep->id]);
        $this->task($company, ['owner_type' => 'department', 'owner_department_id' => $sales]);
        $this->task($company, ['owner_type' => 'department', 'owner_department_id' => $engineers]);
        $this->task($company, ['state' => 'done', 'owner_type' => 'person', 'owner_user_id' => $ena->id]); // done: not counted
        $other = $this->company('Other Co');
        $this->task($other, ['state' => 'held', 'owner_type' => 'person', 'owner_user_id' => $this->member($other, ['name' => 'Olga Other'])->id]);

        $html = $this->actingAs($ceo)->get(route('tasks'))->assertOk()->assertSee('By person')->assertDontSee('Olga Other')->getContent();
        $this->assertStringContainsString('<tr><th scope="row">Ena Engineer</th><td>Site Engineer</td><td class="num">2</td><td class="num">1</td><td class="num">1</td><td>5 days</td></tr>', $html);
        $this->assertStringContainsString('<tr><th scope="row">Ned Nodept</th><td>No department</td><td class="num">1</td>', $html);
        $this->assertStringContainsString('<tr><th scope="row">Sales</th><td class="num">1</td><td class="num">0</td><td class="num">0</td><td class="num">0</td>', $html);
        $this->assertStringContainsString('<tr><th scope="row">Site Engineer</th><td class="num">1</td><td class="num">2</td><td class="num">1</td><td class="num">1</td><td>5 days</td></tr>', $html);
        $this->assertStringContainsString('<tr><th scope="row">No department</th><td class="num">0</td><td class="num">1</td>', $html);
        // "No department" comes last.
        $this->assertGreaterThan(strpos($html, '<th scope="row">Site Engineer</th><td class="num">'), strpos($html, '<th scope="row">No department</th>'));
    }
}
