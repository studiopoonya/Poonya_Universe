<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    private const CACHE_KEY = 'settings:all';

    protected static function booted(): void
    {
        // Any write invalidates the cached copy (here and in other PHP processes)
        static::saved(fn () => static::flush());
        static::deleted(fn () => static::flush());
    }

    /**
     * Every setting as key => value. Read on almost every request (mail config, gateway,
     * checkout keys), so it is loaded once per request and cached between requests.
     *
     * @return array<string, ?string>
     */
    public static function values(): array
    {
        $app = app();
        if (! $app->bound(self::CACHE_KEY)) {
            // Not forever: a read racing an admin save could re-cache the old values; this caps
            // how long such a stale copy can live (saves still invalidate it straight away)
            $app->instance(self::CACHE_KEY, Cache::remember(
                self::CACHE_KEY,
                now()->addMinutes(10),
                fn () => static::pluck('value', 'key')->all(),
            ));
        }

        return $app->make(self::CACHE_KEY);
    }

    /** Drop the per-request copy so the next read goes back to the cache/database. */
    public static function forgetLoaded(): void
    {
        app()->forgetInstance(self::CACHE_KEY);
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
        static::forgetLoaded();
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return static::values()[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
