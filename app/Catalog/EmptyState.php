<?php

namespace App\Catalog;

/**
 * Keadaan kosong pencarian di halaman daftar (card P3c-2): /{type}/{cat}, halaman area
 * /{type}/{cat}/{area}, dan /{type}/vendor dengan ?q= dan 0 hasil.
 *
 * Isi:
 * - judul "Belum ada {noun} {type} untuk '{q}'" + satu baris filter aktif
 *   ("dengan filter: Jakarta Selatan, Halal");
 * - "jalan keluar" (maks. 3, urutan tetap), masing-masing hanya tampil bila memberi ≥ 1 hasil,
 *   beserta jumlahnya:
 *   1. Hapus filter, tetap cari 'q' (N)          → filter + area dibuang, q tetap;
 *   2. Cari 'q' di semua vendor (N)              → /cari?q=… (logika GlobalSearch);
 *   3. Hapus pencarian, tetap pakai filter (N)   → q dibuang, filter + area tetap;
 * - kata populer kategori (config/search.php → popular) sbg. chip pencarian;
 * - prefill formulir "Biar kami carikan" (q + filter aktif sbg. teks).
 *
 * Hitungan memakai Pages::countFor (logika daftar yang sama, tanpa query per vendor) dan
 * GlobalSearch::search (total = jumlah vendor yang cocok lintas jenis acara). Tanpa q atau
 * bila ada hasil → null (keadaan kosong filter-saja / daftar biasa tidak berubah).
 */
final class EmptyState
{
    /** Maksimum chip kata populer per kategori. */
    public const POPULAR_LIMIT = 6;

