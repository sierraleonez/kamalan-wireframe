<?php

namespace App\Catalog;

use App\Catalog\Present as P;
use App\Support\SiteContact;

/**
 * Props siap-tampil per halaman, dirender oleh view Blade di resources/views/pages.
 */
final class Pages
{
    public const PER_PAGE = 9;

    /** Kategori di beranda, urutan sama dengan desain. */
    public const HOME_CATS = ['venue', 'catering', 'eo', 'hiburan', 'dekorasi', 'beauty', 'dokumentasi', 'souvenir'];

    private static function base(string $title, string $page, array $extra = []): array
    {
        return ['title' => $title, 'page' => $page] + $extra;
    }

    /** Jenis acara yang menawarkan kategori ini dan sudah punya vendornya, dalam urutan beranda. */
    public static function typesWithCat(string $cat): array
    {
        return array_values(array_filter(array_keys(Catalog::types()), fn ($t) => in_array($cat, Catalog::type($t)['cats'], true) && Catalog::vendorsOf($t, $cat)));
    }

    /* ---------------- beranda ---------------- */

    public static function catRow(?string $type): array
    {
        // Hanya kategori yang sudah punya vendor (di jenis acara ini, atau di jenis acara mana pun untuk beranda).
        $cats = array_values(array_filter($type ? Catalog::type($type)['cats'] : self::HOME_CATS,
            fn ($cat) => $type ? Catalog::vendorsOf($type, $cat) : self::typesWithCat($cat)));

        return array_map(function ($cat, $i) use ($type) {
            $item = ['name' => Catalog::category($cat)['name'], 'icon' => $cat, 'tone' => 'c'.($i % 6 + 1), 'image' => Catalog::image('categories', $cat), 'href' => null, 'choices' => []];
            if ($type) {
                $item['href'] = '/'.$type.'/'.$cat;

                return $item;
            }
            $types = self::typesWithCat($cat);
            if (count($types) === 1) {
                $item['href'] = '/'.$types[0].'/'.$cat;
            } else {
                $item['choices'] = array_map(fn ($t) => ['label' => Catalog::type($t)['name'], 'href' => '/'.$t.'/'.$cat], $types);
            }

            return $item;
        }, $cats, array_keys($cats));
    }

    public static function occasions(): array
    {
        $out = [];
        $i = 0;
        foreach (Catalog::types() as $slug => $t) {
            $out[] = ['name' => $t['name'], 'href' => '/'.$slug, 'blurb' => $t['blurb'], 'tone' => 'o'.(++$i), 'image' => Catalog::image('occasions', $slug)];
        }

        return $out;
    }

    public static function home(): array
    {
        // Isi bagian beranda: pilihan admin (Konten beranda) kalau ada; kalau tidak, otomatis:
        // yang dipromosikan dulu, lalu urutan editorial. Bagian kosong disembunyikan.
        if ($picked = Catalog::homePicks('bundles')) {
            $bundles = array_map(fn ($s) => Catalog::bundle($s), $picked);
        } else {
            $bundles = array_values(Catalog::bundles());
            usort($bundles, fn ($a, $b) => (int) ! empty($b['promoted']) <=> (int) ! empty($a['promoted']));
            $bundles = array_slice($bundles, 0, 3);
        }
        if ($picked = Catalog::homePicks('vendors')) {
            $venues = array_values(array_filter(array_map(fn ($s) => Catalog::vendor($s), $picked), fn ($v) => $v['types']));
        } else {
            $venues = Catalog::vendorsOf('wedding', 'venue');
            Catalog::editorialSort($venues);
            usort($venues, fn ($a, $b) => (int) $b['promoted'] <=> (int) $a['promoted']);
            $venues = array_slice($venues, 0, 4);
        }
        $collections = ($picked = Catalog::homePicks('collections'))
            ? array_map(fn ($s) => Catalog::collection($s), $picked)
            : array_slice(array_values(Catalog::collections()), 0, 3);

        return self::base('Vendor acara di Jabodetabek', 'home', [
            'hero' => Catalog::image('hero'),
            'heroSlides' => Catalog::image('heroSlides') ?? [],
            'heroInterval' => Catalog::data()['images']['heroInterval'] ?? 5,
            'text' => HomeText::all(),
            'occasions' => self::occasions(),
            'cats' => self::catRow(null),
            'bundles' => array_map(fn ($b) => P::bundleCard($b, ! empty($b['promoted']), 'HOME'), $bundles),
            // Tautan kartu ke halaman wedding kalau vendornya melayani wedding, selain itu jenis acara pertamanya.
            'vendors' => array_map(fn ($v, $i) => P::vendorCard($v, in_array('wedding', $v['types'], true) ? 'wedding' : $v['types'][0], $i === 0 && $v['promoted'], 'HOME'), $venues, array_keys($venues)),
            'collections' => array_map(fn ($c, $i) => ['tone' => 'k'.($i % 3 + 1)] + P::collectionTile($c), $collections, array_keys($collections)),
            'bandHref' => '/kasih-tau-kami',
        ]);
    }

