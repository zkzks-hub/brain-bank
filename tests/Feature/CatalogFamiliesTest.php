<?php

namespace Tests\Feature;

use App\Catalog\Checks;
use App\Catalog\Html;
use App\Connector\Signature;
use App\Models\ActivityEntry;
use App\Models\CatalogDefect;
use App\Models\CatalogFamily;
use App\Models\SiteConnector;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CatalogFamiliesTest extends TestCase
{
    use RefreshDatabase;

    private SiteConnector $connector;

    private string $secret;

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

    /** A product with nothing wrong. */
    private function clean(int $id, array $fields = [], array $item = []): array
    {
        return $item + [
            'site_id' => $id, 'kind' => 'product', 'sku' => 'MOM-'.$id, 'title' => "On-metal tag {$id}", 'status' => 'publish',
            'url' => "http://rfid.local/product/tag-{$id}/", 'modified_at' => '2026-10-04T12:00:00Z',
            'fields' => $fields + [
                'content' => '<p>Rugged tag for metal surfaces.</p><ul><li>Read range: 3 m</li></ul>',
                'excerpt' => '',
                'meta' => ['_thumbnail_id' => '901', 'read_range' => '3 m', '_read_range' => 'field_1'],
                'acf_fields' => ['read_range' => ['key' => 'field_1', 'label' => 'Read range', 'type' => 'text']],
                'terms' => ['product-subcategory' => [['id' => 57, 'slug' => 'mount-on-metal-tags', 'name' => 'Mount-On-Metal Tags', 'parent' => 0]]],
                'woocommerce' => ['type' => 'simple', 'image_id' => 901, 'regular_price' => '', 'sale_price' => '', 'attributes' => []],
                'attachments' => [['id' => 902, 'url' => 'http://rfid.local/wp-content/uploads/tag.pdf', 'mime' => 'application/pdf', 'title' => 'Datasheet']],
                'pdf_links' => [],
            ],
        ];
    }

    /** Send a family from the "site": start, one chunk, finish. */
    private function send(string $slug, string $name, array $items, string $key): void
    {
        $this->signed('POST', '/api/connector/exports', [
            'export_key' => $key, 'family' => ['site_id' => 57, 'slug' => $slug, 'name' => $name],
            'items' => count($items), 'chunks' => 1, 'site_user' => 'Saad', 'site_url' => 'http://rfid.local', 'plugin_version' => '0.1.0',
        ])->assertCreated();
        $this->signed('PUT', "/api/connector/exports/{$key}/chunks/1", ['items' => $items])->assertOk();
        $this->signed('POST', "/api/connector/exports/{$key}/finish", [])->assertOk();
    }

    private function kinds(array $defects): array
    {
        return array_values(array_unique(array_column($defects, 'kind')));
    }

    public function test_html_check_reports_real_breakage_and_allows_optional_end_tags(): void
    {
        $this->assertSame([], Html::problems('<p>One<p>Two<ul><li>a<li>b</ul><table><tr><td>x<td>y</table><br><img src="a.png"> <!-- <div> -->'));
        $this->assertSame([], Html::problems('<a href="x" title="a > b">link</a><script>if (a < b) { "<div>" }</script>'));

        $messages = array_column(Html::problems('<div><span>Text</div></strong><div class="spec"'), 0);
        $this->assertSame(['</div> closes before <span> is closed', '</strong> has no opening tag', '<div is cut off before its ">"'], $messages);
        $this->assertSame(['<div> is never closed'], array_column(Html::problems('<div><p>Open'), 0));
    }

    public function test_a_clean_product_has_no_defects(): void
    {
        $item = $this->clean(1);
        $this->assertSame([], Checks::item($item, $item['fields']));
    }

    public function test_each_check_finds_its_defect(): void
    {
        $item = $this->clean(2, [
            'content' => '<div><p class="MsoNormal">Tag<o:p></o:p></p><span style="font-family: Arial">x</span>'
                .'<table><tr><td>Read range</td><td>5 m</td></tr></table>[vc_row]Lorem ipsum',
            'excerpt' => '&lt;p&gt;Short&amp;nbsp;',
            'meta' => ['read_range' => '3 m', '_read_range' => 'field_1', 'frequency' => '', '_frequency' => 'field_2', '_elementor_data' => '[{"x":"<div>"}]'],
            'acf_fields' => ['read_range' => ['key' => 'field_1', 'label' => 'Read range', 'type' => 'text'],
                'frequency' => ['key' => 'field_2', 'label' => 'Frequency', 'type' => 'text']],
            'woocommerce' => ['type' => 'simple', 'image_id' => 0, 'regular_price' => '10', 'sale_price' => '12', 'attributes' => []],
            'attachments' => [],
            'terms' => ['pa_industry' => array_map(fn ($i) => ['id' => $i, 'slug' => "i{$i}", 'name' => "Industry {$i}", 'parent' => 0], range(1, 19))],
            'truncated' => ['meta.huge_table'],
        ], ['sku' => null]);

        $defects = Checks::item($item, $item['fields']);
        $this->assertSame(['missing', 'broken_html', 'leftover_markup', 'contradiction', 'terms', 'cut'], $this->kinds($defects));

        $details = implode("\n", array_column($defects, 'detail'));
        $this->assertStringContainsString('No product code.', $details);
        $this->assertStringContainsString('No product image.', $details);
        $this->assertStringContainsString('No datasheet', $details);
        $this->assertStringContainsString('1 empty spec field: Frequency.', $details);
        $this->assertStringContainsString('<div> is never closed', $details);
        $this->assertStringContainsString('Word formatting', $details);
        $this->assertStringContainsString('Page-builder shortcode', $details);
        $this->assertStringContainsString('Inline font or colour style', $details);
        $this->assertStringContainsString('Placeholder text', $details);
        $this->assertStringContainsString('Short description: HTML shown as text, Doubled entity.', $details);
        $this->assertStringContainsString('Read range: 3 m (spec field) / 5 m (table in the content).', $details);
        $this->assertStringContainsString('Sale price 12 is not below the regular price 10.', $details);
        $this->assertStringContainsString('Linked to 19 terms of pa_industry.', $details);
        $this->assertStringContainsString('meta.huge_table', $details);
        $this->assertStringNotContainsString('elementor', $details); // the site's own builder data is not checked
    }

    public function test_the_same_spec_written_differently_is_not_a_contradiction(): void
    {
        $item = $this->clean(3, [
            'content' => '<ul><li><strong>Operating temperature:</strong> -40 to +85 °C</li><li>Protocol: EPC Gen2</li></ul>',
            'meta' => ['_thumbnail_id' => '9', 'operating_temp' => '−40 – +85°C', '_operating_temp' => 'field_1', 'protocol' => 'epc gen2', '_protocol' => 'field_2'],
            'acf_fields' => ['operating_temp' => ['key' => 'field_1', 'label' => 'Operating Temperature', 'type' => 'text'],
                'protocol' => ['key' => 'field_2', 'label' => 'Protocol', 'type' => 'text']],
        ]);

        $this->assertSame([], Checks::item($item, $item['fields']));
    }

    public function test_a_finished_export_gets_its_defect_report_and_codes_are_matched_across_families(): void
    {
        $company = $this->company('RFID Canada');
        $this->connect($company);

        $this->send('mount-on-metal-tags', 'Mount-On-Metal Tags', [
            $this->clean(10, item: ['sku' => 'DUP-1']),
            $this->clean(11, item: ['sku' => 'dup-1 ']),
            $this->clean(12),
            $this->clean(13, ['content' => '<div>Open']),
        ], 'export-aaa');

        $family = CatalogFamily::query()->where('tenant_id', $company->id)->where('slug', 'mount-on-metal-tags')->firstOrFail();
        $this->assertSame('done', $family->check_status);
        $this->assertTrue($family->reportIsCurrent());
        $this->assertSame(3, $family->defects);
        $this->assertSame(3, $family->products_with_defects);
        $this->assertSame(['duplicate_code' => 2, 'broken_html' => 1], $family->defect_counts);
        $this->assertSame(1, ActivityEntry::query()->where('action', 'catalog.family_checked')->count());

        // A second family shares a code with the first: both reports show it.
        $this->send('hard-tags', 'Hard Tags', [$this->clean(20, item: ['sku' => 'DUP-1'])], 'export-bbb');
        $family->refresh();
        $this->assertSame(['duplicate_code' => 2, 'broken_html' => 1], $family->defect_counts);
        $this->assertStringContainsString('(#20 in Hard Tags)', CatalogDefect::query()->where('tenant_id', $company->id)->where('site_id', 10)->value('detail'));
        $detail = CatalogDefect::query()->where('tenant_id', $company->id)->where('site_id', 20)->value('detail');
        $this->assertSame('Code DUP-1 is also on 2 other products: On-metal tag 10 (#10 in Mount-On-Metal Tags), On-metal tag 11 (#11 in Mount-On-Metal Tags).', $detail);

        // A product in two families (child terms) is one product, not a duplicate.
        $this->send('all-tags', 'All Tags', [$this->clean(12)], 'export-ccc');
        $this->assertSame(0, CatalogFamily::query()->where('slug', 'all-tags')->value('defects'));

        // Another company's catalog is never compared.
        $other = $this->company('Other Co');
        $this->connect($other);
        $this->send('tags', 'Tags', [$this->clean(10, item: ['sku' => 'DUP-1'])], 'export-xxx');
        $this->assertSame(0, CatalogFamily::query()->where('tenant_id', $other->id)->value('defects'));

        // The screens.
        $this->actingAs($this->admin());
        $this->get("/platform/companies/{$company->id}/families")->assertOk()
            ->assertSeeInOrder(['All Tags', 'Hard Tags', 'Mount-On-Metal Tags'])->assertSee('3 defects')->assertSee('3 of 4 products')
            ->assertDontSee('style="', false)->assertDontSee('<script', false);
        $this->get("/platform/companies/{$company->id}")->assertOk()->assertSee('Product families')->assertSee('3 families, 3 with a current defect report: 4 defects.');

        $page = $this->get("/platform/companies/{$company->id}/families/{$family->id}")->assertOk()
            ->assertSee('Duplicate code 2')->assertSee('Broken HTML 1')->assertSee('On-metal tag 12')
            ->assertSee('Code DUP-1 is also on 2 other products')->assertSee('&lt;div&gt; is never closed', false);
        $page->assertDontSee('style="', false)->assertDontSee('<script', false);

        $this->get("/platform/companies/{$company->id}/families/{$family->id}?kind=broken_html")->assertOk()
            ->assertSee('On-metal tag 13')->assertDontSee('On-metal tag 12')->assertDontSee('On-metal tag 10');
        $this->get("/platform/companies/{$company->id}/families/{$family->id}?defects=1")->assertOk()
            ->assertSee('On-metal tag 10')->assertDontSee('On-metal tag 12');

        $csv = $this->get("/platform/companies/{$company->id}/families/{$family->id}/defects.csv")->assertOk()->streamedContent();
        $this->assertStringStartsWith("site_id,product,code,status,url,defect,field,detail\n", $csv);
        $this->assertSame(4, substr_count($csv, "\n"));
        $this->assertStringContainsString('Broken HTML', $csv);

        // The other company's family is not reachable from this company.
        $otherFamily = CatalogFamily::query()->where('tenant_id', $other->id)->value('id');
        $this->get("/platform/companies/{$company->id}/families/{$otherFamily}")->assertNotFound();
    }

    public function test_a_new_export_replaces_the_report_and_check_again_makes_it_anew(): void
    {
        $company = $this->company();
        $this->connect($company);
        $this->send('mount-on-metal-tags', 'Mount-On-Metal Tags', [$this->clean(10, ['content' => '<div>Open'])], 'export-111');
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->firstOrFail();
        $this->assertSame(1, $family->defects);

        // The fix on the site, sent again.
        $this->send('mount-on-metal-tags', 'Mount-On-Metal Tags', [$this->clean(10)], 'export-222');
        $family->refresh();
        $this->assertSame(0, $family->defects);
        $this->assertSame($family->current_export_id, $family->checked_export_id);
        $this->assertSame(1, CatalogFamily::query()->where('tenant_id', $company->id)->count());

        $this->actingAs($this->admin());
        $this->post("/platform/companies/{$company->id}/families/{$family->id}/check")
            ->assertRedirect("/platform/companies/{$company->id}/families/{$family->id}");
        $this->assertSame('done', $family->refresh()->check_status);
        $this->assertSame(1, ActivityEntry::query()->where('action', 'catalog.check_requested')->count());
        $this->get("/platform/companies/{$company->id}/families/{$family->id}")->assertOk()->assertSee('No defects')->assertSee('Check again');
    }

    public function test_a_check_or_listing_stuck_for_ten_minutes_can_be_started_again(): void
    {
        $company = $this->company();
        $this->connect($company);
        $this->send('mount-on-metal-tags', 'Mount-On-Metal Tags', [$this->clean(10)], 'export-333');
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->firstOrFail();
        $page = "/platform/companies/{$company->id}/families/{$family->id}";
        $checkButtonDisabled = '/<button[^>]*btn-secondary[^>]*disabled/';
        $this->actingAs($this->admin());

        // Running for a minute: wait, the button is off and the server refuses a second run.
        CatalogFamily::query()->whereKey($family->id)->update(['check_status' => 'running', 'sources_status' => 'running', 'updated_at' => now()->subMinute()]);
        $html = $this->get($page)->assertOk()->assertSee('Being checked')->assertDontSee('seems stuck')->assertDontSee('List again')->getContent();
        $this->assertMatchesRegularExpression($checkButtonDisabled, $html);
        $this->post("{$page}/check")->assertSessionHas('status', 'The check is already waiting or running.');
        $this->post("{$page}/sources")->assertSessionHas('status', 'The sources are already being listed.');

        // No progress for ten minutes: it says so and both can start again.
        CatalogFamily::query()->whereKey($family->id)->update(['updated_at' => now()->subMinutes(CatalogFamily::STUCK_MINUTES)]);
        $html = $this->get($page)->assertOk()->assertSee('The last check seems stuck.')->assertSee('Check seems stuck')
            ->assertSee('Listing the sources seems stuck')->assertSee('List again')->getContent();
        $this->assertDoesNotMatchRegularExpression($checkButtonDisabled, $html);
        $this->get("/platform/companies/{$company->id}/families")->assertOk()->assertSee('Check seems stuck')->assertSee('Start the check again');

        $this->post("{$page}/check")->assertSessionHas('status', 'Check started. The report appears here within a minute or two.');
        $this->assertSame('done', $family->refresh()->check_status);
        CatalogFamily::query()->whereKey($family->id)->update(['sources_status' => 'running', 'updated_at' => now()->subMinutes(11)]);
        $this->post("{$page}/sources")->assertSessionHas('status', 'Listing the sources. Outside sources are then fetched in the background.');
        $this->assertSame('done', $family->refresh()->sources_status);
    }

    public function test_only_the_super_admin_reaches_the_family_screens(): void
    {
        $company = $this->company();
        $this->connect($company);
        $this->send('tags', 'Tags', [$this->clean(1)], 'export-111');
        $family = CatalogFamily::query()->firstOrFail();

        $this->get("/platform/companies/{$company->id}/families")->assertRedirect('/');
        $this->actingAs($this->ceo($company));
        $this->get("/platform/companies/{$company->id}/families")->assertNotFound();
        $this->get("/platform/companies/{$company->id}/families/{$family->id}")->assertNotFound();
        $this->post("/platform/companies/{$company->id}/families/{$family->id}/check")->assertNotFound();
        $this->get("/platform/companies/{$company->id}/families/{$family->id}/defects.csv")->assertNotFound();
    }

    public function test_an_empty_company_shows_how_families_arrive(): void
    {
        $company = $this->company();
        $this->actingAs($this->admin())->get("/platform/companies/{$company->id}/families")->assertOk()->assertSee('No families yet.');
    }
}
