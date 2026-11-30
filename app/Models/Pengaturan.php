<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Pengaturan extends Model
{
    protected $fillable = ['key', 'value'];

    /**
     * Dapatkan nilai pengaturan berdasarkan key.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $setting = static::where('key', $key)->first();
        if ($setting && $setting->value !== null && $setting->value !== '') {
            return $setting->value;
        }
        return $default;
    }

    /**
     * Simpan atau perbarui nilai pengaturan.
     */
    public static function set(string $key, mixed $value): static
    {
        $setting = static::firstOrNew(['key' => $key]);
        $setting->value = $value;
        $setting->save();
        return $setting;
    }

    /**
     * Dapatkan URL Logo Website (dengan fallback ke logo default).
     */
    public static function logoUrl(): string
    {
        $logoPath = static::get('logo');
        if ($logoPath) {
            $fullPath = storage_path('app/public/' . ltrim($logoPath, '/\\'));
            $version = file_exists($fullPath) ? filemtime($fullPath) : time();
            return url('storage/' . ltrim($logoPath, '/\\')) . '?v=' . $version;
        }
        return asset('images/logo-fst.png');
    }

    /**
     * Dapatkan URL Favicon Website.
     */
    public static function faviconUrl(): string
    {
        $faviconPath = static::get('favicon');
        if ($faviconPath) {
            $fullPath = storage_path('app/public/' . ltrim($faviconPath, '/\\'));
            $version = file_exists($fullPath) ? filemtime($fullPath) : time();
            return url('storage/' . ltrim($faviconPath, '/\\')) . '?v=' . $version;
        }
        return static::logoUrl();
    }

    /**
     * Dapatkan path fisik file Logo Website di disk server (untuk email embed).
     */
    public static function logoFilePath(): string
    {
        $logoPath = static::get('logo');
        if ($logoPath && Storage::disk('public')->exists($logoPath)) {
            return Storage::disk('public')->path($logoPath);
        }
        return public_path('images/logo-fst.png');
    }
}