    /**
     * @param  bool  $all  halaman semua vendor /{type}/vendor (kategori & area di query)
     * @param  array  $q  query sah halaman (Filters::normalize + area + q terakhir, lihat Pages::listingQuery)
     * @param  array  $areas  area terpilih (slug)
     * @param  array  $prefill  prefill formulir dari Pages::prefill
     * @param  string  $noun  catNoun halaman ("venue", "catering", "vendor")
     * @param  list<array{pre:string,strong:string,href:string,n:int}>  $relaxations  pelonggaran yang sudah ada (Pages::relaxations)
     */
    public static function forListing(string $type, ?string $cat, bool $all, array $areas, array $defs, array $q, array $prefill, string $noun, bool $asQuery = false, array $relaxations = []): ?array
    {
        $search = $q['q'] ?? '';
        if ($search === '' || Search::tokens($search) === []) {
            return null;
        }
        // Filter aktif (tanpa q & urutan): area dulu ("Jakarta Selatan"), lalu filter lain ("Halal",
        // "Outdoor") — diskripsi yang sama dengan chip filter aktif & baris filter keadaan kosong
        // lama (zeroMessage summary di Pages::listing).
        $filters = [];
        foreach ($areas as $a) {
            $filters[] = Catalog::area($a)['name'] ?? $a;
        }
        foreach (Filters::active($defs, $q) as $d) {
            if ($d['kind'] === 'area') {
                continue;
            }
            $filters[] = Filters::chipLabel($d, $q);
        }

        // Alamat daftar dalam bentuk yang sama dengan tautan internal halaman ini.
        // (Pages::listing: halaman pendarat /{type}/{cat}/{area} dengan ?area= dijawab di alamat
        // pendaratnya sendiri — bentuk query, lihat $asQuery.)
        $path = fn (?string $areaArg, array $qq) => $all
            ? Present::allVendorsPath($type, array_filter(['kategori' => $cat, 'area' => $areaArg]) + $qq)
            : Present::listingPath($type, $cat, $areaArg, $qq, $asQuery);
        $hasFilters = $filters !== [];
        $sort = isset($q['urut']) ? ['urut' => $q['urut']] : [];
        $count = fn (?string $areaArg, array $qq) => Pages::countFor($type, $cat, Filters::areas($areaArg) ?: null, self::withoutArea($qq));

        // 1. Hapus filter (termasuk area), tetap cari q.
        $noFilter = ['q' => $search] + $sort;
        $n1 = $count(null, ['q' => $search]);

        // 2. Cari q di semua vendor: hitungan dari GlobalSearch (jenis acara ini; jumlah = vendor
        //    yang cocok = total 'Lihat semua'). /cari?q=…&type=… membuka panel cari global.
        $global = GlobalSearch::search($search, $type);
        $n2 = (int) ($global['seeAll']['count'] ?? 0);

        // 3. Hapus pencarian, tetap pakai filter + area. Area selalu dihitung terpisah (argumen
        //    $areaArg3: null di semua vendor / tanpa area; daftar slug di halaman kategori: satu
        //    area di pendarat menjadi segmen, beberapa area menjadi ?area=a,b lewat Present::path).
        $keep = array_diff_key($q, ['q' => 1]);
        $areaArg3 = $all || $areas === [] ? null : implode(',', $areas);
        $keepCount = $all ? self::withoutArea($keep) : $keep;
        $n3 = $hasFilters ? $count($areaArg3, array_diff_key($keepCount, ['urut' => 1])) : 0;

        $ways = [];
        if ($hasFilters && $n1 > 0) {
            $ways[] = [
                'key' => 'no-filter',
                'label' => "Hapus filter, tetap cari '".$search."'",
                'n' => $n1,
                'href' => $path(null, $noFilter),
            ];
        }
        if ($n2 > 0) {
            // Bentuk /cari?q=…&type=… sama dengan yang dipanggil panel cari global di header
            // (blade.js: new URLSearchParams({ q, type })). Panel itu sendiri hidup di semua
            // halaman dengan header situs — termasuk halaman ini (lihat partials/nav-search).
            $ways[] = [
                'key' => 'global',
                'label' => "Cari '".$search."' di semua vendor",
                'n' => $n2,
                'href' => '/cari?'.http_build_query(['q' => $search, 'type' => $type], '', '&', PHP_QUERY_RFC3986),
                'panel' => $global['seeAll']['href'] ?? null,
            ];
        }
        if ($hasFilters && $n3 > 0) {
            $ways[] = [
                'key' => 'no-query',
                'label' => "Hapus pencarian, tetap pakai filter",
                'n' => $n3,
                'href' => $path($areaArg3, $keepCount + ($sort ?? [])),
            ];
        }

        // Formulir "Biar kami carikan": prefill biasa (jenis, area, kategori, tamu, budget, teks
        // filter "di {Area}, {filter}") + kata yang dicari. Teks "Yang kamu cari" sudah memuat
        // area & filter lain (prefill['cari']), jadi cukup ditambah q — mis. "Venue pernikahan,
        // outdoor, di Jakarta Selatan. Mencari: zzznotfound."
        $pre = $prefill;
        $base = rtrim((string) ($pre['cari'] ?? ''), '.');
        $pre['cari'] = ($base !== '' ? $base.'. ' : '').'Mencari: '.$search.'.';

        // Chip kata populer: pencarian kata itu di daftar ini, filter aktif tetap (di halaman semua
        // vendor kategori terpilih ikut dibawa lewat $path).
        $popular = array_map(
            fn ($term) => ['label' => $term, 'href' => $path($areaArg3, $keepCount + ['q' => $term])],
            self::popular($cat),
        );

        return [
            'q' => $search,
            'noun' => $noun,
            'filterLine' => $hasFilters ? 'dengan filter: '.implode(', ', $filters) : null,
            'ways' => $ways,
            'popular' => $popular,
            'prefill' => $pre,
            // Pelonggaran satu langkah yang sudah ada (Pages::relaxations, termasuk "Hapus
            // pencarian “q”" yang diuji SearchTest) — tetap dirender di bawah jalan keluar.
            'relaxations' => $relaxations,
        ];
    }

    /**
     * Kata populer untuk kategori ini (config/search.php → popular[cat], atau 'default'), hanya
     * yang bisa dicari, tanpa duplikat, maks. POPULAR_LIMIT.
     *
     * @return list<string>
     */
    public static function popular(?string $cat): array
    {
        $all = (array) config('search.popular', []);
        $list = $cat !== null && isset($all[$cat]) ? (array) $all[$cat] : (array) ($all['default'] ?? []);
        $out = [];
        foreach ($list as $term) {
            if (! is_string($term)) {
                continue;
            }
            $t = trim($term);
            if ($t === '' || Search::tokens($t) === [] || in_array($t, $out, true)) {
                continue;
            }
            $out[] = $t;
            if (count($out) >= self::POPULAR_LIMIT) {
                break;
            }
        }

        return $out;
    }

    /** $q tanpa kunci 'area' (area dihitung/diberikan terpisah). */
    private static function withoutArea(array $q): array
    {
        return array_diff_key($q, ['area' => 1]);
    }
}