    public static function branch(string $type): array
    {
        $t = Catalog::type($type);
        $bundles = array_values(array_filter(Catalog::bundles(), fn ($b) => $b['type'] === $type));
        usort($bundles, fn ($a, $b) => (int) ! empty($b['promoted']) <=> (int) ! empty($a['promoted']));
        $venues = Catalog::vendorsOf($type, 'venue');
        Catalog::editorialSort($venues);
        $promo = null;
        foreach ($venues as $v) {
            if ($v['promoted']) {
                $promo = $v;
                break;
            }
        }
        $featured = array_values(array_filter(array_merge([$promo ?? ($venues[0] ?? null)], array_map(fn ($c) => Catalog::firstEditorial($type, $c), array_slice($t['cats'], 1, 3)))));

        $pick = fn (array $list) => array_map(fn ($v, $i) => P::vendorCard($v, $type, $i === 0 && $v['promoted']), $list, array_keys($list));

        // Tab "Vendor pilihan": Semua (pilihan campuran seperti biasa) + tiap kategori yang punya vendor,
        // urut seperti baris kategori. Tiap tab membawa tautan "Semua … →"-nya sendiri; kartu tiap tab
        // dirender di server, perpindahan tab hanya menampilkan panel yang sudah ada.
        $tabs = [[
            'key' => 'semua',
            'label' => 'Semua',
            'more' => 'Semua vendor '.$t['noun'].' →',
            'href' => '/'.$type.'/vendor',
            'cards' => $pick($featured),
        ]];
        foreach (self::catRow($type) as $c) {
            $cat = basename($c['href']); // baris kategori di halaman jenis acara: /{type}/{cat}
            $list = Catalog::vendorsOf($type, $cat);
            Catalog::editorialSort($list);
            $tabs[] = [
                'key' => $cat,
                'label' => $c['name'],
                // Nama kategori tampil apa adanya ("Semua EO →", "Semua AV / produksi →").
                'more' => 'Semua '.$c['name'].' →',
                'href' => $c['href'],
                'cards' => $pick(array_slice($list, 0, 4)),
            ];
        }

        $h1 = match ($type) {
            'corporate' => 'Dari meeting hingga gathering perusahaan, temukan venue dan vendor dengan informasi kapasitas, fasilitas AV, dan faktur yang jelas.',
            'wedding' => 'Harga Lebih Jelas, Persiapan Pernikahan Lebih Tenang',
            'ulang-tahun' => 'Vendor Ulang Tahun yang Sudah Kami Kunjungi',
            'baby-kids' => 'Pilihan Vendor untuk Momen Si Kecil',
            'social-gathering' => 'Pilihan Vendor untuk Momen Kebersamaan',
            'perayaan' => 'Pilihan untuk Setiap Perayaan',
            default => 'Vendor '.$t['noun'].' yang sudah kami kunjungi.',
        };
        // Jenis acara baru (dibuat di admin): deskripsinya + kalimat umum.
        $lead = match ($type) {
            'wedding' => 'Gedung, catering, dekorasi, hingga dokumentasi untuk akad dan resepsi. Informasi harga, kapasitas, dan detail paket dikonfirmasi langsung kepada vendor.',
            'corporate' => 'Temukan venue untuk berbagai acara perusahaan, mulai dari seminar hingga corporate gathering. Cek kapasitas, harga, dan rincian paket sebelum menentukan pilihan.',
            'ulang-tahun' => 'Setiap usia punya alasan untuk dirayakan. Temukan venue dan vendor untuk ulang tahun anak hingga perayaan setengah abad, dengan informasi harga dan kapasitas yang jelas.',
            'baby-kids' => 'Rayakan momen si kecil, dari baby shower hingga aqiqah dan acara sekolah. Temukan venue dan vendor dengan informasi harga, kapasitas, serta biaya tambahan yang jelas.',
            'social-gathering' => 'Dari arisan santai hingga reuni keluarga besar, temukan venue dan vendor yang cocok untuk momen kebersamaanmu, lengkap dengan informasi harga dan kapasitas.',
            'perayaan' => 'Rayakan setiap momen spesial, dari lamaran hingga wisuda dan anniversary. Temukan venue dan vendor dengan informasi harga, kapasitas, serta biaya tambahan yang jelas.',
            default => $t['blurb'].' Informasi harga, kapasitas, dan detail paket dikonfirmasi langsung kepada vendor.',
        };

        return self::base($t['name'], 'branch', [
            'type' => $type,
            'crumb' => P::crumb([['Beranda', '/'], [$t['name']]]),
            'eyebrow' => $t['name'].' · Jabodetabek',
            'h1' => $h1,
            'lead' => $lead,
            'cats' => self::catRow($type),
            'catsMore' => 'Semua vendor '.$t['noun'].' →',
            'catsHref' => '/'.$type.'/vendor',
            // Pencarian di hero: form GET biasa ke /{type}/vendor?q=… (jalan tanpa JS).
            'search' => [
                'action' => '/'.$type.'/vendor',
                'placeholder' => 'Cari vendor '.mb_strtolower($t['noun']).'…',
                'label' => 'Cari vendor '.mb_strtolower($t['noun']),
            ],
            'bundles' => array_map(fn ($b) => P::bundleCard($b, ! empty($b['promoted'])), array_slice($bundles, 0, 3)),
            'perHead' => $type === 'corporate',
            'vendorTabs' => $tabs,
            'collections' => array_values(array_map(fn ($c, $i) => ['tone' => 'k'.($i % 3 + 1)] + P::collectionTile($c), $cs = array_slice(array_values(array_filter(Catalog::collections(), fn ($c) => $c['type'] === $type)), 0, 3), array_keys($cs))),
            'bandHref' => '/kasih-tau-kami?jenis='.$type,
        ]);
    }

    /* ---------------- listing ---------------- */

    /**
     * Kueri yang sah untuk halaman ini, termasuk urutan. $cat = null untuk halaman semua vendor
     * /{type}/vendor tanpa kategori dipilih: yang masuk hanya filter "Semua" (terverifikasi);
     * pilihan kategori dan area dibaca terpisah.
     */
    public static function listingQuery(string $type, ?string $cat, array $raw): array
    {
        $q = Filters::normalize(Filters::defs($type, $cat), $raw);
        // Nilai query bisa berupa array (?urut[]=harga): hanya string yang sah yang dipakai.
        if (isset($raw['urut']) && is_string($raw['urut']) && isset(Filters::SORTS[$raw['urut']]) && $raw['urut'] !== 'editor') {
            $q['urut'] = $raw['urut'];
        }
        // Pencarian di dalam daftar (?q=): bukan filter, tapi ikut di 'query' supaya terbawa ke
        // tautan, pilihan area, urutan, dan hitungan. Hanya kalau ada kata yang bisa dicari.
        $search = Search::normalize($raw['q'] ?? '');
        if (Search::tokens($search) !== []) {
            $q['q'] = $search;
        }

        return $q;
    }

    /** Pencarian kueri yang sah, atau '' kalau kosong/tidak ada kata. */
    public static function searchQuery(array $raw): string
    {
        $q = Search::normalize($raw['q'] ?? '');

        return Search::tokens($q) === [] ? '' : $q;
    }

    public static function countFor(string $type, ?string $cat, ?string $area, array $q): int
    {
        $list = Search::filter(Catalog::vendorsOf($type, $cat, $area), $q['q'] ?? null);

        return count(Filters::apply($list, Filters::defs($type, $cat), $q));
    }

    /**
     * Jumlah vendor per kategori di halaman semua vendor saat kategori belum dipilih: sama dengan
     * countFor() tiap kategori (dengan filter yang dikenal kategori itu), dan jumlahnya = total baris.
     *
     * @return array<string,int> slug kategori → jumlah
     */
    public static function allCounts(string $type, ?string $area, array $q = []): array
    {
        $out = [];
        foreach (Catalog::type($type)['cats'] as $c) {
            $out[$c] = self::countFor($type, $c, $area, self::listingQuery($type, $c, $q));
        }

        return $out;
    }

