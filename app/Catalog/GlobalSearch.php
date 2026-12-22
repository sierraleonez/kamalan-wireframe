<?php

namespace App\Catalog;

/**
 * Pencarian global di header situs (card #16, P3b): endpoint JSON /cari dan isi panel header.
 * Pencocokan vendor memakai App\Catalog\Search (card #15) — tidak ada pencocok kedua: kueri
 * yang sama menghasilkan vendor yang sama dengan /{type}/vendor?q=…, termasuk aturan "hanya
 * vendor yang tampil di daftar publik" (Catalog::vendorsOf + Search::filter).
 *
 * Kelompok hasil (selalu urutan Kategori & area → Vendor → Bundle → "Lihat semua"):
 * - Kategori & area: SATU blok, maks. GROUP_LIMIT baris (4), apa pun chip jenis acaranya.
 *   Saat Semua, baris kategori dari semua jenis acara diranking lebih dulu, lalu baris area;
 *   di dalam masing-masing: jumlah hasil terbanyak dulu, lalu urutan katalog. Jenis acaranya
 *   tertulis di label: "Venue di Wedding", "Ballroom · Jakarta Selatan · Wedding" — bukan judul
 *   per jenis acara (heading blok hanya satu: "Kategori & area"). Baris menunjuk daftar yang
 *   sama seperti /{type}/vendor?kategori=…&q=… / ?area=…&q=… / ?kategori=…&area=…&q=….
 * - Vendor: maks. VENDOR_LIMIT untuk jenis acara yang dipilih (atau jenis acara dengan hasil
 *   terbanyak saat "Semua").
 * - Bundle: maks. BUNDLE_LIMIT; judul, nama + kategori + area EO, dan anggota bundle dicocokkan
 *   dengan Search::tokens / Search::fold yang sama.
 * - "Lihat semua hasil 'q'" → /{type}/vendor?q=… untuk satu jenis acara yang dipilih; untuk
 *   Semua (tanpa jenis acara) → /cari?q=… (halaman hasil semua jenis acara, card #36), labelnya
 *   tanpa nama jenis acara dan menyebut total vendor yang cocok lintas jenis acara.
 *
 * Bentuk JSON: 'groups' = satu grup ringkasan (atau [] kalau tidak ada hasil):
 *   ['type' => null, 'total' => semua vendor yang cocok, 'rows' => [4 baris maks.],
 *    'more' => sisa baris yang tidak tampil, 'moreText' => '+N lainnya di …',
 *    'counts' => [jenis acara => jumlah vendor cocok]]
 * ('type' => null = gabungan semua jenis acara; counts dipakai untuk hitungan per jenis acara). Baris
 * kategori/area membawa 'type' (jenis acaranya) dan 'typeName'. Dulu bentuknya satu grup per
 * jenis acara, yang membuat "Kategori & area" berulang dan mendorong Vendor ke bawah lipatan.
 * Top-level array adalah bentuk JSON endpoint; header() adalah props untuk panel header di
 * layouts/site.blade.php (jenis acara, jumlah maksimum, kata populer).
 */
final class GlobalSearch
{
    public const VENDOR_LIMIT = 5;

    public const BUNDLE_LIMIT = 3;

    /** Kategori & area: maksimum baris di SATU blok, apa pun chip jenis acaranya. */
    public const GROUP_LIMIT = 4;

    public const DEFAULT_TYPE = 'wedding';

    private static function typeName(string $type): string
    {
        return Catalog::type($type)['name'] ?? $type;
    }

    private static function isType(?string $type): bool
    {
        return $type !== null && Catalog::type($type) !== null;
    }

    /** Jenis acara yang dicari: yang dipilih, atau semua jenis acara (urutan katalog) untuk Semua. */
    private static function typesFor(?string $type): array
    {
        return self::isType($type) ? [$type] : array_keys(Catalog::types());
    }

    /**
     * Kata populer (fixed list, config/catalog.php → search.popular): hanya yang bisa dicari
     * (punya kata) dan tidak lebih dari MAX_LENGTH.
     *
     * @return list<string>
     */
    public static function popular(): array
    {
        $out = [];
        foreach ((array) config('catalog.search.popular', []) as $term) {
            $q = Search::normalize($term);
            if ($q !== '' && Search::tokens($q) !== [] && ! in_array($q, $out, true)) {
                $out[] = $q;
            }
        }

        return $out;
    }

    /**
     * Pencarian disembunyikan saat mode Segera hadir aktif (kecuali untuk admin yang sedang
     * melihat pratinjau situs). Pengunjung tidak boleh melihat hasil/panel apa pun.
     */
    private static function hidden(bool $admin = false): bool
    {
        return \App\Support\ComingSoon::active() && ! $admin;
    }

