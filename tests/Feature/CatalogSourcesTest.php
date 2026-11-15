<?php

namespace Tests\Feature;

use App\Catalog\Fetcher;
use App\Catalog\Sources;
use App\Connector\Signature;
use App\Models\CatalogFamily;
use App\Models\CatalogSnapshot;
use App\Models\CatalogSource;
use App\Models\SiteConnector;
use App\Models\SourceHost;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CatalogSourcesTest extends TestCase
{
    use RefreshDatabase;

    private SiteConnector $connector;

    private string $secret;

    private const PDF = "%PDF-1.7\n1 0 obj << /Type /Catalog >> endobj\n%%EOF";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        Fetcher::$pause = 0;
        \App\Support\PublicHost::$resolver = fn (string $host) => $host === 'intranet.example.com' ? ['10.0.0.5'] : ['93.184.216.34'];
    }

    protected function tearDown(): void
    {
        \App\Support\PublicHost::$resolver = null;
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->superAdmin()->create(['name' => 'Platform Owner']);
    }

    private function connect(Tenant $company): void
    {
        $this->connector = SiteConnector::for($company);
        $this->secret = $this->connector->makeSecret();
        $this->connector->active = true;
        $this->connector->save();
    }

    private function signed(string $method, string $path, array $body): TestResponse
    {
        $json = json_encode($body);
        $headers = Signature::headers($this->connector->public_id, $this->secret, $method, $path, $json)
            + ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        return $this->call($method, $path, [], [], [], $this->transformHeadersToServerVars($headers), $json);
    }

    private function item(int $id, string $content = '', array $item = []): array
    {
        return $item + [
            'site_id' => $id, 'kind' => 'product', 'sku' => 'MOM-'.$id, 'title' => "On-metal tag {$id}", 'status' => 'publish',
            'url' => "http://rfid.local/product/tag-{$id}/", 'modified_at' => '2026-10-04T12:00:00Z',
            'fields' => [
                'content' => $content, 'excerpt' => '', 'meta' => [],
                'attachments' => [['id' => 900 + $id, 'url' => "http://rfid.local/wp-content/uploads/tag-{$id}.pdf", 'mime' => 'application/pdf', 'title' => 'Datasheet']],
                'pdf_links' => [],
            ],
        ];
    }

    private function send(array $items, string $key, string $slug = 'tags'): void
    {
        $this->signed('POST', '/api/connector/exports', [
            'export_key' => $key, 'family' => ['site_id' => 57, 'slug' => $slug, 'name' => 'Tags'],
            'items' => count($items), 'chunks' => 1, 'site_user' => 'Saad', 'site_url' => 'http://rfid.local', 'plugin_version' => '0.1.0',
        ])->assertCreated();
        $this->signed('PUT', "/api/connector/exports/{$key}/chunks/1", ['items' => $items])->assertOk();
        $this->signed('POST', "/api/connector/exports/{$key}/finish", [])->assertOk();
    }

    public function test_a_products_sources_are_its_page_its_pdfs_and_its_outside_links(): void
    {
        $fields = [
            'content' => '<p>See <a href="https://www.impinj.com/products/m800?x=1&amp;y=2#specs">the chip</a>, '
                .'<a href="//cdn.maker.com/sheet.PDF">sheet</a>, <a href="http://rfid.local/contact/">us</a>, '
                .'<img src="https://maker.com/photo.jpg">.</p>',
            'meta' => ['spec_link' => 'https://maker.com/specs', '_builder' => 'https://ignored.com/x'],
            'attachments' => [['url' => 'http://rfid.local/wp-content/uploads/a.pdf', 'mime' => 'application/pdf'], ['url' => 'http://rfid.local/b.jpg', 'mime' => 'image/jpeg']],
            'pdf_links' => ['http://rfid.local/wp-content/uploads/a.pdf', 'https://maker.com/b.pdf'],
        ];
        $found = Sources::candidates('publish', 'http://rfid.local/product/x/', $fields, 'rfid.local');
        $by = collect($found)->mapWithKeys(fn ($c) => [$c['url'] => $c['kind'].'/'.$c['origin']])->all();

        $this->assertSame([
            'http://rfid.local/product/x/' => 'page/site',
            'http://rfid.local/wp-content/uploads/a.pdf' => 'datasheet/site',
            'https://maker.com/b.pdf' => 'datasheet/outside',
            'https://www.impinj.com/products/m800?x=1&y=2' => 'manufacturer/outside',
            'https://cdn.maker.com/sheet.PDF' => 'datasheet/outside',
            'https://maker.com/specs' => 'manufacturer/outside',
        ], $by);

        // A draft has no public page the connector could show.
        $this->assertNotContains('page', array_column(Sources::candidates('draft', 'http://rfid.local/?p=4', [], 'rfid.local'), 'kind'));
    }

    public function test_a_finished_export_lists_sources_and_fetches_only_allowed_hosts(): void
    {
        Http::fake([
            'https://maker.com/specs' => Http::response('<html><body>Read range 3 m</body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']),
        ]);
        $company = $this->company();
        $this->connect($company);
        SourceHost::query()->create(['tenant_id' => $company->id, 'host' => 'maker.com']);

        $this->send([
            $this->item(1, '<a href="https://maker.com/specs">Specs</a> <a href="https://reseller.example/tag">elsewhere</a>'),
            $this->item(2, '<a href="https://maker.com/specs">Specs</a>'),
        ], 'export-src-1');

        $family = CatalogFamily::query()->firstOrFail();
        $this->assertSame('done', $family->sources_status);
        $sources = CatalogSource::query()->orderBy('id')->get();
        $this->assertSame(['page' => 2, 'datasheet' => 2, 'manufacturer' => 3], $sources->countBy('kind')->all());
        $this->assertSame(4, $sources->where('origin', 'site')->where('status', 'waiting')->count());
        $this->assertSame('blocked', $sources->firstWhere('host', 'reseller.example')->status);

        // The same address for two products is fetched once and stored once.
        Http::assertSentCount(1);
        $stored = $sources->where('host', 'maker.com')->each->refresh();
        $this->assertSame(['stored', 'stored'], $stored->pluck('status')->values()->all());
        $snapshot = CatalogSnapshot::query()->firstOrFail();
        $this->assertSame(hash('sha256', '<html><body>Read range 3 m</body></html>'), $snapshot->sha256);
        $this->assertSame("{$company->id}/sources/".substr($snapshot->sha256, 0, 2)."/{$snapshot->sha256}.html", $snapshot->path);
        Storage::disk('tenant_files')->assertExists($snapshot->path);
        $this->assertSame('text/html', $snapshot->mime);
        Http::assertSent(fn ($r) => str_starts_with($r->header('User-Agent')[0] ?? '', 'BrainBankSnapshot/'));

        $this->actingAs($this->admin())->get("/platform/companies/{$company->id}/families/{$family->id}")
            ->assertOk()->assertSee('2 of 7 stored, 4 waiting, 1 not on the allowed list.');
    }

    public function test_allowing_a_host_fetches_its_sources_and_removing_it_blocks_them_again(): void
    {
        Http::fake(['https://reseller.example/*' => Http::response(self::PDF, 200, ['Content-Type' => 'application/octet-stream'])]);
        $company = $this->company();
        $this->connect($company);
        $this->send([$this->item(1, '<a href="https://reseller.example/tag.pdf">PDF</a> <a href="https://reseller.example/page">page</a>')], 'export-src-2');
        $this->assertSame(2, CatalogSource::query()->where('status', 'blocked')->count());

        $admin = $this->admin();
        $this->actingAs($admin)->get("/platform/companies/{$company->id}/sources")
            ->assertOk()->assertSee('Linked from products, not allowed')->assertSee('reseller.example');

        // Pasted as an address: stored as the bare host.
        $this->post("/platform/companies/{$company->id}/sources/hosts", ['host' => 'https://www.Reseller.example/tag'])
            ->assertRedirect()->assertSessionHas('status', 'reseller.example allowed. 2 sources are queued to be fetched.');
        $pdf = CatalogSource::query()->where('kind', 'datasheet')->where('origin', 'outside')->firstOrFail();
        $this->assertSame('stored', $pdf->status);
        $this->assertSame('application/pdf', $pdf->latestSnapshot->mime);
        $this->assertDatabaseHas('activity_log', ['action' => 'catalog.source_host_added', 'tenant_id' => $company->id]);

        // The page answered a PDF too: kept, it is a primary source. Removing the host keeps stored copies.
        $entry = SourceHost::query()->firstOrFail();
        CatalogSource::query()->where('kind', 'manufacturer')->update(['status' => 'waiting']);
        $this->delete("/platform/companies/{$company->id}/sources/hosts/{$entry->id}")->assertRedirect();
        $this->assertSame('stored', $pdf->fresh()->status);
        $this->assertSame('blocked', CatalogSource::query()->where('kind', 'manufacturer')->value('status'));

        $this->post("/platform/companies/{$company->id}/sources/hosts", ['host' => 'not a host'])->assertSessionHasErrors('host');
    }

    public function test_the_fetcher_refuses_what_it_must_not_keep_and_gives_up_after_three_tries(): void
    {
        $company = $this->company();
        $allowed = ['maker.com', 'intranet.example.com'];
        foreach ($allowed as $h) {
            SourceHost::query()->create(['tenant_id' => $company->id, 'host' => $h]);
        }
        $make = fn (string $url) => CatalogSource::query()->create([
            'tenant_id' => $company->id, 'site_id' => 1, 'kind' => 'manufacturer', 'origin' => 'outside', 'url' => $url,
            'url_hash' => hash('sha256', $url), 'host' => Sources::host($url), 'status' => 'waiting',
        ]);
        Http::fake([
            'https://maker.com/moved' => Http::response('', 301, ['Location' => 'https://evil.example/x']),
            'https://maker.com/missing' => Http::response('nope', 404),
            'https://maker.com/zip' => Http::response('PK..', 200, ['Content-Type' => 'application/zip']),
            'https://maker.com/hop' => Http::response('', 302, ['Location' => '/final']),
            'https://maker.com/final' => Http::sequence()->push('<html>v1</html>', 200, ['Content-Type' => 'text/html'])
                ->push('<html>v1</html>', 200, ['Content-Type' => 'text/html'])->push('<html>v2</html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $cases = [
            'https://maker.com/moved' => 'Redirected to evil.example, which is not on the allowed list.',
            'https://maker.com/missing' => 'maker.com answered HTTP 404.',
            'https://maker.com/zip' => 'The answer is application/zip, not a page or a PDF.',
            'https://intranet.example.com/x' => 'intranet.example.com points to a private address.',
        ];
        foreach ($cases as $url => $error) {
            $source = $make($url);
            Sources::fetchOne($source, $allowed);
            $this->assertSame(['waiting', $error], [$source->status, $source->error], $url);
        }
        $source = CatalogSource::query()->where('url', 'https://maker.com/missing')->firstOrFail();
        Sources::fetchOne($source, $allowed);
        Sources::fetchOne($source, $allowed);
        $this->assertSame(['failed', 3], [$source->status, $source->attempts]);

        // Redirect inside the host is followed; the same content again adds no copy; new content does.
        $hop = $make('https://maker.com/hop');
        Sources::fetchOne($hop, $allowed);
        $this->assertSame('https://maker.com/final', $hop->latestSnapshot->final_url);
        Sources::fetchOne($hop, $allowed);
        $this->assertSame(1, $hop->fresh()->snapshots);
        CatalogSource::query()->where('id', '!=', $hop->id)->delete(); // no twin to copy from
        CatalogSnapshot::query()->update(['fetched_at' => now()->subHours(2)]);
        Sources::fetchOne($hop->fresh(), $allowed);
        $this->assertSame(2, $hop->fresh()->snapshots);
        $this->assertSame(2, CatalogSnapshot::query()->where('catalog_source_id', $hop->id)->count());
    }

    public function test_the_site_sends_its_own_files_only_for_addresses_its_export_names(): void
    {
        $company = $this->company();
        $this->connect($company);
        $this->send([$this->item(1), $this->item(2, '', ['status' => 'draft'])], 'export-src-3');
        $pdfUrl = 'http://rfid.local/wp-content/uploads/tag-1.pdf';
        $page = '<!DOCTYPE html><html><body><h1>On-metal tag 1</h1></body></html>';

        $this->signed('POST', '/api/connector/exports/export-src-3/files/check', ['files' => [
            ['site_id' => 1, 'kind' => 'datasheet', 'url' => $pdfUrl, 'sha256' => hash('sha256', self::PDF)],
            ['site_id' => 1, 'kind' => 'page', 'url' => 'http://rfid.local/product/tag-1/', 'sha256' => hash('sha256', $page)],
            ['site_id' => 2, 'kind' => 'page', 'url' => 'http://rfid.local/product/tag-2/', 'sha256' => hash('sha256', $page)],
            ['site_id' => 1, 'kind' => 'datasheet', 'url' => 'http://rfid.local/wp-content/uploads/other.pdf', 'sha256' => hash('sha256', 'x')],
        ]])->assertOk()->assertJsonPath('files.*.answer', ['send', 'send', 'refused', 'refused']);

        $this->signed('POST', '/api/connector/exports/export-src-3/files', ['site_id' => 1, 'kind' => 'datasheet', 'url' => $pdfUrl, 'content' => base64_encode(self::PDF)])
            ->assertOk()->assertJson(['stored' => 'new', 'sha256' => hash('sha256', self::PDF)]);
        $this->signed('POST', '/api/connector/exports/export-src-3/files', ['site_id' => 1, 'kind' => 'datasheet', 'url' => $pdfUrl, 'content' => base64_encode(self::PDF)])
            ->assertOk()->assertJson(['stored' => 'unchanged']);
        $this->signed('POST', '/api/connector/exports/export-src-3/files', ['site_id' => 1, 'kind' => 'page', 'url' => 'http://rfid.local/product/tag-1/', 'content' => base64_encode($page)])
            ->assertOk()->assertJson(['stored' => 'new']);
        $this->signed('POST', '/api/connector/exports/export-src-3/files/check', ['files' => [
            ['site_id' => 1, 'kind' => 'datasheet', 'url' => $pdfUrl, 'sha256' => hash('sha256', self::PDF)],
        ]])->assertJsonPath('files.0.answer', 'have');

        $this->signed('POST', '/api/connector/exports/export-src-3/files', ['site_id' => 1, 'kind' => 'datasheet', 'url' => $pdfUrl, 'content' => base64_encode('<html>')])
            ->assertStatus(422)->assertJson(['error' => 'not_a_pdf']);
        $this->signed('POST', '/api/connector/exports/export-src-3/files', ['site_id' => 1, 'kind' => 'datasheet', 'url' => 'http://evil.example/a.pdf', 'content' => base64_encode(self::PDF)])
            ->assertStatus(422)->assertJson(['error' => 'not_in_export']);
        $this->signed('POST', '/api/connector/exports/no-such-export/files', ['site_id' => 1, 'kind' => 'page', 'url' => 'x', 'content' => 'eA=='])
            ->assertNotFound();

        $source = CatalogSource::query()->where('kind', 'datasheet')->where('site_id', 1)->firstOrFail();
        $this->assertSame(['stored', 'site', 1], [$source->status, $source->origin, $source->snapshots]);

        // An export still arriving takes no files.
        $this->signed('POST', '/api/connector/exports', [
            'export_key' => 'export-src-4', 'family' => ['site_id' => 57, 'slug' => 'tags', 'name' => 'Tags'],
            'items' => 1, 'chunks' => 1, 'site_url' => 'http://rfid.local',
        ])->assertCreated();
        $this->signed('POST', '/api/connector/exports/export-src-4/files', ['site_id' => 1, 'kind' => 'datasheet', 'url' => $pdfUrl, 'content' => base64_encode(self::PDF)])
            ->assertStatus(409)->assertJson(['error' => 'export_not_complete']);

        // Another company's connector cannot reach this export.
        $this->connect($this->company('Other Co'));
        $this->signed('POST', '/api/connector/exports/export-src-3/files', ['site_id' => 1, 'kind' => 'datasheet', 'url' => $pdfUrl, 'content' => base64_encode(self::PDF)])
            ->assertNotFound();
    }

    public function test_the_screens_show_sources_and_copies_and_are_for_the_super_admin_only(): void
    {
        $company = $this->company();
        $this->connect($company);
        $this->send([$this->item(1)], 'export-src-5');
        $pdfUrl = 'http://rfid.local/wp-content/uploads/tag-1.pdf';
        $this->signed('POST', '/api/connector/exports/export-src-5/files', ['site_id' => 1, 'kind' => 'datasheet', 'url' => $pdfUrl, 'content' => base64_encode(self::PDF)])->assertOk();
        $source = CatalogSource::query()->where('kind', 'datasheet')->firstOrFail();
        $snapshot = $source->latestSnapshot;
        $family = CatalogFamily::query()->firstOrFail();

        $this->actingAs($this->ceo($company));
        foreach (["/platform/companies/{$company->id}/sources", "/platform/companies/{$company->id}/sources/{$source->id}",
            "/platform/companies/{$company->id}/sources/{$source->id}/snapshots/{$snapshot->id}"] as $url) {
            $this->get($url)->assertNotFound();
        }
        $this->post("/platform/companies/{$company->id}/sources/hosts", ['host' => 'maker.com'])->assertNotFound();

        $this->actingAs($this->admin());
        $this->get("/platform/companies/{$company->id}/sources?family={$family->id}")->assertOk()
            ->assertSee('On-metal tag 1')->assertSee('Stored 1')->assertSee('Waiting 1');
        $this->get("/platform/companies/{$company->id}/sources/{$source->id}")->assertOk()
            ->assertSee($pdfUrl)->assertSee(substr($snapshot->sha256, 0, 16))->assertSee('Sent by the site');
        $download = $this->get("/platform/companies/{$company->id}/sources/{$source->id}/snapshots/{$snapshot->id}");
        $download->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment', $download->headers->get('Content-Disposition'));
        $this->assertSame(self::PDF, $download->streamedContent());

        $this->post("/platform/companies/{$company->id}/sources/{$source->id}/fetch")
            ->assertSessionHas('status', 'This file comes from the site. Send the family again from the site to refresh it.');
        $this->post("/platform/companies/{$company->id}/families/{$family->id}/sources")->assertRedirect()
            ->assertSessionHas('status', 'Listing the sources. Outside sources are then fetched in the background.');

        // Another company's source is not reachable through this company.
        $other = $this->company('Other Co');
        $this->get("/platform/companies/{$other->id}/sources/{$source->id}")->assertNotFound();
    }
}