    /**
     * Props listing. $cat = kategori, atau null untuk halaman semua vendor /{type}/vendor:
     * - $cat = null, $pick = null: semua kategori digabung (urutan kategori seperti halaman jenis
     *   acara; filter "Semua": area + Hanya terverifikasi);
     * - $cat = null, $pick = 'venue': kategori itu dipilih — hasilnya sama dengan listing kategori
     *   itu sendiri /{type}/venue: filter, urutan, kartu, dan tautannya.
     * Saat dipanggil pertama kali lewat URL, $pick diambil dari $raw['kategori'] (kategori yang
     * tidak dilayani jenis acara ini diabaikan). Alamat halaman semua vendor hanya satu, jadi
     * area ada di query ($raw['area']).
     */
    public static function listing(string $type, ?string $cat, ?string $area, array $raw, int $shown = self::PER_PAGE, ?string $pick = null): array
    {
        $all = $cat === null;
        if ($all) {
            $area = is_string($raw['area'] ?? null) && Catalog::area($raw['area']) ? $raw['area'] : null;
            $pick ??= is_string($raw['kategori'] ?? null) ? $raw['kategori'] : null;
            $pick = $pick !== null && Catalog::hasCategory($type, $pick) ? $pick : null;
        } else {
            $pick = $cat;
        }
        $where = $area ? Catalog::area($area)['name'] : 'Jabodetabek';

        $defs = Filters::defs($type, $pick);
        // Pilihan yang boleh dibawa saat pindah kategori: Hanya terverifikasi + urutan untuk semua
        // kategori; ukuran (kapasitas/harga/tipe) ikut kalau kategorinya punya kunci itu. Pilihan
        // fasilitas khas kategori (catering bebas, halal, …) tidak ikut ke kategori lain.
        $shared = $all ? array_intersect_key($raw, array_flip([...Filters::allBandKeys(), 'terverifikasi', 'urut'])) : [];
        $search = self::searchQuery($raw);
        if ($search !== '') {
            $shared['q'] = $search;
        }
        $q = self::listingQuery($type, $pick, $all ? array_intersect_key($shared, array_flip([...array_column($defs, 'key'), 'q'])) : $raw);
        $sort = $q['urut'] ?? 'editor';
        $cats = $pick !== null ? [$pick] : Catalog::type($type)['cats'];

        // Tiap kategori difilter & diurutkan dengan aturan kategorinya sendiri (promosi di depan),
        // lalu digabung berurutan sesuai kategori. Pilihan urut selain editorial mengurutkan ulang
        // gabungan secara stabil; promosi pertama tetap paling atas.
        $base = [];
        $results = [];
        $promo = null;
        foreach ($cats as $c) {
            $cq = $all ? self::listingQuery($type, $c, $shared) : $q;
            $of = Catalog::vendorsOf($type, $c, $area);
            $base = array_merge($base, $of);
            $list = Filters::apply(Search::filter($of, $cq['q'] ?? null), Filters::defs($type, $c), $cq);
            Filters::sort($list, $all ? ($cq['urut'] ?? 'editor') : $sort);
            $p = null;
            foreach ($list as $i => $v) {
                if ($v['promoted']) {
                    $p = $v;
                    array_splice($list, $i, 1);
                    array_unshift($list, $v);
                    break;
                }
            }
            // Promosi kategori pertama jadi promosi halaman (paling atas); yang lain tetap di depan
            // kategorinya, dan untuk urutan editorial ikut urutannya.
            $promo ??= $p;
            $results = array_merge($results, $list);
        }
        if ($all && $sort !== 'editor') {
            $rest = array_values(array_filter($results, fn ($v) => $promo === null || $v !== $promo));
            Filters::sort($rest, $sort);
            $results = $promo === null ? $rest : array_merge([$promo], $rest);
        }

        $typeName = Catalog::type($type)['name'];
        $typeNoun = Catalog::type($type)['noun'];
        $catName = $pick !== null ? Catalog::category($pick)['name'] : null;
        $h1Noun = $pick !== null ? (Catalog::category($pick)['h1'][$type] ?? $catName) : 'Semua vendor '.$typeNoun;
        $act = Filters::active($defs, $q);
        $total = count($results);
        $zero = $total === 0;
        $thin = $total > 0 && $total <= 3 && count($act) > 0;
        $filterQ = array_diff_key($q, ['urut' => 1]);
        // Alamat halaman: biasa /{type}/{cat}/… atau /{type}/vendor?kategori=&area=&…
        $path = fn (?string $a, array $qq = [], ?string $anchor = null) => $all
            ? P::allVendorsPath($type, ['kategori' => $pick, 'area' => $a] + $qq, $anchor)
            : P::listingPath($type, $cat, $a, $qq);

        $chips = [];
        if ($area) {
            $chips[] = ['label' => $where, 'href' => $path(null, $q), 'key' => 'area'];
        }
        foreach ($act as $d) {
            $chips[] = ['label' => Filters::chipLabel($d, $q), 'href' => $path($area, array_diff_key($q, [$d['key'] => 1])), 'key' => $d['key']];
        }

        $crumb = [['Beranda', '/'], [$typeName, '/'.$type]];
        if ($all) {
            $crumb[] = ['Semua vendor', $pick === null ? null : P::allVendorsPath($type, array_filter(['area' => $area]))];
            if ($pick !== null) {
                $crumb[] = [$catName, $area ? P::allVendorsPath($type, ['kategori' => $pick]) : null];
            }
        } else {
            $crumb[] = [$catName, $area ? '/'.$type.'/'.$cat : null];
        }
        if ($area) {
            $crumb[] = [$where];
        }
        $slice = array_slice($results, 0, $shown);
        $h1 = match (true) {
            // Kategori: tanpa area = nama kategorinya sendiri; dengan area: "… di {Area}".
            $pick !== null => mb_strtolower($catName) === mb_strtolower($h1Noun) ? $h1Noun : $h1Noun.' di '.$where,
            $area !== null => $h1Noun.' di '.$where,
            default => $h1Noun,
        };
        $title = $pick !== null ? $h1Noun.' di '.$where : $h1Noun;

        // Halaman semua vendor membawa judul/ringkasan sebagai meta (canonical + OG) lewat share(),
        // sama seperti halaman detail. Kategori yang sah (?kategori=venue) punya halaman sendiri
        // /{type}/{cat}: kanonik & ringkasannya milik halaman kategori itu, bukan /{type}/vendor.
        $share = match (true) {
            ! $all => [],
            $pick !== null => self::share(
                P::listingPath($type, $pick),
                $h1,
                'Daftar '.(count($base) ? count($base).' ' : '').mb_strtolower($catName).' '.mb_strtolower($typeNoun).' di '.$where,
            ),
            default => self::share(
                P::allVendorsPath($type),
                $h1,
                'Daftar '.(count($base) ? count($base).' ' : '').'vendor '.mb_strtolower($typeNoun).' di '.$where.' — venue, catering, dekorasi, dokumentasi, hingga hiburan.',
            ),
        };

        return self::base($title, 'listing', $share + [
            'all' => $all,
            'type' => $type,
            'typeNoun' => $typeNoun,
            'cat' => $pick,
            'area' => $area,
            'crumb' => P::crumb($crumb),
            'banner' => $pick !== null ? Catalog::image('categoryHeroes', $pick) : null,
            'eyebrow' => count($base).' '.($pick === null ? 'vendor '.mb_strtolower($typeNoun) : mb_strtolower($catName)).' · '.$where,
            'h1' => $h1,
            'intro' => $zero ? null : ($pick === null ? Copy::allIntro($type, $area, count($base)) : Copy::listingIntro($type, $pick, $area, count($base))),
            'catNoun' => $pick === null ? 'vendor' : mb_strtolower($catName),
            'query' => $q,
            'basePath' => $path($area),
            'areaOptions' => array_values(array_map(fn ($a) => ['value' => $a['slug'], 'label' => $a['name'], 'short' => $a['short'], 'href' => $path($a['slug'], $q)], Catalog::areas())),
            'allAreasHref' => $all ? $path(null, $q, 'daftar') : $path(null, $q),
            'filters' => Filters::public($defs, $q),
            'activeCount' => count($act) + ($area ? 1 : 0),
            'chips' => $chips,
            'resetHref' => $path(null, isset($q['urut']) ? ['urut' => $q['urut']] : []),
            'sort' => $sort,
            'sorts' => array_map(fn ($k, $l) => ['value' => $k, 'label' => $l], array_keys(Filters::SORTS), Filters::SORTS),
            'total' => $total,
            'shown' => min($shown, $total),
            'results' => array_map(fn ($v, $i) => P::vendorCard($v, $type, $i === 0 && $promo !== null && $v['slug'] === $promo['slug'] && $v['cat'] === $promo['cat']), $slice, array_keys($slice)),
            'zero' => $zero,
            'thin' => $thin,
            'zeroMessage' => $zero ? [
                'noun' => mb_strtolower($h1Noun),
                'summary' => implode(' · ', array_map(fn ($d) => mb_strtolower(Filters::chipLabel($d, $q)), $act)),
                'where' => $where,
            ] : null,
            'relaxations' => ($zero || $thin) ? self::relaxations($type, $pick, $area, $defs, $filterQ, $total, $q['urut'] ?? null) : [],
            'prefill' => ($zero || $thin) ? self::prefill($type, $pick, $area, $defs, $q) : null,
            'formOptions' => ($zero || $thin) ? self::formOptions() : null,
            'asal' => $path($area, $q),
            'sideLinks' => $zero ? [] : ($pick === null ? self::allSideLinks($type, $area, $shared) : self::sideLinks($type, $pick, $area, $defs, $shared)),
            'bandHref' => '/kasih-tau-kami?'.http_build_query(array_filter(['jenis' => $type, 'kategori' => $pick, 'area' => $area])),
            // Halaman semua vendor: pilihan kategori (Semua + tiap kategori yang punya vendor).
            'catOptions' => $all ? self::catOptions($type, $pick, $area, $shared) : [],
            'catAnchor' => $all ? 'daftar' : null,
            // Pencarian aktif (?q=): '' kalau tidak mencari.
            'search' => $search,
        ]);
    }