    /**
     * Props panel header (kolom cari, jenis acara, batas hasil, kata populer). Kosong saat mode
     * Segera hadir aktif: pengunjung tidak boleh melihat/memanggil pencarian.
     */
    public static function header(bool $admin = false): array
    {
        if (self::hidden($admin)) {
            return [];
        }
        $types = [];
        foreach (Catalog::types() as $slug => $t) {
            $types[] = ['slug' => $slug, 'name' => $t['name']];
        }

        // Status kosong (card P3c-3): grid ubin kategori per jenis acara (data sama dengan halaman
        // kategori lewat Pages::catRow) supaya panel bisa menampilkan grid jenis acara yang aktif.
        $grids = [];
        foreach (array_keys(Catalog::types()) as $slug) {
            $grids[$slug] = array_map(fn ($c) => [
                'name' => $c['name'],
                'icon' => $c['icon'],
                'd' => Icons::path($c['icon']),
                'tone' => $c['tone'],
                'href' => $c['href'],
                'image' => $c['image'] ? ['url' => $c['image']['url'], 'alt' => $c['image']['alt']] : null,
            ], Pages::catRow($slug));
        }
        return [
            // Tanpa JS (form GET biasa): Semua → /cari?q=…; chip jenis acara ditangani JS (submit()).
            'action' => '/cari',
            'types' => $types,
            'default' => self::DEFAULT_TYPE,
            'max' => Search::MAX_LENGTH,
            'vendorLimit' => self::VENDOR_LIMIT,
            'bundleLimit' => self::BUNDLE_LIMIT,
            'popular' => self::popular(),
            'grids' => $grids,
            'demand' => '/kasih-tau-kami?cari=',
            'searchPage' => '/cari?',
        ];
    }

