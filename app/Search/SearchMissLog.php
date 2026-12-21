<?php

namespace App\Search;

use App\Catalog\Catalog;
use App\Catalog\Filters;
use App\Livewire\Listing;
use App\Models\SearchMiss;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Log pencarian tanpa hasil (card P3c-1). Dipanggil dari Listing (daftar) dan GlobalSearch
 * (/cari) hanya saat hasilnya 0. Kueri dirapikan: trim, huruf kecil, spasi dirapatkan, maks.
 * MAX_LENGTH karakter. Kueri yang sama (kueri + cakupan) dari sesi yang sama dalam DEDUPE_MINUTES
 * menit tidak dicatat dua kali (penanda di sesi). Hanya pencari sungguhan (request sudah membawa
 * cookie sesi) yang dicatat, dan total maksimal RATE_LIMIT sisipan per menit. Kueri yang memuat
 * '@' atau 8+ digit (kemungkinan e-mail/telepon = PII) dilewati. `filters` dibersihkan: hanya
 * kunci dan nilai opsi yang dikenal. Tidak pernah melempar: kegagalan dilaporkan lewat report()
 * dan pencarian tetap berjalan.
 */
final class SearchMissLog
{
    public const MAX_LENGTH = 100;

    public const MIN_LENGTH = 2;

    public const DEDUPE_MINUTES = 10;

    /** Batas total sisipan per menit (semua pengunjung), lewat cache. */
    public const RATE_LIMIT = 60;

    /**
     * Panjang maksimum satu nilai filter yang disimpan, dipotong mentah (nilai apa pun yang
     * tersimpan). Kunci `area` berisi slug dipisah koma ("a,b") ikut aturan yang sama.
     */
    public const FILTER_VALUE_MAX = 40;

    /** Sesi yang dipakai untuk dedupe (web biasa). */
    private const SESSION_KEY = 'search_misses';

    private const RATE_KEY = 'search_misses:rate:';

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
     * Catat pencarian tanpa hasil. Melewati kueri kosong / < MIN_LENGTH karakter, kueri
     * ber-indikasi PII (@ atau 8+ digit), request tanpa cookie sesi (bot), duplikat (kueri +
     * cakupan sama) dari sesi yang sama dalam DEDUPE_MINUTES menit, dan saat batas global
     * RATE_LIMIT sisipan per menit sudah tercapai.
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
            // Kemungkinan e-mail / nomor telepon: jangan pernah simpan.
            if (str_contains($query, '@') || preg_match_all('/\d/', $query) >= 8) {
                return;
            }
            // Hanya pengunjung dengan sesi berjalan (sudah membawa cookie sesi); bot tanpa cookie dilewati.
            if (! request()->cookies->has((string) config('session.cookie'))) {
                return;
            }
            $scope = mb_substr(trim($scope), 0, 120);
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

            // Batas global per menit: kunci cache per menit, atomik lewat Cache::add (set ke 0
            // kalau belum ada) lalu increment; tidak ada lock. Kalau sudah mencapai batas, lewati.
            $bucket = self::RATE_KEY.now()->format('YmdHi');
            Cache::add($bucket, 0, now()->addMinutes(2));
            if (Cache::increment($bucket) > self::RATE_LIMIT) {
                return;
            }

            $clean = self::sanitizeFilters($filters, $scope);
            $miss = new SearchMiss(['query' => $query, 'scope' => $scope, 'filters' => $clean === [] ? null : $clean]);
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

    /**
     * Filter yang dikenal (semua jenis acara × kategori, plus allDefs): kunci → jenis ('flag' | 'band').
     *
     * @return array<string, array{kind: string, options?: array}>
     */
    private static function filterDefs(): array
    {
        $defs = [];
        $cats = [null, ...array_keys((array) (Catalog::data()['categories'] ?? []))];
        foreach (array_keys(Catalog::types()) as $t) {
            foreach ($cats as $c) {
                foreach (Filters::defs((string) $t, $c) as $d) {
                    $defs[$d['key']] ??= $d;
                }
            }
        }

        return $defs;
    }

    /**
     * Bersihkan `filters` sebelum disimpan: hanya kunci filter yang dikenal (Listing::PROPS +
     * `area`; `type` hanya untuk cakupan global), nilai harus id opsi yang sah (Filters::defs /
     * Filters::areas / Catalog::types), nilai teks dipotong FILTER_VALUE_MAX, kunci diurutkan
     * (ksort) supaya JSON stabil. Kunci tak dikenal / nilai tak sah dibuang.
     *
     * @return array<string, string>
     */
    public static function sanitizeFilters(array $filters, string $scope): array
    {
        $isGlobal = $scope === 'global';
        $allowed = array_fill_keys(array_keys(Listing::PROPS), true) + ['area' => true];
        if ($isGlobal) {
            $allowed['type'] = true;
        }
        $defs = self::filterDefs();

        $out = [];
        foreach ($filters as $k => $v) {
            if (! is_string($k) || ! isset($allowed[$k])) {
                continue;
            }
            if (is_int($v)) {
                $v = (string) $v;
            }
            if (! is_string($v)) {
                continue;
            }
            $v = trim($v);
            if ($v === '') {
                continue;
            }
            $val = self::validValue($k, $v, $defs);
            if ($val === null) {
                continue;
            }
            if (mb_strlen($val) > self::FILTER_VALUE_MAX) {
                $val = mb_substr($val, 0, self::FILTER_VALUE_MAX);
            }
            $out[$k] = $val;
        }
        ksort($out);

        return $out;
    }

    /** Nilai filter yang sah untuk kunci $k, atau null kalau tidak dikenal. */
    private static function validValue(string $k, string $v, array $defs): ?string
    {
        if ($k === 'type') {
            return Catalog::type($v) !== null ? $v : null;
        }
        if ($k === 'area') {
            // Area dikenal (daftar "a,b" dipecah; hanya yang dikenal, urut katalog).
            $areas = Filters::areas($v);

            return $areas === [] ? null : implode(',', $areas);
        }
        // Flag: hanya "1" (dan kunci itu memang flag yang dikenal).
        if ($v === '1') {
            return ($defs[$k]['kind'] ?? null) === 'flag' ? '1' : null;
        }
        // Band: id opsi harus ada di daftar opsi band kunci itu.
        $d = $defs[$k] ?? null;
        if (($d['kind'] ?? null) === 'band') {
            foreach ($d['options'] ?? [] as $o) {
                if (($o['id'] ?? null) === $v) {
                    return $v;
                }
            }
        }

        return null;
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