    /**
     * Pilihan kategori di halaman semua vendor: "Semua" dulu, lalu tiap kategori jenis acara ini
     * yang punya vendor, dengan jumlahnya pada area + filter bersama yang sedang berlaku (hanya
     * filter yang dikenal kategori itu). href = daftar kategori itu; null untuk yang sedang dipilih.
     * Urutan: Semua, Venue, … seperti halaman jenis acara.
     */
    private static function catOptions(string $type, ?string $pick, ?string $area, array $shared): array
    {
        $keep = array_filter($shared, fn ($v) => $v !== null && $v !== '');
        $out = [[
            'value' => '',
            'label' => 'Semua',
            'count' => self::countFor($type, null, $area, $shared),
            // Dari kategori lain "Semua" kembali ke halaman semua vendor (dengan area, filter
            // bersama, dan pencarian). Di Semua sendiri tetap alamat Semua (bukan null):
            // <option value=""> harus membawa data-href supaya memilihnya dari kategori lain
            // kembali ke halaman ini.
            'href' => P::allVendorsPath($type, array_filter(['area' => $area]) + array_intersect_key($keep, array_flip(['terverifikasi', 'urut', 'q'])), 'daftar'),
        ]];
        foreach (Catalog::type($type)['cats'] as $c) {
            if (! Catalog::vendorsOf($type, $c, $area)) {
                continue;
            }
            $out[] = [
                'value' => $c,
                'label' => Catalog::category($c)['name'],
                'count' => self::countFor($type, $c, $area, self::listingQuery($type, $c, $shared)),
                // Pilihan yang sedang aktif membawa href = null (atribut data-href tidak ditulis).
                'href' => $pick === $c ? null : P::allVendorsPath($type, ['kategori' => $c, 'area' => $area] + $keep, 'daftar'),
            ];
        }

        return $out;
    }

    /** Tautan terkait di halaman semua vendor saat kategori belum dipilih: area dan per kategori. */
    private static function allSideLinks(string $type, ?string $area, array $q = []): array
    {
        $cols = [];
        $noun = mb_strtolower(Catalog::type($type)['noun']);
        $search = $q['q'] ?? null;
        // Tautan area membawa pencarian aktif; jumlahnya mengikuti pencarian itu.
        $n = fn (?string $a) => count(Search::filter(Catalog::vendorsOf($type, null, $a), $search));
        $keep = array_filter(['q' => $search]);
        if ($area) {
            $links = [];
            foreach (Catalog::area($area)['near'] as $a) {
                if ($c = $n($a)) {
                    $links[] = ['label' => 'Semua vendor '.$noun.' di '.Catalog::area($a)['name'], 'href' => P::allVendorsPath($type, ['area' => $a] + $keep), 'count' => $c];
                }
            }
            if ($links) {
                $cols[] = ['title' => 'Area terdekat', 'links' => $links];
            }
        } else {
            $links = [];
            foreach (array_slice(Catalog::areas(), 0, 5) as $a) {
                if ($c = $n($a['slug'])) {
                    $links[] = ['label' => $a['name'], 'href' => P::allVendorsPath($type, ['area' => $a['slug']] + $keep), 'count' => $c];
                }
            }
            if ($links) {
                $cols[] = ['title' => 'Per area', 'links' => $links];
            }
        }
        $cats = array_values(array_filter(Catalog::type($type)['cats'], fn ($c) => $search ? Search::filter(Catalog::vendorsOf($type, $c), $search) : Catalog::vendorsOf($type, $c)));
        if ($cats) {
            $cols[] = [
                'title' => 'Per kategori',
                'links' => array_map(fn ($c) => ['label' => Catalog::category($c)['name'], 'href' => P::allVendorsPath($type, ['kategori' => $c] + $keep), 'count' => null], $cats),
            ];
        }

        return $cols;
    }

