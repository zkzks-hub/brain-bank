<?php

namespace App\Knowledge;

use App\Models\CatalogSnapshot;
use App\Models\SourceText;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Config as PdfConfig;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;

/**
 * The plain text of a stored source file (docs/KNOWLEDGE.md "Source text").
 * Made once per content and company, without AI: the reading and the quote
 * check both use this same text, so a quote can only pass if it is really in
 * the file.
 *
 * Pages of a PDF are kept apart by a form feed ("\f"). A web page keeps its
 * main content only: menus, headers, footers, forms, scripts and hidden
 * elements are left out (hidden text is also where instructions to a model
 * would hide).
 */
final class Text
{
    /** Longer text is cut here (and marked). Far more than the parts a reading uses. */
    public const MAX_CHARS = 1_000_000;

    /** A PDF with more pages is read up to here. */
    public const MAX_PAGES = 300;

    /** Elements whose text is never part of the source. */
    private const DROP = ['head', 'script', 'style', 'noscript', 'template', 'svg', 'iframe', 'object', 'embed', 'canvas',
        'video', 'audio', 'map', 'nav', 'header', 'footer', 'aside', 'form', 'button', 'select', 'option', 'input', 'textarea', 'dialog'];

    private const BLOCK = ['p', 'div', 'section', 'article', 'main', 'li', 'ul', 'ol', 'dl', 'dt', 'dd', 'tr', 'table', 'thead',
        'tbody', 'tfoot', 'caption', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'hr', 'br', 'figure', 'figcaption', 'address'];

    /** The text of a snapshot's content, made now if this company has none for it yet. */
    public static function for(CatalogSnapshot $snapshot): SourceText
    {
        $existing = SourceText::query()->where('tenant_id', $snapshot->tenant_id)->where('sha256', $snapshot->sha256)->first();
        if ($existing) {
            return $existing;
        }

        $disk = Storage::disk('tenant_files');
        $method = self::method($snapshot->mime);
        $row = ['tenant_id' => $snapshot->tenant_id, 'sha256' => $snapshot->sha256, 'method' => $method, 'created_at' => now()];

        if (! $disk->exists($snapshot->path)) {
            return self::save($row + ['status' => 'failed', 'error' => 'The stored copy of this file is missing.']);
        }

        try {
            $bytes = (string) $disk->get($snapshot->path);
            [$pages, $count] = match ($method) {
                'pdf' => self::pdf($bytes),
                'html' => [[self::html($bytes)], null],
                default => [[self::clean(self::utf8($bytes))], null],
            };
        } catch (Throwable $e) {
            return self::save($row + ['status' => 'failed', 'error' => mb_substr('The file could not be read: '.self::reason($e), 0, 255)]);
        }

        $text = implode("\f", array_map(fn ($page) => self::clean($page), $pages));
        $cut = mb_strlen($text) > self::MAX_CHARS;
        if ($cut) {
            $text = mb_substr($text, 0, self::MAX_CHARS);
        }
        if (! preg_match('/[\p{L}\p{N}]{2}/u', $text)) {
            return self::save($row + ['status' => 'empty', 'pages' => $count,
                'error' => $method === 'pdf' ? 'This PDF has no text layer (it may be a scanned image).' : 'This file has no readable text.']);
        }

        $path = $snapshot->tenant_id.'/texts/'.substr($snapshot->sha256, 0, 2).'/'.$snapshot->sha256.'.txt';
        $disk->put($path, $text);

        return self::save($row + ['status' => 'ok', 'chars' => mb_strlen($text), 'pages' => $count, 'cut' => $cut, 'path' => $path]);
    }

    /** The stored text ("" when there is none). */
    public static function read(SourceText $text): string
    {
        if ($text->status !== 'ok' || ! $text->path) {
            return '';
        }

        return (string) Storage::disk('tenant_files')->get($text->path);
    }

    public static function method(string $mime): string
    {
        return match (true) {
            str_contains($mime, 'pdf') => 'pdf',
            str_contains($mime, 'html') => 'html',
            default => 'text',
        };
    }

