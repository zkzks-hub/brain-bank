<?php

namespace Tests\Feature;

use App\Catalog\Sources;
use App\Connector\Signature;
use App\Models\CatalogItem;
use App\Models\SiteConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The WordPress connector (connector/wordpress) signs requests with its own
 * copy of the signing rule, in plain PHP. These tests keep the two equal.
 */
class ConnectorPluginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('connector/wordpress/brain-bank-connector/includes/signature.php');
        require_once base_path('connector/wordpress/brain-bank-connector/includes/site-files.php');
    }

    /**
     * The plugin sends only the files Brain Bank's own rule names for a product
     * (anything else is refused), so its copy of the rule must give the same list.
     */
    public function test_the_plugin_names_the_same_site_files_as_the_server(): void
    {
        $cases = [
            ['publish', 'http://rfid.local/product/x/', [
                'content' => '<p>See <a href="https://www.impinj.com/m800">chip</a>, <a href="//rfid.local/wp-content/uploads/a.pdf#page=2">a</a>, '
                    .'<a href="http://www.rfid.local/wp-content/uploads/2024/05/Tag%20Sheet.PDF?v=2&amp;x=1">b</a>, <img src="http://rfid.local/c.png">, '
                    .'<a href="http://rfid.local/contact/">us</a>, <a href="https://maker.com/d.pdf">d</a>.</p>',
                'excerpt' => 'Sheet: http://rfid.local/wp-content/uploads/e.pdf.',
                'meta' => ['spec' => 'http://rfid.local/wp-content/uploads/f.pdf', '_hidden' => 'http://rfid.local/wp-content/uploads/g.pdf', 'list' => ['http://rfid.local/h.pdf'], 'n' => 4],
                'attachments' => [
                    ['url' => 'http://rfid.local/wp-content/uploads/a.pdf', 'mime' => 'application/pdf'],
                    ['url' => 'http://rfid.local/wp-content/uploads/i.jpg', 'mime' => 'image/jpeg'],
                    ['url' => 'http://rfid.local/wp-content/uploads/j.pdf', 'mime' => 'application/x-pdf'],
                    ['url' => 'http://rfid.local/product/x/', 'mime' => 'application/pdf'],
                    'not a file',
                ],
                'pdf_links' => ['http://rfid.local/wp-content/uploads/g.pdf', 'https://maker.com/d.pdf', 'ftp://rfid.local/k.pdf', 5],
            ]],
            ['draft', 'http://rfid.local/?post_type=product&p=4', ['attachments' => [['url' => 'http://rfid.local/wp-content/uploads/l.pdf', 'mime' => 'application/pdf']]]],
            ['publish', null, []],
            ['private', 'http://rfid.local/product/y/', ['content' => 'no links', 'pdf_links' => []]],
        ];
        foreach ($cases as $i => [$status, $url, $fields]) {
            $server = [];
            foreach (Sources::candidates($status, $url, $fields, 'rfid.local') as $c) {
                if ($c['origin'] === 'site') {
                    $server[] = ['kind' => $c['kind'], 'url' => $c['url']];
                }
            }
            $plugin = bbc_site_files(['status' => $status, 'url' => $url, 'fields' => $fields], 'rfid.local');
            $this->assertSame($server, $plugin, "case $i");
        }
        $this->assertCount(8, bbc_site_files(['status' => 'publish', 'url' => $cases[0][1], 'fields' => $cases[0][2]], 'www.rfid.local'));
    }

    public function test_the_plugin_signs_exactly_like_the_server(): void
    {
        $cases = [
            ['POST', '/api/connector/ping', '{}'],
            ['GET', '/api/connector/exports/abc-12345', ''],
            ['PUT', 'api/connector/exports/abc-12345/chunks/2', '{"items":[{"title":"Étiquette é"}]}'],
            ['post', '/api/connector/exports/abc-12345/finish', '{}'],
        ];
        foreach ($cases as [$method, $path, $body]) {
            $this->assertSame(
                Signature::sign('bbs_secret', 1763161200, 'nonce-1234567890ab', $method, $path, $body),
                bbc_sign('bbs_secret', 1763161200, 'nonce-1234567890ab', $method, $path, $body),
                "$method $path"
            );
        }

        $headers = bbc_signature_headers('bbc_x', 'bbs_secret', 'POST', '/api/connector/ping', '{}');
        $this->assertSame(array_keys(Signature::headers('bbc_x', 'bbs_secret', 'POST', '/api/connector/ping', '{}')), array_keys($headers));
        $this->assertMatchesRegularExpression(Signature::NONCE_PATTERN, $headers['X-Brain-Bank-Nonce']);
    }

    public function test_a_ping_signed_by_the_plugin_is_accepted(): void
    {
        $connector = SiteConnector::for($this->company('Plugin Co'));
        $secret = $connector->makeSecret();
        $connector->active = true;
        $connector->save();

        $headers = bbc_signature_headers($connector->public_id, $secret, 'POST', '/api/connector/ping', '{}')
            + ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        $this->call('POST', '/api/connector/ping', [], [], [], $this->transformHeadersToServerVars($headers), '{}')
            ->assertOk()->assertJson(['ok' => true, 'company' => 'Plugin Co']);

        $headers['X-Brain-Bank-Signature'] = bbc_sign('wrong', (int) $headers['X-Brain-Bank-Time'], 'another-nonce-123456', 'POST', '/api/connector/ping', '{}');
        $headers['X-Brain-Bank-Nonce'] = 'another-nonce-123456';
        $this->call('POST', '/api/connector/ping', [], [], [], $this->transformHeadersToServerVars($headers), '{}')
            ->assertStatus(401)->assertJson(['error' => 'signature']);
    }

    public function test_fields_are_kept_exactly_as_the_site_sent_them(): void
    {
        $connector = SiteConnector::for($this->company('Plugin Co'));
        $secret = $connector->makeSecret();
        $connector->active = true;
        $connector->save();
        $send = function (string $method, string $path, array $body) use ($connector, $secret) {
            $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers = bbc_signature_headers($connector->public_id, $secret, $method, $path, $json)
                + ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

            return $this->call($method, $path, [], [], [], $this->transformHeadersToServerVars($headers), $json);
        };

        $send('POST', '/api/connector/exports', ['export_key' => 'exact-0001', 'family' => ['slug' => 'tags', 'name' => 'Tags'], 'items' => 1, 'chunks' => 1])
            ->assertCreated();
        $fields = ['content' => "  <p>Tag</p>\n", 'meta' => ['_sale_price' => '', 'note' => ' padded ']];
        $send('PUT', '/api/connector/exports/exact-0001/chunks/1', ['items' => [
            ['site_id' => 9, 'kind' => 'product', 'sku' => '', 'title' => '', 'status' => 'draft', 'url' => null, 'modified_at' => null, 'fields' => $fields],
        ]])->assertOk();

        $item = CatalogItem::query()->where('site_id', 9)->firstOrFail();
        $this->assertNull($item->sku);
        $this->assertSame('', $item->title);
        $this->assertSame($fields, $item->body->fields);
    }
}
