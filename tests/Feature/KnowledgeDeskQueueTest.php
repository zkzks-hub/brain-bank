<?php

namespace Tests\Feature;

use App\Catalog\Sources;
use App\Knowledge\Cards;
use App\Knowledge\CrossCheck;
use App\Knowledge\Gaps;
use App\Knowledge\Queue;
use App\Knowledge\Routing;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\CatalogExport;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Draft;
use App\Models\Extraction;
use App\Models\Fact;
use App\Models\Gap;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The knowledge desk, part 3 (S6, docs/KNOWLEDGE.md "Knowledge desk, part 3"):
 * the review queue (A10) with its groups and giving cards to a person, and
 * gaps (A11), found and closed without AI. Who sees, who changes, tenant
 * isolation, and the number of queries.
 */
class KnowledgeDeskQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
    }

    protected function family(Tenant $company, array $products, string $slug = 'tags'): CatalogFamily
    {
        $export = CatalogExport::query()->create([
            'tenant_id' => $company->id, 'export_key' => 'key-'.$slug.'-'.$company->id, 'family_slug' => $slug, 'family_name' => ucfirst($slug),
            'status' => 'complete', 'chunks_expected' => 1, 'chunks_received' => 1, 'items_expected' => count($products), 'items_received' => count($products),
            'completed_at' => now(),
        ]);
        foreach ($products as $siteId => [$title, $sku]) {
            CatalogItem::query()->create(['tenant_id' => $company->id, 'catalog_export_id' => $export->id, 'chunk' => 1, 'site_id' => $siteId,
                'kind' => 'product', 'sku' => $sku, 'title' => $title, 'status' => 'publish', 'url' => "http://rfid.local/p/{$siteId}/", 'fields_sha256' => str_repeat('a', 64)]);
        }

        return CatalogFamily::query()->create(['tenant_id' => $company->id, 'slug' => $slug, 'name' => ucfirst($slug),
            'current_export_id' => $export->id, 'latest_export_id' => $export->id]);
    }

    protected function source(Tenant $company, int $siteId, string $kind, string $url, string $origin = 'site', bool $store = true): CatalogSource
    {
        $source = CatalogSource::query()->create(['tenant_id' => $company->id, 'site_id' => $siteId, 'kind' => $kind, 'origin' => $origin,
            'url' => $url, 'url_hash' => hash('sha256', $url), 'host' => (string) parse_url($url, PHP_URL_HOST), 'status' => 'waiting']);
        if ($store) {
            Sources::store($source, "copy of {$url}", 'text/plain', $origin === 'site' ? 'site' : 'fetch');
        }

        return $source->refresh();
    }

    protected function said(CatalogSource $source, string $attribute, string $value, ?string $unit = null): void
    {
        $reading = Extraction::query()->firstOrCreate(
            ['tenant_id' => $source->tenant_id, 'catalog_source_id' => $source->id, 'catalog_snapshot_id' => $source->latest_snapshot_id],
            ['site_id' => $source->site_id, 'status' => 'done'],
        );
        Statement::query()->create([
            'tenant_id' => $source->tenant_id, 'extraction_id' => $reading->id, 'site_id' => $source->site_id,
            'catalog_source_id' => $source->id, 'catalog_snapshot_id' => $source->latest_snapshot_id, 'part' => 1,
            'kind' => 'spec', 'attribute' => $attribute, 'value' => $value, 'unit' => $unit,
            'quote' => trim("{$attribute}: {$value} ".($unit ?? '')), 'result' => 'verified', 'match_kind' => 'exact',
        ]);
    }

    /** Two products: MT-100 with its page and datasheet (they disagree on the read range), MT-200 with no source. */
    protected function catalog(Tenant $company): CatalogFamily
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']]);
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/');
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100.pdf', 'outside');
        $this->said($page, 'Read range', '6', 'm');
        $this->said($sheet, 'Read range', '8', 'm');
        $this->said($sheet, 'IP rating', 'IP68');
        CrossCheck::product($company->id, 10);

        return $family;
    }

    protected function card(CatalogFamily $family, string $topic, string $statement, array $extra = []): Card
    {
        return Card::query()->forceCreate($extra + [
            'tenant_id' => $family->tenant_id, 'catalog_family_id' => $family->id, 'card_key' => hash('sha256', $family->id.$statement),
            'kind' => 'draft', 'topic' => $topic, 'lane' => 3, 'question' => 'not_for', 'statement' => $statement, 'status' => 'open',
            'signature' => str_repeat('b', 64), 'opened_at' => now(),
        ]);
    }

    protected function deskMember(Tenant $company, array $permissions, array $attributes = []): User
    {
        return $this->member($company, $attributes + ['two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()], permissions: $permissions);
    }

    /** Three reviewers by department, and cards in topics T1, T4 and T7 over two families. */
    protected function team(Tenant $company): array
    {
        $people = [
            'engineer' => $this->member($company, ['name' => 'Ena Engineer'], department: 'Site Engineer'),
            'seller' => $this->member($company, ['name' => 'Sam Sales'], department: 'Sales'),
            'support' => $this->member($company, ['name' => 'Tia Support'], department: 'Tech Support'),
        ];
        $tags = $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);
        $readers = $this->family($company, [20 => ['RD-1 reader', 'RD-1']], 'readers');
        $cards = [
            't1' => $this->card($tags, 'T1', 'Conflict about the read range.', ['opened_at' => now()->subDays(3)]),
            't4' => $this->card($tags, 'T4', 'Buyers are logistics firms.'),
            't4b' => $this->card($readers, 'T4', 'Buyers are hospitals.', ['status' => 'changed']),
            't7' => $this->card($readers, 'T7', 'Works with the RD-1 reader.'),
            'done' => $this->card($readers, 'T7', 'Already reviewed.', ['status' => 'done', 'reviewed_at' => now()]),
        ];

        return [$people, $cards, $tags, $readers];
    }

    protected function queueOf(User $user, Tenant $company): array
    {
        return Routing::queue($this->membershipOf($user, $company))->pluck('id')->all();
    }

    public function test_the_queue_shows_every_waiting_card_by_person_family_and_topic(): void
    {
        $company = $this->company();
        [$people, $cards, $tags, $readers] = $this->team($company);
        $this->actingAs($this->ceo($company));

        $page = $this->get(route('knowledge.queue'))->assertOk()->assertSee('Review queue')
            ->assertSee('Ena Engineer')->assertSee('Sam Sales')->assertSee('Tia Support')
            ->assertSee('Conflict about the read range.')->assertSee('Buyers are hospitals.')->assertDontSee('Already reviewed.')
            ->assertSee('In the queue 4')->assertSee('Changed since made 1')->assertSee('Give ticked')
            ->assertSee('Reaches Sales (1 person)');
        // By person: Ena T1 (1), Sam T4 (2, one changed), Tia T7 (1).
        $this->assertMatchesRegularExpression('#Ena Engineer</a>.*?<td class="num">1</td>\s*<td class="num">0</td>#s', $page->getContent());
        $this->assertMatchesRegularExpression('#Sam Sales</a>.*?<td class="num">2</td>\s*<td class="num">1</td>#s', $page->getContent());

        $this->get(route('knowledge.queue', ['group' => 'family']))->assertOk()
            ->assertSee(e(route('knowledge.queue', ['group' => 'family', 'family' => $readers->id])), false)->assertSee('Readers');
        $this->get(route('knowledge.queue', ['group' => 'topic']))->assertOk()->assertSee('Typical buyer and industries that buy');

        // Waiting for one person: only the cards that reach them.
        $this->get(route('knowledge.queue', ['person' => $people['seller']->id]))->assertOk()->assertSee('Waiting for Sam Sales')
            ->assertSee('Buyers are logistics firms.')->assertSee('Buyers are hospitals.')
            ->assertDontSee('Conflict about the read range.')->assertDontSee('Works with the RD-1 reader.');
        $this->get(route('knowledge.queue', ['family' => $readers->id, 'show' => 'changed']))->assertOk()
            ->assertSee('Buyers are hospitals.')->assertDontSee('Works with the RD-1 reader.')->assertDontSee('Buyers are logistics firms.');

        // Oldest first puts the three-day-old card on top; queue order keeps lanes, then age of the id.
        $oldest = $this->get(route('knowledge.queue', ['order' => 'oldest']))->getContent();
        $this->assertLessThan(strpos($oldest, 'Buyers are logistics firms.'), strpos($oldest, 'Conflict about the read range.'));

        // Rubbish in the address is ignored, never an error.
        $this->get(route('knowledge.queue', ['person' => 'x', 'topic' => 'T9', 'group' => 'nope', 'order' => 'random', 'family' => '999999', 'kind' => 'zzz']))
            ->assertOk()->assertSee('In the queue 4');
    }

    public function test_a_card_given_to_a_person_reaches_only_them_and_goes_back_when_they_cannot_review(): void
    {
        $company = $this->company();
        [$people, $cards] = $this->team($company);
        $ceo = $this->ceo($company);
        $this->actingAs($ceo);
        $this->assertContains($cards['t1']->id, $this->queueOf($people['engineer'], $company));

        // The engineer's T1 card goes to the seller, with a note.
        $this->post(route('knowledge.queue.assign'), ['scope' => 'ticked', 'ids' => [$cards['t1']->id], 'assignee' => (string) $people['seller']->id, 'note' => 'You met this customer.'])
            ->assertRedirect(route('knowledge.queue'))->assertSessionHas('status', '1 card given to Sam Sales.');
        $card = $cards['t1']->refresh();
        $this->assertSame([$people['seller']->id, $ceo->id, 'You met this customer.'], [$card->assignee_id, $card->assigned_by, $card->assign_note]);
        $this->assertNotContains($card->id, $this->queueOf($people['engineer'], $company));
        $this->assertContains($card->id, $this->queueOf($people['seller'], $company));
        $this->assertNotContains($card->id, $this->queueOf($people['support'], $company));
        $entry = ActivityEntry::query()->where('action', 'knowledge.card_assigned')->sole();
        $this->assertSame([$company->id, $ceo->id, 'card', $card->id], [$entry->tenant_id, $entry->user_id, $entry->subject_type, $entry->subject_id]);
        $this->assertSame(['assignee' => 'The topic\'s people'], $entry->before);
        $this->assertSame(['assignee' => 'Sam Sales', 'with_note' => true], $entry->after);
        $this->get(route('knowledge.queue'))->assertSee('Given to Sam Sales')->assertSee('You met this customer.');

        // Sam is paused: the card is back with the people of T1, and marked so.
        $this->membershipOf($people['seller'], $company)->update(['status' => 'disabled']);
        $this->assertContains($card->id, $this->queueOf($people['engineer'], $company));
        $this->get(route('knowledge.queue'))->assertSee('who can no longer review cards: back with the topic')->assertDontSee('>Sam Sales<', false);
        $this->membershipOf($people['seller'], $company)->update(['status' => 'active']);

        // Every T4 card shown (the filter) to the engineer; then back to the topic's people.
        $this->post(route('knowledge.queue.assign'), ['scope' => 'all', 'topic' => 'T4', 'assignee' => (string) $people['engineer']->id])
            ->assertRedirect(route('knowledge.queue', ['topic' => 'T4']))->assertSessionHas('status', '2 cards given to Ena Engineer.');
        $this->assertEqualsCanonicalizing([$cards['t4']->id, $cards['t4b']->id], Card::query()->where('assignee_id', $people['engineer']->id)->pluck('id')->all());
        $this->assertSame([], array_intersect([$cards['t4']->id, $cards['t4b']->id], $this->queueOf($people['seller'], $company)));
        $this->assertSame(['assignee' => 'Ena Engineer', 'cards' => 2, 'scope' => 'all'], ActivityEntry::query()->where('action', 'knowledge.cards_assigned')->sole()->after);

        $this->post(route('knowledge.queue.assign'), ['scope' => 'all', 'assignee' => 'topic'])
            ->assertSessionHas('status', '3 cards back with the people who hold their topics.');
        $this->assertSame(0, Card::query()->whereNotNull('assignee_id')->count());
        $this->assertNull($card->refresh()->assign_note);
        $this->post(route('knowledge.queue.assign'), ['scope' => 'all', 'assignee' => 'topic'])
            ->assertSessionHas('status', 'Nothing changed: none of these cards was given to anyone.');

        // A reviewed card is never moved.
        $this->post(route('knowledge.queue.assign'), ['scope' => 'ticked', 'ids' => [$cards['done']->id], 'assignee' => (string) $people['support']->id])
            ->assertSessionHas('status', 'Nothing changed: none of these cards waits any more.');
        $this->assertNull($cards['done']->refresh()->assignee_id);

        // A card given to someone comes back to them after it changes (the cards build keeps the assignee).
        $cards['t7']->forceFill(['assignee_id' => $people['support']->id])->save();
        $cards['t7']->forceFill(['status' => 'changed'])->save();
        $this->assertContains($cards['t7']->id, $this->queueOf($people['support'], $company));
    }

    public function test_giving_cards_is_refused_for_the_wrong_person_or_nothing_ticked(): void
    {
        $company = $this->company();
        [$people, $cards] = $this->team($company);
        $web = $this->member($company, ['name' => 'Wes Web'], department: 'Website Admin'); // no R1
        $stranger = $this->member($this->company('Other Co'), ['name' => 'Olga Other'], department: 'Sales');
        $this->actingAs($this->ceo($company));

        foreach ([(string) $web->id, (string) $stranger->id, 'abc', '-1'] as $who) {
            $this->post(route('knowledge.queue.assign'), ['scope' => 'ticked', 'ids' => [$cards['t1']->id], 'assignee' => $who])
                ->assertRedirect(route('knowledge.queue'))->assertSessionHasErrors('assignee');
        }
        $this->post(route('knowledge.queue.assign'), ['scope' => 'ticked', 'assignee' => (string) $people['seller']->id])->assertSessionHasErrors('ids');
        $this->post(route('knowledge.queue.assign'), ['scope' => 'ticked', 'ids' => range(1, Queue::PICK_MAX + 1), 'assignee' => 'topic'])->assertSessionHasErrors('ids');
        $this->post(route('knowledge.queue.assign'), ['scope' => 'sideways', 'assignee' => 'topic'])->assertSessionHasErrors('scope');
        $this->post(route('knowledge.queue.assign'), ['scope' => 'all', 'assignee' => (string) $people['seller']->id, 'note' => str_repeat('a', Queue::NOTE_MAX + 1)])
            ->assertSessionHasErrors('note');
        $this->assertSame(0, Card::query()->whereNotNull('assignee_id')->count());
        $this->assertSame(0, ActivityEntry::query()->where('action', 'like', 'knowledge.card%_assigned')->count());
    }

    public function test_only_desk_people_see_the_queue_and_only_the_ceo_super_admin_and_c4_give_cards(): void
    {
        $company = $this->company();
        [$people, $cards] = $this->team($company);
        $assign = ['scope' => 'ticked', 'ids' => [$cards['t1']->id], 'assignee' => (string) $people['seller']->id];

        // K1 without C4 sees, cannot give.
        $this->actingAs($this->deskMember($company, ['K1']));
        $this->get(route('knowledge.queue'))->assertOk()->assertSee('Conflict about the read range.')->assertDontSee('Give ticked')->assertDontSee('name="ids[]"', false);
        $this->post(route('knowledge.queue.assign'), $assign)->assertNotFound();

        // C4 with a desk switch gives.
        $this->actingAs($this->deskMember($company, ['K2', 'C4']));
        $this->get(route('knowledge.queue'))->assertOk()->assertSee('Give ticked');
        $this->post(route('knowledge.queue.assign'), $assign)->assertSessionHas('status', '1 card given to Sam Sales.');

        // A reviewer has no desk: not found, and no menu item.
        $this->actingAs($people['engineer']);
        $this->get(route('knowledge.queue'))->assertNotFound();
        $this->post(route('knowledge.queue.assign'), $assign)->assertNotFound();
        $this->get(route('profile'))->assertOk()->assertDontSee(route('knowledge.queue'), false)->assertDontSee(route('knowledge.gaps'), false);

        // The Super Admin must open the company first.
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get(route('knowledge.queue'))->assertNotFound();
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id]);
        $page = $this->get(route('knowledge.queue'))->assertOk()->assertSee('Give ticked')->getContent();
        $this->assertMatchesRegularExpression('#class="nav-item" href="'.preg_quote(route('knowledge.queue'), '#').'"\s+aria-current="page"#', $page);

        $this->post(route('sign-out'));
        $this->get(route('knowledge.queue'))->assertRedirect(route('login'));
    }

    public function test_companies_never_see_or_move_each_others_cards(): void
    {
        $company = $this->company();
        [$people] = $this->team($company);
        $other = $this->company('Other Co');
        [$theirPeople, $theirCards] = $this->team($other);
        $this->actingAs($this->ceo($company));

        $this->get(route('knowledge.queue'))->assertOk()->assertSee('In the queue 4')->assertDontSee('/knowledge/facts/', false);
        $this->get(route('knowledge.queue', ['person' => $theirPeople['seller']->id]))->assertOk()->assertDontSee('Waiting for Sam Sales')->assertSee('In the queue 4');
        $this->post(route('knowledge.queue.assign'), ['scope' => 'ticked', 'ids' => collect($theirCards)->pluck('id')->all(), 'assignee' => (string) $people['seller']->id])
            ->assertSessionHas('status', 'Nothing changed: none of these cards waits any more.');
        $this->assertSame(0, Card::query()->where('tenant_id', $other->id)->whereNotNull('assignee_id')->count());
    }

    public function test_the_queue_takes_the_same_number_of_queries_whatever_the_page_holds(): void
    {
        $company = $this->company();
        [$people, $cards, $tags] = $this->team($company);
        $ceo = $this->ceo($company);
        $cards['t1']->forceFill(['assignee_id' => $people['seller']->id, 'assigned_by' => $ceo->id, 'assigned_at' => now()])->save();
        $count = function () use ($ceo) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($ceo)->get(route('knowledge.queue'))->assertOk();
            DB::disableQueryLog();

            return array_map(fn ($q) => preg_replace(['/\d+/', '/\?(, \?)+/'], ['N', '?'], $q['query']), DB::getQueryLog());
        };
        $count();
        $few = $count();
        foreach (range(1, 30) as $i) {
            $this->card($tags, 'T'.(($i % 7) + 1), "Answer {$i}.", ['assignee_id' => $i % 2 ? null : $people['engineer']->id, 'assigned_by' => $ceo->id, 'assigned_at' => now()]);
        }
        $this->assertSame($few, $count());
    }

    public function test_gaps_come_from_questions_facts_with_no_source_and_products_without_a_datasheet(): void
    {
        $company = $this->company();
        $family = $this->catalog($company); // MT-100 has a datasheet, MT-200 none
        $this->source($company, 11, 'datasheet', 'https://blocked.example/mt200.pdf', 'outside', store: false)->forceFill(['status' => 'blocked'])->save();

        // Drafting: one question lacks something, one got no answer through the checks, one is answered.
        Draft::query()->forceCreate(['tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'catalog_export_id' => $family->current_export_id,
            'status' => 'done', 'plan' => ['not_for', 'buyers', 'compatibility'], 'questions_done' => 3, 'notes' => [
                'not_for' => ['missing' => 'Which chemicals the housing resists.', 'dropped' => []],
                'buyers' => ['missing' => null, 'dropped' => [['reason' => 'no_fact', 'statement' => 'x']]],
                'compatibility' => ['missing' => null, 'dropped' => []],
            ]]);
        $answered = $this->card($family, 'T7', 'Works with every UHF reader.', ['question' => 'compatibility']);
        \App\Models\CardFact::query()->insert(['tenant_id' => $company->id, 'card_id' => $answered->id,
            'fact_id' => Fact::query()->where('tenant_id', $company->id)->where('attribute_key', 'read range')->value('id')]);

        // A fact the team approved loses its last source.
        $fact = Fact::query()->where('tenant_id', $company->id)->where('attribute_key', 'ip rating')->sole();
        $fact->forceFill(['status' => 'approved', 'agreement' => 'none'])->save();

        Cards::rebuild($family); // the gaps follow each build of the cards
        $gaps = Gap::query()->where('tenant_id', $company->id)->where('status', 'open')->get();
        $this->assertEqualsCanonicalizing(['question:not_for', 'question:buyers', 'no_source:'.$fact->id, 'no_datasheet:11'],
            $gaps->map(fn ($g) => $g->kind.':'.($g->question ?? $g->fact_id ?? $g->site_id))->all());
        $this->assertSame('Which chemicals the housing resists.', $gaps->firstWhere('question', 'not_for')->detail);
        $this->assertStringContainsString('Your team relies on it', $gaps->firstWhere('kind', 'no_source')->detail);
        $this->assertSame('Its datasheet could not be stored: blocked.example (not on the allowed list).', $gaps->firstWhere('kind', 'no_datasheet')->detail);

        // Looking again changes nothing.
        $this->assertSame(0, Gaps::family($family));

        // The datasheet arrives: that gap closes. It goes away again: the gap opens again.
        $sheet = $this->source($company, 11, 'datasheet', 'https://maker.example/mt200.pdf', 'outside');
        $this->assertSame(1, Gaps::family($family));
        $closed = Gap::query()->where('kind', 'no_datasheet')->sole();
        $this->assertSame('closed', $closed->status);
        $this->assertNotNull($closed->closed_at);
        $sheet->forceFill(['status' => 'failed'])->save();
        Gaps::family($family);
        $this->assertSame(['open', null], [$closed->refresh()->status, $closed->closed_at]);
        $this->assertStringContainsString('maker.example (failed)', $closed->detail);

        // A product that left the family takes its gaps with it; a family with no export has none open.
        $family->forceFill(['current_export_id' => null])->save();
        Gaps::family($family);
        $this->assertSame(0, Gap::query()->where('status', 'open')->count());
    }

    public function test_the_gaps_screen_shows_where_each_gap_came_from_and_k1_dismisses_and_reopens(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        Gaps::family($family);
        $gap = Gap::query()->where('kind', 'no_datasheet')->sole();
        $editor = $this->deskMember($company, ['K1']);
        $this->actingAs($editor);

        $this->get(route('knowledge.gaps'))->assertOk()->assertSee('Gaps')->assertSee('MT-200 tag (MT-200)')->assertSee('No datasheet is listed for this product.')
            ->assertSee('Came from:')->assertSee(e(route('knowledge.sources', ['family' => $family->id, 'kind' => 'datasheet'])), false)
            ->assertSee('Look again now')->assertSee('Mark as not a gap')->assertSee('Open 1');
        $this->get(route('knowledge.gaps', ['kind' => 'question']))->assertOk()->assertSee('No gap in this view.');

        $this->post(route('knowledge.gaps.dismiss', $gap->id), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post(route('knowledge.gaps.dismiss', $gap->id), ['reason' => 'The maker publishes no datasheet.'])
            ->assertSessionHas('status', 'Marked as not a gap. It stays that way while it holds; it closes by itself when it goes away.');
        $this->assertSame(['dismissed', $editor->id, 'The maker publishes no datasheet.'], [$gap->refresh()->status, $gap->dismissed_by, $gap->reason]);
        $this->assertSame(0, Gaps::family($family), 'a dismissed gap stays dismissed while it holds');
        $this->get(route('knowledge.gaps', ['show' => 'dismissed']))->assertOk()->assertSee('The maker publishes no datasheet.')->assertSee('Open it again');
        $this->post(route('knowledge.gaps.dismiss', $gap->id), ['reason' => 'again'])->assertSessionHas('status', 'This gap is no longer open.');

        $this->post(route('knowledge.gaps.reopen', $gap->id))->assertSessionHas('status', 'The gap is open again.');
        $this->assertSame(['open', null, null], [$gap->refresh()->status, $gap->dismissed_by, $gap->reason]);
        $this->assertSame(['knowledge.gap_dismissed', 'knowledge.gap_reopened'], ActivityEntry::query()->where('subject_type', 'gap')->orderBy('id')->pluck('action')->all());

        $this->post(route('knowledge.gaps.refresh'))->assertRedirect(route('knowledge.gaps'))->assertSessionHas('status', 'Looked again: nothing changed.');
        $this->assertSame(['families' => 1, 'changed' => 0], ActivityEntry::query()->where('action', 'knowledge.gaps_checked')->sole()->after);
    }

    public function test_only_k1_changes_gaps_and_companies_never_reach_each_others(): void
    {
        $company = $this->company();
        Gaps::family($this->catalog($company));
        $gap = Gap::query()->where('tenant_id', $company->id)->firstOrFail();
        $other = $this->company('Other Co');
        Gaps::family($this->catalog($other));
        $theirs = Gap::query()->where('tenant_id', $other->id)->firstOrFail();

        foreach ([$this->ceo($company), $this->deskMember($company, ['K2', 'K3'])] as $viewer) {
            $this->actingAs($viewer);
            $this->get(route('knowledge.gaps'))->assertOk()->assertSee('MT-200 tag')->assertDontSee('Look again now')->assertDontSee('Mark as not a gap')
                ->assertSee('Marking one as not a gap needs');
            $this->post(route('knowledge.gaps.refresh'))->assertNotFound();
            $this->post(route('knowledge.gaps.dismiss', $gap->id), ['reason' => 'x'])->assertNotFound();
            $this->post(route('knowledge.gaps.reopen', $gap->id))->assertNotFound();
        }
        $this->actingAs($this->member($company, department: 'Sales'))->get(route('knowledge.gaps'))->assertNotFound();

        $this->actingAs($this->deskMember($company, ['K1']));
        $this->get(route('knowledge.gaps'))->assertOk()->assertSee('Open 1');
        $this->post(route('knowledge.gaps.dismiss', $theirs->id), ['reason' => 'x'])->assertNotFound();
        $this->post(route('knowledge.gaps.reopen', $theirs->id))->assertNotFound();
        $this->get(route('knowledge.gaps', ['family' => $theirs->catalog_family_id]))->assertOk()->assertSee('Open 1');
        $this->assertSame(['open', 'open'], [$gap->refresh()->status, $theirs->refresh()->status]);
    }
}
