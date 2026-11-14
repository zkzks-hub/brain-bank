<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Platform settings (system plan A20): one JSON value per key. Read with
 * Setting::get('key', default), written with Setting::put(). Values are
 * looked up once per request.
 */
class Setting extends Model
{
    public const CREATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $guarded = [];

    /** @var array<string, mixed> */
    private static array $loaded = [];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (! array_key_exists($key, self::$loaded)) {
            self::$loaded[$key] = static::query()->find($key)?->value;
        }

        return self::$loaded[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        self::$loaded[$key] = $value;
    }

    /** Tests and long-running workers start from the database again. */
    public static function forget(): void
    {
        self::$loaded = [];
    }
}
