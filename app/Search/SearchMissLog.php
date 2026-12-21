<?php

namespace App\Search;

use App\Models\SearchMiss;
use Throwable;

/**
 * Log pencarian tanpa hasil (card P3c-1). Dipanggil dari Listing (daftar) dan GlobalSearch
 * (/cari) hanya saat hasilnya 0. Kueri dirapikan: trim, huruf kecil, spasi dirapatkan, maks.
 * MAX_LENGTH karakter. Kueri yang sama (kueri + cakupan) dari sesi yang sama dalam DEDUPE_MINUTES
 * menit tidak dicatat dua kali (penanda di sesi). Tidak pernah melempar: kegagalan dilaporkan
 * lewat report() dan pencarian tetap berjalan.
 */
final class SearchMissLog
{
    public const MAX_LENGTH = 100;

    public const MIN_LENGTH = 2;

    public const DEDUPE_MINUTES = 10;

    /** Sesi yang dipakai untuk dedupe (web biasa). */
    private const SESSION_KEY = 'search_misses';

    /**
     * Rapikan kueri: buang karakter kontrol, trim, huruf kecil, spasi berlebih jadi satu,
     * potong MAX_LENGTH.
     */
    public static function normalize(string $q): string
    {
        $q = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $q) ?? '';
        $q = preg_replace('/\s+/u', ' ', trim($q)) ?? '';
        $q = mb_strtolower($q, 'UTF-8');
        if (mb_strlen($q) > self::MAX_LENGTH) {
            $q = rtrim(mb_substr($q, 0, self::MAX_LENGTH));
        }

        return $q;
    }

    /**
     * Catat pencarian tanpa hasil. Melewati kueri kosong / < MIN_LENGTH karakter dan duplikat
     * (kueri + cakupan sama) dari sesi yang sama dalam DEDUPE_MINUTES menit.
     *
     * @param  array  $filters  filter lain yang aktif (tanpa q), boleh kosong
     */
    public static function record(string $q, string $scope, array $filters = []): void
    {
        try {
            $query = self::normalize($q);
            if (mb_strlen($query) < self::MIN_LENGTH) {
                return;
            }
            $scope = mb_substr(trim($scope), 0, 120);
            $filters = array_filter($filters, fn ($v) => $v !== null && $v !== '');
            $key = $query."\0".$scope;

            $session = self::session();
            $seen = $session ? (array) $session->get(self::SESSION_KEY, []) : [];
            $now = now()->getTimestamp();
            $window = self::DEDUPE_MINUTES * 60;
            // Buang penanda yang sudah lewat jendela dedupe supaya sesi tidak membesar.
            $seen = array_filter($seen, fn ($t) => is_int($t) && $t > $now - $window);
            if (isset($seen[$key])) {
                return;
            }

            $miss = new SearchMiss(['query' => $query, 'scope' => $scope, 'filters' => $filters === [] ? null : $filters]);
            $miss->created_at = now();
            $miss->save();

            if ($session) {
                $seen[$key] = $now;
                $session->put(self::SESSION_KEY, $seen);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Sesi web untuk dedupe; null di luar request web (mis. CLI) atau kalau sesi belum siap. */
    private static function session(): ?\Illuminate\Session\Store
    {
        try {
            if (! app()->bound('request')) {
                return null;
            }
            $session = request()->hasSession() ? request()->session() : null;

            return $session instanceof \Illuminate\Session\Store ? $session : null;
        } catch (Throwable) {
            return null;
        }
    }
}
