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
 *   2. Cari 'q' di semua vendor (N)              → /{type}/vendor?q=… (halaman daftar HTML "Lihat
 *      semua" panel cari global — bukan /cari yang JSON);
 *   3. Hapus pencarian, tetap pakai filter (N)   → q dibuang, filter + area tetap;
 * - kata populer kategori (config/search.php → popular) sbg. chip pencarian, hanya yang memberi ≥ 1
 *   hasil dengan filter aktif (hitungan Pages::countFor yang sama dengan jalan keluar);
 * - prefill formulir "Biar kami carikan" (q + filter aktif sbg. teks).
 *
 * Tanpa q atau bila ada hasil → null (keadaan kosong filter-saja / daftar biasa tidak berubah).
 * Semua hitungan memakai logika daftar yang sama dengan halaman tujuan: Pages::countFor
 * (Search::filter(Catalog::vendorsOf($type, $cat, …), q) + Filters::apply) untuk jalan keluar 1 & 3
 * dan chip populer, count(Search::filter(Catalog::vendorsOf($type, null), q)) untuk jalan keluar 2
 * (= total halaman /{type}/vendor?q=…). Tidak memanggil GlobalSearch::search: fungsi itu juga
 * dipakai jalur pencarian (pencatat miss) dan tidak boleh terpanggil dari keadaan kosong.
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
     * @param  string|null  $pick  kategori terpilih di halaman semua vendor (Pages::listing $pick;
     *                             dipakai jalan keluar "Lihat semua {noun}" tanpa filter — halaman
     *                             tujuan /{type}/vendor?kategori=…)
     * @param  list<array{pre:string,strong:string,href:string,n:int}>  $relaxations  pelonggaran yang sudah ada (Pages::relaxations)
     */
    public static function forListing(string $type, ?string $cat, bool $all, array $areas, array $defs, array $q, array $prefill, string $noun, bool $asQuery = false, array $relaxations = [], ?string $pick = null): ?array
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
        // Hitungan memakai logika daftar yang sama dengan halaman tujuan: Pages::countFor
        // (= Search::filter + Catalog::vendorsOf + Filters::apply dengan $defs kategori).
        // Di halaman kategori ($cat = kategori): Pages::countFor($type, $cat, area, $qq) — semua
        // filter kategori berlaku. Di halaman semua vendor ($all): daftar /{type}/vendor menyaring
        // tiap kategori dengan aturan kategorinya sendiri; untuk halaman ini Pages::countFor
        // dipanggil dengan $cat = null (filter yang dikenal "Semua" hanya terverifikasi + area,
        // filter khas kategori diabaikan — sama seperti Pages::listing yang meneruskan hanya q
        // ke listingQuery per kategori). Jadi $count selalu memakai $all ? null : $cat dan
        // menyerahkan $qq utuh (area sudah di $qq['area'] untuk $all).
        $count = fn (?string $areaArg, array $qq) => Pages::countFor($type, $all ? null : $cat, $areaArg === null ? null : Filters::areas($areaArg), $qq);
        // Jumlah halaman ini tanpa q (untuk jalan keluar "Lihat semua {noun}" tanpa filter):
        // halaman kategori = Pages::countFor($type, $cat, null, []); halaman semua vendor =
        // Pages::allVendorsCount($type, $pick) — hitungan biasa (Pages::countFor), bukan
        // Pages::listing penuh dengan PHP_INT_MAX (kartu untuk tiap vendor). Tanpa kategori
        // terpilih = semua vendor; dengan ?kategori=… = daftar kategori itu. Nol bila halaman
        // tujuan tidak punya hasil.
        $noQTotal = function () use ($type, $all, $cat, $pick): int {
            if (! $all) {
                return Pages::countFor($type, (string) $cat, null, []);
            }

            return Pages::allVendorsCount($type, $pick);
        };

        // 1. Hapus filter (termasuk area), tetap cari q. Alamat: halaman daftar biasa tanpa
        //    filter, q tetap (hanya urutan yang ikut); di semua vendor kategori terpilih tetap
        //    dibawa. Hanya bila ada filter yang dibuang (tanpa filter tidak ada yang dihapus;
        //    di halaman kategori tanpa filter hasilnya daftar biasa, di semua vendor tanpa filter
        //    sama dengan jalan keluar 2).
        $noFilter = ['q' => $search] + $sort;
        $n1 = $hasFilters ? $count(null, ['q' => $search]) : 0;

        // 2. Cari q di semua vendor jenis acara ini: /{type}/vendor?q=… (tanpa kategori/filter,
        //    semua area). Hitungan = jumlah kartu halaman tujuan itu, dihitung dengan logika
        //    daftar yang sama (Pages::countFor tanpa kategori = Search::filter(Catalog::vendorsOf
        //    ($type, null), q)); alamatnya "Lihat semua" panel cari global (GlobalSearch::seeAllHref,
        //    untuk jenis acara ini = /{type}/vendor?q=…). Tidak lewat GlobalSearch::search supaya
        //    keadaan kosong tidak memicu logika/pencatatan miss milik jalur pencarian.
        $n2 = Pages::countFor($type, null, null, ['q' => $search]);
        $globalHref = GlobalSearch::seeAllHref($type, $search);

        // 3. Hapus pencarian, tetap pakai filter + area. Alamat memakai Present::path yang bentuk
        //    kanonisnya (area dulu) sama dengan tautan chip filter di daftar ini: daftar
        //    ?area=a,b → /…?area=a,b&…; pendarat satu area dengan ?area= di alamat → ?area=…;
        //    pendarat tanpa ?area= di alamat → /…/{area}?…. Di semua vendor area selalu di query
        //    (Present::allVendorsPath): /{type}/vendor?kategori=…&area=…&….
        $keep = array_diff_key($q, ['q' => 1]);
        $keepAreas = $areas;
        $keepArg = $keep;
        unset($keepArg['area'], $keepArg['q']);
        $areaQuery = array_filter(['area' => implode(',', $keepAreas)]);
        $noQHref = $all
            ? $path(null, $keepArg + $sort)
            : $path(implode(',', $keepAreas), $keepArg + $sort);
        // Filter aktif tanpa q & urutan, area sebagai argumen terpisah ke Pages::countFor:
        // halaman kategori — area hanya di argumen; halaman semua vendor — area di $qq['area']
        // (Pages::countFor $cat = null membaca 'area' dari $qq, Filters::apply mengabaikan argumen
        // area karena vendor sudah difilter Catalog::vendorsOf($type, null, $areas)).
        $filterArg = array_diff_key($keep, ['area' => 1, 'urut' => 1, 'q' => 1]);
        $areaArg3 = $all || $keepAreas === [] ? null : implode(',', $keepAreas);
        $countArg = $all && $keepAreas !== [] ? $filterArg + ['area' => implode(',', $keepAreas)] : $filterArg;
        $n3 = $hasFilters ? $count($areaArg3, $countArg) : 0;

        // Alamat jalan keluar 1: /{type}/{cat}?q=… (bukan pendarat area — "hapus filter" berarti
        // semua area); di semua vendor /{type}/vendor?kategori=…&q=….
        $noFilterHref = $all
            ? Present::allVendorsPath($type, array_filter(['kategori' => $cat]) + $noFilter)
            : Present::listingPath($type, $cat, null, $noFilter);

        $ways = [];
        if ($hasFilters && $n1 > 0) {
            $ways[] = [
                'key' => 'no-filter',
                'label' => 'Hapus filter, tetap cari “'.$search.'”',
                'n' => $n1,
                'href' => $noFilterHref,
            ];
        }
        if ($n2 > 0) {
            // Tautan "Lihat semua" panel cari global: halaman daftar HTML /{type}/vendor?q=…,
            // BUKAN /cari (itu endpoint JSON panel header). Pengunjung tanpa JS pun sampai ke
            // daftar dengan kartu.
            $ways[] = [
                'key' => 'global',
                'label' => 'Cari “'.$search.'” di semua vendor',
                'n' => $n2,
                'href' => $globalHref,
            ];
        }
        if ($hasFilters && $n3 > 0) {
            $ways[] = [
                'key' => 'no-query',
                'label' => "Hapus pencarian, tetap pakai filter",
                'n' => $n3,
                'href' => $noQHref,
            ];
        }
        // 4. Tanpa filter sama sekali (q saja yang menyaring): q dibuang → daftar ini tanpa q
        //    (filter & area kosong, urutan tetap), jumlahnya = total daftar itu. Hanya bila q
        //    memang satu-satunya penyaring & daftar tanpa q punya hasil (hidup: tanpa q tidak
        //    pernah keadaan kosong pencarian; daftar kosong = 0 → tidak ditawarkan).
        if (! $hasFilters && $search !== '') {
            // Tanpa filter: q satu-satunya penyaring. Buang q → halaman ini tanpa q (/{type}/{cat}
            // + urut; di semua vendor /{type}/vendor + kategori terpilih). Jumlahnya = total
            // halaman tujuan itu; 0 → tidak ditawarkan. Label & n dirender sebagai
            // "Lihat semua {noun} (N)" oleh blade (span .n).
            $allNoQ = $noQTotal();
            if ($allNoQ > 0) {
                $ways[] = [
                    'key' => 'all',
                    'label' => 'Lihat semua '.$noun,
                    'n' => $allNoQ,
                    'href' => $all ? $path(null, $sort) : Present::listingPath($type, $cat, null, $sort, $asQuery),
                ];
            }
        }

        // Formulir "Biar kami carikan": prefill biasa (jenis, area, kategori, tamu, budget, teks
        // filter "di {Area}, {filter}") + kata yang dicari. Teks "Yang kamu cari" sudah memuat
        // area & filter lain (prefill['cari']), jadi cukup ditambah q — mis. "Venue pernikahan,
        // outdoor, di Jakarta Selatan. Mencari: zzznotfound."
        $pre = $prefill;
        $base = rtrim((string) ($pre['cari'] ?? ''), '.');
        $pre['cari'] = ($base !== '' ? $base.'. ' : '').'Mencari: “'.$search.'”.';

        // Chip kata populer: pencarian kata itu di daftar ini, filter aktif (area + filter lain)
        // tetap; tautan sama bentuknya dengan cara tautan chip di daftar ini dibentuk. Hanya chip
        // yang memberi ≥ 1 hasil dengan filter aktif: hitungan dengan aturan Pages::countFor yang
        // sama dengan jalan keluar 3 (area sebagai argumen terpisah — null di semua vendor karena
        // Pages::countFor($type, null, …) hanya mengenal terverifikasi & area, filter khas
        // kategori tidak menyaring daftar semua vendor — filter aktif + kata; urutan tidak
        // mengubah hitungan). Urutan config dipertahankan, maks. POPULAR_LIMIT chip tampil.
        $popular = [];
        foreach (self::popular($cat) as $term) {
            if ($count($areaArg3, $countArg + ['q' => $term]) < 1) {
                continue;
            }
            $popular[] = ['label' => $term, 'href' => $all ? $path(null, $areaQuery + $keepArg + $sort + ['q' => $term]) : $path(implode(',', $keepAreas), $keepArg + $sort + ['q' => $term])];
            if (count($popular) >= self::POPULAR_LIMIT) {
                break;
            }
        }

        // Saran salah ketik "Maksud kamu: …?" (card P3c-3): koreksi dari Suggest::forChip pada jenis
        // acara halaman ini. Tautan = halaman ini dengan q diganti (filter, area & urutan tetap),
        // bentuk yang sama dengan chip kata populer. null kalau tak ada saran.
        $suggestion = null;
        $fix = \App\Search\Suggest::forChip($search, $type);
        if ($fix !== null) {
            $suggestion = [
                'q' => $fix,
                'href' => $all ? $path(null, $areaQuery + $keepArg + $sort + ['q' => $fix]) : $path(implode(',', $keepAreas), $keepArg + $sort + ['q' => $fix]),
            ];
        }

        return [
            'q' => $search,
            'noun' => $noun,
            'suggestion' => $suggestion,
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
