<?php

namespace Tests\Feature;

use App\Catalog\Sources;
use App\Jobs\CheckFamily;
use App\Jobs\FetchSources;
use App\Jobs\FindSources;
use App\Knowledge\CrossCheck;
use App\Models\ActivityEntry;
use App\Models\CatalogExport;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Extraction;
use App\Models\Fact;
use App\Models\SourceHost;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The knowledge desk, part 2 (S6, docs/KNOWLEDGE.md "Knowledge desk, part 2"):
 * product families (A5, A6) with their statements and cards, and sources
 * (A9), inside the company. Who sees them, who runs a step (K1), who downloads
 * the defect report (K1 or M4), that every link and redirect stays on the
 * desk, and tenant isolation.
 */
class KnowledgeDeskFamiliesTest extends TestCase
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

    private function source(Tenant $company, int $siteId, string $kind, string $url, string $origin = 'site'): CatalogSource
    {
        $source = CatalogSource::query()->create(['tenant_id' => $company->id, 'site_id' => $siteId, 'kind' => $kind, 'origin' => $origin,
            'url' => $url, 'url_hash' => hash('sha256', $url), 'host' => (string) parse_url($url, PHP_URL_HOST), 'status' => 'waiting']);
        Sources::store($source, "copy of {$url}", 'text/plain', $origin === 'site' ? 'site' : 'fetch');

        return $source->refresh();
    }

    private function said(CatalogSource $source, string $attribute, string $value, ?string $unit = null): void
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

    /** A family of two products with a page, a datasheet (outside, maker.example) and a few statements, cross-checked. */
    private function catalog(Tenant $company): array
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']]);
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/');
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100.pdf', 'outside');
        $this->said($page, 'Read range', '6', 'm');
        $this->said($sheet, 'Read range', '8', 'm');
        $this->said($sheet, 'IP rating', 'IP68');
        CrossCheck::product($company->id, 10);

        return [$family, $page, $sheet];
    }

    private function deskMember(Tenant $company, array $permissions): User
    {
        return $this->member($company, ['two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()], permissions: $permissions);
    }

    private function admin(): User
    {
        return User::factory()->superAdmin()->create();
    }

    /** Every screen of the part, as [method, url]. */
    private function screens(CatalogFamily $family, CatalogSource $source): array
    {
        $snapshot = $source->latest_snapshot_id;

        return [
            ['get', route('knowledge.families')],
            ['get', route('knowledge.families.show', $family->id)],
            ['get', route('knowledge.families.statements', $family->id)],
            ['get', route('knowledge.families.live', $family->id)],
            ['get', route('knowledge.families.cards', $family->id)],
            ['get', route('knowledge.sources')],
            ['get', route('knowledge.sources.show', $source->id)],
            ['get', route('knowledge.sources.download', [$source->id, $snapshot])],
        ];
    }

    /** Every change of the part, as [method, url, data]. */
    private function changes(CatalogFamily $family, CatalogSource $source, ?SourceHost $host = null): array
    {
        return array_filter([
            ['post', route('knowledge.families.check', $family->id), []],
            ['post', route('knowledge.families.sources', $family->id), []],
            ['post', route('knowledge.families.extract', $family->id), []],
            ['post', route('knowledge.families.reading.pause', $family->id), []],
            ['post', route('knowledge.families.reading.resume', $family->id), []],
            ['post', route('knowledge.families.cards.draft', $family->id), []],
            ['post', route('knowledge.families.cards.build', $family->id), []],
            ['post', route('knowledge.sources.fetch', $source->id), []],
            ['post', route('knowledge.sources.allow'), ['host' => 'other-maker.example']],
            $host ? ['delete', route('knowledge.sources.disallow', $host->id), []] : null,
        ]);
    }

    public function test_an_editor_works_on_families_and_sources_inside_the_company_and_stays_on_the_desk(): void
    {
        Queue::fake();
        $company = $this->company();
        [$family, $page, $sheet] = $this->catalog($company);
        $editor = $this->deskMember($company, ['K1']);
        $this->actingAs($editor);

        $this->get(route('knowledge.families'))->assertOk()->assertSee('Product families')->assertSee('Tags')
            ->assertSee(route('knowledge.families.show', $family->id), false)->assertSee(route('knowledge.sources'), false)
            ->assertDontSee('/platform/', false)->assertDontSee('Site connection');
        $this->get(route('knowledge.families.show', $family->id))->assertOk()
            ->assertSee('MT-100 tag')->assertSee('Check now')->assertSee('List again')->assertSee('Read the sources')
            ->assertSee(e(route('knowledge.facts', ['family' => $family->id, 'show' => 'all'])), false)
            ->assertSee(route('knowledge.families.cards', $family->id), false)
            ->assertDontSee('/platform/', false)->assertDontSee('Open the export')->assertDontSee('Running its steps needs');

        // Each step of the pipeline, back on the desk.
        $this->post(route('knowledge.families.check', $family->id))->assertRedirect(route('knowledge.families.show', $family->id))
            ->assertSessionHas('status', 'Check started. The report appears here within a minute or two.');
        Queue::assertPushed(CheckFamily::class, fn ($job) => $job->familyId === $family->id);
        $this->assertSame('queued', $family->refresh()->check_status);
        $this->assertTrue(ActivityEntry::query()->where('tenant_id', $company->id)->where('action', 'catalog.check_requested')->where('user_id', $editor->id)->exists());

        $this->post(route('knowledge.families.sources', $family->id))->assertRedirect(route('knowledge.families.show', $family->id));
        Queue::assertPushed(FindSources::class);
        $this->post(route('knowledge.families.extract', $family->id))->assertRedirect(route('knowledge.families.show', $family->id))
            ->assertSessionHas('status', 'Every stored source is read. A source is read again when a new copy of it is stored.');

        $this->get(route('knowledge.families.statements', $family->id))->assertOk()->assertSee('Read range')
            ->assertSee(route('knowledge.sources.show', $sheet->id), false)->assertDontSee('/platform/', false);
        $this->get(route('knowledge.families.cards', $family->id))->assertOk()->assertSee('Build the cards again')->assertSee('Draft the answers')
            ->assertDontSee('/platform/', false);
        $this->post(route('knowledge.families.cards.build', $family->id))->assertRedirect(route('knowledge.families.cards', $family->id))
            ->assertSessionHas('status');
        $this->post(route('knowledge.families.cards.draft', $family->id))->assertRedirect(route('knowledge.families.cards', $family->id));

        // The defect report, once made.
        (new CheckFamily($family->id))->handle();
        $this->assertTrue($family->refresh()->reportIsCurrent());
        $this->get(route('knowledge.families.show', $family->id))->assertSee(route('knowledge.families.csv', $family->id), false);
        $csv = $this->get(route('knowledge.families.csv', $family->id));
        $csv->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringStartsWith('site_id,product,code,status,url,defect,field,detail', $csv->streamedContent());

        // Sources: the allowed list, one source, a fresh fetch and a stored copy.
        $this->get(route('knowledge.sources', ['family' => $family->id]))->assertOk()->assertSee('MT-100 tag')->assertSee('Allowed sources')
            ->assertSee('name="host"', false)->assertSee('maker.example')->assertDontSee('/platform/', false);
        $this->post(route('knowledge.sources.allow'), ['host' => 'https://Maker.Example/path'])->assertRedirect(route('knowledge.sources'))
            ->assertSessionHas('status', 'maker.example allowed.');
        $host = SourceHost::query()->where('tenant_id', $company->id)->sole();
        $this->assertSame(['maker.example', $editor->id], [$host->host, $host->added_by]);
        $this->post(route('knowledge.sources.allow'), ['host' => 'not a host'])->assertRedirect(route('knowledge.sources'))->assertSessionHasErrors('host');

        $this->get(route('knowledge.sources.show', $sheet->id))->assertOk()->assertSee('Fetch again')->assertSee('https://maker.example/mt100.pdf')
            ->assertSee(route('knowledge.sources.download', [$sheet->id, $sheet->latest_snapshot_id]), false)->assertDontSee('/platform/', false);
        $this->post(route('knowledge.sources.fetch', $sheet->id))->assertRedirect(route('knowledge.sources.show', $sheet->id))
            ->assertSessionHas('status', 'Fetch queued. The new snapshot appears here within a minute or two.');
        Queue::assertPushed(FetchSources::class);
        $this->post(route('knowledge.sources.fetch', $page->id))->assertRedirect(route('knowledge.sources.show', $page->id))
            ->assertSessionHas('status', 'This file comes from the site. Send the family again from the site to refresh it.');

        $download = $this->get(route('knowledge.sources.download', [$sheet->id, $sheet->latest_snapshot_id]));
        $download->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment', $download->headers->get('Content-Disposition'));
        $this->assertSame('copy of https://maker.example/mt100.pdf', $download->streamedContent());

        $this->delete(route('knowledge.sources.disallow', $host->id))->assertRedirect(route('knowledge.sources'))
            ->assertSessionHas('status', 'maker.example removed. Snapshots already stored are kept.');
        $this->assertSame(0, SourceHost::query()->count());
    }

    public function test_the_ceo_and_other_desk_people_see_everything_but_change_nothing(): void
    {
        Queue::fake();
        $company = $this->company();
        [$family, , $sheet] = $this->catalog($company);
        (new CheckFamily($family->id))->handle();
        $host = SourceHost::query()->create(['tenant_id' => $company->id, 'host' => 'maker.example']);
        $before = [$family->refresh()->check_status, CatalogSource::query()->pluck('status', 'id')->all()];

        foreach ([$this->ceo($company), $this->deskMember($company, ['K2', 'K3'])] as $viewer) {
            $this->actingAs($viewer);
            foreach ($this->screens($family, $sheet) as [$method, $url]) {
                $this->{$method}($url)->assertOk();
            }
            $this->get(route('knowledge.families.show', $family->id))->assertSee('Running its steps needs the switch')
                ->assertDontSee('Check again')->assertDontSee('List again')->assertDontSee('Read the sources</button>', false);
            $this->get(route('knowledge.families.cards', $family->id))->assertDontSee('Build the cards again')->assertDontSee('Draft the answers</button>', false);
            $this->get(route('knowledge.sources'))->assertSee('maker.example')->assertSee('Changing this list needs')
                ->assertDontSee('name="host"', false)->assertDontSee('Remove');
            $this->get(route('knowledge.sources.show', $sheet->id))->assertDontSee('Fetch again');
            foreach ($this->changes($family, $sheet, $host) as [$method, $url, $data]) {
                $this->{$method}($url, $data)->assertNotFound();
            }
        }

        // The defect report: the CEO exports data (M4), the K2/K3 member does not.
        $this->actingAs($this->ceo($company))->get(route('knowledge.families.csv', $family->id))->assertOk();
        $this->actingAs($this->deskMember($company, ['K2', 'K3']))->get(route('knowledge.families.show', $family->id))->assertDontSee('Download the report');
        $this->actingAs($this->deskMember($company, ['K2', 'K3']))->get(route('knowledge.families.csv', $family->id))->assertNotFound();

        Queue::assertNothingPushed();
        $this->assertSame($before, [$family->refresh()->check_status, CatalogSource::query()->pluck('status', 'id')->all()]);
        $this->assertSame(['maker.example'], SourceHost::query()->pluck('host')->all());
    }

    public function test_people_without_the_desk_and_the_super_admin_outside_the_company_get_not_found(): void
    {
        Queue::fake();
        $company = $this->company();
        [$family, , $sheet] = $this->catalog($company);

        $reviewer = $this->member($company, department: 'Sales');
        $this->actingAs($reviewer);
        foreach ($this->screens($family, $sheet) as [$method, $url]) {
            $this->{$method}($url)->assertNotFound();
        }
        foreach ($this->changes($family, $sheet) as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertNotFound();
        }
        $this->get(route('profile'))->assertOk()->assertDontSee(route('knowledge.families'), false)->assertDontSee('>Families<', false);

        // The Super Admin must open the company; there they also get the platform's own links.
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('knowledge.families'))->assertNotFound();
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id]);
        $this->get(route('knowledge.families'))->assertOk()->assertSee('Site connection');
        $this->get(route('knowledge.families.show', $family->id))->assertOk()->assertSee('Open the export')->assertSee('Cross-check details')
            ->assertSee(route('knowledge.families.check', $family->id), false);

        $this->post(route('sign-out'));
        $this->get(route('knowledge.families'))->assertRedirect(route('login'));
        $this->get(route('knowledge.sources'))->assertRedirect(route('login'));
        Queue::assertNothingPushed();
    }

    public function test_the_side_menu_leads_to_the_desk_families_and_marks_them(): void
    {
        $company = $this->company();
        [$family] = $this->catalog($company);
        $editor = $this->deskMember($company, ['K1']);

        foreach ([route('knowledge.families'), route('knowledge.families.show', $family->id), route('knowledge.sources')] as $url) {
            $page = $this->actingAs($editor)->get($url)->assertOk()->getContent();
            $this->assertMatchesRegularExpression('#class="nav-item" href="'.preg_quote(route('knowledge.families'), '#').'"\s+aria-current="page"#', $page);
            $this->assertStringContainsString('class="tab" href="'.route('knowledge.families').'"', $page);
        }
    }

    public function test_companies_never_reach_each_others_families_sources_or_hosts(): void
    {
        Queue::fake();
        $company = $this->company();
        $this->catalog($company);
        $other = $this->company('Other Co');
        [$theirFamily, , $theirSheet] = $this->catalog($other);
        $theirHost = SourceHost::query()->create(['tenant_id' => $other->id, 'host' => 'maker.example']);
        $theirStatuses = CatalogSource::query()->where('tenant_id', $other->id)->pluck('status', 'id')->all();
        $editor = $this->deskMember($company, ['K1', 'K2', 'K3', 'K4']);
        $this->actingAs($editor);

        foreach ($this->screens($theirFamily, $theirSheet) as [$method, $url]) {
            if ($url !== route('knowledge.families') && $url !== route('knowledge.sources')) {
                $this->{$method}($url)->assertNotFound();
            }
        }
        foreach ($this->changes($theirFamily, $theirSheet, $theirHost) as [$method, $url, $data]) {
            if ($url !== route('knowledge.sources.allow')) {
                $this->{$method}($url, $data)->assertNotFound();
            }
        }
        $this->get(route('knowledge.families.csv', $theirFamily->id))->assertNotFound();
        $this->get(route('knowledge.families'))->assertOk()->assertDontSee(route('knowledge.families.show', $theirFamily->id), false);
        $this->get(route('knowledge.sources', ['family' => $theirFamily->id]))->assertOk()->assertDontSee(route('knowledge.sources.show', $theirSheet->id), false);

        // Allowing a host is for this company only.
        $this->post(route('knowledge.sources.allow'), ['host' => 'maker.example'])->assertSessionHas('status', 'maker.example allowed.');
        $this->assertSame(1, SourceHost::query()->where('tenant_id', $company->id)->count());
        $this->assertTrue(SourceHost::query()->whereKey($theirHost->id)->exists());
        $this->assertSame($theirStatuses, CatalogSource::query()->where('tenant_id', $other->id)->pluck('status', 'id')->all());
        $this->assertNull($theirFamily->refresh()->check_status);
        Queue::assertNotPushed(CheckFamily::class);
        Queue::assertNotPushed(FindSources::class);
    }

    public function test_the_sources_screen_takes_the_same_number_of_queries_whatever_the_page_holds(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->deskMember($company, ['K1']);
        $count = function () use ($editor) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($editor)->get(route('knowledge.sources'))->assertOk();
            DB::disableQueryLog();

            return array_map(fn ($q) => preg_replace(['/\d+/', '/\?(, \?)+/', '/N(, N)+/'], ['N', '?', 'N'], $q['query']), DB::getQueryLog());
        };
        $count();
        $few = $count();
        $this->family($company, array_combine(range(100, 129), array_map(fn ($i) => ["Tag {$i}", "T-{$i}"], range(100, 129))), 'more');
        foreach (range(100, 129) as $site) {
            $this->source($company, $site, 'datasheet', "https://maker.example/{$site}.pdf", 'outside');
        }
        $this->assertSame($few, $count());
    }

    public function test_the_platform_family_facts_lead_to_the_desk_fact_pages(): void
    {
        $company = $this->company();
        [$family, , $sheet] = $this->catalog($company);
        $fact = Fact::query()->where('tenant_id', $company->id)->where('attribute_key', 'read range')->firstOrFail();
        $admin = $this->admin();

        // From the platform: one button opens the company on this family.
        $this->actingAs($admin)->get(route('platform.companies.families.facts', [$company, $family->id]))->assertOk()
            ->assertSee('Open Acme Sensors')->assertSee('value="/knowledge/families/'.$family->id.'"', false)
            ->assertDontSee(route('knowledge.facts.show', $fact->id), false);
        $this->post(route('workspace.switch'), ['company' => $company->id, 'next' => '/knowledge/families/'.$family->id])
            ->assertRedirect('/knowledge/families/'.$family->id);

        // With the company open, each fact links to its desk page.
        $this->get(route('platform.companies.families.facts', [$company, $family->id]))->assertOk()
            ->assertSee(route('knowledge.facts.show', $fact->id), false)->assertDontSee('Open Acme Sensors');
        $this->get(route('knowledge.facts.show', $fact->id))->assertOk()
            ->assertSee('href="'.route('knowledge.sources.show', $sheet->id).'"', false)->assertDontSee('/platform/companies/'.$company->id.'/sources', false);
    }
}
