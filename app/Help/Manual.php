<?php

namespace App\Help;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerHelper;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;

/**
 * The user manual in docs/help/, shown in the app as Help (docs/help/README.md).
 *
 * Each page is a Markdown file with a header block (title, summary, audience,
 * section, order, screens). The headers are read once per deploy and kept in a
 * small JSON file, so the shell can find "Help for this screen" on every page
 * without reading the folder. Bodies are rendered on request, with raw HTML
 * stripped and unsafe links dropped; links to other pages point into Help, or
 * become plain text when the reader cannot open that page.
 */
final class Manual
{
    /** Sections in the order Help lists them, with their headings. */
    public const SECTIONS = [
        'start' => 'Start here',
        'account' => 'Your account',
        'company' => 'Your company',
        'review' => 'Reviewing cards',
        'knowledge' => 'Knowledge desk',
        'platform' => 'Platform',
        'ai' => 'AI',
        'catalog' => 'Catalog',
        'reference' => 'Reference',
    ];

    /** The help home. Not listed as a page: /help shows it. */
    public const HOME = 'index';

    /** A page name is its file name: lower case letters, digits and dashes. */
    public const NAME = '[a-z0-9]+(?:-[a-z0-9]+)*';

    /** Longest search, in characters. */
    public const MAX_QUERY = 100;

    /**
     * The Super Admin's Help has two guides: their own (pages no company
     * member can open) and the one their users read.
     */
    public const GUIDES = [
        'admin' => ['label' => 'Super Admin guide', 'intro' => 'Only you see these pages: running the platform, companies, accounts, AI, the catalog and the server.'],
        'users' => ['label' => "Your users' guide", 'intro' => 'What members and CEOs read. Parts marked "Only the Super Admin sees this part" are hidden from them.'],
    ];

    /**
     * A part of a page for some readers only, on lines of their own:
     * <!-- only: super-admin --> ... <!-- /only -->. GitHub hides the markers.
     */
    private const ONLY_START = '/^<!-- only: ([a-z, -]+) -->$/';

    private const ONLY_END = '<!-- /only -->';

    /** Bump when the shape of the cached index changes. */
    private const FORMAT = 3;

    /** Ids the page around the help text already uses; a heading never takes them. */
    private const RESERVED_IDS = ['main', 'help-search', 'help-pages', 'help-pages-phone', 'help-on-this-page', 'rail-platform'];

    /** @var array<string, array<string, mixed>>|null */
    private ?array $pages = null;

    public function __construct(
        private readonly string $directory,
        private readonly ?string $cacheFile = null,
    ) {}

    /**
     * Every page, sorted by section, then order, then title.
     *
     * @return array<string, array{name: string, title: string, summary: string, audience: list<string>, section: string, order: int, screens: list<string>, headings: list<array{level: int, text: string, id: string}>}>
     */
    public function pages(): array
    {
        return $this->pages ??= $this->load();
    }

    /** @return array<string, mixed>|null */
    public function page(string $name): ?array
    {
        return preg_match('/\A'.self::NAME.'\z/', $name) ? ($this->pages()[$name] ?? null) : null;
    }

    /**
     * The pages a viewer sees, without the home page, sorted.
     *
     * @return array<string, array<string, mixed>>
     */
    public function visibleTo(Viewer $viewer): array
    {
        $pages = array_filter($this->pages(), fn (array $page) => $page['name'] !== self::HOME && $viewer->sees($page));
        if ($viewer->isSuperAdmin()) {
            // Their own guide first, then their users' guide; each keeps section order.
            $pages = array_merge(
                array_filter($pages, fn (array $page) => self::guideOf($page) === 'admin'),
                array_filter($pages, fn (array $page) => self::guideOf($page) === 'users'),
            );
        }

        return $pages;
    }

    /** "admin" for pages no company member can open, else "users". */
    public static function guideOf(array $page): string
    {
        return Viewer::of(Viewer::CEO)->sees($page) ? 'users' : 'admin';
    }

