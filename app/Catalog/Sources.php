<?php

namespace App\Catalog;

use App\Jobs\FetchSources;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogItemBody;
use App\Models\CatalogSnapshot;
use App\Models\CatalogSource;
use App\Models\SourceHost;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Step 2 of the pipeline (architecture doc section 6): find each product's
 * sources in the family's current export and keep a hashed copy of each one.
 * No model is used. docs/CATALOG.md "Sources and snapshots".
 *
 * The site's own files (product page, datasheets in its uploads) are sent by
 * the connector, because Brain Bank never calls the site. Outside sources are
 * fetched by Brain Bank, from the company's allowed hosts only.
 */
class Sources
{
    /** Products read per round. */
    private const BATCH = 100;

    /** Outside pages kept per product, so a page full of links does not flood the list. */
    private const OUTSIDE_LINKS = 20;

    /** A stored outside source is fetched again when the family is sent and it is older than this. */
    public const REFRESH_DAYS = 30;

    /** Tries before an outside source is marked failed; minutes between tries. */
    public const TRIES = 3;

    public const RETRY_MINUTES = 10;

    /** Find the sources of the family's current export, then queue the outside fetches. */
    public static function find(CatalogFamily $family): CatalogFamily
    {
        $exportId = $family->current_export_id;
        if (! $exportId) {
            $family->forceFill(['sources_status' => null])->save();

            return $family;
        }
        $family->forceFill(['sources_status' => 'running', 'sources_error' => null])->save();
        $tenant = $family->tenant_id;
        $siteHost = self::host((string) $family->currentExport?->site_url);
        $allowed = SourceHost::listFor($tenant);

        $lastId = 0;
        do {
            $items = CatalogItem::query()->where('tenant_id', $tenant)->where('catalog_export_id', $exportId)
                ->where('id', '>', $lastId)->orderBy('id')->limit(self::BATCH)->get(['id', 'site_id', 'status', 'url']);
            if ($items->isEmpty()) {
                break;
            }
            $bodies = CatalogItemBody::query()->where('tenant_id', $tenant)->whereIn('catalog_item_id', $items->modelKeys())
                ->get()->keyBy('catalog_item_id');
            $found = [];
            foreach ($items as $item) {
                $fields = $bodies[$item->id]?->fields;
                foreach (self::candidates($item->status, $item->url, is_array($fields) ? $fields : [], $siteHost) as $c) {
                    $found[$item->site_id.'|'.hash('sha256', $c['url'])] = $c + ['site_id' => $item->site_id];
                }
            }
            self::upsert($tenant, $found, $allowed);
            $lastId = $items->last()->id;
        } while ($items->count() === self::BATCH);

        $family->forceFill(['sources_status' => 'done', 'sources_export_id' => $exportId, 'sources_at' => now()])->save();
        self::queueFetch($tenant);

        return $family;
    }

    /**
     * The sources one product names, as [kind, url, origin, host]: its page (published products
     * only: the site cannot show a draft to the connector), every PDF it links or has attached,
     * and links to outside pages.
     */
    public static function candidates(?string $status, ?string $url, array $fields, ?string $siteHost): array
    {
        $out = [];
        $add = function (string $kind, ?string $raw) use (&$out, $siteHost) {
            if (! ($url = self::cleanUrl($raw)) || isset($out[$url])) {
                return;
            }
            $host = self::host($url);
            $origin = $siteHost !== null && self::sameHost($host, $siteHost) ? 'site' : 'outside';
            if ($kind === 'manufacturer' && $origin === 'site') {
                return; // a link to another page of the site itself
            }
            $out[$url] = ['kind' => $kind, 'url' => $url, 'origin' => $origin, 'host' => $host];
        };

        if ($status === 'publish') {
            $add('page', $url);
        }
        foreach ((array) ($fields['attachments'] ?? []) as $file) {
            if (is_array($file) && str_contains(strtolower((string) ($file['mime'] ?? '')), 'pdf')) {
                $add('datasheet', is_string($file['url'] ?? null) ? $file['url'] : null);
            }
        }
        foreach ((array) ($fields['pdf_links'] ?? []) as $link) {
            $add('datasheet', is_string($link) ? $link : null);
        }

        $links = 0;
        foreach (self::texts($fields) as $text) {
            if (! preg_match_all('#(?:https?:)?//[a-z0-9.-]+\.[a-z]{2,63}(?::\d+)?(?:/[^\s"\'<>()\\\\]*)?#i', $text, $m)) {
                continue;
            }
            foreach ($m[0] as $link) {
                $clean = self::cleanUrl($link);
                if (! $clean || preg_match('#\.(?:jpe?g|png|gif|webp|svg|ico|css|js|mp4|webm|zip)(?:\?|$)#i', $clean)) {
                    continue;
                }
                if (preg_match('#\.pdf(?:\?|$)#i', $clean)) {
                    $add('datasheet', $clean);

                    continue;
                }
                if ($links < self::OUTSIDE_LINKS && ! isset($out[$clean])) {
                    $before = count($out);
                    $add('manufacturer', $clean);
                    $links += count($out) - $before;
                }
            }
        }

        return array_values($out);
    }

