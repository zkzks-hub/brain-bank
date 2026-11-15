<?php

namespace App\Catalog;

use App\Models\SourceHost;
use Closure;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Fetches one outside source (docs/CATALOG.md). Only http(s), only hosts on
 * the company's allowed list (every redirect too), only public addresses (the
 * address checked is the one connected to), at most MAX_BYTES, and only page,
 * PDF and plain-text answers.
 */
class Fetcher
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    public const AGENT = 'BrainBankSnapshot/1.0 (source snapshots for an allowed-source list)';

    private const REDIRECTS = 3;

    private const KEPT = ['text/html', 'application/xhtml+xml', 'application/pdf', 'text/plain'];

    /** Microseconds between two fetches (tests set 0). */
    public static int $pause = 300000;

    /** Replaces the DNS lookup in tests: fn (string $host): array of IPv4 addresses. */
    public static ?Closure $resolver = null;

    /** @return array{status:int, body:string, mime:string, url:string} */
    public static function get(string $url, array $allowed): array
    {
        $hop = $url;
        for ($i = 0; $i <= self::REDIRECTS; $i++) {
            $parts = parse_url($hop);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = strtolower((string) ($parts['host'] ?? ''));
            if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user'])) {
                throw new FetchFailed('Address is not a plain http or https link.');
            }
            if (! SourceHost::allows($allowed, $host)) {
                throw new FetchFailed($i ? "Redirected to {$host}, which is not on the allowed list." : "{$host} is not on the allowed list.");
            }
            $ip = self::publicAddress($host);
            $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

            try {
                $response = Http::withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]],
                    'on_headers' => function (ResponseInterface $r) {
                        if ((int) $r->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                            throw new RuntimeException('too_large');
                        }
                    },
                    'progress' => function ($total, $done) {
                        if ($done > self::MAX_BYTES) {
                            throw new RuntimeException('too_large');
                        }
                    },
                ])->withHeaders(['User-Agent' => self::AGENT, 'Accept' => 'text/html,application/pdf;q=0.9,text/plain;q=0.8'])
                    ->connectTimeout(5)->timeout(20)->get($hop);
            } catch (Throwable $e) {
                $tooLarge = str_contains($e->getMessage(), 'too_large') || str_contains((string) $e->getPrevious()?->getMessage(), 'too_large');
                throw new FetchFailed($tooLarge ? 'Larger than 8 MB.' : 'No answer from '.$host.'.');
            }

            $status = $response->status();
            if ($status >= 300 && $status < 400 && $response->header('Location') !== '') {
                $hop = self::follow($hop, $response->header('Location'));

                continue;
            }
            if ($status !== 200) {
                throw new FetchFailed("{$host} answered HTTP {$status}.");
            }
            $body = $response->body();
            if (strlen($body) > self::MAX_BYTES) {
                throw new FetchFailed('Larger than 8 MB.');
            }
            if ($body === '') {
                throw new FetchFailed('The answer was empty.');
            }
            $mime = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));
            if (str_starts_with($body, '%PDF-')) {
                $mime = 'application/pdf';
            }
            if (! in_array($mime, self::KEPT, true)) {
                throw new FetchFailed('The answer is '.($mime !== '' ? $mime : 'of no stated type').', not a page or a PDF.');
            }

            return ['status' => $status, 'body' => $body, 'mime' => $mime, 'url' => $hop];
        }

        throw new FetchFailed('More than '.self::REDIRECTS.' redirects.');
    }

    /** A redirect target, made absolute against the address that sent it. */
    private static function follow(string $from, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $p = parse_url($from);
        $base = $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
        if (str_starts_with($location, '//')) {
            return $p['scheme'].':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return $base.$location;
        }

        return $base.rtrim(dirname($p['path'] ?? '/'), '/').'/'.$location;
    }

    /** The host's address, refused when any address it has is private, reserved or local. */
    private static function publicAddress(string $host): string
    {
        $ips = self::$resolver ? (self::$resolver)($host) : (filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []));
        if (! $ips) {
            throw new FetchFailed("{$host} has no address.");
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new FetchFailed("{$host} points to a private address.");
            }
        }

        return $ips[0];
    }
}
