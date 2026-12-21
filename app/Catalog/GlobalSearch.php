<?php

namespace App\Catalog;

/**
 * Pencarian global di header situs (card #16, P3b): endpoint JSON /cari dan isi panel header.
 * Pencocokan vendor memakai App\Catalog\Search (card #15) — tidak ada pencocok kedua: kueri
 * yang sama menghasilkan vendor yang sama dengan /{type}/vendor?q=…, termasuk aturan "hanya
 * vendor yang tampil di daftar publik" (Catalog::vendorsOf + Search::filter).
 *
 * Kelompok hasil:
 * - Kategori & area: "Venue di Wedding · 18" (→ /wedding/vendor?kategori=venue&q=…),
 *   "{Kategori} · {Area} · 4" (→ /wedding/vendor?kategori=venue&area=jakarta-selatan&q=…),
 *   "Area · Jakarta Selatan · 12" (→ /wedding/vendor?area=jakarta-selatan&q=…).
 * - Vendor: maks. VENDOR_LIMIT untuk jenis acara yang dipilih (atau jenis acara dengan hasil
 *   terbanyak saat "Semua").
 * - Bundle: maks. BUNDLE_LIMIT; judul, nama + kategori + area EO, dan anggota bundle dicocokkan
 *   dengan Search::tokens / Search::fold yang sama.
 * - "Lihat semua hasil 'q'" → /{type}/vendor?q=…; dengan Semua = jenis acara dengan hasil terbanyak.
 *
 * Top-level array adalah bentuk JSON endpoint; header() adalah props untuk panel header di
 * layouts/site.blade.php (jenis acara, jumlah maksimum, kata populer).
 */
final class GlobalSearch
{
    public const VENDOR_LIMIT = 5;

    public const BUNDLE_LIMIT = 3;

    /** Kategori & area: maksimum baris per jenis acara di tab Semua. */
    public const GROUP_LIMIT = 6;

    /** Kategori & area: maksimum baris untuk satu jenis acara yang dipilih. */
    public const GROUP_LIMIT_ONE = 20;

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

        return [
            'action' => '/'.self::DEFAULT_TYPE.'/vendor',
            'types' => $types,
            'default' => self::DEFAULT_TYPE,
            'max' => Search::MAX_LENGTH,
            'vendorLimit' => self::VENDOR_LIMIT,
            'bundleLimit' => self::BUNDLE_LIMIT,
            'popular' => self::popular(),
        ];
    }

    /**
     * Hasil pencarian global. $type = slug jenis acara, atau null/'' untuk Semua.
     */
    public static function search(mixed $query, mixed $type = null, bool $admin = false): array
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
        ];
        if ($hidden || $q === '' || Search::tokens($q) === []) {
            return $out;
        }

        $groups = [];
        $vendors = [];
        $best = null;
        $listLimit = $picked !== null ? self::GROUP_LIMIT_ONE : self::GROUP_LIMIT;
        foreach (self::typesFor($picked) as $t) {
            $cats = Catalog::type($t)['cats'];
            $found = Search::filter(Catalog::vendorsOf($t, null), $q);
            if ($found === []) {
                continue;
            }
            $byCat = [];
            $byArea = [];
            foreach ($found as $v) {
                $byCat[$v['cat']] = ($byCat[$v['cat']] ?? 0) + 1;
                $byArea[$v['area']] = ($byArea[$v['area']] ?? 0) + 1;
            }
            // Kelompok kategori dulu (urutan kategori di halaman jenis acara), lalu area (urutan katalog).
            $rows = [];
            foreach ($cats as $cat) {
                if (! isset($byCat[$cat])) {
                    continue;
                }
                $rows[] = self::catGroup($t, $cat, $byCat[$cat], $q);
            }
            foreach (array_keys(Catalog::areas()) as $area) {
                if (! isset($byArea[$area])) {
                    continue;
                }
                $rows[] = self::areaGroup($t, $area, $byArea[$area], $q);
            }
            $total = count($found);
            $groups[] = [
                'type' => $t,
                'typeName' => self::typeName($t),
                'total' => $total,
                'rows' => array_slice($rows, 0, $listLimit),
                'more' => max(0, count($rows) - $listLimit),
            ];
            if ($best === null || $total > $best['count']) {
                $best = ['type' => $t, 'name' => self::typeName($t), 'count' => $total];
            }
            $vendors = array_merge($vendors, array_map(fn ($v) => self::vendorRow($v, $t), $found));
        }

        // Vendor: mulai dari jenis acara yang dipilih, lalu (untuk Semua) jenis acara dengan
        // hasil terbanyak, sisanya menyusul — maksimum VENDOR_LIMIT dengan satu vendor sekali saja.
        $ordered = self::orderVendors($vendors, $groups, $picked, $best);
        $out['groups'] = $groups;
        $out['vendors'] = array_slice($ordered, 0, self::VENDOR_LIMIT);
        $out['bundles'] = self::bundles($q, $picked);
        $out['best'] = $best;
        $out['seeAll'] = $best === null ? null : [
            'type' => $best['type'],
            'name' => $best['name'],
            'count' => $best['count'],
            'href' => self::seeAllHref($best['type'], $q),
        ];

        return $out;
    }

    /** "Lihat semua" untuk satu jenis acara: halaman semua vendor dengan q. */
    public static function seeAllHref(string $type, string $q): string
    {
        return Present::allVendorsPath($type, ['q' => $q]);
    }

    private static function catGroup(string $type, string $cat, int $count, string $q): array
    {
        $name = Catalog::category($cat)['name'];

        return [
            'kind' => 'cat',
            'label' => $name.' di '.self::typeName($type),
            'meta' => $count,
            'href' => Present::allVendorsPath($type, ['kategori' => $cat, 'q' => $q]),
        ];
    }

    private static function areaGroup(string $type, string $area, int $count, string $q): array
    {
        return [
            'kind' => 'area',
            'label' => 'Area · '.Catalog::area($area)['name'],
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
    private static function orderVendors(array $vendors, array $groups, ?string $picked, ?array $best): array
    {
        $rank = [];
        $order = [];
        foreach ($groups as $g) {
            $order[] = $g['type'];
        }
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