    /** Product text where links are written: content, short description, text meta of the site (not "_" bookkeeping). */
    private static function texts(array $fields): array
    {
        $texts = [(string) ($fields['content'] ?? ''), (string) ($fields['excerpt'] ?? '')];
        foreach ((array) ($fields['meta'] ?? []) as $key => $value) {
            if (is_string($value) && ! str_starts_with((string) $key, '_') && str_contains($value, '//')) {
                $texts[] = $value;
            }
        }

        return array_filter($texts, fn ($t) => $t !== '');
    }

    /** Make new sources and move existing outside ones between waiting and blocked as the allowed list says. */
    private static function upsert(int $tenant, array $found, array $allowed): void
    {
        if (! $found) {
            return;
        }
        $existing = CatalogSource::query()->where('tenant_id', $tenant)->whereIn('site_id', array_unique(array_column($found, 'site_id')))
            ->get()->keyBy(fn ($s) => $s->site_id.'|'.$s->url_hash);
        $now = now();
        $rows = [];
        foreach ($found as $key => $c) {
            $isAllowed = $c['origin'] === 'site' || SourceHost::allows($allowed, $c['host']);
            if ($source = $existing[$key] ?? null) {
                if ($source->origin !== 'outside') {
                    continue;
                }
                $due = $source->status === 'stored' && (! $source->checked_at || $source->checked_at->lt($now->copy()->subDays(self::REFRESH_DAYS)));
                $status = match (true) {
                    ! $isAllowed && in_array($source->status, ['waiting', 'failed', 'blocked'], true) => 'blocked',
                    $isAllowed && ($source->status === 'blocked' || $due) => 'waiting',
                    default => $source->status,
                };
                if ($status !== $source->status) {
                    $source->forceFill(['status' => $status, 'attempts' => 0, 'error' => null, 'last_attempt_at' => null])->save();
                }

                continue;
            }
            $rows[] = [
                'tenant_id' => $tenant, 'site_id' => $c['site_id'], 'kind' => $c['kind'], 'origin' => $c['origin'],
                'url' => $c['url'], 'url_hash' => hash('sha256', $c['url']), 'host' => $c['host'],
                'status' => $isAllowed ? 'waiting' : 'blocked', 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('catalog_sources')->insertOrIgnore($chunk);
        }
    }

    /**
     * Keep a copy of a source. A new snapshot only when the content changed; the same content
     * again only confirms the date. Files are named by their sha256, so one datasheet linked
     * from many products is stored once.
     */
    public static function store(CatalogSource $source, string $bytes, string $mime, string $from, ?int $http = null, ?string $finalUrl = null): CatalogSnapshot
    {
        $sha = hash('sha256', $bytes);
        $latest = $source->latestSnapshot;
        $now = now();
        if ($latest && $latest->sha256 === $sha) {
            $source->forceFill(['status' => 'stored', 'checked_at' => $now, 'error' => null, 'attempts' => 0])->save();

            return $latest;
        }

        $ext = match (true) { str_contains($mime, 'pdf') => 'pdf', str_contains($mime, 'html') => 'html', default => 'txt' };
        $path = $source->tenant_id.'/sources/'.substr($sha, 0, 2).'/'.$sha.'.'.$ext;
        $disk = Storage::disk('tenant_files');
        if (! $disk->exists($path)) {
            $disk->put($path, $bytes);
        }

        return DB::transaction(function () use ($source, $sha, $bytes, $mime, $from, $http, $finalUrl, $path, $now) {
            $snapshot = CatalogSnapshot::query()->create([
                'tenant_id' => $source->tenant_id, 'catalog_source_id' => $source->id, 'sha256' => $sha, 'bytes' => strlen($bytes),
                'mime' => mb_substr($mime, 0, 100), 'path' => $path, 'http_status' => $http,
                'final_url' => $finalUrl && $finalUrl !== $source->url ? mb_substr($finalUrl, 0, 1000) : null,
                'received_from' => $from, 'fetched_at' => $now,
            ]);
            $source->forceFill([
                'latest_snapshot_id' => $snapshot->id, 'snapshots' => $source->snapshots + 1, 'status' => 'stored',
                'checked_at' => $now, 'error' => null, 'attempts' => 0,
            ])->save();
            $source->setRelation('latestSnapshot', $snapshot);

            return $snapshot;
        });
    }

    /**
     * Seconds in which FetchSources starts fetches. The last one may then take
     * Fetcher::DEADLINE + Fetcher::LOOKUP_ALLOWANCE more, plus storing it, and
     * all of it stays under the job's limit (tests/Feature/QueueWorkerTest.php).
     */
    public const FETCH_WINDOW = 15;

    /** Seconds allowed for storing one fetched copy (file and rows). */
    public const STORE_ALLOWANCE = 5;

    /**
     * Fetch outside sources that are due, starting fetches for $seconds. Returns true when more
     * are due, so the job queues itself again.
     */
    public static function fetchDue(int $tenant, int $seconds = self::FETCH_WINDOW): bool
    {
        $until = microtime(true) + $seconds;
        $allowed = SourceHost::listFor($tenant);
        while (microtime(true) < $until) {
            $batch = self::due($tenant)->limit(10)->get();
            if ($batch->isEmpty()) {
                return false;
            }
            foreach ($batch as $source) {
                if (microtime(true) >= $until) {
                    break;
                }
                self::fetchOne($source, $allowed);
                if (Fetcher::$pause > 0) {
                    usleep(Fetcher::$pause);
                }
            }
        }

        return self::due($tenant)->exists();
    }

    private static function due(int $tenant)
    {
        return CatalogSource::query()->where('tenant_id', $tenant)->where('status', 'waiting')->where('origin', 'outside')
            ->where(fn ($q) => $q->whereNull('last_attempt_at')->orWhere('last_attempt_at', '<', now()->subMinutes(self::RETRY_MINUTES)))
            ->orderBy('id');
    }

    /** One outside source: reuse a copy of the same address made in the last hour, else fetch it. */
    public static function fetchOne(CatalogSource $source, array $allowed): void
    {
        if (! SourceHost::allows($allowed, $source->host)) {
            $source->forceFill(['status' => 'blocked'])->save();

            return;
        }
        $source->forceFill(['attempts' => $source->attempts + 1, 'last_attempt_at' => now()])->save();

        $twin = CatalogSnapshot::query()->where('catalog_snapshots.tenant_id', $source->tenant_id)
            ->join('catalog_sources as s', 's.latest_snapshot_id', '=', 'catalog_snapshots.id')
            ->where('s.tenant_id', $source->tenant_id)->where('s.url_hash', $source->url_hash)->where('s.id', '!=', $source->id)
            ->where('catalog_snapshots.received_from', 'outside')->where('catalog_snapshots.fetched_at', '>', now()->subHour())
            ->select('catalog_snapshots.*')->first();
        try {
            if ($twin && Storage::disk('tenant_files')->exists($twin->path)) {
                self::store($source, Storage::disk('tenant_files')->get($twin->path), $twin->mime, 'outside', $twin->http_status, $twin->final_url);

                return;
            }
            $got = Fetcher::get($source->url, $allowed);
            self::store($source, $got['body'], $got['mime'], 'outside', $got['status'], $got['url']);
        } catch (Throwable $e) {
            $message = $e instanceof FetchFailed ? $e->getMessage() : 'Could not fetch: '.class_basename($e).'.';
            $source->forceFill([
                'status' => $source->attempts >= self::TRIES ? 'failed' : 'waiting',
                'error' => mb_substr($message, 0, 255),
            ])->save();
        }
    }

    /** Queue the outside fetches of a company when any are waiting. */
    public static function queueFetch(int $tenant): void
    {
        if (CatalogSource::query()->where('tenant_id', $tenant)->where('status', 'waiting')->where('origin', 'outside')->exists()) {
            FetchSources::dispatch($tenant);
        }
    }

    /** Re-check every outside source of one host after the allowed list changed. Returns how many changed. */
    public static function hostChanged(int $tenant, string $host): int
    {
        $allowed = SourceHost::listFor($tenant);
        $sources = CatalogSource::query()->where('tenant_id', $tenant)->where('origin', 'outside')
            ->where(fn ($q) => $q->where('host', $host)->orWhere('host', 'like', '%.'.$host))->get();
        $changed = 0;
        foreach ($sources as $source) {
            $ok = SourceHost::allows($allowed, $source->host);
            $status = match (true) {
                $ok && $source->status === 'blocked' => 'waiting',
                ! $ok && in_array($source->status, ['waiting', 'failed'], true) => 'blocked',
                default => $source->status,
            };
            if ($status !== $source->status) {
                $source->forceFill(['status' => $status, 'attempts' => 0, 'error' => null, 'last_attempt_at' => null])->save();
                $changed++;
            }
        }
        self::queueFetch($tenant);

        return $changed;
    }

    /** Number of sources by status for the products of one export (the family screen's step 3). */
    public static function summary(int $tenant, int $exportId): array
    {
        return CatalogSource::query()->where('tenant_id', $tenant)
            ->whereIn('site_id', CatalogItem::query()->select('site_id')->where('tenant_id', $tenant)->where('catalog_export_id', $exportId))
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
    }

    /** An address as stored: absolute http(s), no fragment, entities decoded, trailing punctuation dropped. */
    public static function cleanUrl(?string $url): ?string
    {
        $url = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (str_starts_with($url, '//')) {
            $url = 'https:'.$url;
        }
        $url = rtrim(preg_replace('/#.*$/s', '', $url), '.,;:!?\'"');
        if (strlen($url) > 1000 || ! preg_match('#^https?://#i', $url) || ! self::host($url)) {
            return null;
        }

        return $url;
    }

    public static function host(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    private static function sameHost(?string $a, string $b): bool
    {
        $strip = fn ($h) => preg_replace('/^www\./', '', strtolower((string) $h));

        return $a !== null && $strip($a) === $strip($b);
    }
}
