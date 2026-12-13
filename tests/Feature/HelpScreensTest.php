<?php

namespace Tests\Feature;

use App\Help\Manual;
use App\Help\Viewer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Help in the app (App\Help\Manual, HelpController): who sees which page, the
 * "Help for this screen" link, search, and that the Markdown is rendered safely.
 */
class HelpScreensTest extends TestCase
{
    use RefreshDatabase;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = storage_path('framework/testing/help-'.bin2hex(random_bytes(4)));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->fixtures);
        parent::tearDown();
    }

    private function manual(): Manual
    {
        return app(Manual::class);
    }

    /** Help page names linked from a response. */
    private function linkedPages(string $html): array
    {
        preg_match_all('#href="'.preg_quote(url('/help'), '#').'/([a-z0-9-]+)#', $html, $links);

        return array_values(array_unique($links[1]));
    }

    /** Help pages listed as search results (not the full list below them). */
    private function resultPages(string $html): array
    {
        $start = strpos($html, 'id="help-results"');
        $this->assertNotFalse($start, 'No search results on the page.');

        return $this->linkedPages(substr($html, $start, strpos($html, 'id="help-guide-', $start) - $start));
    }

    // Who sees what

    public function test_guests_see_only_the_sign_in_pages(): void
    {
        $this->assertGuest();
        $home = $this->get('/help')->assertOk()->assertSee('Back to sign in')->assertDontSee('People');
        $this->assertEqualsCanonicalizing(Viewer::GUEST_PAGES, $this->linkedPages($home->getContent()));

        foreach (Viewer::GUEST_PAGES as $name) {
            $this->get("/help/{$name}")->assertOk()->assertSee($this->manual()->page($name)['title']);
        }

        // Anything else: sign in first, as everywhere in the app. Nothing tells whether the page exists.
        $this->get('/help/people')->assertRedirect('/');
        $this->get('/help/getting-started')->assertRedirect('/');
        $this->get('/help/no-such-page')->assertRedirect('/');
        $this->get('/help/People')->assertRedirect('/');

        // A path with "../" never reaches a file outside the manual. Since symfony/routing 7.4.26
        // the cached router refuses such paths outright (405), the plain router sends them to
        // sign in; either way an existing file and a missing one get the same answer.
        $escape = $this->get('/help/../SETUP');
        $missing = $this->get('/help/../no-such-file');
        $this->assertNotSame(200, $escape->getStatusCode());
        $this->assertSame($missing->getStatusCode(), $escape->getStatusCode());
        $escape->assertDontSee('brain-bank-private');
    }

    public function test_a_guest_who_signs_in_from_a_help_link_lands_on_that_page(): void
    {
        $this->get('/help/people')->assertRedirect('/');
        $this->assertSame(url('/help/people'), session('url.intended'));
    }

    public function test_members_see_the_pages_for_everyone_and_members(): void
    {
        $member = $this->member();
        $home = $this->actingAs($member)->get('/help')->assertOk()->assertSee('Member');
        $pages = $this->linkedPages($home->getContent());

        $this->assertContains('getting-started', $pages);
        $this->assertContains('my-profile', $pages);
        $this->assertContains('permissions-reference', $pages);
        $this->assertNotContains('people', $pages);
        $this->assertNotContains('companies-and-contracts', $pages);
        $this->assertNotContains('wordpress-connector', $pages);

        $this->get('/help/getting-started')->assertOk();
        $this->get('/help/people')->assertNotFound();
        $this->get('/help/ai-overview')->assertNotFound();
        $this->get('/help/no-such-page')->assertNotFound();
        $this->get('/help/index')->assertRedirect('/help')->assertStatus(301);
    }

    public function test_a_ceo_also_sees_the_company_pages_but_not_the_platform(): void
    {
        $company = $this->company();
        $this->actingAs($this->ceo($company));

        $pages = $this->linkedPages($this->get('/help')->assertOk()->assertSee('CEO')->getContent());
        $this->assertContains('people', $pages);
        $this->assertContains('departments', $pages);
        $this->assertNotContains('platform-accounts', $pages);
        $this->get('/help/people')->assertOk();
        $this->get('/help/platform-accounts')->assertNotFound();
    }

    public function test_a_ceo_in_one_company_is_a_member_in_another(): void
    {
        $ceoHere = $this->company('Alpha');
        $memberThere = $this->company('Beta');
        $person = $this->ceo($ceoHere);
        \App\Models\Membership::create(['tenant_id' => $memberThere->id, 'user_id' => $person->id, 'level' => 'member']);

        $this->actingAs($person)->withSession(['workspace.tenant_id' => $ceoHere->id])->get('/help/people')->assertOk();
        $this->actingAs($person)->withSession(['workspace.tenant_id' => $memberThere->id])->get('/help/people')->assertNotFound();
    }

    public function test_the_super_admin_sees_every_page_and_each_one_renders(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        $pages = array_keys($this->manual()->visibleTo(Viewer::of(Viewer::SUPER_ADMIN)));
        $this->assertCount(count($this->manual()->pages()) - 1, $pages);

        $ids = [];
        foreach ($pages as $name) {
            $html = $this->get("/help/{$name}")->assertOk()->assertSee($this->manual()->page($name)['title'])->getContent();
            $this->assertStringNotContainsString('<script', $html, "{$name} has a script.");
            $this->assertSame(1, substr_count($html, '<h1'), "{$name} must have one main heading.");
            preg_match_all('/ id="([^"]+)"/', $html, $found);
            $this->assertSame($found[1], array_unique($found[1]), "{$name} repeats an id.");
            $ids[$name] = $found[1];
        }

        // Every link inside Help reaches a page, and every anchor a heading of that page.
        foreach ($pages as $name) {
            $body = $this->manual()->render($name, Viewer::of(Viewer::SUPER_ADMIN))['html'];
            preg_match_all('/href="([^"]+)"/', $body, $links);
            foreach ($links[1] as $link) {
                $link = html_entity_decode($link);
                if (str_starts_with($link, '#')) {
                    $this->assertContains(substr($link, 1), $ids[$name], "{$name} links to a missing {$link}.");
                } elseif (preg_match('#^'.preg_quote(url('/help'), '#').'/([a-z0-9-]+)(?:\#(.+))?$#', $link, $match)) {
                    $this->assertContains($match[1], $pages, "{$name} links to {$match[1]}.");
                    if (isset($match[2])) {
                        $this->assertContains($match[2], $ids[$match[1]], "{$name} links to {$link}, which is not a heading there.");
                    }
                } else {
                    $this->assertTrue($link === url('/help') || str_starts_with($link, 'https://') || str_starts_with($link, 'mailto:'), "{$name} links to {$link}.");
                }
            }
        }
    }

    public function test_every_reader_gets_links_and_anchors_that_resolve(): void
    {
        foreach ([Viewer::GUEST, Viewer::MEMBER, Viewer::CEO] as $kind) {
            $viewer = Viewer::of($kind);
            $visible = array_keys($this->manual()->visibleTo($viewer));
            $ids = [];
            foreach ($visible as $name) {
                $ids[$name] = array_column($this->manual()->render($name, $viewer)['headings'], 'id');
            }
            foreach ($visible as $name) {
                preg_match_all('/href="([^"]+)"/', $this->manual()->render($name, $viewer)['html'], $links);
                foreach (array_map('html_entity_decode', $links[1]) as $link) {
                    if (str_starts_with($link, '#')) {
                        $this->assertContains(substr($link, 1), $ids[$name], "{$kind}: {$name} links to a hidden or missing {$link}.");
                    } elseif (preg_match('#^'.preg_quote(url('/help'), '#').'/([a-z0-9-]+)\#(.+)$#', $link, $match)) {
                        $this->assertContains($match[2], $ids[$match[1]], "{$kind}: {$name} links to {$link}, hidden from them.");
                    }
                }
            }
        }
    }

    public function test_super_admin_parts_of_shared_pages_are_hidden_from_users(): void
    {
        $company = $this->company();

        $this->actingAs($this->member($company));
        $this->get('/help/trusted-browsers')->assertOk()
            ->assertDontSee('how many days')->assertDontSee('Days a browser')->assertDontSee('Only the Super Admin sees this part');
        $this->get('/help/troubleshooting')->assertOk()->assertDontSee('brainbank:check')->assertDontSee('Website and catalog');
        $this->get('/help/getting-started')->assertOk()->assertDontSee('Preview screens')->assertDontSee('Open workspace');
        $this->assertNotContains('troubleshooting', $this->resultPages($this->get('/help?q=brainbank+check')->getContent()));
        $this->assertNotContains('trusted-browsers', $this->resultPages($this->get('/help?q=shorter+number')->getContent()));

        $this->actingAs($this->ceo($company));
        $this->get('/help/activity-log')->assertOk()->assertDontSee('The platform activity log');

        $this->actingAs(User::factory()->superAdmin()->create());
        $this->get('/help/trusted-browsers')->assertOk()
            ->assertSee('id="for-the-super-admin-how-many-days"', false)
            ->assertSee('<section class="only-part"><p class="only-label">Only the Super Admin sees this part</p>', false);
        $this->assertContains('troubleshooting', $this->resultPages($this->get('/help?q=brainbank+check')->getContent()));

        // The ids do not move: a member's page keeps the ids the Super Admin's page has.
        $member = array_column($this->manual()->render('troubleshooting', Viewer::of(Viewer::MEMBER))['headings'], 'id');
        $super = array_column($this->manual()->render('troubleshooting', Viewer::of(Viewer::SUPER_ADMIN))['headings'], 'id');
        $this->assertSame([], array_diff($member, $super));
        $this->assertNotContains('website-and-catalog', $member);
    }

    public function test_the_super_admin_has_their_own_guide_first_and_the_users_guide_after(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        $home = $this->get('/help')->assertOk()->assertSeeInOrder(['Running Brain Bank?', 'Super Admin guide', 'Super Admin checklist', 'Running the server', "Your users&#039; guide", 'Getting started'], false)->getContent();
        $guides = $this->manual()->guidesFor(Viewer::of(Viewer::SUPER_ADMIN));
        $this->assertSame(['admin', 'users'], array_keys($guides));
        foreach ($guides['admin']['sections'] as $section) {
            foreach ($section['pages'] as $page) {
                $this->assertFalse(Viewer::of(Viewer::CEO)->sees($page), "{$page['name']} is in the Super Admin guide but a CEO can open it.");
            }
        }
        $this->assertContains('running-the-server', $this->linkedPages($home));
        $this->get('/help/running-the-server')->assertOk()->assertSee('Super Admin guide')->assertSee('brainbank:check');

        $this->actingAs($this->ceo($this->company()));
        $this->get('/help')->assertOk()->assertDontSee('Super Admin guide')->assertDontSee('Running the server');
        $this->get('/help/running-the-server')->assertNotFound();
    }

    public function test_a_part_left_open_stays_for_its_readers(): void
    {
        $segments = Manual::segments("Everyone.\n\n<!-- only: super-admin -->\nSecret.\n<!-- /only -->\n\nAgain.\n\n<!-- only: ceo, super-admin -->\nLeft open.");
        $this->assertSame([null, ['super-admin'], null, ['ceo', 'super-admin']], array_column($segments, 'only'));
    }

    public function test_links_to_pages_the_reader_cannot_open_are_plain_words(): void
    {
        $member = Viewer::of(Viewer::MEMBER);
        $visible = array_keys($this->manual()->visibleTo($member));
        $unlinked = 0;

        foreach ($visible as $name) {
            $html = $this->manual()->render($name, $member)['html'];
            foreach ($this->linkedPages($html) as $target) {
                $this->assertContains($target, $visible, "{$name} links a member to {$target}.");
            }
            $unlinked += substr_count((string) file_get_contents(base_path("docs/help/{$name}.md")), '](') - substr_count($html, '<a ');
        }
        $this->assertGreaterThan(0, $unlinked, 'Some member pages mention Super Admin pages; those must lose their links.');

        // The same text keeps its links for the Super Admin.
        $this->assertStringContainsString('href="'.url('/help/people').'"', $this->manual()->render('getting-started', Viewer::of(Viewer::SUPER_ADMIN))['html']);
    }

    public function test_a_paused_member_can_still_read_help(): void
    {
        $this->actingAs($this->member($this->company('Acme Sensors', ['status' => 'suspended'])));

        $this->get('/')->assertForbidden()->assertSee(route('help.show', 'roles-and-access').'#when-access-is-paused', false);
        $this->get('/help')->assertOk();
        $this->get('/help/roles-and-access')->assertOk()->assertSee('id="when-access-is-paused"', false);
        $this->get('/people')->assertForbidden();
    }

    // Help for this screen

    public function test_each_screen_links_to_the_page_that_explains_it(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $member = $this->member($company);

        $this->actingAs($ceo)->get('/people')->assertOk()
            ->assertSee('href="'.route('help.show', 'people').'"', false)
            ->assertSee('aria-label="Help for this screen: People"', false);
        $this->actingAs($member)->get('/profile')->assertOk()
            ->assertSee('aria-label="Help for this screen: My profile"', false);
        $this->actingAs($member)->get('/')->assertOk()
            ->assertSee('aria-label="Help for this screen: Getting started"', false);
        $this->actingAs($member)->get('/account/security')->assertOk()
            ->assertSee('aria-label="Help for this screen: Security page"', false);

        $this->actingAs(User::factory()->superAdmin()->create())->get('/platform/ai')->assertOk()
            ->assertSee('aria-label="Help for this screen: How the AI layer works"', false);
    }

    public function test_every_screen_a_reader_can_open_has_a_page_they_can_open(): void
    {
        foreach ([Viewer::MEMBER, Viewer::CEO, Viewer::SUPER_ADMIN] as $kind) {
            $viewer = Viewer::of($kind);
            foreach ($this->manual()->pages() as $page) {
                foreach ($page['screens'] as $screen) {
                    $found = $this->manual()->forScreen($screen, $viewer);
                    if ($found !== null) {
                        $this->assertTrue($viewer->sees($found));
                        $this->assertContains($screen, $found['screens']);
                    }
                }
            }
        }
        $this->assertSame('signing-in', $this->manual()->forScreen('login', Viewer::of(Viewer::GUEST))['name']);
        $this->assertSame('getting-started', $this->manual()->forScreen('login', Viewer::of(Viewer::MEMBER))['name']);
        $this->assertNull($this->manual()->forScreen('help.show', Viewer::of(Viewer::MEMBER)));
        $this->assertNull($this->manual()->forScreen(null, Viewer::of(Viewer::MEMBER)));
    }

    public function test_the_sign_in_screens_link_their_help(): void
    {
        $this->get('/')->assertOk()->assertSee('href="'.route('help.show', 'signing-in').'"', false)->assertSee('Help: Signing in and out');
        $this->get('/forgot-password')->assertOk()->assertSee('href="'.route('help.show', 'forgotten-password').'"', false);
    }

    public function test_the_navigation_has_help_and_the_help_screens_mark_it(): void
    {
        $this->actingAs($this->member());

        $this->get('/')->assertOk()->assertSee('href="'.route('help').'"', false);
        $page = $this->get('/help/getting-started')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#class="nav-item" href="'.preg_quote(route('help'), '#').'"\s+aria-current="page"#', $page);
        $this->assertMatchesRegularExpression('#href="'.preg_quote(route('help.show', 'getting-started'), '#').'"\s+aria-current="page"#', $page);
        $this->assertStringContainsString('rel="next"', $page);
    }

    public function test_no_help_link_in_the_top_bar_while_two_step_setup_is_required(): void
    {
        $ceo = $this->member($this->company(), [], 'ceo');
        $this->actingAs($ceo)->get('/account/two-step')->assertOk()->assertDontSee('class="topbar-help"', false);
        $this->get('/help')->assertRedirect(route('account.two-step'));
    }

    // Search

    public function test_search_finds_pages_by_title_heading_and_text_for_this_reader_only(): void
    {
        $this->actingAs($this->member());

        $results = $this->get('/help?q=recovery+codes')->assertOk()->assertSee('for “recovery codes”', false)->getContent();
        $this->assertSame('two-step-verification', $this->linkedPages($results)[0]);
        $this->assertStringContainsString('<mark>', $results);

        $this->assertNotContains('ai-providers-and-models', $this->linkedPages($this->get('/help?q=provider')->getContent()));
        $super = $this->manual()->search('provider', Viewer::of(Viewer::SUPER_ADMIN));
        $this->assertContains('ai-providers-and-models', array_column(array_column($super, 'page'), 'name'));

        $this->get('/help?q=zzqx+nothing')->assertOk()->assertSee('0 pages for', false)->assertSee('No help page matches these words.');
    }

    public function test_search_input_is_escaped_and_bounded(): void
    {
        $this->actingAs($this->member());

        $this->get('/help?q='.urlencode('<script>alert(1)</script>'))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        $this->get('/help?q[]=two')->assertOk()->assertDontSee('id="help-results"', false);
        $this->get('/help?q='.str_repeat('a', 5000))->assertOk()->assertSee('value="'.str_repeat('a', Manual::MAX_QUERY).'"', false);

        $this->assertSame(['two', 'step'], Manual::words('  Two-STEP two '));
        $this->assertSame([], Manual::words('a ! ?'));
    }

    public function test_guests_search_only_the_sign_in_pages(): void
    {
        $results = $this->manual()->search('company', Viewer::of(Viewer::GUEST));
        $this->assertNotEmpty($results);
        foreach ($results as $result) {
            $this->assertContains($result['page']['name'], Viewer::GUEST_PAGES);
        }
    }

    // Rendering

    public function test_markdown_is_rendered_without_raw_html_or_unsafe_links(): void
    {
        File::ensureDirectoryExists($this->fixtures);
        File::put("{$this->fixtures}/unsafe.md", <<<'MD'
            ---
            title: Unsafe
            summary: Tries every trick.
            audience: [everyone]
            section: reference
            order: 1
            screens: []
            ---

            # Unsafe

            <script>alert('raw')</script>
            <img src=x onerror="alert('img')">

            Some <b onclick="alert(1)">bold</b> words.

            [js](javascript:alert('link')) [data](data:text/html;base64,PHNjcmlwdD4=) [vb](vbscript:msgbox)
            [outside](../SETUP.md) [absolute](/platform/accounts) [web](https://example.com/page) [mail](mailto:help@example.com)
            [secret](secret.md) [missing](missing.md#part) [self](#main) [home](index.md)

            ![tracker](https://evil.example/pixel.png)

            ## Main

            ## Main

            | A | B |
            |---|---|
            | `x` | y |
            MD);
        File::put("{$this->fixtures}/secret.md", "---\ntitle: Secret\nsummary: S.\naudience: [super-admin]\nsection: platform\norder: 1\nscreens: []\n---\n\n# Secret\n");
        File::put("{$this->fixtures}/index.md", "---\ntitle: Home\nsummary: H.\naudience: [everyone]\nsection: start\norder: 0\nscreens: []\n---\n\n# Home\n\nWelcome.\n");

        $manual = new Manual($this->fixtures);
        $rendered = $manual->render('unsafe', Viewer::of(Viewer::MEMBER));
        $html = $rendered['html'];

        foreach (['<script', 'onerror', 'onclick', '<img', '<b ', 'javascript:', 'data:text', 'vbscript:', 'evil.example', 'SETUP.md', '/platform/accounts', 'secret.md', 'missing.md'] as $unsafe) {
            $this->assertStringNotContainsStringIgnoringCase($unsafe, $html, "{$unsafe} got through.");
        }
        $this->assertStringNotContainsString('<h1', $html, 'The title is shown by the screen, not twice.');
        $this->assertStringContainsString('<a rel="noopener noreferrer" href="https://example.com/page">web</a>', $html);
        $this->assertStringContainsString('<a href="mailto:help@example.com">mail</a>', $html);
        $this->assertStringContainsString('<a href="'.route('help').'">home</a>', $html);
        $this->assertStringContainsString('secret', $html, 'An unreachable page keeps its words.');
        $this->assertStringContainsString('tracker', $html, 'A picture keeps its description.');

        // Headings never take an id the page around them uses, and never repeat one.
        $this->assertSame(['main-1', 'main-2'], array_column($rendered['headings'], 'id'));
        $this->assertStringContainsString('<h2 id="main-1">', $html);
        $this->assertSame(['main-1', 'main-2'], array_column($manual->page('unsafe')['headings'], 'id'));

        // Tables scroll inside their frame on phones, and can be scrolled with the keyboard.
        $this->assertStringContainsString('<div class="table-wrap" tabindex="0" role="region" aria-label="Table"><table class="table">', $html);

        $this->assertStringContainsString('href="'.route('help.show', 'secret').'"', $manual->render('unsafe', Viewer::of(Viewer::SUPER_ADMIN))['html']);
        $this->assertSame('Welcome.', $manual->intro('index'));
        $this->assertNull($manual->page('../unsafe'));
        $this->assertNull($manual->page('Unsafe'));
    }

    public function test_pages_with_a_broken_header_are_left_out(): void
    {
        File::ensureDirectoryExists($this->fixtures);
        File::put("{$this->fixtures}/no-header.md", "# No header\n");
        File::put("{$this->fixtures}/bad-section.md", "---\ntitle: Bad\nsummary: B.\naudience: [everyone]\nsection: nowhere\norder: 1\nscreens: []\n---\n\n# Bad\n");
        File::put("{$this->fixtures}/README.md", "---\ntitle: Readme\nsummary: R.\naudience: [everyone]\nsection: start\norder: 1\nscreens: []\n---\n\n# Readme\n");
        File::put("{$this->fixtures}/good.md", "---\ntitle: Good\nsummary: G.\naudience: [everyone]\nsection: start\norder: 1\nscreens: []\n---\n\n# Good\n");

        $this->assertSame(['good'], array_keys((new Manual($this->fixtures))->pages()));
    }

    // Speed: the headers are read once per deploy

    public function test_the_page_headers_are_kept_in_a_file_until_a_page_changes(): void
    {
        File::ensureDirectoryExists($this->fixtures);
        $page = "{$this->fixtures}/one.md";
        $cache = "{$this->fixtures}/index.json";
        File::put($page, "---\ntitle: One\nsummary: O.\naudience: [everyone]\nsection: start\norder: 1\nscreens: [login]\n---\n\n# One\n\n## Part\n");

        $this->assertSame('One', (new Manual($this->fixtures, $cache))->page('one')['title']);
        $this->assertFileExists($cache);
        $this->assertSame([], glob("{$this->fixtures}/*.tmp"), 'No temporary file is left behind.');

        // A new instance (the next request) reads the file, not the pages.
        $stored = json_decode(File::get($cache), true);
        $stored['pages']['one']['title'] = 'From the cache';
        File::put($cache, json_encode($stored));
        $this->assertSame('From the cache', (new Manual($this->fixtures, $cache))->page('one')['title']);

        // A deploy that changes a page builds it again.
        File::put($page, "---\ntitle: One again\nsummary: O.\naudience: [everyone]\nsection: start\norder: 1\nscreens: [login]\n---\n\n# One again\n");
        $this->assertSame('One again', (new Manual($this->fixtures, $cache))->page('one')['title']);

        // A damaged file is ignored and replaced.
        File::put($cache, '{not json');
        $this->assertSame('One again', (new Manual($this->fixtures, $cache))->page('one')['title']);
        $this->assertIsArray(json_decode(File::get($cache), true));

        // A place it cannot write to only costs speed.
        $this->assertSame('One again', (new Manual($this->fixtures, "{$this->fixtures}/missing-folder/index.json"))->page('one')['title']);
    }

    public function test_help_screens_send_the_usual_security_headers(): void
    {
        $this->actingAs($this->member());
        $response = $this->get('/help/getting-started')->assertOk();
        $this->assertStringContainsString("default-src 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $response->assertDontSee('style="', false);
    }
}