    /** Two readers of the same content at once: the unique key keeps one row, both get it. */
    private static function save(array $row): SourceText
    {
        SourceText::query()->insertOrIgnore([$row]);

        return SourceText::query()->where('tenant_id', $row['tenant_id'])->where('sha256', $row['sha256'])->firstOrFail();
    }

    /** @return array{0: list<string>, 1: int} the text of each page, and the page count */
    private static function pdf(string $bytes): array
    {
        if (! str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF-')) {
            throw new \RuntimeException('it is not a PDF.');
        }
        $config = new PdfConfig;
        $config->setRetainImageContent(false);    // images are not needed for text, and are the bulk of the memory
        $config->setIgnoreEncryption(false);
        $config->setDecodeMemoryLimit(64 * 1024 * 1024); // one stream may not unpack past 64 MB
        $pdf = (new PdfParser([], $config))->parseContent($bytes);
        $pages = [];
        $all = $pdf->getPages();
        foreach (array_slice($all, 0, self::MAX_PAGES) as $page) {
            $pages[] = self::utf8((string) $page->getText());
        }

        return [$pages, count($all)];
    }

    /** The main content of a web page as text, one line per block. */
    public static function html(string $bytes): string
    {
        $html = self::utf8($bytes);
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $xpath = new DOMXPath($doc);
        $style = 'translate(@style, "ABCDEFGHIJKLMNOPQRSTUVWXYZ ", "abcdefghijklmnopqrstuvwxyz")'; // lower case, spaces out
        $drop = implode(' | ', array_map(fn ($tag) => '//'.$tag, self::DROP))
            .' | //*[@hidden] | //*[@aria-hidden="true"]'
            // The site's own copy of Brain Bank's public facts (docs/SITE-SYNC.md): never read back as a source of them.
            .' | //*[@data-brain-bank-details]'
            ." | //*[contains({$style}, \"display:none\")] | //*[contains({$style}, \"visibility:hidden\")]";
        foreach (iterator_to_array($xpath->query($drop) ?: []) as $node) {
            $node->parentNode?->removeChild($node);
        }

        $root = null;
        foreach (['//main', '//*[@role="main"]', '//article', '//*[contains(concat(" ", normalize-space(@class), " "), " product ")]'] as $query) {
            $found = $xpath->query($query)?->item(0);
            if ($found && mb_strlen(trim($found->textContent)) >= 200) {
                $root = $found;
                break;
            }
        }
        $root ??= $doc->getElementsByTagName('body')->item(0) ?? $doc->documentElement;

        return $root ? self::walk($root) : '';
    }

    private static function walk(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            return $node->nodeValue ?? '';
        }
        if (! $node instanceof DOMElement && $node->nodeType !== XML_DOCUMENT_NODE) {
            return '';
        }
        $out = '';
        $cells = 0;
        foreach ($node->childNodes as $child) {
            $tag = $child instanceof DOMElement ? strtolower($child->tagName) : null;
            $text = self::walk($child);
            if ($tag === 'td' || $tag === 'th') {
                $out .= ($cells++ > 0 ? ' | ' : '').trim($text);
            } else {
                $out .= $text;
            }
        }
        $tag = $node instanceof DOMElement ? strtolower($node->tagName) : null;

        return $tag !== null && in_array($tag, self::BLOCK, true) ? "\n".$out."\n" : $out;
    }

    /** Valid UTF-8: a page in another encoding is read as Windows-1252, the usual case. */
    private static function utf8(string $text): string
    {
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;

        return mb_check_encoding($text, 'UTF-8') ? $text : (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }

    /** Line ends, control characters and runs of spaces tidied; line breaks kept. */
    public static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\f"], ["\n", "\n", "\n"], $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        $text = preg_replace('/[^\S\n]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */u', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;

        return trim($text);
    }

    private static function reason(Throwable $e): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? '');

        return match (true) {
            stripos($message, 'secured') !== false || stripos($message, 'encrypt') !== false => 'it is protected by a password or encryption.',
            $message === '' => 'it is damaged.',
            default => rtrim($message, '.').'.',
        };
    }
}
