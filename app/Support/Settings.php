<?php

namespace App\Support;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Cache;

/**
 * Runtime-editable platform settings. Values saved via the admin UI
 * live in the platform_settings table and override the matching
 * config('accounting.*') / env defaults. Read paths should use
 * Settings::get() so admin changes take effect without a redeploy.
 */
class Settings
{
    private const CACHE_KEY = 'platform_settings.all';

    private const TTL = 300;

    /**
     * Effective value for a dotted key (e.g. 'accounting.commission_percent').
     * DB override wins; falls back to config, then the given default.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $override = self::all()[$key] ?? null;

        if ($override !== null && $override !== '') {
            return $override;
        }

        $configValue = config($key);

        return $configValue ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        PlatformSetting::updateOrCreate(['key' => $key], ['value' => (string) $value]);
        self::flush();
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        return Cache::remember(self::CACHE_KEY, self::TTL, function () {
            return PlatformSetting::query()
                ->pluck('value', 'key')
                ->map(fn ($v) => (string) $v)
                ->all();
        });
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