    public static function relaxations(string $type, ?string $cat, ?string $area, array $defs, array $q, int $current, ?string $sort = null): array
    {
        $out = [];
        $path = fn (?string $a, array $qq) => $cat === null ? P::allVendorsPath($type, ['area' => $a] + $qq) : P::listingPath($type, $cat, $a, $qq);
        // Pencarian aktif selalu ikut di tautan & hitungan pelonggaran (menghapus filter/area
        // tidak menghapus q; menghapus pencarian mengganti nilai 'q' di $qq).
        $sq = array_filter(['q' => $q['q'] ?? null]);
        $count = fn (?string $ar, array $qq) => count(Filters::apply(Search::filter(Catalog::vendorsOf($type, $cat, $ar), $qq['q'] ?? null), $defs, $qq));
        $with = fn (array $qq) => $qq + $sq + ($sort ? ['urut' => $sort] : []);
        $act = Filters::active($defs, $q);

        foreach ($act as $d) {
            if (! empty($d['ordered'])) {
                $ids = array_column($d['options'], 'id');
                $i = array_search($q[$d['key']], $ids, true);
                if ($i !== false && $i < count($ids) - 1) {
                    $q2 = array_merge($q, [$d['key'] => $ids[$i + 1]]);
                    $out[] = ['pre' => $d['label'].' ', 'strong' => $d['options'][$i + 1]['label'], 'href' => $path($area, $with($q2)), 'n' => $count($area, $q2)];
                }
            }
            $q3 = array_diff_key($q, [$d['key'] => 1]);
            $out[] = ['pre' => 'Hapus ', 'strong' => mb_strtolower(Filters::chipLabel($d, $q)), 'href' => $path($area, $with($q3)), 'n' => $count($area, $q3)];
        }

        // Pencarian adalah salah satu hal yang bisa dilonggarkan: hapus kata kuncinya.
        if (! empty($sq)) {
            $q4 = array_diff_key($q, ['q' => 1]);
            $out[] = ['pre' => 'Hapus ', 'strong' => 'pencarian “'.$sq['q'].'”', 'href' => $path($area, $q4 + ($sort ? ['urut' => $sort] : [])), 'n' => $count($area, $q4), 'search' => true];
        }

        if ($area) {
            $sum = implode(', ', array_map(fn ($d) => Filters::valueLabel($d, $q), $act));
            foreach (Catalog::area($area)['near'] as $a2) {
                $out[] = ['pre' => $sum !== '' ? $sum.' di ' : 'Di ', 'strong' => Catalog::area($a2)['name'], 'href' => $path($a2, $with($q)), 'n' => $count($a2, $q)];
            }
        }

        $out = array_values(array_filter($out, fn ($o) => $o['n'] > $current));
        usort($out, fn ($a, $b) => $b['n'] <=> $a['n']);
        $top = array_slice($out, 0, 4);
        // Menghapus pencarian selalu ditawarkan saat nol hasil (kalau memberi hasil), meskipun
        // pelonggaran filter lain memberi lebih banyak hasil.
        $clear = collect($out)->first(fn ($o) => ! empty($o['search']));
        if ($clear && ! in_array($clear, $top, true)) {
            array_pop($top);
            $top[] = $clear;
        }

        return array_map(fn ($o) => array_diff_key($o, ['search' => 1]), $top);
    }

    private static function prefill(string $type, ?string $cat, ?string $area, array $defs, array $q): array
    {
        $pre = ['jenis' => $type, 'area' => $area ?? '', 'kategori' => $cat ?? '', 'tamu' => '', 'budget' => '', 'tanggal' => '', 'wa' => ''];
        foreach ($defs as $d) {
            if ($d['key'] === 'kapasitas' && isset($q['kapasitas'])) {
                $pre['tamu'] = Filters::valueLabel($d, $q);
            }
            if ($d['key'] === 'harga' && isset($q['harga'])) {
                $pre['budget'] = Filters::valueLabel($d, $q);
            }
        }
        $rest = array_map(fn ($d) => mb_strtolower(Filters::valueLabel($d, $q)), array_filter(Filters::active($defs, $q), fn ($d) => ! in_array($d['key'], ['kapasitas', 'harga'], true)));
        $noun = $cat !== null ? (Catalog::category($cat)['h1'][$type] ?? Catalog::category($cat)['name']) : 'Semua vendor '.Catalog::type($type)['noun'];
        $pre['cari'] = $noun.($rest ? ', '.implode(', ', $rest) : '').'.';

        return $pre;
    }

    private static function sideLinks(string $type, string $cat, ?string $area, array $defs, array $q = []): array
    {
        $cols = [];
        $h1 = Catalog::category($cat)['h1'][$type] ?? Catalog::category($cat)['name'];
        $search = $q['q'] ?? null;
        // Tautan samping ikut mempertahankan pencarian aktif; hitungannya mengikuti pencarian itu.
        $keep = array_filter(['q' => $search]);
        $n = fn (?string $a) => count(Search::filter(Catalog::vendorsOf($type, $cat, $a), $search));

        if ($area) {
            $links = [];
            foreach (Catalog::area($area)['near'] as $a) {
                if ($c = $n($a)) {
                    $links[] = ['label' => $h1.' di '.Catalog::area($a)['name'], 'href' => P::listingPath($type, $cat, $a, $keep), 'count' => $c];
                }
            }
            if ($links) {
                $cols[] = ['title' => 'Area terdekat', 'links' => $links];
            }
        } else {
            $links = [];
            foreach (array_slice(Catalog::areas(), 0, 5) as $a) {
                if ($c = $n($a['slug'])) {
                    $links[] = ['label' => $a['name'], 'href' => P::listingPath($type, $cat, $a['slug'], $keep), 'count' => $c];
                }
            }
            if ($links) {
                $cols[] = ['title' => 'Per area', 'links' => $links];
            }
        }

        foreach ($defs as $d) {
            if ($d['key'] !== 'kapasitas') {
                continue;
            }
            $base = Search::filter(Catalog::vendorsOf($type, $cat, $area), $search);
            $links = [];
            foreach ($d['options'] as $o) {
                $n = count(array_filter($base, fn ($v) => ($d['test'])($v, $o['id'])));
                if ($n) {
                    $links[] = ['label' => $o['label'].' '.P::guestWord($type), 'href' => P::listingPath($type, $cat, $area, ['kapasitas' => $o['id']] + $keep), 'count' => $n];
                }
            }
            if ($links) {
                $cols[] = ['title' => $type === 'corporate' ? 'Jumlah peserta lain' : 'Kapasitas lain', 'links' => $links];
            }
        }

        $colls = array_values(array_filter(Catalog::collections(), fn ($c) => $c['type'] === $type && $c['cat'] === $cat));
        if ($colls) {
            $cols[] = ['title' => 'Koleksi terkait', 'links' => array_map(fn ($c) => ['label' => $c['short'], 'href' => '/koleksi/'.$c['slug'], 'count' => null], $colls)];
        }

        $others = array_slice(array_values(array_filter(Catalog::type($type)['cats'], fn ($c) => $c !== $cat)), 0, 4);
        $cols[] = [
            'title' => 'Kategori lain'.($area ? ' di '.Catalog::area($area)['short'] : ''),
            'links' => array_map(fn ($c) => ['label' => Catalog::category($c)['name'], 'href' => P::listingPath($type, $c, $area), 'count' => null], $others),
        ];

        return $cols;
    }

    /* ---------------- bagikan ---------------- */

    /**
     * Tautan untuk dibagikan ke teman: URL kanonik bersih tanpa kode referral.
     * Kode referral hanya ikut di tombol hubungi vendor/EO. Ikut membentuk meta
     * Open Graph supaya pratinjau tautan di WhatsApp rapi.
     *
     * @return array{share: array, og: array}
     */
    public static function share(string $path, string $title, string $summary): array
    {
        $url = url($path);
        $text = $title.' — '.$summary.'. Lihat di Kamalan:';

        return [
            'share' => ['url' => $url, 'title' => $title, 'text' => $text, 'wa' => 'https://wa.me/?text='.rawurlencode($text.' '.$url)],
            'og' => ['title' => $title.' — Kamalan Event Hub', 'description' => $text, 'url' => $url],
        ];
    }

    /** Foto untuk pratinjau link (WhatsApp dll.): ukuran gallery, dengan dimensinya. */
    private static function ogImage(array $img): array
    {
        $w = min($img['width'], (int) config('media.vendor_sizes.gallery'));

        return ['url' => url($img['gallery']), 'width' => $w, 'height' => $img['width'] ? (int) round($img['height'] * $w / $img['width']) : 0];
    }

