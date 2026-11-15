<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The user manual in docs/help/ (see docs/help/README.md). These checks keep
 * it usable as in-app Help: every page has its header, every link and anchor
 * resolves, every screen it names exists, and every named screen of the app
 * is explained by at least one page.
 */
class HelpDocsTest extends TestCase
{
    private const KEYS = ['title', 'summary', 'audience', 'section', 'order', 'screens'];

    private const AUDIENCES = ['everyone', 'member', 'ceo', 'super-admin', 'site-admin'];

    private const SECTIONS = ['start', 'account', 'company', 'review', 'knowledge', 'platform', 'ai', 'catalog', 'reference'];

    /** Named routes that are not screens a person uses. generated::: unnamed routes under route:cache (the deploy branch). */
    private const NOT_SCREENS = ['/^connector\./', '/^storage\./', '/^ignition\./', '/^generated::/'];

    /** @return array<string, array{meta: array<string, string|list<string>>, body: string}> file name => page */
    private function pages(): array
    {
        $pages = [];
        foreach (glob(base_path('docs/help/*.md')) as $path) {
            $name = basename($path);
            if ($name === 'README.md') {
                continue;
            }
            $text = (string) file_get_contents($path);
            $this->assertMatchesRegularExpression('/\A---\n.*?\n---\n/s', $text, "{$name} has no header block.");
            preg_match('/\A---\n(.*?)\n---\n/s', $text, $match);
            $meta = [];
            foreach (explode("\n", $match[1]) as $line) {
                if (preg_match('/^([a-z]+):\s*(.*)$/', $line, $pair)) {
                    $value = trim($pair[2]);
                    $meta[$pair[1]] = str_starts_with($value, '[')
                        ? array_values(array_filter(array_map('trim', explode(',', trim($value, '[]')))))
                        : $value;
                }
            }
            $pages[$name] = ['meta' => $meta, 'body' => substr($text, strlen($match[0]))];
        }

        return $pages;
    }

    private static function anchor(string $heading): string
    {
        return str_replace(' ', '-', trim((string) preg_replace('/[^a-z0-9 -]/', '', strtolower($heading))));
    }

    public function test_every_page_has_a_complete_header(): void
    {
        $pages = $this->pages();
        $this->assertGreaterThan(20, count($pages));
        $this->assertArrayHasKey('index.md', $pages);

        foreach ($pages as $name => $page) {
            foreach (self::KEYS as $key) {
                $this->assertArrayHasKey($key, $page['meta'], "{$name}: header has no {$key}.");
            }
            $this->assertNotSame('', $page['meta']['title'], "{$name}: empty title.");
            $this->assertNotSame('', $page['meta']['summary'], "{$name}: empty summary.");
            $this->assertIsArray($page['meta']['audience'], "{$name}: audience must be a list.");
            $this->assertSame([], array_diff($page['meta']['audience'], self::AUDIENCES), "{$name}: unknown audience.");
            $this->assertContains($page['meta']['section'], self::SECTIONS, "{$name}: unknown section.");
            $this->assertMatchesRegularExpression('/^\d+$/', $page['meta']['order'], "{$name}: order must be a number.");
            $this->assertStringStartsWith('# ', ltrim($page['body']), "{$name}: the page must start with its title.");
        }
    }

    public function test_links_and_anchors_resolve(): void
    {
        $pages = $this->pages();
        $anchors = array_map(function (array $page) {
            preg_match_all('/^#+ (.+)$/m', $page['body'], $headings);

            return array_map([self::class, 'anchor'], $headings[1]);
        }, $pages);

        foreach ($pages as $name => $page) {
            preg_match_all('/\]\(([^)\s]+)\)/', $page['body'], $links);
            foreach ($links[1] as $link) {
                if (preg_match('#^https?://#', $link)) {
                    continue;
                }
                [$file, $anchor] = array_pad(explode('#', $link, 2), 2, null);
                $this->assertArrayHasKey($file, $pages, "{$name} links to {$link}, which is not a help page.");
                if ($anchor !== null) {
                    $this->assertContains($anchor, $anchors[$file], "{$name} links to #{$anchor}, which is not a heading of {$file}.");
                }
            }
        }
    }

    public function test_the_index_lists_every_page(): void
    {
        $pages = $this->pages();
        foreach (array_keys($pages) as $name) {
            if ($name !== 'index.md') {
                $this->assertStringContainsString("({$name}", $pages['index.md']['body'], "index.md does not link {$name}.");
            }
        }
    }

    public function test_screens_named_by_the_pages_exist(): void
    {
        foreach ($this->pages() as $name => $page) {
            foreach ($page['meta']['screens'] as $screen) {
                $this->assertTrue(Route::has($screen), "{$name} names the screen {$screen}, which is not a route.");
            }
        }
    }

    public function test_every_screen_has_a_help_page(): void
    {
        $covered = array_merge(...array_values(array_map(fn (array $page) => $page['meta']['screens'], $this->pages())));

        foreach (Route::getRoutes()->getRoutesByName() as $name => $route) {
            foreach (self::NOT_SCREENS as $pattern) {
                if (preg_match($pattern, $name)) {
                    continue 2;
                }
            }
            $this->assertContains($name, $covered, "The screen {$name} has no help page. Add it to the screens list of the page that explains it (docs/help/README.md).");
        }
    }

    public function test_parts_for_some_readers_are_closed_and_name_known_readers(): void
    {
        foreach ($this->pages() as $name => $page) {
            $open = false;
            foreach (explode("\n", $page['body']) as $number => $line) {
                if (preg_match('/^<!-- only: (.+) -->$/', trim($line), $match)) {
                    $this->assertFalse($open, "{$name}: a part opens inside another (line ".($number + 1).').');
                    $this->assertSame([], array_diff(array_map('trim', explode(',', $match[1])), self::AUDIENCES), "{$name}: unknown reader in {$line}.");
                    $open = true;
                } elseif (trim($line) === '<!-- /only -->') {
                    $this->assertTrue($open, "{$name}: a part closes that was not opened (line ".($number + 1).').');
                    $open = false;
                } elseif (str_contains($line, '<!--')) {
                    $this->fail("{$name}: only <!-- only: ... --> and <!-- /only --> comments are allowed, on lines of their own.");
                }
            }
            $this->assertFalse($open, "{$name}: a part is not closed.");
        }
    }

    public function test_pages_use_the_product_voice(): void
    {
        foreach ($this->pages() as $name => $page) {
            $this->assertStringNotContainsStringIgnoringCase('paraguru', $page['body'], "{$name} names another brand.");
            $this->assertStringNotContainsString("\u{2014}", $page['body'], "{$name} uses an em dash; use a colon, a comma or two sentences.");
        }
    }
}
