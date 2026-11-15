<?php

namespace Tests\Feature;

use App\Connector\Signature;
use App\Jobs\PrepareSiteBatch;
use App\Knowledge\CrossCheck;
use App\Knowledge\FactDesk;
use App\Models\ActivityEntry;
use App\Models\Fact;
use App\Models\Notice;
use App\Models\SiteBatch;
use App\Models\SiteBatchItem;
use App\Models\SiteConnector;
use App\Models\SiteProduct;
use App\Models\Tenant;
use App\Models\User;
use App\Publishing\Batches;
use App\Publishing\PublicCopy;
use App\Publishing\SiteSync;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * Site sync (S9 part 2, docs/SITE-SYNC.md): change batches made from the
 * public copy, pulled by the site, applied and undone there, who may see and
 * prepare them, the screens, and tenant isolation. The acceptance rule: the
 * site is only ever sent facts the public copy holds at that moment, and
 * apply and undo both leave Brain Bank's record equal to what the site shows.
 */
class SiteSyncTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    private string $secret = '';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
    }

    /** A company with a switched-on site connection. */
    private function site(string $name = 'Acme Sensors'): array
    {
        $company = $this->company($name);
        $connector = SiteConnector::for($company);
        $secret = $connector->makeSecret();
        $connector->active = true;
        $connector->save();

        return [$company, $connector, $secret];
    }

    private function signed(string $method, string $path, array $body, SiteConnector $connector, string $secret): TestResponse
    {
        $json = $body === [] ? '{}' : json_encode($body);
        $headers = Signature::headers($connector->public_id, $secret, $method, $path, $json)
            + ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        return $this->call($method, $path, [], [], [], $this->transformHeadersToServerVars($headers), $json);
    }

    /** Write rows into the public copy (as a publish batch would): fact id => [site id, kind, attribute, value, unit]. */
    private function publish(Tenant $company, array $rows): void
    {
        $values = [];
        foreach ($rows as $id => [$site, $kind, $attribute, $value, $unit]) {
            $values[$id] = ['site_id' => $site, 'kind' => $kind, 'attribute' => $attribute, 'value' => $value, 'unit' => $unit,
                'batch_number' => 1, 'published_at' => now()];
        }
        PublicCopy::apply($company->id, $values, [], ['batch_number' => 1, 'policy_version' => 1, 'published_at' => now()]);
    }

    private function withdraw(Tenant $company, array $factIds): void
    {
        PublicCopy::apply($company->id, [], $factIds);
    }

    /** Apply (or undo) a batch the way the plugin does: start, every page, finish. Returns what the site was sent, by site id. */
    private function runBatch(SiteConnector $connector, string $secret, int $number, string $mode, array $missing = []): array
    {
        $this->signed('POST', "/api/connector/site-batches/{$number}/start", ['mode' => $mode, 'site_user' => 'Wes Web', 'plugin_version' => '0.4.0'], $connector, $secret)
            ->assertOk()->assertJson(['status' => $mode === 'apply' ? 'applying' : 'undoing']);
        $sent = [];
        $after = 0;
        do {
            $page = $this->signed('POST', "/api/connector/site-batches/{$number}/items", ['for' => $mode, 'after' => $after, 'limit' => 1], $connector, $secret)->assertOk()->json();
            foreach ($page['items'] as $item) {
                $sent[$item['site_id']] = $item['action'] === 'clear' ? 'clear' : array_map(fn ($f) => $f['attribute'].': '.$f['value'], $item['facts']);
            }
            $after = (int) $page['next'];
        } while ($page['next'] !== null);
        $this->signed('POST', "/api/connector/site-batches/{$number}/finish", ['mode' => $mode, 'site_user' => 'Wes Web', 'missing' => $missing], $connector, $secret)
            ->assertOk()->assertJson(['status' => $mode === 'apply' ? 'applied' : 'undone']);

        return $sent;
    }

    /** What Brain Bank records the site shows: site id => list of "attribute: value". */
    private function shown(Tenant $company): array
    {
        return SiteProduct::query()->where('tenant_id', $company->id)->where('missing', false)->orderBy('site_id')->get()
            ->mapWithKeys(fn (SiteProduct $p) => [$p->site_id => array_map(fn ($f) => $f['attribute'].': '.$f['value'], $p->facts)])->all();
    }

    private function webAdmin(Tenant $company, string $name = 'Wanda Website'): User
    {
        return $this->member($company, ['name' => $name], permissions: ['W2', 'W3']);
    }

    // Preparing

    public function test_a_change_of_the_public_copy_prepares_one_batch_which_a_newer_change_replaces(): void
    {
        [$company, $connector, $secret] = $this->site();
        $web = $this->webAdmin($company);
        $reviewer = $this->member($company, permissions: ['R1']);

        $this->publish($company, [1 => [10, 'spec', 'Read range', '6', 'm'], 2 => [10, 'spec', 'IP rating', 'IP68', null], 3 => [11, 'application', 'Use', 'metal racks', null]]);
        $first = SiteBatch::query()->sole();
        $this->assertSame(['ready', 1, 2, 0, 3, 0, null], [$first->status, $first->number, $first->products_set, $first->products_cleared, $first->facts, $first->facts_removed, $first->prepared_by]);
        $this->assertSame([10, 11], SiteBatchItem::query()->where('site_batch_id', $first->id)->orderBy('site_id')->pluck('site_id')->all());

        // The Website Admin is told on the bell, once; others are not.
        $this->assertSame([$web->id], Notice::query()->where('type', 'site_batch')->pluck('user_id')->map(fn ($id) => (int) $id)->all());

        // Nothing moved: the same batch stays. A change before the site starts replaces it.
        $this->assertSame($first->id, SiteSync::prepare($company->id)->id);
        $this->publish($company, [4 => [12, 'spec', 'Chip', 'Monza R6', null]]);
        $this->assertSame('replaced', $first->refresh()->status);
        $second = SiteSync::ready($company->id);
        $this->assertSame([2, 3, 4], [$second->number, $second->products_set, $second->facts]);
        $this->assertSame(1, Notice::query()->where('type', 'site_batch')->count());

        // Taken out again before the site applied anything: nothing is left to do.
        $this->withdraw($company, [1, 2, 3, 4]);
        $this->assertNull(SiteSync::ready($company->id));
        $this->assertSame(['replaced', 'replaced'], SiteBatch::query()->orderBy('number')->pluck('status')->all());

        $this->assertSame(['sync.batch_ready', 'sync.batch_ready'], ActivityEntry::query()->where('action', 'like', 'sync.%')->orderBy('id')->pluck('action')->all());
        $this->assertNotContains($reviewer->id, Notice::query()->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_no_batch_without_a_site_connection_and_the_sweep_asks_for_switched_on_sites_only(): void
    {
        $company = $this->company();
        $this->publish($company, [1 => [10, 'spec', 'Read range', '6', 'm']]);
        $this->assertSame(0, SiteBatch::query()->count());

        [$other] = $this->site('Other Co');
        $off = SiteConnector::for($company);
        $off->forceFill(['active' => false])->save();
        Queue::fake();
        SiteSync::sweep();
        Queue::assertPushed(PrepareSiteBatch::class, 1);
        Queue::assertPushed(PrepareSiteBatch::class, fn ($job) => $job->tenantId === $other->id);
    }

    // Applying

    public function test_the_site_applies_a_batch_and_is_only_ever_sent_facts_that_are_public_at_that_moment(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->publish($company, [1 => [10, 'spec', 'Read range', '6', 'm'], 2 => [10, 'spec', 'IP rating', 'IP68', null], 3 => [11, 'spec', 'Chip', 'Monza R6', null]]);

        $this->signed('GET', '/api/connector/site-batches', [], $connector, $secret)->assertOk()
            ->assertJson(['ready' => ['number' => 1, 'status' => 'ready', 'products_set' => 2, 'facts' => 3], 'working' => null, 'undoable' => null, 'shown' => ['products' => 0, 'facts' => 0], 'page_max' => SiteSync::PAGE]);
        $preview = $this->signed('POST', '/api/connector/site-batches/1/items', ['for' => 'preview'], $connector, $secret)->assertOk()->json();
        $this->assertSame([10, 11], array_column($preview['items'], 'site_id'));
        $this->assertSame(['Read range', 'IP rating'], array_column($preview['items'][0]['facts'], 'attribute'));
        $this->assertNull($preview['next']);

        // The site starts; then a fact leaves the public copy: the site never gets it, and no new batch starts meanwhile.
        $this->signed('POST', '/api/connector/site-batches/1/start', ['mode' => 'apply', 'site_user' => 'Wes Web', 'plugin_version' => '0.4.0'], $connector, $secret)->assertOk();
        $this->withdraw($company, [2]);
        $this->assertSame(1, SiteBatch::query()->count());
        $sent = $this->runBatch($connector, $secret, 1, 'apply');
        $this->assertSame([10 => ['Read range: 6'], 11 => ['Chip: Monza R6']], $sent);

        $batch = SiteBatch::query()->sole();
        $this->assertSame(['applied', 'Wes Web', 2, '0.4.0'], [$batch->status, $batch->site_user, $batch->written, $batch->plugin_version]);
        $this->assertSame([10 => ['Read range: 6'], 11 => ['Chip: Monza R6']], $this->shown($company));
        // The site shows what the public copy holds: nothing waits.
        $this->assertNull(SiteSync::ready($company->id));

        // A corrected value: the old one leaves the site with the next batch.
        $this->publish($company, [3 => [11, 'spec', 'Chip', 'Monza R6-P', null]]);
        $next = SiteSync::ready($company->id);
        $this->assertSame([2, 1, 1, 1], [$next->number, $next->products_set, $next->facts, $next->facts_removed]);
        $this->assertSame([11 => ['Chip: Monza R6-P']], $this->runBatch($connector, $secret, 2, 'apply'));
        $this->assertSame([10 => ['Read range: 6'], 11 => ['Chip: Monza R6-P']], $this->shown($company));

        // Every fact of a product withdrawn: the product is cleared, and that comes first.
        $this->withdraw($company, [1]);
        $this->publish($company, [5 => [12, 'spec', 'Weight', '4', 'g']]);
        $three = SiteSync::ready($company->id);
        $this->assertSame(4, $three->number); // batch 3 (the withdrawal) was replaced by 4
        $this->assertSame(['clear', 'set'], SiteBatchItem::query()->where('site_batch_id', $three->id)->orderBy('id')->pluck('action')->all());
        $this->assertSame([10 => 'clear', 12 => ['Weight: 4']], $this->runBatch($connector, $secret, $three->number, 'apply'));
        $this->assertSame([11 => ['Chip: Monza R6-P'], 12 => ['Weight: 4']], $this->shown($company));

        $this->assertSame(['sync.batch_ready', 'sync.batch_applying', 'sync.batch_applied'],
            ActivityEntry::query()->where('subject_type', 'site_batch')->where('subject_id', $batch->id)->orderBy('id')->pluck('action')->all());
        $this->assertSame('connector', ActivityEntry::query()->where('action', 'sync.batch_applied')->firstOrFail()->actor);
        $this->assertSame('Wes Web', ActivityEntry::query()->where('action', 'sync.batch_applied')->firstOrFail()->after['on_site_by']);
    }

    public function test_products_the_site_no_longer_has_are_dropped_from_the_record(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->publish($company, [1 => [10, 'spec', 'Read range', '6', 'm'], 2 => [11, 'spec', 'Chip', 'Monza R6', null]]);
        $this->runBatch($connector, $secret, 1, 'apply', missing: [11, 999]);

        $batch = SiteBatch::query()->where('number', 1)->sole();
        $this->assertSame([1, 1], [$batch->written, $batch->missing]);
        $this->assertSame([10 => ['Read range: 6']], $this->shown($company));
        $this->assertSame(['products' => 1, 'facts' => 1], SiteSync::shown($company->id));
        // The missing product is not sent again and again: only when its public facts change.
        $this->assertNull(SiteSync::ready($company->id));
        $this->publish($company, [2 => [11, 'spec', 'Chip', 'Monza R6-P', null]]);
        $this->assertSame([11], SiteBatchItem::query()->where('site_batch_id', SiteSync::ready($company->id)->id)->pluck('site_id')->all());
    }

    public function test_the_site_cannot_skip_steps_and_each_company_sees_only_its_own_batches(): void
    {
        [$company, $connector, $secret] = $this->site();
        [, $otherConnector, $otherSecret] = $this->site('Other Co');
        $this->publish($company, [1 => [10, 'spec', 'Read range', '6', 'm'], 2 => [11, 'spec', 'Chip', 'Monza R6', null]]);

        $this->signed('POST', '/api/connector/site-batches/1/items', ['for' => 'apply'], $connector, $secret)->assertStatus(409)->assertJson(['error' => 'wrong_state']);
        $this->signed('POST', '/api/connector/site-batches/1/finish', ['mode' => 'apply'], $connector, $secret)->assertStatus(409)->assertJson(['error' => 'wrong_state']);
        $this->signed('POST', '/api/connector/site-batches/1/start', ['mode' => 'undo'], $connector, $secret)->assertStatus(409)->assertJson(['error' => 'not_undoable']);
        $this->signed('POST', '/api/connector/site-batches/1/start', ['mode' => 'wipe'], $connector, $secret)->assertStatus(422)->assertJson(['error' => 'invalid']);
        $this->signed('POST', '/api/connector/site-batches/1/items', ['for' => 'apply', 'limit' => SiteSync::PAGE + 1], $connector, $secret)->assertStatus(422);
        $this->signed('POST', '/api/connector/site-batches/9/start', ['mode' => 'apply'], $connector, $secret)->assertNotFound()->assertJson(['error' => 'unknown_batch']);

        // Another company's connector does not see this company's batch.
        $this->signed('GET', '/api/connector/site-batches/1', [], $otherConnector, $otherSecret)->assertNotFound();
        $this->signed('POST', '/api/connector/site-batches/1/start', ['mode' => 'apply'], $otherConnector, $otherSecret)->assertNotFound();
        $this->signed('GET', '/api/connector/site-batches', [], $otherConnector, $otherSecret)->assertOk()->assertJson(['ready' => null]);

        // Starting twice resumes; finishing before every page was fetched is refused; finishing twice is harmless.
        $this->signed('POST', '/api/connector/site-batches/1/start', ['mode' => 'apply', 'site_user' => 'Wes Web'], $connector, $secret)->assertOk();
        $this->signed('POST', '/api/connector/site-batches/1/start', ['mode' => 'apply', 'site_user' => 'Wes Web'], $connector, $secret)->assertOk()->assertJson(['status' => 'applying']);
        $this->signed('POST', '/api/connector/site-batches/1/items', ['for' => 'apply', 'limit' => 1], $connector, $secret)->assertOk()->assertJson(['next' => 10]);
        $this->signed('POST', '/api/connector/site-batches/1/finish', ['mode' => 'apply'], $connector, $secret)->assertStatus(422)->assertJson(['error' => 'not_finished']);
        $this->signed('POST', '/api/connector/site-batches/1/items', ['for' => 'apply', 'after' => 10, 'limit' => 1], $connector, $secret)->assertOk()->assertJson(['next' => null]);
        $this->signed('POST', '/api/connector/site-batches/1/finish', ['mode' => 'apply'], $connector, $secret)->assertOk()->assertJson(['status' => 'applied', 'undoable' => true]);
        $this->signed('POST', '/api/connector/site-batches/1/finish', ['mode' => 'apply'], $connector, $secret)->assertOk()->assertJson(['status' => 'applied']);
        $this->signed('POST', '/api/connector/site-batches/1/start', ['mode' => 'apply'], $connector, $secret)->assertStatus(409)->assertJson(['error' => 'not_ready']);

        // A batch replaced before the site started says so.
        $this->publish($company, [3 => [12, 'spec', 'Weight', '4', 'g']]);
        $this->publish($company, [4 => [13, 'spec', 'Weight', '5', 'g']]);
        $this->signed('POST', '/api/connector/site-batches/2/start', ['mode' => 'apply'], $connector, $secret)->assertStatus(409)->assertJson(['error' => 'replaced']);
        $this->signed('POST', '/api/connector/site-batches/2/items', ['for' => 'preview'], $connector, $secret)->assertStatus(409)->assertJson(['error' => 'replaced']);

        // Unsigned requests are refused before anything is read.
        $this->postJson('/api/connector/site-batches/3/start', ['mode' => 'apply'])->assertUnauthorized();
    }

    // Undo

    public function test_undo_puts_back_what_the_site_showed_before_without_anything_no_longer_public(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->publish($company, [1 => [10, 'spec', 'Read range', '6', 'm'], 2 => [10, 'spec', 'IP rating', 'IP67', null]]);
        $this->runBatch($connector, $secret, 1, 'apply');
        // The company corrects one value and adds a fact: batch 2.
        $this->publish($company, [2 => [10, 'spec', 'IP rating', 'IP68', null], 3 => [10, 'spec', 'Chip', 'Monza R6', null]]);
        $this->runBatch($connector, $secret, 2, 'apply');
        $this->assertSame([10 => ['Read range: 6', 'IP rating: IP68', 'Chip: Monza R6']], $this->shown($company));

        // Only the latest applied batch can be undone.
        $this->signed('POST', '/api/connector/site-batches/1/start', ['mode' => 'undo'], $connector, $secret)->assertStatus(409)->assertJson(['error' => 'not_undoable']);
        $this->signed('GET', '/api/connector/site-batches', [], $connector, $secret)->assertJson(['undoable' => ['number' => 2]]);

        // Meanwhile the read range is withdrawn; batch 3 waits. Undoing 2 replaces it, and the read range does not come back.
        $this->withdraw($company, [1]);
        $this->assertSame(3, SiteSync::ready($company->id)->number);
        $sent = $this->runBatch($connector, $secret, 2, 'undo');
        $this->assertSame([10 => []], array_map(fn ($v) => $v === 'clear' ? [] : $v, $sent));
        $two = SiteBatch::query()->where('number', 2)->sole();
        $this->assertSame(['undone', 0, 2, 'Wes Web'], [$two->status, $two->restored, $two->left_out, $two->undo_user]);
        $this->assertSame('replaced', SiteBatch::query()->where('number', 3)->value('status'));
        $this->assertSame([], $this->shown($company));

        // The next batch shows what the public copy holds now; an undone batch cannot be undone again.
        $four = SiteSync::ready($company->id);
        $this->assertSame([4, 1, 2], [$four->number, $four->products_set, $four->facts]);
        $this->signed('POST', '/api/connector/site-batches/2/start', ['mode' => 'undo'], $connector, $secret)->assertStatus(409)->assertJson(['error' => 'not_undoable']);
        $this->signed('GET', '/api/connector/site-batches', [], $connector, $secret)->assertJson(['undoable' => null, 'ready' => ['number' => 4]]);
    }

    public function test_undo_keeps_facts_still_public_and_works_on_a_batch_being_applied(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->publish($company, [1 => [10, 'spec', 'Read range', '6', 'm'], 2 => [10, 'spec', 'IP rating', 'IP67', null]]);
        $this->runBatch($connector, $secret, 1, 'apply');
        $this->publish($company, [2 => [10, 'spec', 'IP rating', 'IP68', null], 3 => [11, 'spec', 'Chip', 'Monza R6', null]]);

        // The site stops part way (one page of two), then undoes instead of resuming.
        $this->signed('POST', '/api/connector/site-batches/2/start', ['mode' => 'apply', 'site_user' => 'Wes Web'], $connector, $secret)->assertOk();
        $this->signed('POST', '/api/connector/site-batches/2/items', ['for' => 'apply', 'limit' => 1], $connector, $secret)->assertOk();
        $this->signed('GET', '/api/connector/site-batches', [], $connector, $secret)->assertJson(['working' => ['number' => 2, 'undoable' => true]]);
        $sent = $this->runBatch($connector, $secret, 2, 'undo');
        // Product 10 gets back its read range (still public); the old IP rating is no longer the company's value. Product 11 showed nothing.
        $this->assertSame([10 => ['Read range: 6'], 11 => 'clear'], $sent);
        $this->assertSame([1, 1], [SiteBatch::query()->where('number', 2)->value('restored'), SiteBatch::query()->where('number', 2)->value('left_out')]);
        $this->assertSame([10 => ['Read range: 6']], $this->shown($company));
        $this->assertSame([3, 2, 3], [SiteSync::ready($company->id)->number, SiteSync::ready($company->id)->products_set, SiteSync::ready($company->id)->facts]);
    }

    // Full batches, the screens and who may do what

    public function test_a_full_batch_sends_everything_again_and_clears_what_it_does_not_name(): void
    {
        [$company, $connector, $secret] = $this->site();
        $planner = $this->member($company, ['name' => 'Paul Platform'], permissions: ['K1', 'W1']);
        $web = $this->webAdmin($company);
        $this->publish($company, [1 => [10, 'spec', 'Read range', '6', 'm']]);
        $this->runBatch($connector, $secret, 1, 'apply');
        // The record says the site shows a product the public copy does not have (the site was restored from a backup, say).
        SiteProduct::query()->create(['tenant_id' => $company->id, 'site_id' => 77, 'facts' => [], 'hash' => str_repeat('0', 64), 'facts_count' => 0, 'batch_number' => 1]);

        // Only W1 prepares a full batch.
        $this->actingAs($web)->post(route('site-sync.full'))->assertNotFound();
        $this->actingAs($planner)->post(route('site-sync.full'))->assertSessionHasNoErrors();
        $full = SiteSync::ready($company->id);
        $this->assertTrue($full->full);
        $this->assertSame([$planner->id, 1, 1], [(int) $full->prepared_by, $full->products_set, $full->products_cleared]);
        // A change of the public copy keeps it full.
        $this->publish($company, [2 => [11, 'spec', 'Chip', 'Monza R6', null]]);
        $this->assertTrue(SiteSync::ready($company->id)->full);
        $number = SiteSync::ready($company->id)->number;
        $this->runBatch($connector, $secret, $number, 'apply');
        $this->assertSame([10 => ['Read range: 6'], 11 => ['Chip: Monza R6']], $this->shown($company));

        // While the site works on a batch, no full batch can be prepared.
        $this->publish($company, [3 => [12, 'spec', 'Weight', '4', 'g']]);
        $next = SiteSync::ready($company->id);
        $this->signed('POST', "/api/connector/site-batches/{$next->number}/start", ['mode' => 'apply'], $connector, $secret)->assertOk();
        try {
            SiteSync::prepare($company->id, $planner, true);
            $this->fail('A full batch was prepared while the site applies one.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('is being applied on the site', $e->getMessage());
        }
    }

    public function test_the_screens_show_the_site_and_open_only_for_the_right_people(): void
    {
        [$company, $connector, $secret] = $this->site();
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $web = $this->webAdmin($company);
        $planner = $this->member($company, permissions: ['K1', 'W1']);
        $reviewer = $this->member($company, permissions: ['R1', 'K1']);
        $admin = User::factory()->superAdmin()->create();
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);
        $this->publish($company, [1 => [10, 'spec', 'Read range', '6', 'm'], 2 => [10, 'spec', 'IP rating', 'IP67', null]]);
        $this->runBatch($connector, $secret, 1, 'apply');
        $this->withdraw($company, [2]);
        $ready = SiteSync::ready($company->id);

        $this->actingAs($reviewer)->get(route('site-sync'))->assertNotFound();
        $this->get(route('site-sync.batch', $ready->id))->assertNotFound();
        $this->actingAs($web)->get(route('site-sync'))->assertOk()
            ->assertSee('Site sync')->assertSee('Change batch '.$ready->number)->assertSee('Waiting for the site')
            ->assertSee('1 fact the site shows is no longer public, or no longer')->assertSee('Applied on the site')->assertSee('Wes Web')
            ->assertDontSee('Prepare a full batch')->assertSee('Latest exports from the site')->assertSee('Tags');
        $this->get(route('site-sync.batch', $ready->id))->assertOk()->assertSee('MT-100 tag')->assertSee('Leaving the site, or shown with a new value')
            ->assertSee('Specification: IP rating IP67');
        $this->actingAs($planner)->get(route('site-sync'))->assertOk()->assertSee('Prepare a full batch');
        $this->actingAs($ceo)->get(route('site-sync'))->assertOk();
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->get(route('site-sync'))->assertOk()->assertSee('Prepare a full batch');
        $this->get(route('site-sync.batch', SiteBatch::query()->where('number', 1)->value('id')))->assertOk()
            ->assertSee('This is the latest batch the site applied');

        // Another company's batch is not found from this one.
        [$other] = $this->site('Other Co');
        $this->publish($other, [9 => [50, 'spec', 'Chip', 'Monza 4', null]]);
        $this->actingAs($ceo)->get(route('site-sync.batch', SiteSync::ready($other->id)->id))->assertNotFound();

        // The menu has it for the people who see it.
        $this->actingAs($web)->get(url('/'))->assertSee(route('site-sync'), false);
        $this->actingAs($reviewer)->get(url('/'))->assertDontSee(route('site-sync'), false);
        $this->assertNotNull($family);
    }

    public function test_a_product_page_is_never_read_back_with_the_facts_the_site_got_from_brain_bank(): void
    {
        $page = '<html><body><main><h1>MT-100 tag</h1><p>'.str_repeat('A rugged on-metal tag for racks. ', 8).'</p>'
            .'<div class="bbc-details" data-brain-bank-details="1"><table><tr><th>Read range</th><td>6 m</td></tr></table></div></main></body></html>';
        $text = \App\Knowledge\Text::html($page);
        $this->assertStringContainsString('A rugged on-metal tag', $text);
        $this->assertStringNotContainsString('Read range', $text);
    }

    public function test_a_company_without_a_site_connection_sees_how_to_start(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $this->actingAs($ceo)->get(route('site-sync'))->assertOk()->assertSee('The company has no site connection yet');
    }

    // The real publishing path

    public function test_publishing_and_withdrawing_real_facts_reaches_the_site_through_batches(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100.pdf');
        $this->said($sheet, 'Read range', '6', 'm');
        $this->said($sheet, 'IP rating', 'IP68');
        CrossCheck::product($company->id, 10);
        $this->signedPolicy($company);
        $editor = $this->member($company, ['name' => 'Pia Prepare'], permissions: ['K1', 'K3', 'K4']);
        $ceo = $this->ceo($company);
        foreach (['read range', 'ip rating'] as $key) {
            $fact = Fact::query()->where('tenant_id', $company->id)->where('attribute_key', $key)->firstOrFail();
            FactDesk::decide($fact, $editor, $company, 'approve');
            FactDesk::visibility($fact->refresh(), $editor, $company, 'public', 'On the datasheet.');
        }
        $batch = Batches::prepare($company, $editor);
        $this->actingAs($ceo)->post(route('publish.sign', $batch->id), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('published', $batch->refresh()->status);

        $ready = SiteSync::ready($company->id);
        $this->assertSame([1, 2, $batch->number], [$ready->products_set, $ready->facts, $ready->public_batch]);
        $this->assertSame([10 => ['Read range: 6', 'IP rating: IP68']], $this->runBatch($connector, $secret, $ready->number, 'apply'));

        // Made internal: it leaves the public copy at once, and the next batch takes it off the site.
        $ip = Fact::query()->where('tenant_id', $company->id)->where('attribute_key', 'ip rating')->firstOrFail();
        FactDesk::visibility($ip, $editor, $company, 'internal', 'Not for customers.');
        $next = SiteSync::ready($company->id);
        $this->assertSame(1, $next->facts_removed);
        $this->assertSame([10 => ['Read range: 6']], $this->runBatch($connector, $secret, $next->number, 'apply'));
        $this->assertSame([10 => ['Read range: 6']], $this->shown($company));
    }
}