    /**
     * The viewer's pages, by guide and then by section. Members, CEOs and
     * guests have one guide without a label; the Super Admin has two.
     *
     * @return array<string, array{label: string|null, intro: string|null, sections: array<string, array{label: string, pages: list<array<string, mixed>>}>}>
     */
    public function guidesFor(Viewer $viewer): array
    {
        $guides = [];
        foreach ($this->visibleTo($viewer) as $page) {
            $key = $viewer->isSuperAdmin() ? self::guideOf($page) : 'users';
            $guides[$key] ??= [
                'label' => $viewer->isSuperAdmin() ? self::GUIDES[$key]['label'] : null,
                'intro' => $viewer->isSuperAdmin() ? self::GUIDES[$key]['intro'] : null,
                'sections' => [],
            ];
            $guides[$key]['sections'][$page['section']] ??= ['label' => self::SECTIONS[$page['section']], 'pages' => []];
            $guides[$key]['sections'][$page['section']]['pages'][] = $page;
        }

        return $guides;
    }

    /**
     * The page's headings this viewer sees (parts for other readers left out).
     *
     * @return list<array{level: int, text: string, id: string}>
     */
    public function headingsFor(array $page, Viewer $viewer): array
    {
        return array_values(array_map(
            fn (array $heading) => array_diff_key($heading, ['only' => true]),
            array_filter($page['headings'], fn (array $heading) => $heading['only'] === null || $viewer->seesAudience($heading['only'])),
        ));
    }

    /**
     * The page that explains a screen (a route name) to this viewer: the first
     * one they can open, by section and then order. Null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function forScreen(?string $route, Viewer $viewer): ?array
    {
        if ($route === null || str_starts_with($route, 'help')) {
            return null;
        }
        foreach ($this->pages() as $page) {
            if ($page['name'] !== self::HOME && in_array($route, $page['screens'], true) && $viewer->sees($page)) {
                return $page;
            }
        }

        return null;
    }

    /**
     * The page before and after this one in the viewer's list, for reading Help in order.
     *
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null}
     */
    public function neighbours(string $name, Viewer $viewer): array
    {
        $names = array_keys($this->visibleTo($viewer));
        $at = array_search($name, $names, true);
        if ($at === false) {
            return [null, null];
        }

        return [
            $at > 0 ? $this->pages()[$names[$at - 1]] : null,
            $at < count($names) - 1 ? $this->pages()[$names[$at + 1]] : null,
        ];
    }

    /**
     * Renders a page body for a viewer. The page's own "# Title" is left out:
     * the screen shows the title in its heading.
     *
     * @return array{html: string, headings: list<array{level: int, text: string, id: string}>}
     */
    public function render(string $name, Viewer $viewer): array
    {
        $page = $this->page($name);
        if ($page === null) {
            throw new \InvalidArgumentException("No help page {$name}.");
        }

        $environment = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
            'renderer' => ['soft_break' => "\n"],
            'table' => ['wrap' => ['enabled' => true, 'tag' => 'div', 'attributes' => [
                'class' => 'table-wrap', 'tabindex' => '0', 'role' => 'region', 'aria-label' => 'Table',
            ]]],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new GithubFlavoredMarkdownExtension);

        $parser = new MarkdownParser($environment);
        $renderer = new HtmlRenderer($environment);

        // Every part is parsed, so heading ids are the same for every reader;
        // only the parts this reader may see are rendered.
        $html = '';
        $headings = [];
        $taken = array_fill_keys(self::RESERVED_IDS, true);
        $title = false;
        foreach (self::segments($this->body($name)) as $segment) {
            $visible = $segment['only'] === null || $viewer->seesAudience($segment['only']);
            $document = $parser->parse($segment['text']);

            $nodes = [];
            foreach ($document->iterator() as $node) {
                $nodes[] = $node;
            }
            foreach ($nodes as $node) {
                if ($node instanceof Heading) {
                    if (! $title && $node->getLevel() === 1) {
                        $title = true;
                        $node->detach();

                        continue;
                    }
                    $text = trim(StringContainerHelper::getChildText($node));
                    $id = self::uniqueId(self::slug($text), $taken);
                    $node->data->set('attributes/id', $id);
                    if ($visible) {
                        $headings[] = ['level' => $node->getLevel(), 'text' => $text, 'id' => $id];
                    }
                } elseif ($node instanceof Link) {
                    $this->resolveLink($node, $viewer);
                } elseif ($node instanceof Image) {
                    // Help has no pictures yet; show the description, never fetch an address.
                    $node->replaceWith(new Text(StringContainerHelper::getChildText($node)));
                } elseif ($node instanceof Table) {
                    $node->data->append('attributes/class', 'table');
                }
            }

            if (! $visible) {
                continue;
            }
            $part = (string) $renderer->renderDocument($document);
            $html .= $segment['only'] === null ? $part
                : '<section class="only-part"><p class="only-label">'.e(self::onlyLabel($segment['only'])).'</p>'."\n".$part.'</section>'."\n";
        }

