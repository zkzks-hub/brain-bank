<?php

namespace Tests\Feature;

use App\Connector\Housekeeping;
use App\Connector\Signature;
use App\Models\ActivityEntry;
use App\Models\CatalogExport;
use App\Models\CatalogItem;
use App\Models\CatalogItemBody;
use App\Models\SiteConnector;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SiteConnectorTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->superAdmin()->create(['name' => 'Platform Owner']);
    }

    /** A switched-on connector for $company, with its secret. @return array{0: SiteConnector, 1: string} */
    private function connector(?Tenant $company = null): array
    {
        $connector = SiteConnector::for($company ?? $this->company());
        $secret = $connector->makeSecret();
        $connector->active = true;
        $connector->save();

        return [$connector, $secret];
    }

    private function signed(string $method, string $path, array|string $body, SiteConnector $connector, string $secret, array $headers = [], ?int $time = null, ?string $nonce = null): TestResponse
    {
        $json = is_string($body) ? $body : json_encode($body);
        $headers = array_merge(Signature::headers($connector->public_id, $secret, $method, $path, $json, $time, $nonce),
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'], $headers);

        return $this->call($method, $path, [], [], [], $this->transformHeadersToServerVars($headers), $json);
    }

    private function item(int $id, array $overrides = []): array
    {
        return $overrides + [
            'site_id' => $id, 'kind' => 'product', 'sku' => 'MOM-'.$id, 'title' => "On-metal tag {$id}", 'status' => 'publish',
            'url' => "http://rfid.local/product/tag-{$id}/", 'modified_at' => '2026-10-04T12:00:00Z',
            'fields' => ['content' => '<p>Rugged tag.</p>', 'meta' => ['operating_temperature' => '-40 to 85 C'], 'terms' => ['brand' => ['Xerafy']]],
        ];
    }

    private function start(SiteConnector $connector, string $secret, array $overrides = []): TestResponse
    {
        return $this->signed('POST', '/api/connector/exports', $overrides + [
            'export_key' => 'exp-0001-aaaa', 'family' => ['site_id' => 57, 'slug' => 'mount-on-metal-tags', 'name' => 'Mount-On-Metal Tags'],
            'items' => 3, 'chunks' => 2, 'site_user' => 'Saad', 'site_url' => 'http://rfid.local', 'plugin_version' => '0.1.0',
        ], $connector, $secret);
    }

    public function test_only_the_super_admin_reaches_the_site_connection_screens(): void
    {
        $company = $this->company();
        $this->get("/platform/companies/{$company->id}/site")->assertRedirect('/');

        $this->actingAs($this->ceo($company));
        $this->get("/platform/companies/{$company->id}/site")->assertNotFound();
        $this->post("/platform/companies/{$company->id}/site/secret")->assertNotFound();
        $this->put("/platform/companies/{$company->id}/site", ['active' => 1])->assertNotFound();
        $this->assertDatabaseCount('site_connectors', 0);

        $this->actingAs($this->admin())->get("/platform/companies/{$company->id}/site")
            ->assertOk()->assertSee('Site connection')->assertSee('Make the secret')->assertSee(url('/api/connector'))
            ->assertDontSee('style="', false)->assertDontSee('<script', false);
        $this->assertDatabaseCount('site_connectors', 0); // looking makes nothing
    }

    public function test_the_secret_is_shown_once_stored_encrypted_and_replacing_it_ends_the_old_one(): void
    {
        $company = $this->company();
        $this->actingAs($this->admin());

        $this->post("/platform/companies/{$company->id}/site/secret")->assertRedirect("/platform/companies/{$company->id}/site");
        $connector = SiteConnector::where('tenant_id', $company->id)->sole();
        $secret = $connector->readableSecret();
        $this->assertStringStartsWith('bbs_', $secret);
        $this->assertNotSame($secret, DB::table('site_connectors')->value('secret'));
        $this->assertArrayNotHasKey('secret', $connector->toArray());
        $this->assertFalse($connector->active);

        $this->get("/platform/companies/{$company->id}/site")->assertSee($secret)->assertSee($connector->public_id)->assertSee('Shown only now');
        $this->get("/platform/companies/{$company->id}/site")->assertDontSee($secret); // once only
        $this->assertSame(1, ActivityEntry::where('action', 'connector.secret_made')->where('tenant_id', $company->id)->count());
        $this->assertStringNotContainsString($secret, json_encode(ActivityEntry::all()->toArray()));

        $this->put("/platform/companies/{$company->id}/site", ['site_url' => 'http://rfid.local', 'active' => 1])->assertRedirect();
        $this->signed('POST', '/api/connector/ping', [], $connector->fresh(), $secret)->assertOk();

        $this->post("/platform/companies/{$company->id}/site/secret")->assertSessionHas('connector_secret');
        $new = $connector->fresh()->readableSecret();
        $this->assertNotSame($secret, $new);
        $this->signed('POST', '/api/connector/ping', [], $connector->fresh(), $secret)->assertUnauthorized()->assertJson(['error' => 'signature']);
        $this->signed('POST', '/api/connector/ping', [], $connector->fresh(), $new)->assertOk();
        $this->assertSame(1, ActivityEntry::where('action', 'connector.secret_replaced')->count());
        $this->assertSame(['site_url' => null, 'active' => false], ActivityEntry::where('action', 'connector.updated')->sole()->before);
    }

    public function test_ping_needs_a_valid_fresh_signature_used_once(): void
    {
        [$connector, $secret] = $this->connector();

        $this->postJson('/api/connector/ping')->assertUnauthorized()->assertJson(['error' => 'unknown_connector']);
        $this->signed('POST', '/api/connector/ping', [], $connector, 'bbs_wrong')->assertUnauthorized()->assertJson(['error' => 'signature']);
        $this->assertSame('signature', $connector->fresh()->last_refused_reason);
        $this->signed('POST', '/api/connector/ping', [], $connector, $secret, time: time() - 301)->assertUnauthorized()->assertJson(['error' => 'clock']);
        $this->signed('POST', '/api/connector/ping', [], $connector, $secret, [Signature::HEADER_NONCE => 'short'])->assertUnauthorized()->assertJson(['error' => 'bad_headers']);

        // The body is signed: changing it after signing fails.
        $headers = Signature::headers($connector->public_id, $secret, 'POST', '/api/connector/ping', '{}');
        $this->call('POST', '/api/connector/ping', [], [], [], $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json']), '{"x":1}')
            ->assertUnauthorized()->assertJson(['error' => 'signature']);

        $nonce = str_repeat('a', 32);
        $ok = $this->signed('POST', '/api/connector/ping', [], $connector, $secret, nonce: $nonce)
            ->assertOk()->assertJson(['ok' => true, 'company' => 'Acme Sensors', 'max_chunk_items' => 100]);
        $this->assertFalse($ok->headers->has('Set-Cookie')); // no session for the connector
        $this->assertNotNull($connector->fresh()->last_contact_at);
        $this->signed('POST', '/api/connector/ping', [], $connector, $secret, nonce: $nonce)->assertUnauthorized()->assertJson(['error' => 'replayed']);

        $connector->forceFill(['active' => false])->save();
        $this->signed('POST', '/api/connector/ping', [], $connector, $secret)->assertForbidden()->assertJson(['error' => 'connector_off']);
    }

    /** Plugin 0.3.0 waits as long as Retry-After says instead of guessing (docs/CONNECTOR.md). */
    public function test_too_many_requests_says_when_to_try_again(): void
    {
        [$connector, $secret] = $this->connector();

        for ($i = 0; $i < 120; $i++) {
            $this->signed('POST', '/api/connector/ping', [], $connector, $secret)->assertOk();
        }
        $refused = $this->signed('POST', '/api/connector/ping', [], $connector, $secret)
            ->assertStatus(429)->assertExactJson(['error' => 'rate_limited']);
        $wait = (int) $refused->headers->get('Retry-After');
        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual(60, $wait);
    }

    public function test_a_company_without_a_running_contract_is_refused(): void
    {
        [$connector, $secret] = $this->connector($this->company('Lapsed Labels', ['status' => 'ended']));

        $this->signed('POST', '/api/connector/ping', [], $connector, $secret)->assertForbidden()->assertJson(['error' => 'paused']);
    }

    public function test_a_family_arrives_in_chunks_in_any_order_and_is_finished(): void
    {
        $company = $this->company();
        [$connector, $secret] = $this->connector($company);

        $this->start($connector, $secret)->assertCreated()->assertExactJson(['export_key' => 'exp-0001-aaaa', 'status' => 'receiving',
            'chunks_expected' => 2, 'chunks_received' => 0, 'items_expected' => 3, 'items_received' => 0]);
        $this->start($connector, $secret)->assertOk(); // a retried start finds the same export
        $this->start($connector, $secret, ['items' => 4])->assertStatus(409)->assertJson(['error' => 'export_key_taken']);

        $base = '/api/connector/exports/exp-0001-aaaa';
        $second = ['items' => [$this->item(103)]];
        $this->signed('PUT', "{$base}/chunks/2", $second, $connector, $secret)->assertOk()->assertJson(['chunk' => 'received', 'chunks_received' => 1]);
        $this->signed('PUT', "{$base}/chunks/2", $second, $connector, $secret)->assertOk()->assertJson(['chunk' => 'already_received', 'chunks_received' => 1]);
        $this->signed('PUT', "{$base}/chunks/2", ['items' => [$this->item(104)]], $connector, $secret)->assertStatus(409)->assertJson(['error' => 'chunk_differs']);
        $this->signed('PUT', "{$base}/chunks/3", $second, $connector, $secret)->assertStatus(422)->assertJson(['error' => 'chunk_number']);

        $this->signed('POST', "{$base}/finish", [], $connector, $secret)->assertStatus(422)->assertJson(['error' => 'missing_chunks', 'missing' => [1]]);
        $this->signed('GET', $base, '', $connector, $secret)->assertOk()->assertJson(['chunks_received' => 1]);

        $this->signed('PUT', "{$base}/chunks/1", ['items' => [$this->item(101), $this->item(103)]], $connector, $secret)
            ->assertStatus(422)->assertJson(['error' => 'duplicate_item']);
        $this->signed('PUT', "{$base}/chunks/1", ['items' => [['site_id' => 'x']]], $connector, $secret)
            ->assertStatus(422)->assertJson(['error' => 'invalid'])->assertJsonStructure(['fields' => ['items.0.site_id', 'items.0.kind']]);
        $this->signed('PUT', "{$base}/chunks/1", ['items' => [$this->item(101, ['title' => str_repeat('Long ', 80)]), $this->item(102, ['sku' => null])]], $connector, $secret)
            ->assertOk()->assertJson(['chunks_received' => 2, 'items_received' => 3]);

        $this->signed('POST', "{$base}/finish", [], $connector, $secret)->assertOk()->assertJson(['status' => 'complete']);
        $this->signed('POST', "{$base}/finish", [], $connector, $secret)->assertOk(); // finishing twice is harmless
        $this->signed('PUT', "{$base}/chunks/1", ['items' => [$this->item(105)]], $connector, $secret)->assertStatus(409);

        $export = CatalogExport::sole();
        $this->assertSame(['complete', 3, 'Saad'], [$export->status, $export->items_received, $export->site_user]);
        $items = CatalogItem::where('catalog_export_id', $export->id)->orderBy('site_id')->get();
        $this->assertSame([101, 102, 103], $items->pluck('site_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(255, mb_strlen($items[0]->title));
        $this->assertNull($items[1]->sku);
        $this->assertSame('-40 to 85 C', CatalogItemBody::find($items[0]->id)->fields['meta']['operating_temperature']);

        $entry = ActivityEntry::where('action', 'catalog.export_received')->sole();
        $this->assertSame(['connector', null, $company->id], [$entry->actor, $entry->user_id, (int) $entry->tenant_id]);
        $this->assertSame(['family' => 'Mount-On-Metal Tags', 'items' => 3, 'site_user' => 'Saad'], $entry->after);
    }

    public function test_start_checks_the_chunk_count_and_a_newer_push_replaces_one_still_arriving(): void
    {
        [$connector, $secret] = $this->connector();

        $this->start($connector, $secret, ['items' => 250, 'chunks' => 2])->assertStatus(422)->assertJson(['error' => 'chunk_count']);
        $this->start($connector, $secret, ['items' => 2, 'chunks' => 0])->assertStatus(422);
        $this->start($connector, $secret, ['items' => 0, 'chunks' => 0, 'export_key' => 'empty-family'])->assertCreated();
        $this->signed('POST', '/api/connector/exports/empty-family/finish', [], $connector, $secret)->assertOk()->assertJson(['status' => 'complete']);

        $this->start($connector, $secret)->assertCreated();
        $this->start($connector, $secret, ['export_key' => 'exp-0002-bbbb'])->assertCreated();
        $old = CatalogExport::where('export_key', 'exp-0001-aaaa')->sole();
        $this->assertSame(['failed', 'A newer export of the family started.'], [$old->status, $old->failed_reason]);
        $this->assertSame('connector', ActivityEntry::where('action', 'catalog.export_failed')->sole()->actor);
        $this->start($connector, $secret)->assertStatus(409)->assertJson(['error' => 'export_failed']);
    }

    public function test_one_company_cannot_reach_another_companys_exports(): void
    {
        [$mine, $mySecret] = $this->connector($this->company('Acme Sensors'));
        [$theirs, $theirSecret] = $this->connector($this->company('Other Tags'));

        $this->start($mine, $mySecret)->assertCreated();
        $this->signed('GET', '/api/connector/exports/exp-0001-aaaa', '', $theirs, $theirSecret)->assertNotFound();
        $this->signed('PUT', '/api/connector/exports/exp-0001-aaaa/chunks/1', ['items' => [$this->item(1)]], $theirs, $theirSecret)->assertNotFound();
        $this->start($theirs, $theirSecret)->assertCreated(); // the same key is free in another company
        $this->assertSame(2, CatalogExport::count());
    }

    public function test_housekeeping_fails_stalled_exports_and_forgets_old_request_ids(): void
    {
        [$connector, $secret] = $this->connector();
        $this->start($connector, $secret)->assertCreated();
        $this->start($connector, $secret, ['export_key' => 'other-family', 'family' => ['slug' => 'handheld-readers', 'name' => 'Handheld Readers']])->assertCreated();
        CatalogExport::where('export_key', 'exp-0001-aaaa')->update(['created_at' => now()->subHours(25)]);
        DB::table('connector_nonces')->update(['seen_at' => now()->subMinutes(11)]);
        $this->signed('POST', '/api/connector/ping', [], $connector, $secret)->assertOk();

        $this->assertSame(['nonces' => 2, 'failed' => 1], Housekeeping::run());
        $this->assertSame('failed', CatalogExport::where('export_key', 'exp-0001-aaaa')->value('status'));
        $this->assertSame('receiving', CatalogExport::where('export_key', 'other-family')->value('status'));
        $this->assertSame('system', ActivityEntry::where('action', 'catalog.export_failed')->sole()->actor);
        $this->assertSame(1, DB::table('connector_nonces')->count());
    }

    public function test_the_screens_list_exports_and_every_product_received(): void
    {
        $company = $this->company();
        [$connector, $secret] = $this->connector($company);
        $this->start($connector, $secret)->assertCreated();
        $this->signed('PUT', '/api/connector/exports/exp-0001-aaaa/chunks/1', ['items' => [$this->item(101), $this->item(102)]], $connector, $secret)->assertOk();
        $export = CatalogExport::sole();

        $this->actingAs($this->admin());
        $this->get("/platform/companies/{$company->id}")->assertOk()->assertSee('Site connection')->assertSee('Latest export: Mount-On-Metal Tags');
        $this->get("/platform/companies/{$company->id}/site")->assertOk()
            ->assertSee('Connected')->assertSee('Mount-On-Metal Tags')->assertSee('Receiving 1 of 2')->assertSee('Ending in '.$connector->secret_hint)
            ->assertDontSee($secret);
        $this->get("/platform/companies/{$company->id}/site/exports/{$export->id}")->assertOk()
            ->assertSee('On-metal tag 101')->assertSee('MOM-102')->assertSee('Still waiting for chunk 2')
            ->assertDontSee('style="', false);

        $other = $this->company('Other Tags');
        $this->get("/platform/companies/{$other->id}/site/exports/{$export->id}")->assertNotFound();
    }
}
