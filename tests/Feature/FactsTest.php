<?php

namespace Tests\Feature;

use App\Catalog\Sources;
use App\Jobs\CrossCheckFacts;
use App\Jobs\ExtractStatements;
use App\Knowledge\Attributes;
use App\Knowledge\CrossCheck;
use App\Knowledge\Extractor;
use App\Knowledge\Values;
use App\Models\AiProvider;
use App\Models\AiRoute;
use App\Models\AttributeSynonym;
use App\Models\CatalogExport;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Extraction;
use App\Models\Fact;
use App\Models\FactCheck;
use App\Models\FactSource;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * The cross-check (S5 part 2, docs/KNOWLEDGE.md): names and units made
 * comparable, facts with their agreement, the datasheet outranking the site,
 * builds that write only what changed, the jobs, the screens and the
 * company's attribute names.
 */
class FactsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        Sleep::fake();
    }

    private function admin(): User
    {
        return User::factory()->superAdmin()->create(['name' => 'Platform Owner']);
    }

    /** A family with one complete export of the given products (site_id => [title, sku]). */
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

    private function source(Tenant $company, int $siteId, string $kind, string $url, string $bytes = ''): CatalogSource
    {
        $source = CatalogSource::query()->create(['tenant_id' => $company->id, 'site_id' => $siteId, 'kind' => $kind, 'origin' => 'site',
            'url' => $url, 'url_hash' => hash('sha256', $url), 'host' => (string) parse_url($url, PHP_URL_HOST), 'status' => 'waiting']);
        Sources::store($source, $bytes !== '' ? $bytes : "copy of {$url}", 'text/plain', 'site');

        return $source->refresh();
    }

    /** A statement of the latest copy of a source, as a reading would have kept it. */
    private function said(CatalogSource $source, string $attribute, string $value, ?string $unit = null, string $kind = 'spec', string $result = 'verified'): Statement
    {
        $reading = Extraction::query()->firstOrCreate(
            ['tenant_id' => $source->tenant_id, 'catalog_source_id' => $source->id, 'catalog_snapshot_id' => $source->latest_snapshot_id],
            ['site_id' => $source->site_id, 'status' => 'done'],
        );

        return Statement::query()->create([
            'tenant_id' => $source->tenant_id, 'extraction_id' => $reading->id, 'site_id' => $source->site_id,
            'catalog_source_id' => $source->id, 'catalog_snapshot_id' => $source->latest_snapshot_id, 'part' => 1,
            'kind' => $kind, 'attribute' => $attribute, 'value' => $value, 'unit' => $unit,
            'quote' => trim("{$attribute}: {$value} ".($unit ?? '')), 'result' => $result, 'match_kind' => $result === 'verified' ? 'exact' : null,
            'reason' => $result === 'verified' ? null : 'quote_missing',
        ]);
    }

    private function fact(Tenant $company, int $siteId, string $attributeKey, string $kind = 'spec'): ?Fact
    {
        return Fact::query()->where('tenant_id', $company->id)->where('site_id', $siteId)->where('attribute_key', $attributeKey)->where('kind', $kind)->first();
    }

    /** The sources of a fact as [kind => agrees]. */
    private function links(Fact $fact): array
    {
        return FactSource::query()->where('fact_id', $fact->id)->orderBy('statement_id')->get()
            ->map(fn ($l) => $l->source_kind.':'.($l->agrees ? 'yes' : 'no'))->all();
    }

    // Values and names

    public function test_values_are_compared_in_one_unit_per_measure_and_words_by_their_words(): void
    {
        $same = [
            [['-40 to 85', '°C'], ['-40 to 185', '°F']],
            [['−40 ~ +85 °C', null], ['-40-85', '°C']],
            [['-40 °C to +85 °C', null], ['-40 to 85', 'deg. C']],
            [['6 m', null], ['19.7 ft', null]],
            [['10 mm', null], ['0.39 in', null]],
            [['6 m', null], ['20 ft', null]],              // how datasheets round: "6 m (20 ft)"
            [['860-960', 'MHz'], ['0.86 to 0.96', 'GHz']],
            [['50 x 20 x 3', 'mm'], ['20x50x3mm', null]],
            [['2,5', 'g'], ['2.5 g', null]],
            [['2,500', 'mm'], ['2.5', 'm']],
            [['6 m (20 ft)', null], ['6', 'm']],
            [['up to 6 m', null], ['max. 6', 'm']],
            [['96', 'bits'], ['12 bytes', null]],
            [['IP68', null], ['IP 68', null]],
            [['Impinj Monza R6', null], ['Monza R6', null]],
            [['Monza R6-P', null], ['monza r6p', null]],
            [['Yes', null], ['yes', null]],
            [['6 m on metal', null], ['6 m', null]],
            [['3', 'dB'], ['3 dB', null]],
        ];
        foreach ($same as [[$a, $ua], [$b, $ub]]) {
            $this->assertTrue(Values::same(Values::read($a, $ua), Values::read($b, $ub)), "{$a} {$ua} should be the same as {$b} {$ub}");
        }

        $different = [
            [['865-868', 'MHz'], ['902-928', 'MHz']],
            [['865', 'MHz'], ['868', 'MHz']],          // within 2%, but both metric: exact
            [['6', 'm'], ['6', 'ft']],
            [['6', 'm'], ['6', 'MHz']],                // different measures
            [['6 m', null], ['6.5 m', null]],
            [['860-960 MHz', null], ['860 MHz', null]], // a range is not one number
            [['Monza R6', null], ['Monza R6-P', null]],
            [['4QT', null], ['4', null]],              // a code, not a number
            [['suitable for metal', null], ['not suitable for metal', null]],
            [['Yes', null], ['No', null]],
            [['-40 to 85', '°C'], ['-40 to 70', '°C']],
            [['6 m', null], ['21 ft', null]],          // 6401 mm: more than rounding
        ];
        foreach ($different as [[$a, $ua], [$b, $ub]]) {
            $this->assertFalse(Values::same(Values::read($a, $ua), Values::read($b, $ub)), "{$a} {$ua} should differ from {$b} {$ub}");
        }

        $this->assertSame('-40, 85 °C', Values::label(Values::read('-40 to 185', '°F')));
        $this->assertSame('6000 mm', Values::label(Values::read('6', 'm')));
        $this->assertSame('impinj monza r6', Values::label(Values::read('Impinj Monza R6')));
    }

    public function test_attribute_names_are_read_in_a_plain_form_and_common_names_as_one(): void
    {
        foreach (['Operating Temperature (°C)', 'Operating temp.', 'Operating temperature range', 'Working temperature', 'operating temperature, °C'] as $name) {
            $this->assertSame('operating temperature', Attributes::key($name), $name);
        }
        $this->assertSame('read range', Attributes::key('Read distance'));
        $this->assertSame('read range', Attributes::key('Read-range'));
        $this->assertSame('read range on metal', Attributes::key('Read range (on metal)'), 'words that change the meaning stay');
        $this->assertSame('chip', Attributes::key('IC'));
        $this->assertSame('ip rating', Attributes::key('Ingress Protection'));
        $this->assertSame('dimension', Attributes::key('Size'));
        $this->assertSame('weight', Attributes::key('Weight (g)'));
        $this->assertSame('epc memory', Attributes::key('EPC Memory (bits)'));
        $this->assertSame('temperature range', Attributes::key('Temperature range'), 'ambiguous names are not guessed');

        // The company's names come first, then the built-in ones.
        $this->assertSame('read range', Attributes::key('Max. tag read', ['max tag read' => 'read distance']));
        $this->assertSame('', Attributes::key(' :: '));
    }

    // Building facts

    public function test_sources_that_agree_disagree_or_stand_alone_and_the_datasheet_outranks_the_site(): void
    {
        $company = $this->company();
        $page = $this->source($company, 501, 'page', 'http://rfid.local/p/501/');
        $sheet = $this->source($company, 501, 'datasheet', 'http://rfid.local/wp-content/uploads/mt100.pdf');
        $maker = $this->source($company, 501, 'manufacturer', 'https://maker.example/mt100');

        $this->said($page, 'Operating Temperature', '-40 to 85', '°C');
        $this->said($sheet, 'Operating temp.', '-40 to 185', '°F');
        $this->said($page, 'Read range', 'up to 8', 'm');
        $this->said($sheet, 'Read distance', '6', 'm');
        $this->said($maker, 'Read range', '19.7 ft');
        $this->said($sheet, 'IP Rating', 'IP68');
        $this->said($page, 'Chip', 'Monza R6');
        $this->said($sheet, 'IC', 'Impinj Monza R6');
        $this->said($page, 'Application', 'Metal containers', null, 'application');
        $this->said($sheet, 'Applications', 'metal containers', null, 'application');
        $this->said($page, 'Application', 'Pallets', null, 'application');

        $result = CrossCheck::product($company->id, 501);
        $this->assertSame(['statements' => 11, 'facts' => 6, 'conflicts' => 1, 'written' => 6], $result);

        $temperature = $this->fact($company, 501, 'operating temperature');
        $this->assertSame(['agree', 'all', 2, 3], [$temperature->agreement, $temperature->basis, $temperature->sources, $temperature->top_rank]);
        $this->assertSame(['-40 to 185', '°F', ['-40, 85 °C']], [$temperature->value, $temperature->unit, $temperature->compared], 'the datasheet speaks for the value');

        // The page says 8 m; the datasheet and the manufacturer say 6 m: the datasheet's value is shown.
        $range = $this->fact($company, 501, 'read range');
        $this->assertSame(['conflict', 'rank', 3, '6 m'], [$range->agreement, $range->basis, $range->sources, $range->shown()]);
        $this->assertSame('Read distance', $range->attribute);
        $this->assertSame(['page:no', 'datasheet:yes', 'manufacturer:yes'], $this->links($range));
        $this->assertSame([1, 3, 2], FactSource::query()->where('fact_id', $range->id)->orderBy('statement_id')->pluck('rank')->all());

        $this->assertSame(['single', 'only', 1], [$this->fact($company, 501, 'ip rating')->agreement, $this->fact($company, 501, 'ip rating')->basis, $this->fact($company, 501, 'ip rating')->sources]);
        $this->assertSame(['agree', 'Impinj Monza R6'], [$this->fact($company, 501, 'chip')->agreement, $this->fact($company, 501, 'chip')->value]);

        // Applications are words: each is its own fact, two sources agree, they never conflict.
        $applications = Fact::query()->where('kind', 'application')->orderBy('id')->get();
        $this->assertSame([['application', 'agree', 2], ['application', 'single', 1]], $applications->map(fn ($f) => [$f->attribute_key, $f->agreement, $f->sources])->all());
        $this->assertSame(['draft'], Fact::query()->distinct()->pluck('status')->all());
    }

    public function test_sources_of_the_same_rank_that_disagree_are_a_tie_and_a_source_may_give_a_set_of_values(): void
    {
        $company = $this->company();
        $first = $this->source($company, 7, 'datasheet', 'http://rfid.local/a.pdf');
        $second = $this->source($company, 7, 'datasheet', 'http://rfid.local/b.pdf');
        $third = $this->source($company, 7, 'datasheet', 'http://rfid.local/c.pdf');
        $page = $this->source($company, 7, 'page', 'http://rfid.local/p/7/');
        $this->said($first, 'Read range', '6', 'm');
        $this->said($second, 'Read range', '7', 'm');
        $this->said($third, 'Read range', '7 m');
        $this->said($page, 'Read range', '6 m');

        // Two frequency bands from each source, in another order: the same set.
        $this->said($first, 'Frequency', '902-928', 'MHz');
        $this->said($first, 'Frequency', '865-868', 'MHz');
        $this->said($page, 'Frequency range', '865-868 MHz');
        $this->said($page, 'Frequency range', '0.902-0.928 GHz');

        CrossCheck::product($company->id, 7);

        $range = $this->fact($company, 7, 'read range');
        $this->assertSame(['conflict', 'tie', '7 m'], [$range->agreement, $range->basis, $range->shown()], 'two of three datasheets say 7 m');
        $this->assertSame(['datasheet:no', 'datasheet:yes', 'datasheet:yes', 'page:no'], $this->links($range));

        $frequency = $this->fact($company, 7, 'frequency');
        $this->assertSame(['agree', 'all', 2], [$frequency->agreement, $frequency->basis, $frequency->sources]);
        $this->assertSame(['902-928 MHz; 865-868 MHz', null], [$frequency->value, $frequency->unit]);
        $this->assertSame(['902, 928 MHz', '865, 868 MHz'], $frequency->compared);
    }

    public function test_only_verified_statements_of_the_latest_copy_of_each_source_count(): void
    {
        $company = $this->company();
        $sheet = $this->source($company, 9, 'datasheet', 'http://rfid.local/old.pdf');
        $page = $this->source($company, 9, 'page', 'http://rfid.local/p/9/');
        $this->said($sheet, 'Weight', '5', 'g');                                   // an older copy's reading
        Sources::store($sheet, 'datasheet rev B', 'text/plain', 'site');
        $sheet->refresh();
        $this->said($sheet, 'Weight', '4', 'g');
        $this->said($page, 'Weight', '4 g');
        $this->said($page, 'Weight', '9 g', null, 'spec', 'dropped');              // failed the quote check

        CrossCheck::product($company->id, 9);
        $weight = $this->fact($company, 9, 'weight');
        $this->assertSame(['agree', 2, '4 g'], [$weight->agreement, $weight->sources, $weight->shown()]);
        $this->assertSame(2, FactSource::query()->where('fact_id', $weight->id)->count());
    }

    public function test_a_build_writes_only_what_changed_deletes_drafts_with_no_source_and_keeps_reviewed_facts(): void
    {
        $company = $this->company();
        $page = $this->source($company, 3, 'page', 'http://rfid.local/p/3/');
        $this->said($page, 'Read range', '8', 'm');
        $this->said($page, 'Chip', 'Monza R6');
        $this->said($page, 'Colour', 'White');
        CrossCheck::product($company->id, 3);
        $before = Fact::query()->orderBy('id')->get()->keyBy('attribute_key');
        $this->travel(5)->minutes();

        // Nothing new: nothing written, same rows.
        $this->assertSame(0, CrossCheck::product($company->id, 3)['written']);
        $this->assertEquals($before->pluck('updated_at', 'id'), Fact::query()->orderBy('id')->get()->pluck('updated_at', 'id'));

        // The datasheet arrives and disagrees: the fact changes in place, with the time of the change.
        $sheet = $this->source($company, 3, 'datasheet', 'http://rfid.local/3.pdf');
        $this->said($sheet, 'Read range', '6', 'm');
        $this->assertSame(1, CrossCheck::product($company->id, 3)['written']);
        $range = Fact::query()->find($before['read range']->id);
        $this->assertSame(['conflict', 'rank', '6 m'], [$range->agreement, $range->basis, $range->shown()]);
        $this->assertTrue($range->changed_at->greaterThan($before['read range']->changed_at));
        $this->assertSame(2, FactSource::query()->where('fact_id', $range->id)->count());

        // The page drops its chip and colour: the draft goes, a reviewed fact stays for a person, who must look again.
        Fact::query()->whereKey($before['color']->id)->update(['status' => 'approved']);
        Statement::query()->whereIn('attribute', ['Chip', 'Colour'])->delete();
        CrossCheck::product($company->id, 3);
        $this->assertNull(Fact::query()->find($before['chip']->id));
        $kept = Fact::query()->find($before['color']->id);
        $this->assertSame(['none', 'none', 0, 'changed'], [$kept->agreement, $kept->basis, $kept->sources, $kept->status]);
        $this->assertSame(0, FactSource::query()->whereIn('fact_id', [$before['chip']->id, $before['color']->id])->count());
        $this->assertSame(0, CrossCheck::product($company->id, 3)['written'], 'a kept fact is not written again');
    }

    public function test_the_company_names_group_attributes_and_a_newer_request_keeps_the_product_due(): void
    {
        $company = $this->company();
        $page = $this->source($company, 4, 'page', 'http://rfid.local/p/4/');
        $sheet = $this->source($company, 4, 'datasheet', 'http://rfid.local/4.pdf');
        $this->said($page, 'Max. tag read', '6 m');
        $this->said($sheet, 'Read range', '6', 'm');

        CrossCheck::markDue($company->id, [4]);
        $this->assertTrue(CrossCheck::work($company->id) === false);
        $this->assertSame(2, Fact::query()->where('site_id', 4)->count(), 'two names, two facts');
        $this->assertSame(['done', 2, 2, 0], [FactCheck::query()->value('status'), FactCheck::query()->value('statements'), FactCheck::query()->value('facts'), FactCheck::query()->value('conflicts')]);

        AttributeSynonym::query()->create(['tenant_id' => $company->id, 'alias_key' => 'max tag read', 'target_key' => 'read range', 'alias' => 'Max. tag read', 'target' => 'Read range']);
        CrossCheck::markDue($company->id, [4]);
        $row = FactCheck::query()->firstOrFail();
        CrossCheck::markDue($company->id, [4]);                         // asked again while it builds
        $this->assertSame('again', CrossCheck::run($row, AttributeSynonym::map($company->id)));
        $this->assertSame(['due', 3], [FactCheck::query()->value('status'), FactCheck::query()->value('version')]);
        $this->assertSame(['agree'], Fact::query()->where('site_id', 4)->pluck('agreement')->all(), 'one name now');
        $this->assertFalse(CrossCheck::work($company->id));
        $this->assertSame('done', FactCheck::query()->value('status'));
    }

    // From a reading to facts

    public function test_a_reading_that_ends_queues_the_cross_check_of_its_product(): void
    {
        $company = $this->company();
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);
        $this->source($company, 10, 'page', 'http://rfid.local/p/10/', 'MT-100 tag. Operating temperature: -40 to 85 °C. Read range: up to 6 m on metal.');
        $provider = new AiProvider(['name' => 'DeepSeek', 'kind' => 'openai_compatible', 'base_url' => 'https://api.deepseek.com',
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => '', 'json_mode' => 'json_object', 'timeout' => 60]]);
        $provider->setKey('sk-crosscheck-0123456789abcdefWXYZ');
        $provider->save();
        $model = $provider->models()->create(['model' => 'deepseek-1', 'label' => 'DeepSeek One', 'input_price' => 5, 'output_price' => 25,
            'max_output_tokens' => 8000, 'effort' => ['light' => '', 'standard' => '', 'deep' => '', 'maximum' => '']]);
        AiRoute::create(['task' => 'extract_statements', 'ai_model_id' => $model->id, 'effort' => 'standard']);
        Http::fake(['https://api.deepseek.com/*' => fn (HttpRequest $request) => Http::response([
            'model' => 'deepseek-1', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200],
            'choices' => [['message' => ['content' => json_encode(['statements' => [
                ['kind' => 'spec', 'attribute' => 'Operating temperature', 'value' => '-40 to 85', 'unit' => '°C', 'quote' => 'Operating temperature: -40 to 85 °C'],
            ]])], 'finish_reason' => 'stop']],
        ])]);

        Queue::fake();
        Extractor::queueFamily($family, null);
        $job = new ExtractStatements($company->id);
        $job->handle();
        $this->assertSame('done', Extraction::query()->value('status'));
        $this->assertSame('due', FactCheck::query()->where('tenant_id', $company->id)->where('site_id', 10)->value('status'));
        Queue::assertPushed(CrossCheckFacts::class, fn ($pushed) => $pushed->tenantId === $company->id);

        (new UniqueLock(app('cache')->store()))->release(new CrossCheckFacts($company->id));
        (new CrossCheckFacts($company->id))->handle();
        $this->assertSame(['single', '-40 to 85 °C'], [Fact::query()->value('agreement'), Fact::query()->first()->shown()]);
        Queue::assertPushed(CrossCheckFacts::class, 1); // nothing left: no next round
    }

    public function test_each_round_of_the_job_stays_inside_its_time_limit_and_queues_the_next(): void
    {
        $this->assertLessThan(CrossCheck::JOB_TIMEOUT, CrossCheck::WINDOW + 5);
        $this->assertSame(CrossCheck::JOB_TIMEOUT, (new CrossCheckFacts(1))->timeout);
        $this->assertLessThanOrEqual((int) config('queue.connections.database.retry_after', 90), CrossCheck::JOB_TIMEOUT);

        $company = $this->company();
        foreach ([21, 22] as $site) {
            $this->said($this->source($company, $site, 'page', "http://rfid.local/p/{$site}/"), 'Weight', '4', 'g');
        }
        CrossCheck::markDue($company->id, [21, 22]);
        Queue::fake();
        CrossCheck::$window = 0;
        try {
            $round = function () use ($company) {
                $job = new CrossCheckFacts($company->id);
                (new UniqueLock(app('cache')->store()))->release($job);
                $job->handle();
            };
            $round();
            Queue::assertPushed(CrossCheckFacts::class, 1);
            $round();
            Queue::assertPushed(CrossCheckFacts::class, 1);
            $this->assertSame(['done', 'done'], FactCheck::query()->orderBy('id')->pluck('status')->all());
        } finally {
            CrossCheck::$window = CrossCheck::WINDOW;
        }
    }

    // Screens

    public function test_the_facts_page_opens_on_conflicts_with_every_source_and_its_quote(): void
    {
        $company = $this->company();
        $family = $this->family($company, [501 => ['MT-100 tag', 'MT-100'], 502 => ['MT-200 tag', 'MT-200']]);
        $page = $this->source($company, 501, 'page', 'http://rfid.local/p/501/');
        $sheet = $this->source($company, 501, 'datasheet', 'http://rfid.local/mt100.pdf');
        $this->said($page, 'Read range', 'up to 8', 'm');
        $this->said($sheet, 'Read distance', '6', 'm');
        $this->said($page, 'IP rating', 'IP68');
        $this->said($sheet, 'Ingress protection', 'IP 68');
        $this->said($this->source($company, 502, 'page', 'http://rfid.local/p/502/'), 'Chip', 'Monza R6');
        CrossCheck::markFamily($family);
        CrossCheck::work($company->id);
        $admin = $this->admin();
        $url = "/platform/companies/{$company->id}/families/{$family->id}";

        $this->actingAs($admin)->get($url)->assertOk()
            ->assertSee('5. Facts: sources compared')->assertSee('3 facts on 2 products:')->assertSee('1 where sources disagree')->assertSee('Open the facts');

        $this->get("{$url}/facts")->assertOk()
            ->assertSee('Sources disagree 1')->assertSee('Sources agree 1')->assertSee('One source 1')->assertSee('All 3')
            ->assertSee('Read distance: 6 m')->assertSee('Read range: up to 8 m')->assertSee('Read distance: 6 m', false)
            ->assertSee('the value of the datasheet, which outranks the others')->assertSee('Says something else')
            ->assertSee('Compared as 6000 mm')->assertDontSee('IP rating: IP68');
        $this->get("{$url}/facts?show=all")->assertOk()->assertSee('IP rating: IP68')->assertSee('Chip: Monza R6');
        $this->get("{$url}/facts?show=all&product=502")->assertOk()->assertSee('Chip: Monza R6')->assertDontSee('IP rating: IP68');
        $this->get("{$url}/facts?show=all&name=ip+rating")->assertOk()->assertSee('IP rating: IP68')->assertDontSee('Chip: Monza R6');
        $this->get("{$url}/facts?show=bogus&kind=bogus&product=x")->assertOk();

        // The page asks the same number of queries for one fact as for many.
        DB::enableQueryLog();
        $this->get("{$url}/facts?show=all&product=502")->assertOk();
        $few = count(DB::getQueryLog());
        DB::flushQueryLog();
        $this->get("{$url}/facts?show=all")->assertOk();
        $this->assertSame($few, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    public function test_check_again_queues_every_product_of_the_family_and_is_logged(): void
    {
        $company = $this->company();
        $family = $this->family($company, [1 => ['A', 'A-1'], 2 => ['B', 'B-1']]);
        $admin = $this->admin();
        Queue::fake();

        $this->actingAs($admin)->post("/platform/companies/{$company->id}/families/{$family->id}/facts/check")
            ->assertRedirect("/platform/companies/{$company->id}/families/{$family->id}/facts")
            ->assertSessionHas('status', '2 products are queued to be cross-checked again. The facts update within a minute or two.');
        $this->assertSame(['due', 'due'], FactCheck::query()->orderBy('site_id')->pluck('status')->all());
        Queue::assertPushed(CrossCheckFacts::class, fn ($job) => $job->tenantId === $company->id);
        $this->assertDatabaseHas('activity_log', ['action' => 'knowledge.crosscheck_requested', 'tenant_id' => $company->id, 'user_id' => $admin->id]);
        $this->get("/platform/companies/{$company->id}/families/{$family->id}/facts")->assertOk()->assertSee('2 products are being cross-checked.');

        FactCheck::query()->update(['status' => 'failed', 'error' => 'Could not build the facts: test']);
        $this->get("/platform/companies/{$company->id}/families/{$family->id}/facts")->assertOk()
            ->assertSee('Products not cross-checked')->assertSee('Could not build the facts: test');
    }

    public function test_company_names_are_added_changed_and_removed_without_chains(): void
    {
        $company = $this->company();
        $family = $this->family($company, [4 => ['A', 'A-1']]);
        $this->said($this->source($company, 4, 'page', 'http://rfid.local/p/4/'), 'Max. tag read', '6 m');
        $admin = $this->admin();
        Queue::fake();
        $facts = "/platform/companies/{$company->id}/families/{$family->id}/facts";
        $add = fn (string $alias, string $target) => $this->post("/platform/companies/{$company->id}/attribute-names", ['alias' => $alias, 'target' => $target, 'family' => $family->id]);

        $this->actingAs($admin);
        $add('Max. tag read', 'Tag read range')->assertRedirect($facts)
            ->assertSessionHas('status', '"Max. tag read" is now read as "Tag read range". The facts of 1 product are being built again.');
        $this->assertSame(['max tag read' => 'tag read range'], AttributeSynonym::map($company->id));
        $this->assertSame('due', FactCheck::query()->value('status'));
        Queue::assertPushed(CrossCheckFacts::class);
        $this->assertDatabaseHas('activity_log', ['action' => 'knowledge.attribute_name_added', 'tenant_id' => $company->id]);

        // The target becomes an alias itself: names that meant it are pointed further, never at an alias.
        $add('Tag read range', 'Read range')->assertRedirect($facts);
        $this->assertSame(['max tag read' => 'read range', 'tag read range' => 'read range'], AttributeSynonym::map($company->id));
        // A loop, or names already read as one, are refused.
        $add('Read range', 'Max. tag read')->assertSessionHasErrors(['alias' => 'These names are already read as the same attribute.']);
        $add('Read distance', 'Read range')->assertSessionHasErrors('alias');
        $add(' :: ', 'Read range')->assertSessionHasErrors(['alias' => 'Write each name with letters or digits.']);
        $add(str_repeat('x', 121), 'Read range')->assertSessionHasErrors('alias');
        $this->post("/platform/companies/{$company->id}/attribute-names", ['alias' => 'A'])->assertSessionHasErrors('target');

        // Adding a name again changes what it means.
        $add('Max. tag read', 'Range on metal')->assertRedirect($facts);
        $this->assertSame('range on metal', AttributeSynonym::map($company->id)['max tag read']);
        $this->assertSame(2, AttributeSynonym::query()->count());

        CrossCheck::work($company->id);
        $this->get($facts.'?show=all')->assertOk()->assertSee('Max. tag read')->assertSee('is read as')->assertSee('Range on metal');
        $this->assertSame('range on metal', Fact::query()->value('attribute_key'));

        $name = AttributeSynonym::query()->where('alias_key', 'max tag read')->firstOrFail();
        $this->delete("/platform/companies/{$company->id}/attribute-names/{$name->id}", ['family' => $family->id])->assertRedirect($facts)
            ->assertSessionHas('status', '"Max. tag read" is its own attribute again. The facts of 1 product are being built again.');
        $this->assertDatabaseHas('activity_log', ['action' => 'knowledge.attribute_name_removed', 'tenant_id' => $company->id]);
        $this->delete("/platform/companies/{$company->id}/attribute-names/{$name->id}")->assertNotFound();

        // The list has a limit.
        $now = now();
        AttributeSynonym::query()->insert(array_map(fn ($i) => ['tenant_id' => $company->id, 'alias_key' => "name {$i}", 'target_key' => 'read range',
            'alias' => "Name {$i}", 'target' => 'Read range', 'created_at' => $now, 'updated_at' => $now], range(1, AttributeSynonym::LIMIT)));
        $add('One more', 'Read range')->assertSessionHasErrors(['alias' => 'The list holds at most 500 names. Remove one first.']);
    }

    // Isolation and access

    public function test_companies_never_see_or_change_each_others_facts_and_names(): void
    {
        $mine = $this->company('Acme Sensors');
        $theirs = $this->company('Other Co');
        $myFamily = $this->family($mine, [10 => ['MT-100 tag', 'MT-100']]);
        $theirFamily = $this->family($theirs, [10 => ['Secret tag', 'SEC-1']], 'secret');
        $this->said($this->source($theirs, 10, 'datasheet', 'http://other.local/10.pdf'), 'Secret range', '9 m');
        $this->said($this->source($mine, 10, 'page', 'http://rfid.local/p/10/'), 'Read range', '6 m');
        $theirName = AttributeSynonym::query()->create(['tenant_id' => $theirs->id, 'alias_key' => 'read range', 'target_key' => 'secret range', 'alias' => 'Read range', 'target' => 'Secret range']);

        CrossCheck::markCompany($mine->id);
        CrossCheck::work($mine->id);
        $this->assertSame(['read range'], Fact::query()->where('tenant_id', $mine->id)->pluck('attribute_key')->all(), 'their names and statements are not mine');
        $this->assertSame(1, FactSource::query()->where('tenant_id', $mine->id)->count());
        $this->assertSame(0, Fact::query()->where('tenant_id', $theirs->id)->count(), 'their products were not asked for');
        $this->assertSame(1, FactCheck::query()->count());

        $admin = $this->admin();
        $this->actingAs($admin)->get("/platform/companies/{$mine->id}/families/{$theirFamily->id}/facts")->assertNotFound();
        $this->post("/platform/companies/{$mine->id}/families/{$theirFamily->id}/facts/check")->assertNotFound();
        $this->delete("/platform/companies/{$mine->id}/attribute-names/{$theirName->id}")->assertNotFound();
        $this->assertNotNull($theirName->fresh());
        // A family of another company given as the way back is ignored.
        $this->post("/platform/companies/{$mine->id}/attribute-names", ['alias' => 'Max. tag read', 'target' => 'Read range', 'family' => $theirFamily->id])
            ->assertRedirect("/platform/companies/{$mine->id}/families");
        $this->get("/platform/companies/{$mine->id}/families/{$myFamily->id}/facts?show=all")->assertOk()
            ->assertSee('Read range: 6 m')->assertDontSee('Secret range')->assertDontSee('9 m');
    }

    public function test_only_the_super_admin_sees_and_changes_facts(): void
    {
        $company = $this->company();
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);
        $name = AttributeSynonym::query()->create(['tenant_id' => $company->id, 'alias_key' => 'a', 'target_key' => 'b', 'alias' => 'A', 'target' => 'B']);
        $this->get("/platform/companies/{$company->id}/families/{$family->id}/facts")->assertRedirect();
        foreach ([$this->ceo($company), $this->member($company)] as $person) {
            $this->actingAs($person)->get("/platform/companies/{$company->id}/families/{$family->id}/facts")->assertNotFound();
            $this->post("/platform/companies/{$company->id}/families/{$family->id}/facts/check")->assertNotFound();
            $this->post("/platform/companies/{$company->id}/attribute-names", ['alias' => 'X', 'target' => 'Y'])->assertNotFound();
            $this->delete("/platform/companies/{$company->id}/attribute-names/{$name->id}")->assertNotFound();
        }
        $this->assertSame(0, FactCheck::query()->count());
        $this->assertSame(1, AttributeSynonym::query()->count());
    }
}