    /* ---------------- detail ---------------- */

    public static function detail(string $type, array $v): array
    {
        $cat = Catalog::category($v['cat']);
        $area = Catalog::area($v['area']);
        $summary = implode(', ', array_filter([$v['hood'], P::capText($v, $type), 'mulai '.P::priceFrom($v)]));

        $tags = [];
        if ($v['setting'] && in_array($v['cat'], ['venue', 'dekorasi', 'av-produksi'], true)) {
            $tags[] = P::settingText($v['setting']);
        }
        foreach ([['cateringBebas', 'Catering bebas'], ['transit', 'Ruang transit'], ['av', 'AV in-house']] as [$k, $label]) {
            if (! empty($v[$k])) {
                $tags[] = $label;
            }
        }
        if (($v['halal'] ?? 'unknown') === 'certified') {
            $tags[] = 'Halal';
        }
        if ($v['bus'] >= 3 && $v['cat'] === 'venue') {
            $tags[] = 'Parkir bus';
        }

        // Jenis acara yang dilayani (untuk tautan, breadcrumb dan pesan WhatsApp per acara).
        $occasions = [];
        foreach ($v['types'] as $o) {
            $t = Catalog::type($o);
            $occasions[] = [
                'slug' => $o,
                'name' => $t['name'],
                'phrase' => $t['phrase'],
                'href' => P::vendorPath($v, $o),
                'url' => url(P::vendorPath($v, $o)),
                'crumbHref' => '/'.$o,
                'catHref' => '/'.$o.'/'.$v['cat'],
                'areaHref' => P::listingPath($o, $v['cat'], $v['area']),
                'wa' => P::goHref($v['ref'], $o, 'DETAIL'),
            ];
        }

        $bundles = array_values(array_filter(Catalog::bundles(), fn ($b) => $b['type'] === $type && ($b['eo'] === $v['slug'] || in_array($v['slug'], array_column($b['members'], 1), true))));
        $similar = array_values(array_filter(Catalog::vendorsOf($type, $v['cat']), fn ($x) => $x['slug'] !== $v['slug']));
        usort($similar, fn ($a, $b) => [(int) ($a['area'] !== $v['area']), abs($a['price'] - $v['price'])] <=> [(int) ($b['area'] !== $v['area']), abs($b['price'] - $v['price'])]);
        $similar = array_slice($similar, 0, 4);
        $sameArea = $similar && ! array_filter($similar, fn ($x) => $x['area'] !== $v['area']);

        $words = Copy::writeup($v);

        $share = self::share(P::vendorPath($v, $type), $v['name'], $summary);
        if ($v['images']) {
            $share['og']['image'] = self::ogImage($v['images'][0]);
        }

        return self::base($v['name'], 'detail', $share + [
            'type' => $type,
            'saveKey' => P::savedKey('v', $type, $v['slug']),
            'crumb' => P::crumb([['Beranda', '/'], [Catalog::type($type)['name'], '/'.$type], [$cat['name'], '/'.$type.'/'.$v['cat']], [$area['name'], P::listingPath($type, $v['cat'], $v['area'])], [$v['name']]]),
            'eyebrow' => $cat['name'].' · '.P::place($v),
            'name' => $v['name'],
            'verifiedMonth' => P::verifiedMonth($v),
            'vendorRef' => ['id' => $v['id'], 'slug' => $v['slug'], 'rating' => $v['rating'] ?? null],
            'photos' => $v['photos'],
            'gallery' => $v['images'],
            'tones' => ['s1', 's2', 's3', 's4'],
            'tags' => $tags,
            // Teks deskripsi dikosongkan admin: tidak ada paragraf pembuka/isi (tetap '', bukan null).
            'lead' => $words[0] ?? '',
            'hasWriteup' => $words !== [],
            'paras' => array_slice($words, 1),
            'facts' => Copy::facts($v),
            'occasions' => $occasions,
            'active' => $type,
            'includedNote' => 'Rincian dari pengelola, per September 2026.',
            'facilities' => Copy::facilities($v),
            'packages' => $v['packages'] ?? [],
            'location' => Copy::locationLine($v),
            'mapLabel' => P::place($v),
            'address' => $v['address'],
            // Kosong sengaja ([] / '') tidak diisi template; template hanya untuk vendor lama (null).
            'faqs' => ($v['faqs'] ?? null) === null ? Copy::faqs($v) : ($v['faqs'] ?? []),
            'cta' => [
                'label' => 'Mulai dari',
                'price' => P::priceLong($v),
                'note' => ($v['priceNote'] ?? null) === null ? P::priceNote($v) : (string) ($v['priceNote'] ?? ''),
                'wa' => P::goHref($v['ref'], $type, 'DETAIL'),
                'waLabel' => 'Hubungi via WhatsApp',
                'refCode' => P::refCode($v['ref'], 'DETAIL'),
                'messageName' => $v['name'],
                'phrase' => Catalog::type($type)['phrase'],
                'foot' => null,
                'socials' => array_values(array_filter([
                    $v['ig'] !== '' ? ['label' => 'Instagram', 'href' => 'https://instagram.com/'.ltrim($v['ig'], '@')] : null,
                    $v['web'] !== '' ? ['label' => 'Website', 'href' => 'https://'.$v['web']] : null,
                ])),
            ],
            'mbar' => ['label' => 'Mulai dari', 'price' => P::priceFrom($v), 'wa' => P::goHref($v['ref'], $type, 'DETAIL'), 'waLabel' => 'Hubungi via WhatsApp'],
            'bundlesTitle' => 'Paket yang memakai '.mb_strtolower($cat['name']).' ini',
            'bundles' => array_map(fn ($b) => P::bundleCard($b, ! empty($b['promoted']), 'DETAIL'), array_slice($bundles, 0, 3)),
            'similarTitle' => $sameArea ? $cat['name'].' lain di '.$area['name'] : $cat['name'].' lain yang mirip',
            'similar' => array_map(fn ($x) => P::vendorCard($x, $type, false, 'DETAIL'), $similar),
        ]);
    }

    /* ---------------- bundle ---------------- */