    /**
     * Hasil pencarian global. $type = slug jenis acara, atau null/'' untuk Semua.
     * $log = false untuk pencarian internal (mis. Suggest yang menguji kandidat koreksi):
     * tidak pernah mencatat baris search_misses.
     */
    public static function search(mixed $query, mixed $type = null, bool $admin = false, bool $log = true): array
    {
        $q = Search::normalize($query);
        $picked = is_string($type) && self::isType($type) ? $type : null;
        $hidden = self::hidden($admin);
        $out = [
            'q' => $q,
            'type' => $picked,
            'hidden' => $hidden,
            'groups' => [],
            'vendors' => [],
            'bundles' => [],
            // Jenis acara dengan hasil terbanyak (lihat semua saat Semua): null kalau tidak ada hasil.
            'best' => null,
            'seeAll' => null,
            // Hasil kosong (card P3c-3): jenis acara lain yang punya hasil, dan saran ejaan.
            'elsewhere' => null,
            'suggestion' => null,
        ];
        if ($hidden || $q === '' || Search::tokens($q) === []) {
            return $out;
        }

        $vendors = [];
        $rows = [];
        $counts = [];
        $total = 0;
        $best = null;
        $types = [];
        foreach (self::typesFor($picked) as $t) {
            $cats = Catalog::type($t)['cats'];
            $found = Search::filter(Catalog::vendorsOf($t, null), $q);
            if ($found === []) {
                continue;
            }
            $types[] = $t;
            $byCat = [];
            $byArea = [];
            foreach ($found as $v) {
                $byCat[$v['cat']] = ($byCat[$v['cat']] ?? 0) + 1;
                $byArea[$v['area']] = ($byArea[$v['area']] ?? 0) + 1;
            }
            // Baris kategori (urutan kategori di halaman jenis acara) sudah berurutan jumlah
            // menurun; baris area mengikuti urutan katalog. Keduanya diranking lintas jenis acara
            // di bawah (kategori dulu, lalu area; jumlah terbanyak dulu; seri = urutan katalog).
            $catRows = [];
            foreach ($cats as $cat) {
                if (isset($byCat[$cat])) {
                    $catRows[] = self::catGroup($t, $cat, $byCat[$cat], $q);
                }
            }
            usort($catRows, fn ($a, $b) => $b['meta'] <=> $a['meta']);
            array_push($rows, ...$catRows);
            foreach (array_keys(Catalog::areas()) as $area) {
                if (isset($byArea[$area])) {
                    $rows[] = self::areaGroup($t, $area, $byArea[$area], $q);
                }
            }
            $n = count($found);
            $counts[$t] = $n;
            $total += $n;
            if ($best === null || $n > $best['count']) {
                $best = ['type' => $t, 'name' => self::typeName($t), 'count' => $n];
            }
            $vendors = array_merge($vendors, array_map(fn ($v) => self::vendorRow($v, $t), $found));
        }

        // Satu blok "Kategori & area": kategori dulu, lalu area; jumlah hasil terbanyak dulu,
        // seri = urutan katalog (stabil: urutan baris di atas). Maksimum GROUP_LIMIT baris.
        $ranked = $rows;
        usort($ranked, fn ($a, $b) => [$a['kind'] === 'area' ? 1 : 0, -$a['meta']] <=> [$b['kind'] === 'area' ? 1 : 0, -$b['meta']]);
        $shown = array_slice($ranked, 0, self::GROUP_LIMIT);

        $more = max(0, count($ranked) - self::GROUP_LIMIT);
        $groups = $shown === [] ? [] : [[
            'type' => null,
            'total' => $total,
            'rows' => $shown,
            'more' => $more,
            'moreText' => $more > 0
                ? '+'.$more.' lainnya di '.($picked !== null ? self::typeName($picked) : 'semua jenis acara')
                : '',
            'counts' => $counts,
        ]];

        // Bundle dihitung dulu: pencarian yang hanya cocok lewat bundle bukan "tanpa hasil".
        $bundles = self::bundles($q, $picked);
        if ($log && $groups === [] && $bundles === []) {
            \App\Search\SearchMissLog::record($q, 'global', $picked !== null ? ['type' => $picked] : []);
        }

        // Vendor: mulai dari jenis acara yang dipilih, lalu (untuk Semua) jenis acara dengan
        // hasil terbanyak, sisanya menyusul — maksimum VENDOR_LIMIT dengan satu vendor sekali saja.
        $ordered = self::orderVendors($vendors, $types, $picked, $best);
        $out['groups'] = $groups;
        $out['vendors'] = array_slice($ordered, 0, self::VENDOR_LIMIT);
        $out['bundles'] = $bundles;
        $out['best'] = $best;
        // "Lihat semua": untuk jenis acara yang dipilih → daftar jenis acara itu; untuk Semua →
        // halaman hasil semua jenis acara /cari?q=… (card #36). Tanpa hasil: tidak ada tautan.
        $out['seeAll'] = $best === null ? null : ($picked !== null ? [
            'type' => $best['type'],
            'name' => $best['name'],
            'count' => $best['count'],
            'total' => $total,
            'href' => self::seeAllHref($best['type'], $q),
        ] : [
            'type' => null,
            'name' => null,
            'count' => $total,
            'total' => $total,
            'href' => self::allResultsHref($q),
        ]);

        // Card P3c-3: tanpa hasil → "Ada N hasil di {Type} →" (jenis acara lain yang punya hasil)
        // dan saran ejaan "Maksud kamu: …?". Dengan hasil: keduanya tidak pernah dikirim.
        // Saran dihitung SETELAH pencatatan miss di atas, dan Suggest memanggil search(…, log: false)
        // sehingga uji kandidatnya tidak pernah menambah baris search_misses.
        if ($total === 0) {
            $out['elsewhere'] = self::elsewhere($q, $picked);
            $out['suggestion'] = $picked === null ? \App\Search\Suggest::for($q) : \App\Search\Suggest::forChip($q, $picked);
        }

        return $out;
    }

    /**
     * "Ada N hasil di {Type} →": jenis acara dengan hasil terbanyak yang BUKAN chip aktif (atau
     * jenis acara pertama yang punya hasil saat chip "Semua"). null kalau tidak ada jenis acara
     * lain yang punya hasil. href = /cari?q=…&type={slug} (HTML untuk permintaan non-JSON); panel header memakai setType, halaman /cari
     * memakai /cari?q=…&type={slug}.
     */
    private static function elsewhere(string $q, ?string $picked): ?array
    {
        $best = null;
        foreach (array_keys(Catalog::types()) as $t) {
            if ($picked !== null && $t === $picked) {
                continue;
            }
            $n = count(Search::filter(Catalog::vendorsOf($t, null), $q));
            if ($n === 0) {
                continue;
            }
            if ($picked === null) {
                $best = ['type' => $t, 'name' => self::typeName($t), 'count' => $n];
                break; // chip Semua: jenis acara pertama yang punya hasil (urutan katalog).
            }
            if ($best === null || $n > $best['count']) {
                $best = ['type' => $t, 'name' => self::typeName($t), 'count' => $n];
            }
        }
        if ($best === null) {
            return null;
        }
        $best['href'] = '/cari?'.http_build_query(['q' => $q, 'type' => $best['type']]);

        return $best;
    }

