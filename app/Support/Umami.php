<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Baca angka dari Umami (server sendiri) lewat API-nya, dengan akun view-only di .env.
 * Hasil di-cache 10 menit; kalau Umami tidak bisa dihubungi, kembalikan null (admin tetap jalan).
 */
final class Umami
{
    public static function configured(): bool
    {
        return filled(config('services.umami.url')) && filled(config('services.umami.website_id'))
            && filled(config('services.umami.username')) && filled(config('services.umami.password'));
    }

    private static function base(): string
    {
        return rtrim((string) config('services.umami.url'), '/');
    }

    private static function token(): ?string
    {
        return Cache::remember('umami.token', now()->addMinutes(50), function () {
            $res = Http::timeout(8)->post(self::base().'/api/auth/login', [
                'username' => config('services.umami.username'),
                'password' => config('services.umami.password'),
            ]);

            return $res->successful() ? $res->json('token') : null;
        });
    }

    /** GET ke API Umami untuk website ini; null kalau gagal. */
    private static function get(string $path, array $query, int $days): ?array
    {
        if (! self::configured()) {
            return null;
        }
        $query += ['startAt' => now()->subDays($days)->startOfDay()->getTimestampMs(), 'endAt' => now()->getTimestampMs()];
        $key = 'umami.'.md5($path.json_encode($query).floor(time() / 600));

        try {
            return Cache::remember($key, 600, function () use ($path, $query) {
                $token = self::token();
                if (! $token) {
                    return null;
                }
                $res = Http::timeout(8)->withToken($token)
                    ->get(self::base().'/api/websites/'.config('services.umami.website_id').$path, $query);
                if ($res->status() === 401) {
                    Cache::forget('umami.token');
                }

                return $res->successful() ? $res->json() : null;
            });
        } catch (Throwable) {
            return null;
        }
    }

    /** Kunjungan halaman ke semua alamat yang berakhir "/{cat}/{slug}" (semua jenis acara). */
    public static function vendorViews(string $cat, string $slug, int $days): ?int
    {
        // Umami baru menamai metrik halaman 'path', versi lama 'url'.
        $rows = self::get('/metrics', ['type' => 'path', 'limit' => 1000], $days) ?? self::get('/metrics', ['type' => 'url', 'limit' => 1000], $days);
        if ($rows === null) {
            return null;
        }
        $tail = '/'.$cat.'/'.$slug;

        return (int) collect($rows)->filter(fn ($r) => str_ends_with(strtok((string) ($r['x'] ?? ''), '?'), $tail))->sum('y');
    }

    /** Jumlah event (mis. 'save') untuk satu nilai properti (mis. vendor = slug). */
    public static function eventCount(string $event, string $property, string $value, int $days): ?int
    {
        $rows = self::get('/event-data/values', ['eventName' => $event, 'propertyName' => $property], $days);
        if ($rows === null) {
            return null;
        }

        return (int) collect($rows)->where('value', $value)->sum('total');
    }
}
