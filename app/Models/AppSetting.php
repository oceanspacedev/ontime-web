<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * A platform setting changed from the panel (Pengaturan Sistem). Values are encrypted with the app key
 * and cached until they change.
 *
 * @property string $key
 * @property string|null $value
 */
class AppSetting extends Model
{
    public const GOOGLE_MAPS_API_KEY = 'google_maps_api_key';

    private const CACHE_PREFIX = 'app_settings:';

    protected $fillable = ['key', 'value'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'encrypted',
        ];
    }

    /**
     * The Google Maps key of the location picker: the one set in Pengaturan Sistem, else GOOGLE_MAPS_API_KEY
     * from .env, else none (OpenStreetMap).
     */
    public static function googleMapsApiKey(): ?string
    {
        $key = static::get(self::GOOGLE_MAPS_API_KEY) ?: config('services.google.maps_key');

        return filled($key) ? (string) $key : null;
    }

    public static function get(string $key): ?string
    {
        return Cache::rememberForever(self::CACHE_PREFIX.$key, fn (): ?string => static::query()->where('key', $key)->first()?->value);
    }

    /**
     * Store a setting; an empty value removes it.
     */
    public static function put(string $key, ?string $value): void
    {
        $value = filled($value) ? trim($value) : null;

        if ($value === null) {
            static::query()->where('key', $key)->delete();
        } else {
            static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        }

        Cache::forget(self::CACHE_PREFIX.$key);
    }
}
