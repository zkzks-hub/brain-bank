<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One host on a company's allowed source list (system plan A9): a manufacturer
 * site, a standards body, the regulator. Brain Bank fetches outside sources
 * from these hosts only; a host also allows its subdomains.
 */
class SourceHost extends Model
{
    protected $guarded = ['id'];

    /** The host part people paste, as stored: lower case, no scheme, path, port or leading "www.". */
    public static function clean(string $value): ?string
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return null;
        }
        $host = parse_url(str_contains($value, '://') ? $value : 'http://'.$value, PHP_URL_HOST);
        if (! is_string($host)) {
            return null;
        }
        $host = preg_replace('/^www\./', '', rtrim($host, '.'));

        return preg_match('/^(?=.{3,191}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) ? $host : null;
    }

    /** The company's allowed hosts. */
    public static function listFor(int $tenantId): array
    {
        return static::query()->where('tenant_id', $tenantId)->orderBy('host')->pluck('host')->all();
    }

    /** True when $host is one of $allowed or a subdomain of one. */
    public static function allows(array $allowed, string $host): bool
    {
        $host = preg_replace('/^www\./', '', strtolower($host));
        foreach ($allowed as $entry) {
            if ($host === $entry || str_ends_with($host, '.'.$entry)) {
                return true;
            }
        }

        return false;
    }
}