    public static function bundle(array $b): array
    {
        $eo = Catalog::vendor($b['eo'] ?? '');
        $members = [];
        foreach ($b['members'] as [$mcat, $slug]) {
            $v = $slug ? Catalog::vendor($slug) : null;
            if (! $v) {
                continue;
            }
            $members[] = [
                'key' => $v['slug'],
                'chip' => Catalog::category($mcat)['name'],
                'name' => $v['name'],
                'href' => P::vendorPath($v, $b['type']),
                'tone' => P::tone($v['slug']),
                'img' => P::cover($v),
                'meta' => implode(' · ', array_filter([$v['hood'], P::capText($v, $b['type'])])),
                'more' => 'Lihat '.mb_strtolower(Catalog::category($mcat)['name']).' →',
            ];
        }
        $catList = implode(', ', array_map(fn ($m) => mb_strtolower(Catalog::category($m[0])['name']), $b['members']));
        $summary = implode(', ', array_filter([
            implode(' + ', array_map(fn ($m) => Catalog::category($m[0])['name'], $b['members'])),
            Catalog::area($b['area'])['name'],
            P::bundlePrice($b),
            $eo ? 'oleh '.$eo['name'] : null,
        ]));
        $price = $b['perHead'] ? 'Rp '.$b['priceMin'].' rb' : 'Rp '.$b['priceMin'].' – '.$b['priceMax'].' juta';

        $share = self::share(P::bundlePath($b), $b['title'], $summary);
        $cover = null;
        foreach ($b['members'] as [, $slug]) {
            if ($slug && ($mv = Catalog::vendor($slug)) && $mv['images']) {
                $cover = $mv['images'][0];
                $share['og']['image'] = self::ogImage($cover);
                break;
            }
        }

        return self::base($b['title'], 'bundle', $share + [
            'cover' => $cover,
            'type' => $b['type'],
            'saveKey' => P::savedKey('b', $b['type'], $b['slug']),
            'crumb' => P::crumb([['Beranda', '/'], [Catalog::type($b['type'])['name'], '/'.$b['type']], ['Bundle', '/'.$b['type'].'/bundle'], [$b['title']]]),
            'eyebrow' => 'Bundle · '.Catalog::area($b['area'])['name'],
            'name' => $b['title'],
            'promo' => ! empty($b['promoted']),
            'eo' => $eo ? ['name' => $eo['name'], 'href' => P::vendorPath($eo, $b['type'])] : null,
            'lead' => 'Satu kontak untuk '.count($b['members']).' vendor. EO yang mengoordinasi '.$catList.' sampai hari-H, jadi kamu bicara ke satu orang, bukan '.count($b['members']).'.',
            'facts' => array_values(array_filter([
                ['Tamu', $b['perHead'] ? 'min. '.$b['minGuests'] : $b['guests'].' pax'],
                ['Vendor', (string) count($b['members'])],
                ['Area', Catalog::area($b['area'])['name']],
                ['Harga berlaku', $b['validity']],
            ])),
            'members' => $members,
            'included' => $b['included'],
            'excluded' => $b['excluded'],
            'cta' => [
                'label' => $b['perHead'] ? 'Per peserta, mulai dari' : 'Kisaran harga paket',
                'price' => $price,
                'note' => $b['perHead'] ? 'Minimum '.$b['minGuests'].' peserta; di bawah itu dihitung minimum' : 'Untuk '.$b['guests'].' pax; tamu tambahan dihitung per orang',
                'wa' => P::goHref($b['ref'], $b['type'], 'BUNDLE'),
                'waLabel' => 'Hubungi EO via WhatsApp',
                'refCode' => P::refCode($b['ref'], 'BUNDLE'),
                'messageName' => $b['title'],
                'phrase' => Catalog::type($b['type'])['phrase'],
                'foot' => 'Harga dari '.($eo['name'] ?? 'EO').', berlaku per '.$b['validity'].'.',
                'socials' => [],
            ],
            'mbar' => ['label' => $b['perHead'] ? 'Per peserta' : 'Mulai dari', 'price' => $b['perHead'] ? 'Rp '.$b['priceMin'].' rb' : 'Rp '.$b['priceMin'].' jt', 'wa' => P::goHref($b['ref'], $b['type'], 'BUNDLE'), 'waLabel' => 'Hubungi EO'],
        ]);
    }

    public static function bundles(?string $type): array
    {
        $types = $type ? [$type] : array_keys(Catalog::types());
        $sections = [];
        foreach ($types as $t) {
            $list = array_values(array_filter(Catalog::bundles(), fn ($b) => $b['type'] === $t));
            if (! $list) {
                continue;
            }
            usort($list, fn ($a, $b) => (int) ! empty($b['promoted']) <=> (int) ! empty($a['promoted']));
            $sections[] = [
                'eyebrow' => Catalog::type($t)['name'],
                'title' => $t === 'corporate' ? 'Dihargai per peserta' : 'Paket '.Catalog::type($t)['noun'],
                'cards' => array_map(fn ($b) => P::bundleCard($b, ! empty($b['promoted'])), $list),
            ];
        }

        return self::base('Bundle', 'bundles', [
            'crumb' => P::crumb($type ? [['Beranda', '/'], [Catalog::type($type)['name'], '/'.$type], ['Bundle']] : [['Beranda', '/'], ['Bundle']]),
            'h1' => 'Satu kontak, semua vendornya',
            'lead' => 'Paket yang disusun EO dari vendor rekanan mereka sendiri. Kamu bicara ke satu orang, bukan lima.',
            'sections' => $sections,
            'empty' => ! $sections,
            'bandHref' => '/kasih-tau-kami'.($type ? '?jenis='.$type : ''),
        ]);
    }

    /* ---------------- koleksi ---------------- */

    public static function collectionPicks(array $c): array
    {
        return array_slice($c['picks'], 0, 7);
    }

    public static function collections(): array
    {
        $sections = [];
        foreach (array_keys(Catalog::types()) as $t) {
            $cards = [];
            foreach (Catalog::collections() as $c) {
                if ($c['type'] !== $t) {
                    continue;
                }
                $cards[] = ['tone' => 'k'.(count($cards) % 3 + 1)] + P::collectionTile($c) + ['meta' => count(self::collectionPicks($c)).' pilihan'];
            }
            if ($cards) {
                $sections[] = ['eyebrow' => Catalog::type($t)['name'], 'title' => 'Untuk '.Catalog::type($t)['noun'], 'cards' => $cards];
            }
        }

        return self::base('Koleksi', 'collections', [
            'crumb' => P::crumb([['Beranda', '/'], ['Koleksi']]),
            'sections' => $sections,
        ]);
    }

    public static function collection(array $c): array
    {
        $items = [];
        foreach (self::collectionPicks($c) as $i => $slug) {
            $v = Catalog::vendor($slug);
            $items[] = [
                'rank' => $i + 1,
                'key' => P::savedKey('v', $c['type'], $v['slug']),
                'name' => $v['name'],
                'href' => P::vendorPath($v, $c['type']),
                'tone' => P::tone($v['slug']),
                'img' => P::cover($v),
                'meta' => implode(' · ', array_filter([P::place($v, short: true), P::capText($v, $c['type'])])),
                'price' => 'Mulai '.P::priceFrom($v),
                'blurb' => Copy::highlight($v, $c['type']),
                'wa' => P::goHref($v['ref'], $c['type'], 'KOLEKSI'),
            ];
        }
        $title = count($items).' '.mb_strtolower(mb_substr($c['title'], 0, 1)).mb_substr($c['title'], 1);

        return self::base($c['short'], 'collection', [
            'crumb' => P::crumb([['Beranda', '/'], ['Koleksi', '/koleksi'], [$c['short']]]),
            'sponsor' => $c['sponsor'] ?? null,
            'tone' => P::tone($c['slug'], 'k', 3),
            'eyebrow' => 'Koleksi · '.Catalog::type($c['type'])['name'],
            'h1' => $title,
            'intro' => $c['intro'],
            'locks' => $c['locks'],
            'items' => $items,
            'outHref' => P::listingPath($c['type'], $c['cat'], $c['area']),
            'outLabel' => 'Lihat semua '.mb_strtolower(Catalog::category($c['cat'])['h1'][$c['type']] ?? Catalog::category($c['cat'])['name']).' di '.($c['area'] ? Catalog::area($c['area'])['name'] : 'Jabodetabek').' →',
        ]);
    }