        // Each table scrolls in its own labelled region; with several on a page the labels must differ.
        $tables = substr_count($html, 'aria-label="Table"');
        if ($tables > 1) {
            $n = 0;
            $html = preg_replace_callback('/aria-label="Table"/', function () use (&$n, $tables) {
                return 'aria-label="Table '.++$n.' of '.$tables.'"';
            }, $html);
        }

        return ['html' => $html, 'headings' => $headings];
    }

    /** The first paragraph of a page, as plain text: the help home shows the one from index.md. */
    public function intro(string $name): string
    {
        if ($this->page($name) === null) {
            return '';
        }
        foreach (preg_split('/\n\s*\n/', trim($this->body($name))) ?: [] as $block) {
            if (! preg_match('/\A(#|\||[-*+] |\d+\. |```|>)/', ltrim($block))) {
                return self::plainText($block);
            }
        }

        return '';
    }

    /**
     * Pages that match a search, best first. Every word must appear in the
     * page; a word in the title counts most, then headings, summary and text.
     *
     * @return list<array{page: array<string, mixed>, headings: list<array<string, mixed>>, snippet: array{before: string, match: string, after: string}|null}>
     */
    public function search(string $query, Viewer $viewer): array
    {
        $words = self::words($query);
        if ($words === []) {
            return [];
        }

        $results = [];
        foreach ($this->visibleTo($viewer) as $name => $page) {
            $text = self::plainText($this->bodyFor($name, $viewer));
            $pageHeadings = $this->headingsFor($page, $viewer);
            $haystacks = [
                'title' => mb_strtolower($page['title']),
                'headings' => mb_strtolower(implode("\n", array_column($pageHeadings, 'text'))),
                'summary' => mb_strtolower($page['summary']),
                'text' => mb_strtolower($text),
            ];
            $score = 0;
            foreach ($words as $word) {
                $found = 0;
                foreach (['title' => 10, 'headings' => 5, 'summary' => 3, 'text' => 1] as $field => $weight) {
                    if (str_contains($haystacks[$field], $word)) {
                        $found += $weight;
                    }
                }
                if ($found === 0) {
                    continue 2;
                }
                $score += $found;
            }

            $headings = array_values(array_filter(
                $pageHeadings,
                fn (array $heading) => self::containsAny(mb_strtolower($heading['text']), $words),
            ));

            $results[] = [
                'page' => $page,
                'score' => $score,
                'headings' => array_slice($headings, 0, 3),
                'snippet' => self::snippet($text, $words),
            ];
        }

        usort($results, fn (array $a, array $b) => [$b['score'], $a['page']['title']] <=> [$a['score'], $b['page']['title']]);

        return array_map(fn (array $result) => array_diff_key($result, ['score' => true]), $results);
    }

    /** Lower-case words of a search, without duplicates; the query is cut at MAX_QUERY characters. */
    public static function words(string $query): array
    {
        $query = mb_strtolower(mb_substr(trim($query), 0, self::MAX_QUERY));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, fn (string $word) => mb_strlen($word) > 1 || ctype_digit($word))));
    }

    /** The anchor of a heading: lower case, punctuation removed, spaces as dashes (as docs/help/README.md says). */
    public static function slug(string $heading): string
    {
        return str_replace(' ', '-', trim((string) preg_replace('/[^a-z0-9 -]/', '', strtolower($heading))));
    }

    /** @param  array<string, true>  $taken */
    private static function uniqueId(string $slug, array &$taken): string
    {
        $slug = $slug === '' ? 'section' : $slug;
        $id = $slug;
        for ($n = 1; isset($taken[$id]); $n++) {
            $id = "{$slug}-{$n}";
        }
        $taken[$id] = true;

        return $id;
    }

    private function resolveLink(Link $link, Viewer $viewer): void
    {
        $url = $link->getUrl();

        if (str_starts_with($url, '#')) {
            return;
        }
        if (preg_match('#\Ahttps?://#i', $url)) {
            $link->data->set('attributes/rel', 'noopener noreferrer');

            return;
        }
        if (str_starts_with(strtolower($url), 'mailto:')) {
            return;
        }

        if (preg_match('/\A('.self::NAME.')\.md(#[a-z0-9-]*)?\z/', $url, $match)) {
            $target = $this->page($match[1]);
            if ($target !== null && $target['name'] === self::HOME) {
                $link->setUrl(route('help'));

                return;
            }
            if ($target !== null && $viewer->sees($target)) {
                $link->setUrl(route('help.show', $target['name']).($match[2] ?? ''));

                return;
            }
        }

        // A page this reader cannot open, or an address outside Help: keep the words, drop the link.
        foreach (iterator_to_array($link->children(), false) as $child) {
            $link->insertBefore($child);
        }
        $link->detach();
    }

    /**
     * A page's Markdown split into parts: for every reader (only null), or for some.
     *
     * @return list<array{only: list<string>|null, text: string}>
     */
    public static function segments(string $markdown): array
    {
        $segments = [];
        $only = null;
        $lines = [];
        foreach (explode("\n", $markdown) as $line) {
            if ($only === null && preg_match(self::ONLY_START, trim($line), $match)) {
                $segments[] = ['only' => null, 'text' => implode("\n", $lines)];
                $only = array_values(array_filter(array_map('trim', explode(',', $match[1]))));
                $lines = [];
            } elseif ($only !== null && trim($line) === self::ONLY_END) {
                $segments[] = ['only' => $only, 'text' => implode("\n", $lines)];
                $only = null;
                $lines = [];
            } else {
                $lines[] = $line;
            }
        }
        // A part left open runs to the end of the page, still for its readers only.
        $segments[] = ['only' => $only, 'text' => implode("\n", $lines)];

        return array_values(array_filter($segments, fn (array $segment) => trim($segment['text']) !== ''));
    }

    /** The parts of a page this viewer may read, as Markdown. */
    private function bodyFor(string $name, Viewer $viewer): string
    {
        return implode("\n\n", array_column(array_filter(
            self::segments($this->body($name)),
            fn (array $segment) => $segment['only'] === null || $viewer->seesAudience($segment['only']),
        ), 'text'));
    }

    private static function onlyLabel(array $only): string
    {
        $names = ['super-admin' => 'the Super Admin', 'ceo' => 'CEOs', 'member' => 'members', 'site-admin' => 'site administrators'];
        $readers = array_values(array_filter(array_map(fn (string $who) => $names[$who] ?? null, $only)));
        if ($readers === [] || $readers === ['the Super Admin']) {
            return 'Only the Super Admin sees this part';
        }
        $last = array_pop($readers);

        return 'Only '.($readers ? implode(', ', $readers).' and ' : '').$last.' see this part';
    }

    private function body(string $name): string
    {
        $text = (string) file_get_contents($this->directory.'/'.$name.'.md');
        $text = str_replace("\r\n", "\n", $text);

        return (string) preg_replace('/\A---\n.*?\n---\n/s', '', $text);
    }

    /** Markdown reduced to its words, for search and snippets. */
    private static function plainText(string $markdown): string
    {
        $text = (string) preg_replace(['/^```.*$/m', '/^<!-- .* -->$/m'], '', $markdown);
        $text = (string) preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $text);
        $text = (string) preg_replace('/^\s*(#+|>|[-*+]|\d+\.)\s+/m', '', $text);
        $text = (string) preg_replace('/^\|?[\s:|-]+\|?$/m', '', $text);
        $text = strtr($text, ['**' => '', '`' => '', '|' => ' ', '_' => ' ']);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function containsAny(string $text, array $words): bool
    {
        foreach ($words as $word) {
            if (str_contains($text, $word)) {
                return true;
            }
        }

        return false;
    }

    /** About 160 characters of text around the first word found. */
    private static function snippet(string $text, array $words): ?array
    {
        $lower = mb_strtolower($text);
        $at = null;
        $word = null;
        foreach ($words as $candidate) {
            $position = mb_strpos($lower, $candidate);
            if ($position !== false && ($at === null || $position < $at)) {
                [$at, $word] = [$position, $candidate];
            }
        }
        if ($at === null) {
            return null;
        }

        $start = max(0, $at - 60);
        if ($start > 0) {
            // Begin at a word, not in the middle of one.
            $space = mb_strpos($text, ' ', $start);
            $start = $space !== false && $space < $at ? $space + 1 : $start;
        }
        $length = mb_strlen($word);
        $before = mb_substr($text, $start, $at - $start);
        $after = mb_substr($text, $at + $length, 100);
        $cut = $at + $length + 100 < mb_strlen($text);

        return [
            'before' => ($start > 0 ? '…' : '').ltrim($before),
            'match' => mb_substr($text, $at, $length),
            'after' => $cut ? rtrim(mb_substr($after, 0, mb_strrpos($after, ' ') ?: mb_strlen($after))).'…' : rtrim($after),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function load(): array
    {
        $files = glob($this->directory.'/*.md') ?: [];
        $parts = [self::FORMAT];
        foreach ($files as $path) {
            $parts[] = basename($path).':'.filemtime($path).':'.filesize($path);
        }
        $fingerprint = hash('sha256', implode("\n", $parts));

        if ($this->cacheFile !== null && is_file($this->cacheFile)) {
            $cached = json_decode((string) @file_get_contents($this->cacheFile), true);
            if (is_array($cached) && ($cached['fingerprint'] ?? null) === $fingerprint && is_array($cached['pages'] ?? null)) {
                return $cached['pages'];
            }
        }

        $pages = [];
        foreach ($files as $path) {
            $name = basename($path, '.md');
            if ($name === 'README' || ! preg_match('/\A'.self::NAME.'\z/', $name)) {
                continue;
            }
            $page = self::parse($name, (string) file_get_contents($path));
            if ($page !== null) {
                $pages[$name] = $page;
            }
        }

        $sections = array_flip(array_keys(self::SECTIONS));
        uasort($pages, fn (array $a, array $b) => [$sections[$a['section']], $a['order'], $a['title']]
            <=> [$sections[$b['section']], $b['order'], $b['title']]);

        if ($this->cacheFile !== null) {
            $this->store($fingerprint, $pages);
        }

        return $pages;
    }

    /** Written beside, then moved into place, so a reader never sees half a file. A failed write only costs speed. */
    private function store(string $fingerprint, array $pages): void
    {
        $temporary = $this->cacheFile.'.'.bin2hex(random_bytes(4)).'.tmp';
        $json = json_encode(['fingerprint' => $fingerprint, 'pages' => $pages], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false && @file_put_contents($temporary, $json, LOCK_EX) !== false) {
            @rename($temporary, $this->cacheFile) || @unlink($temporary);
        }
    }

    /** A page's header and headings; null when the header is missing or wrong (HelpDocsTest stops that from shipping). */
    private static function parse(string $name, string $text): ?array
    {
        $text = str_replace("\r\n", "\n", $text);
        if (! preg_match('/\A---\n(.*?)\n---\n/s', $text, $match)) {
            return null;
        }

        $meta = [];
        foreach (explode("\n", $match[1]) as $line) {
            if (preg_match('/^([a-z]+):\s*(.*)$/', $line, $pair)) {
                $value = trim($pair[2]);
                $meta[$pair[1]] = str_starts_with($value, '[')
                    ? array_values(array_filter(array_map('trim', explode(',', trim($value, '[]')))))
                    : $value;
            }
        }
        if (! is_string($meta['title'] ?? null) || ! isset(self::SECTIONS[$meta['section'] ?? ''])) {
            return null;
        }

        $body = substr($text, strlen($match[0]));
        $headings = [];
        $taken = array_fill_keys(self::RESERVED_IDS, true);
        foreach (self::segments($body) as $segment) {
            $fenced = false;
            foreach (explode("\n", $segment['text']) as $line) {
                if (str_starts_with($line, '```')) {
                    $fenced = ! $fenced;

                    continue;
                }
                if (! $fenced && preg_match('/^(#{2,6})\s+(.+?)\s*#*\s*$/', $line, $heading)) {
                    $words = trim((string) preg_replace(['/!?\[([^\]]*)\]\([^)]*\)/', '/[*_`]/'], ['$1', ''], $heading[2]));
                    $headings[] = ['level' => strlen($heading[1]), 'text' => $words, 'id' => self::uniqueId(self::slug($words), $taken), 'only' => $segment['only']];
                }
            }
        }

        return [
            'name' => $name,
            'title' => $meta['title'],
            'summary' => is_string($meta['summary'] ?? null) ? $meta['summary'] : '',
            'audience' => is_array($meta['audience'] ?? null) ? $meta['audience'] : [],
            'section' => $meta['section'],
            'order' => (int) ($meta['order'] ?? 0),
            'screens' => is_array($meta['screens'] ?? null) ? $meta['screens'] : [],
            'headings' => $headings,
        ];
    }
}