    /** "Lihat semua" untuk satu jenis acara: halaman semua vendor dengan q. */
    public static function seeAllHref(string $type, string $q): string
    {
        return Present::allVendorsPath($type, ['q' => $q]);
    }

    /** "Lihat semua" untuk Semua (tanpa jenis acara): halaman hasil semua jenis acara /cari?q=…. */
    public static function allResultsHref(string $q): string
    {
        return '/cari?'.http_build_query(['q' => $q]);
    }

    private static function catGroup(string $type, string $cat, int $count, string $q): array
    {
        $name = Catalog::category($cat)['name'];

        return [
            'kind' => 'cat',
            'type' => $type,
            'typeName' => self::typeName($type),
            'label' => $name.' di '.self::typeName($type),
            'meta' => $count,
            'href' => Present::allVendorsPath($type, ['kategori' => $cat, 'q' => $q]),
        ];
    }

    private static function areaGroup(string $type, string $area, int $count, string $q): array
    {
        return [
            'kind' => 'area',
            'type' => $type,
            'typeName' => self::typeName($type),
            'label' => 'Area · '.Catalog::area($area)['name'].' · '.self::typeName($type),
            'meta' => $count,
            'href' => Present::allVendorsPath($type, ['area' => $area, 'q' => $q]),
        ];
    }

    private static function vendorRow(array $v, string $type): array
    {
        return [
            'kind' => 'vendor',
            'type' => $type,
            'slug' => $v['slug'],
            'name' => $v['name'],
            'cat' => Catalog::category($v['cat'])['name'],
            'area' => Catalog::area($v['area'])['name'],
            'href' => Present::vendorPath($v, $type),
        ];
    }

    /**
     * Urutan vendor: jenis acara pilihan (kalau ada) dulu; untuk Semua, vendor jenis acara
     * dengan hasil terbanyak dulu, lalu sisa jenis acara sesuai urutan katalog.
     */
    private static function orderVendors(array $vendors, array $types, ?string $picked, ?array $best): array
    {
        $rank = [];
        $order = array_values($types);
        if ($picked !== null) {
            $order = [$picked];
        } elseif ($best !== null) {
            $order = array_values(array_unique([$best['type'], ...$order]));
        }
        foreach ($order as $i => $t) {
            $rank[$t] = $i;
        }
        $sorted = $vendors;
        usort($sorted, fn ($a, $b) => ($rank[$a['type']] ?? PHP_INT_MAX) <=> ($rank[$b['type']] ?? PHP_INT_MAX));
        $seen = [];
        $out = [];
        foreach ($sorted as $row) {
            if (! isset($seen[$row['slug']])) {
                $seen[$row['slug']] = true;
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * Bundle yang cocok: token kueri harus muncul di judul, jenis acara, nama/area EO, atau
     * nama/kategori anggota bundle. Hanya jenis acara pilihan, atau semua jenis acara untuk Semua
     * (jenis acara teratas lebih dulu). Maksimum BUNDLE_LIMIT.
     */
    private static function bundles(string $q, ?string $picked): array
    {
        $tokens = Search::tokens($q);
        if ($tokens === []) {
            return [];
        }
        $found = [];
        foreach (Catalog::bundles() as $b) {
            if ($picked !== null && $b['type'] !== $picked) {
                continue;
            }
            $eo = $b['eo'] ? Catalog::vendor($b['eo']) : null;
            $parts = [$b['title'], self::typeName($b['type']), $eo['name'] ?? ''];
            foreach ($b['members'] as [$cat, $slug]) {
                $v = Catalog::vendor($slug);
                $parts[] = $v['name'] ?? '';
                $parts[] = Catalog::category($cat)['name'] ?? '';
            }
            $text = Search::fold(implode(' | ', array_filter(array_map('trim', $parts), fn ($s) => $s !== '')));
            $ok = true;
            foreach ($tokens as $t) {
                if (! str_contains($text, $t)) {
                    $ok = false;
                    break;
                }
            }
            if (! $ok) {
                continue;
            }
            $found[] = [
                'kind' => 'bundle',
                'type' => $b['type'],
                'slug' => $b['slug'],
                'name' => $b['title'],
                'meta' => self::typeName($b['type']).' · '.($eo ? 'oleh '.$eo['name'] : 'Paket bundle'),
                'href' => Present::bundlePath($b),
            ];
        }
        // Jenis acara pilihan: urutan katalog. Semua: promosi dulu, lalu urutan katalog (stabil).
        usort($found, fn ($a, $b) => (int) ! empty(Catalog::bundle($b['slug'])['promoted']) <=> (int) ! empty(Catalog::bundle($a['slug'])['promoted']));

        return array_slice($found, 0, self::BUNDLE_LIMIT);
    }
}
