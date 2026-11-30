<?php

namespace Tests\Feature;

use App\Catalog\Sources;
use App\Http\Middleware\SecurityHeaders;
use App\Jobs\ExtractStatements;
use App\Knowledge\Extractor;
use App\Knowledge\ReadingProgress;
use App\Models\ActivityEntry;
use App\Models\CatalogExport;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Extraction;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Step 4 of the family page while AI reads the sources (docs/KNOWLEDGE.md
 * "Live progress" and "Stop and resume"): the progress bar and "brain at
 * work", the live updates (CatalogFamilyController::live, public/js/live.js),
 * the script allowed by nonce only, Stop and Resume reading, and the AI cost
 * for the Super Admin (the company sees its price).
 */
class ReadingProgressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
    }

    private function family(Tenant $company, array $products, string $slug = 'tags'): CatalogFamily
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

    /** A stored source of product $siteId with a reading in $status. */
    private function reading(Tenant $company, int $siteId, string $status, float $cost = 0.0, string $kind = 'page'): Extraction
    {
        $url = "http://rfid.local/p/{$siteId}/{$kind}-".CatalogSource::query()->count();
        $source = CatalogSource::query()->create(['tenant_id' => $company->id, 'site_id' => $siteId, 'kind' => $kind, 'origin' => 'site',
            'url' => $url, 'url_hash' => hash('sha256', $url), 'host' => 'rfid.local', 'status' => 'waiting']);
        Sources::store($source, "copy of {$url}", 'text/plain', 'site');
        $source->refresh();

        return Extraction::query()->create(['tenant_id' => $company->id, 'site_id' => $siteId, 'catalog_source_id' => $source->id,
            'catalog_snapshot_id' => $source->latest_snapshot_id, 'status' => $status, 'cost' => $cost,
            'found' => $status === 'done' ? 4 : 0, 'verified' => $status === 'done' ? 3 : 0, 'dropped' => $status === 'done' ? 1 : 0]);
    }

    /** A family of two products with 1 source read and 3 queued (one under way). */
    private function underWay(Tenant $company): CatalogFamily
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']]);
        $this->reading($company, 10, 'done', 1.2345);
        $this->reading($company, 10, 'running', kind: 'datasheet');
        $this->reading($company, 11, 'queued');
        $this->reading($company, 11, 'queued', kind: 'datasheet');

        return $family;
    }

    private function editor(Tenant $company): User
    {
        return $this->member($company, ['two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()], permissions: ['K1']);
    }

    private function viewer(Tenant $company): User
    {
        return $this->member($company, ['two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()], permissions: ['K2']);
    }

    public function test_while_ai_reads_the_page_shows_the_progress_and_loads_the_live_script_by_nonce_only(): void
    {
        $company = $this->company();
        $family = $this->underWay($company);
        $this->actingAs($this->editor($company));

        $page = $this->get(route('knowledge.families.show', $family->id))->assertOk()
            ->assertSee('Reading now')->assertSee('25%')
            ->assertSee('1 of 4 sources read, 3 in the queue.')
            ->assertSee('role="progressbar"', false)->assertSee('aria-valuenow="1"', false)->assertSee('aria-valuemax="4"', false)
            ->assertSee('aria-valuetext="1 of 4 sources read"', false)
            ->assertSee('class="thinking is-busy"', false)
            ->assertSee('data-live-url="'.route('knowledge.families.live', $family->id).'"', false)
            ->assertSee('data-live-every="'.ReadingProgress::EVERY.'"', false)
            ->assertSee('role="status" aria-live="polite"', false)
            ->assertSee('<noscript><meta http-equiv="refresh" content="'.ReadingProgress::RELOAD.'"></noscript>', false)
            ->assertSee('Stop reading')->assertSee('This step updates by itself.')
            ->assertDontSee('Read the sources</button>', false); // all queued: Stop is the only thing to do

        // The one script is a file of this site with this response's nonce; nothing inline, no other source.
        $csp = $page->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/script-src 'nonce-([A-Za-z0-9+\\/=]{24})'/", $csp);
        preg_match("/'nonce-([^']+)'/", $csp, $nonce);
        $this->assertStringContainsString("connect-src 'self'", $csp);
        $this->assertStringNotContainsString('unsafe', $csp);
        $html = $page->getContent();
        $this->assertSame(1, preg_match_all('/<script\b/', $html));
        $this->assertMatchesRegularExpression('#<script src="[^"]*/js/live\.js\?v=\d+" nonce="'.preg_quote($nonce[1], '#').'" defer></script>#', $html);
        $this->assertStringNotContainsString('style="', $html);
        $this->assertFileExists(public_path('js/live.js'));

        // A new nonce for every response.
        $again = $this->get(route('knowledge.families.show', $family->id))->headers->get('Content-Security-Policy');
        $this->assertNotSame($csp, $again);
    }

    public function test_the_live_answer_is_the_same_step_and_says_when_to_stop_asking(): void
    {
        $company = $this->company();
        $family = $this->underWay($company);
        $this->actingAs($this->editor($company));

        $live = $this->getJson(route('knowledge.families.live', $family->id))->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJson(['live' => true, 'every' => ReadingProgress::EVERY, 'phase' => 'reading', 'message' => 'Reading the sources: 1 of 4 sources read.'])
            ->json();
        $this->assertStringContainsString('no-store', $this->getJson(route('knowledge.families.live', $family->id))->headers->get('Cache-Control'));
        $part = $live['parts']['reading'];
        $this->assertStringStartsWith('<li class="" data-live-part="reading">', trim($part));
        $this->assertStringContainsString('1 of 4 sources read, 3 in the queue.', $part);
        $this->assertStringContainsString('Stop reading', $part);
        $this->assertStringContainsString(route('knowledge.families.reading.pause', $family->id), $part, 'links stay on the desk');

        // Two more read: the counts move.
        Extraction::query()->where('status', 'running')->update(['status' => 'done']);
        Extraction::query()->where('status', 'queued')->orderBy('id')->limit(1)->update(['status' => 'skipped']);
        $this->getJson(route('knowledge.families.live', $family->id))->assertJson(['live' => true, 'phase' => 'reading'])
            ->assertJsonPath('parts.reading', fn ($html) => str_contains($html, '3 of 4 sources read, 1 in the queue.') && str_contains($html, '75%'));

        // All read: done, nothing more to ask, and the page no longer loads the script.
        Extraction::query()->where('status', 'queued')->update(['status' => 'done']);
        $this->getJson(route('knowledge.families.live', $family->id))
            ->assertJson(['live' => false, 'phase' => 'done', 'message' => 'Reading finished: 4 of 4 sources read.'])
            ->assertJsonPath('parts.reading', fn ($html) => str_contains($html, 'class="step-done"') && ! str_contains($html, 'Reading now'));
        $page = $this->get(route('knowledge.families.show', $family->id))->assertOk()
            ->assertDontSee('data-live-url', false)->assertDontSee('<script', false)->assertDontSee('http-equiv="refresh"', false)
            ->assertDontSee('Stop reading');

        // On the platform, the Super Admin's address.
        $this->actingAs(User::factory()->superAdmin()->create());
        Extraction::query()->orderBy('id')->limit(1)->update(['status' => 'queued']);
        $this->get(route('platform.companies.families.show', [$company, $family->id]))
            ->assertSee('data-live-url="'.route('platform.companies.families.live', [$company, $family->id]).'"', false);
        $this->getJson(route('platform.companies.families.live', [$company, $family->id]))->assertOk()->assertJson(['live' => true])
            ->assertJsonPath('parts.reading', fn ($html) => str_contains($html, route('platform.companies.families.reading.pause', [$company, $family->id])));
    }

    public function test_readings_that_wait_for_ai_or_end_with_failures_say_so(): void
    {
        $company = $this->company();
        $family = $this->underWay($company);
        $this->actingAs($this->editor($company));

        Extraction::query()->where('status', 'running')->update(['status' => 'waiting']);
        $this->getJson(route('knowledge.families.live', $family->id))
            ->assertJson(['live' => true, 'phase' => 'waiting', 'message' => 'Reading waits for AI: 1 of 4 sources read.'])
            ->assertJsonPath('parts.reading', fn ($html) => str_contains($html, 'Waiting for AI') && str_contains($html, '1 waiting for AI.')
                && ! str_contains($html, 'is-busy'));

        Extraction::query()->where('status', 'queued')->update(['status' => 'failed']);
        Extraction::query()->where('status', 'waiting')->update(['status' => 'done']);
        $this->getJson(route('knowledge.families.live', $family->id))
            ->assertJson(['live' => false, 'phase' => 'ended', 'message' => 'Reading ended: 2 of 4 sources read, 2 failed.']);

        // A family with nothing stored yet has nothing to follow.
        $empty = $this->family($company, [20 => ['HF-1', 'HF-1']], 'hf');
        $this->getJson(route('knowledge.families.live', $empty->id))->assertJson(['live' => false, 'phase' => 'none']);
        $this->get(route('knowledge.families.show', $empty->id))->assertOk()->assertSee('Nothing to read yet')->assertDontSee('role="progressbar"', false);
    }

    public function test_the_ai_cost_is_for_the_super_admin_and_the_company_sees_its_price(): void
    {
        $company = $this->company();
        $family = $this->underWay($company);
        $price = '$'.number_format(\App\Billing\Pricing::price($company, 1.2345), 2);

        foreach ([$this->editor($company), $this->viewer($company), $this->ceo($company)] as $person) {
            $this->actingAs($person);
            $this->get(route('knowledge.families.show', $family->id))->assertOk()->assertSee('3 of 4 statements passed')
                ->assertDontSee('AI cost')->assertSee("Usage so far: {$price}.");
            $this->getJson(route('knowledge.families.live', $family->id))->assertOk()
                ->assertJsonPath('parts.reading', fn ($html) => ! str_contains($html, 'AI cost') && str_contains($html, "Usage so far: {$price}."));
            $this->get(route('knowledge.families.statements', $family->id))->assertOk()->assertDontSee('AI cost');
        }

        $this->actingAs(User::factory()->superAdmin()->create());
        $this->get(route('platform.companies.families.show', [$company, $family->id]))->assertSee('AI cost so far: $1.23.')->assertDontSee('Usage so far');
        $this->getJson(route('platform.companies.families.live', [$company, $family->id]))
            ->assertJsonPath('parts.reading', fn ($html) => str_contains($html, 'AI cost so far: $1.23.'));
        $this->get(route('platform.companies.families.statements', [$company, $family->id]))->assertSee('AI cost')->assertSee('$1.23');
    }

    public function test_stop_holds_the_family_readings_and_resume_goes_on_from_where_they_stopped(): void
    {
        Queue::fake();
        $company = $this->company();
        $family = $this->underWay($company);
        $other = $this->family($company, [30 => ['NFC card', 'NFC-1']], 'cards');
        $theirs = $this->reading($company, 30, 'queued');
        $editor = $this->editor($company);
        $this->actingAs($editor);
        $running = Extraction::query()->where('status', 'running')->sole();

        $this->assertSame($running->id, Extractor::next($company->id)->id, 'before: the reading under way comes first');

        $this->post(route('knowledge.families.reading.pause', $family->id))->assertRedirect(route('knowledge.families.show', $family->id))
            ->assertSessionHas('status', 'Reading stopped. The source being read is saved first; nothing that was read is lost. Press Resume reading to go on.');
        $family->refresh();
        $this->assertNotNull($family->reading_paused_at);
        $this->assertSame($editor->id, $family->reading_paused_by);
        $this->assertDatabaseHas('activity_log', ['action' => 'knowledge.reading_paused', 'tenant_id' => $company->id, 'user_id' => $editor->id]);

        // Nothing is undone, and the worker takes the other family's reading only.
        $this->assertSame(['done', 'running', 'queued', 'queued', 'queued'], Extraction::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame($theirs->id, Extractor::next($company->id)->id);
        $theirs->forceFill(['status' => 'done'])->save();
        $this->assertNull(Extractor::next($company->id));
        $this->assertFalse(Extractor::work($company->id, 0), 'a round with only stopped readings does nothing');

        // The page: stopped, no animation, no live updates, Resume instead of Stop and Read the sources.
        $this->get(route('knowledge.families.show', $family->id))->assertOk()
            ->assertSee('Stopped')->assertSee('1 of 4 sources read, 3 left.')->assertSee('What was read is kept')
            ->assertSee('Resume reading')->assertDontSee('Stop reading')->assertDontSee('Read the sources</button>', false)
            ->assertDontSee('is-busy')->assertDontSee('data-live-url', false)->assertDontSee('<script', false);
        $this->getJson(route('knowledge.families.live', $family->id))
            ->assertJson(['live' => false, 'phase' => 'paused', 'message' => 'Reading is stopped: 1 of 4 sources read. Nothing is lost.']);
        $this->get(route('activity'))->assertSee('stopped reading the sources of a product family');

        // Stopping again, or reading while stopped, changes nothing.
        $this->post(route('knowledge.families.reading.pause', $family->id))->assertSessionHas('status', 'Reading was already stopped.');
        $this->assertSame(1, ActivityEntry::query()->where('action', 'knowledge.reading_paused')->count());
        $this->post(route('knowledge.families.extract', $family->id))->assertSessionHas('status', 'Reading is stopped. Press Resume reading to go on.');
        $this->assertSame(0, ActivityEntry::query()->where('action', 'knowledge.extraction_requested')->count());
        Queue::assertNothingPushed();

        // Resume: the reading under way goes on first, and a round of work is queued.
        $this->post(route('knowledge.families.reading.resume', $family->id))->assertRedirect(route('knowledge.families.show', $family->id))
            ->assertSessionHas('status', 'Reading goes on: 3 sources left. This step shows the progress as it happens.');
        $this->assertNull($family->refresh()->reading_paused_at);
        $this->assertNull($family->reading_paused_by);
        $this->assertSame($running->id, Extractor::next($company->id)->id);
        Queue::assertPushed(ExtractStatements::class, fn ($job) => $job->tenantId === $company->id);
        $this->assertDatabaseHas('activity_log', ['action' => 'knowledge.reading_resumed', 'tenant_id' => $company->id, 'user_id' => $editor->id]);
        $this->get(route('knowledge.families.show', $family->id))->assertSee('Stop reading')->assertSee('data-live-url', false);

        $this->post(route('knowledge.families.reading.resume', $family->id))->assertSessionHas('status', 'Reading was not stopped.');
        $this->assertSame(1, ActivityEntry::query()->where('action', 'knowledge.reading_resumed')->count());
    }

    public function test_only_k1_stops_and_resumes_and_no_one_reaches_another_company(): void
    {
        Queue::fake();
        $company = $this->company();
        $family = $this->underWay($company);

        $viewer = $this->viewer($company);
        $this->actingAs($viewer);
        $this->get(route('knowledge.families.show', $family->id))->assertOk()->assertSee('Reading now')->assertDontSee('Stop reading');
        $this->getJson(route('knowledge.families.live', $family->id))->assertOk()
            ->assertJsonPath('parts.reading', fn ($html) => ! str_contains($html, '<form'));
        $this->post(route('knowledge.families.reading.pause', $family->id))->assertNotFound();
        Extractor::pause($family, $this->editor($company));
        $this->post(route('knowledge.families.reading.resume', $family->id))->assertNotFound();
        $this->assertNotNull($family->refresh()->reading_paused_at);

        // Someone of another company, and the families of another company.
        $elsewhere = $this->company('Other Co');
        $theirs = $this->underWay($elsewhere);
        $this->actingAs($this->editor($elsewhere));
        $this->getJson(route('knowledge.families.live', $family->id))->assertNotFound();
        $this->post(route('knowledge.families.reading.resume', $family->id))->assertNotFound();
        $this->assertNotNull($family->refresh()->reading_paused_at);
        $this->actingAs($this->editor($company));
        $this->getJson(route('knowledge.families.live', $theirs->id))->assertNotFound();
        $this->post(route('knowledge.families.reading.pause', $theirs->id))->assertNotFound();
        $this->assertNull($theirs->refresh()->reading_paused_at);

        // Signed out: no answer, and the script stops on it.
        auth()->logout();
        $this->flushSession();
        $this->getJson(route('knowledge.families.live', $family->id))->assertUnauthorized();
        $this->getJson(route('platform.companies.families.live', [$company, $family->id]))->assertUnauthorized();
    }

    public function test_the_platform_addresses_are_for_the_super_admin(): void
    {
        Queue::fake();
        $company = $this->company();
        $family = $this->underWay($company);

        $this->actingAs($this->editor($company));
        $this->getJson(route('platform.companies.families.live', [$company, $family->id]))->assertNotFound();
        $this->post(route('platform.companies.families.reading.pause', [$company, $family->id]))->assertNotFound();

        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin);
        $this->post(route('platform.companies.families.reading.pause', [$company, $family->id]))
            ->assertRedirect(route('platform.companies.families.show', [$company, $family->id]));
        $this->assertSame($admin->id, $family->refresh()->reading_paused_by);
        $this->post(route('platform.companies.families.reading.resume', [$company, $family->id]))
            ->assertRedirect(route('platform.companies.families.show', [$company, $family->id]));
        $this->assertNull($family->refresh()->reading_paused_at);
    }

    public function test_every_page_carries_a_fresh_nonce_and_no_inline_script(): void
    {
        $this->actingAs($this->member());
        $response = $this->get('/')->assertOk();
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertMatchesRegularExpression("/script-src 'nonce-[A-Za-z0-9+\\/=]{24}'; connect-src 'self'$/", $csp);
        $response->assertDontSee('<script', false);
        $this->assertSame(SecurityHeaders::NONCE, 'csp_nonce');
    }
}