    /* ---------------- tersimpan ---------------- */

    public static function saved(): array
    {
        return self::base('Tersimpan', 'saved', [
            'empty' => [
                ['label' => 'Venue wedding', 'href' => '/wedding/venue', 'primary' => true],
                ['label' => 'Venue corporate', 'href' => '/corporate/venue', 'primary' => false],
                ['label' => 'Bundle', 'href' => '/bundle', 'primary' => false],
            ],
        ]);
    }

    /** Data kolom tabel perbandingan untuk kunci tersimpan. */
    public static function savedItems(array $keys): array
    {
        $out = [];
        foreach (array_slice($keys, 0, 30) as $key) {
            $p = explode(':', (string) $key);
            if (count($p) !== 3 || ! Catalog::type($p[1])) {
                continue;
            }
            [$kind, $type, $slug] = $p;
            if ($kind === 'v' && ($v = Catalog::vendor($slug)) && in_array($type, $v['types'], true)) {
                $out[] = [
                    'key' => $key, 'name' => $v['name'], 'href' => P::vendorPath($v, $type), 'tone' => P::tone($v['slug']), 'img' => P::cover($v),
                    'kind' => Catalog::type($type)['name'].' · '.Catalog::category($v['cat'])['name'],
                    'area' => P::place($v, short: true),
                    'capacity' => P::capText($v, $type) ?: '—',
                    'price' => P::priceFrom($v),
                    'wa' => P::goHref($v['ref'], $type, 'SAVED'), 'waLabel' => 'WhatsApp',
                ];
            } elseif ($kind === 'b' && ($b = Catalog::bundle($slug)) && $b['type'] === $type) {
                $out[] = [
                    'key' => $key, 'name' => $b['title'], 'href' => P::bundlePath($b), 'tone' => P::tone($b['slug']), 'img' => P::bundleCover($b),
                    'kind' => Catalog::type($type)['name'].' · Bundle',
                    'area' => Catalog::area($b['area'])['name'],
                    'capacity' => $b['guests'].' '.P::guestWord($type),
                    'price' => P::bundlePrice($b),
                    'wa' => P::goHref($b['ref'], $type, 'SAVED'), 'waLabel' => 'Hubungi EO',
                ];
            }
        }

        return $out;
    }

    /* ---------------- form ---------------- */

    public static function formOptions(): array
    {
        $jenis = [];
        foreach (Catalog::types() as $slug => $t) {
            $jenis[] = ['value' => $slug, 'label' => $t['name']];
        }
        $jenis[] = ['value' => 'lainnya', 'label' => 'Lainnya'];

        return [
            'jenis' => $jenis,
            'areas' => array_merge(array_values(array_map(fn ($a) => ['value' => $a['slug'], 'label' => $a['name']], Catalog::areas())), [['value' => 'lainnya', 'label' => 'Di luar Jabodetabek']]),
        ];
    }

    public static function form(array $query): array
    {
        $pre = ['jenis' => '', 'area' => '', 'kategori' => '', 'tamu' => '', 'budget' => '', 'tanggal' => '', 'wa' => '', 'cari' => ''];
        foreach (['jenis', 'area', 'kategori', 'tamu', 'budget'] as $k) {
            $pre[$k] = is_string($query[$k] ?? null) ? $query[$k] : '';
        }
        if ($pre['kategori'] && ($c = Catalog::category($pre['kategori']))) {
            $pre['cari'] = ($c['h1'][$pre['jenis']] ?? $c['name']).'.';
        }

        return self::base('Kasih tau kami', 'form', ['prefill' => $pre, 'options' => self::formOptions()]);
    }

    public static function success(?array $sent): array
    {
        return self::base('Terkirim', 'form', ['sent' => $sent]);
    }

    /** Form pendaftaran vendor: pilihan kategori dan area. */
    public static function vendorForm(): array
    {
        $cats = array_values(array_map(fn ($c) => ['value' => $c['slug'], 'label' => $c['name']], Catalog::data()['categories']));
        $cats[] = ['value' => 'lainnya', 'label' => 'Lainnya'];

        return self::base('Daftarkan usaha', 'form', ['options' => ['categories' => $cats, 'areas' => self::formOptions()['areas']]]);
    }

    public static function vendorDone(?array $sent): array
    {
        return self::base('Pendaftaran terkirim', 'form', ['sent' => $sent]);
    }

    public static function notFound(): array
    {
        return self::base('Tidak ditemukan', 'notfound', ['cats' => self::catRow(null), 'bandHref' => '/kasih-tau-kami']);
    }

    /* ---------------- bersama ---------------- */

    public static function footer(): array
    {
        $occ = [];
        foreach (Catalog::types() as $slug => $t) {
            $occ[] = ['label' => $t['name'], 'href' => '/'.$slug];
        }

        return [
            // Hanya tautan ke halaman yang sudah punya vendor.
            'wedding' => array_map(fn ($c) => ['label' => Catalog::category($c)['name'], 'href' => '/wedding/'.$c], array_filter(['venue', 'catering', 'eo', 'dekorasi'], fn ($c) => Catalog::vendorsOf('wedding', $c))),
            'corporate' => array_map(fn ($c) => ['label' => $c === 'av-produksi' ? 'AV & Produksi' : Catalog::category($c)['name'], 'href' => '/corporate/'.$c], array_filter(['venue', 'catering', 'eo', 'av-produksi'], fn ($c) => Catalog::vendorsOf('corporate', $c))),
            'occasions' => $occ,
            'cats' => array_map(fn ($c) => ['label' => Catalog::category($c)['name'], 'href' => '/'.self::typesWithCat($c)[0].'/'.$c], array_filter(self::HOME_CATS, fn ($c) => self::typesWithCat($c))),
            'areas' => array_values(array_filter([
                ['label' => 'Jakarta Selatan', 'href' => '/wedding/venue/jakarta-selatan', 'area' => 'jakarta-selatan'],
                ['label' => 'BSD & Tangerang', 'href' => '/wedding/venue/tangerang-selatan', 'area' => 'tangerang-selatan'],
                ['label' => 'Bekasi', 'href' => '/wedding/venue/bekasi', 'area' => 'bekasi'],
                ['label' => 'Depok', 'href' => '/wedding/venue/depok', 'area' => 'depok'],
            ], fn ($a) => Catalog::vendorsOf('wedding', 'venue', $a['area']))),
            'about' => [
                // 'Tentang kami' (/#tentang) dan 'Kasih tau kami' disembunyikan dari footer (Nov 2026).
                ['label' => 'Daftarkan usaha', 'href' => '/daftarkan-usaha'],
            ],
            // Kolom "Hubungi kami" (Konten beranda → Kontak); tidak tampil kalau semua kosong.
            'contact' => SiteContact::links(Catalog::data()['contact'] ?? SiteContact::fromSettings([])),
        ];
    }
}
