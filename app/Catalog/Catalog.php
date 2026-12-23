<?php

namespace App\Catalog;

use App\Support\HeroSlides;
use App\Support\ImageStore;
use App\Support\SiteContact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Katalog baca-saja untuk situs publik. Dibangun dari database (diedit lewat /admin) menjadi
 * array dengan bentuk yang sama seperti ekspor prototipe dulu, lalu disimpan sebagai file PHP
 * di bootstrap/cache agar ikut opcache. Model katalog memanggil flush() setiap kali disimpan.
 */
final class Catalog
{
    /**
     * Kata yang sudah dipakai halaman lain di awal URL, jadi tidak boleh jadi slug jenis acara.
     * Rute jenis acara menerima slug apa pun selain ini; yang tidak ada di database jadi 404.
     */
    public const RESERVED = [
        'admin', 'livewire', 'filament', 'storage', 'build', 'brand', 'css', 'js', 'fonts', 'up',
        'go', 'bundle', 'koleksi', 'tersimpan', 'kasih-tau-kami', 'daftarkan-usaha',
        'masuk', 'keluar', 'akun', 'auth', 'privasi', 'syarat-ketentuan', 'ulasan', 'media', 'cari',
    ];

    /**
     * Kata yang tidak boleh jadi slug kategori: segmen kedua URL /{type}/{cat}. "vendor" dipakai
     * halaman semua vendor /{type}/vendor, jadi tidak ada kategori yang boleh memakainya.
     */
    public const RESERVED_CATEGORY = ['vendor'];

    /** Pola rute untuk {type}: slug, kecuali kata di RESERVED. */
    public static function typePattern(): string
    {
        return '(?!(?:'.implode('|', array_map('preg_quote', self::RESERVED)).')(?![a-z0-9-]))[a-z0-9-]+';
    }

    private static ?array $data = null;

    private static bool $flushQueued = false;

    public static function data(): array
    {
        if (self::$data !== null) {
            return self::$data;
        }

        $cache = self::cacheFile();
        if ($cache === null) {
            return self::$data = self::build();
        }

        if (is_file($cache)) {
            $data = require $cache;
            // Cache lama (dibangun sebelum kunci 'search' ada, mis. sebelum P3a ter-deploy) tidak
            // punya teks pencarian: semua kueri akan cocok dengan nol vendor. Anggap basi, bangun ulang.
            if (is_array($data) && array_key_exists('search', $data)) {
                return self::$data = $data;
            }
        }

        $built = self::build();
        $tmp = $cache.'.'.getmypid().'.tmp';
        file_put_contents($tmp, '<?php return '.var_export($built, true).';');
        rename($tmp, $cache);
        self::invalidate($cache);

        return self::$data = $built;
    }

    /** Buang cache; permintaan berikutnya membangun ulang dari database. */
    public static function flush(): void
    {
        self::dropCache();

        // Admin menyimpan relasi (jenis acara, anggota bundle) setelah model induknya; buang sekali
        // lagi di akhir permintaan supaya cache tidak dibangun dari data setengah tersimpan.
        if (! self::$flushQueued && app()->isBooted()) {
            self::$flushQueued = true;
            app()->terminating(function () {
                self::$flushQueued = false;
                self::dropCache();
            });
        }
    }

    private static function dropCache(): void
    {
        self::$data = null;
        $cache = self::cacheFile();
        if ($cache !== null && is_file($cache)) {
            @unlink($cache);
            self::invalidate($cache);
        }
    }

    private static function cacheFile(): ?string
    {
        return config('catalog.file_cache', true) ? base_path('bootstrap/cache/catalog.php') : null;
    }

    /** Dengan opcache.validate_timestamps=0 file baru tidak terbaca tanpa ini. */
    private static function invalidate(string $file): void
    {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }

    /** Susun katalog dari database. Sepuluh query, tanpa N+1. */
    public static function build(): array
    {
        $occasions = DB::table('occasions')->orderBy('sort')->get()->keyBy('id');
        $categories = DB::table('categories')->orderBy('sort')->get()->keyBy('id');
        $areaRows = DB::table('areas')->orderBy('sort')->orderBy('id')->get()->keyBy('id');
        $links = DB::table('category_occasion')->orderBy('sort')->get();

        $types = [];
        foreach ($occasions as $o) {
            $types[$o->slug] = [
                'slug' => $o->slug, 'name' => $o->name, 'guest' => $o->guest, 'cats' => [],
                'noun' => $o->noun, 'phrase' => $o->phrase, 'pane' => $o->pane, 'blurb' => $o->blurb,
            ];
        }

        $cats = [];
        foreach ($categories as $c) {
            // Slug yang dipakai halaman lain (mis. "vendor" → /{type}/vendor) bukan kategori: URLs
            // /{type}/vendor harus tetap halaman semua vendor, jadi baris itu diabaikan.
            if (in_array($c->slug, self::RESERVED_CATEGORY, true)) {
                continue;
            }
            $cats[$c->slug] = ['slug' => $c->slug, 'name' => $c->name, 'code' => $c->code, 'unit' => $c->unit, 'h1' => []];
        }
        foreach ($links as $l) {
            $slug = $categories[$l->category_id]->slug;
            if (isset($cats[$slug])) {
                $types[$occasions[$l->occasion_id]->slug]['cats'][] = $slug;
            }
        }
        // h1 berurutan mengikuti jenis acara, seperti di ekspor lama.
        $byOcc = $links->groupBy('occasion_id');
        foreach ($occasions as $o) {
            foreach ($byOcc[$o->id] ?? [] as $l) {
                $slug = $categories[$l->category_id]->slug;
                if (isset($cats[$slug])) {
                    $cats[$slug]['h1'][$o->slug] = $l->h1;
                }
            }
        }

        $areas = [];
        $i = 0;
        foreach ($areaRows as $a) {
            $areas[$a->slug] = [
                'slug' => $a->slug, 'name' => $a->name, 'short' => $a->short,
                'hoods' => json_decode($a->hoods, true), 'near' => json_decode($a->near, true), 'order' => $i++,
            ];
        }
        foreach ($areas as &$a) {
            $a['near'] = array_values(array_filter($a['near'], fn ($s) => isset($areas[$s])));
        }
        unset($a);

        $occOf = [];
        foreach (DB::table('occasion_vendor')->get() as $p) {
            $occOf[$p->vendor_id][] = $occasions[$p->occasion_id];
        }

        // Foto vendor (admin → Vendor → Foto): urutan pertama sampul. Migrasi lama membangun katalog
        // sebelum tabelnya ada.
        $photosOf = Schema::hasTable('vendor_photos')
            ? DB::table('vendor_photos')->orderBy('sort')->orderBy('id')->get()->groupBy('vendor_id')
            : collect();
        $packagesOf = Schema::hasTable('vendor_packages')
            ? DB::table('vendor_packages')->orderBy('sort')->orderBy('id')->get()->groupBy('vendor_id')
            : collect();
        // Video vendor yang siap tayang (V4): hanya baris 'ready' dengan file mp4 (dan sampul bila ada).
        // Rute media ada di domain kita; berkasnya sendiri di R2 privat lewat serah terima Caddy.
        $videosOf = Schema::hasTable('vendor_videos')
            ? DB::table('vendor_videos')->where('status', 'ready')->whereNotNull('key')->orderBy('sort')->orderBy('id')->get()->groupBy('vendor_id')
            : collect();
        $sizes = array_keys(config('media.vendor_sizes'));

        $vendors = [];
        $slugOf = [];
        $refs = [];
        $ratings = [];
        if (Schema::hasTable('reviews')) {
            foreach (DB::table('reviews')->where('status', 'approved')->selectRaw('vendor_id, rating, count(*) as n')->groupBy('vendor_id', 'rating')->get() as $r) {
                $ratings[$r->vendor_id]['dist'][(int) $r->rating] = (int) $r->n;
            }
            foreach ($ratings as $id => $x) {
                $count = array_sum($x['dist']);
                $sum = array_sum(array_map(fn ($star, $n) => $star * $n, array_keys($x['dist']), $x['dist']));
                $ratings[$id] = ['avg' => round($sum / $count, 1), 'count' => $count, 'dist' => $x['dist'] + array_fill_keys([5, 4, 3, 2, 1], 0)];
            }
        }
        foreach (DB::table('vendors')->orderBy('id')->get() as $v) {
            $vt = $occOf[$v->id] ?? [];
            usort($vt, fn ($a, $b) => $a->sort <=> $b->sort);
            $slugOf[$v->id] = $v->slug;
            $vendors[$v->slug] = [
                'name' => trim($v->name),
                'cat' => $categories[$v->category_id]->slug,
                'area' => $areaRows[$v->area_id]->slug,
                'hood' => trim((string) $v->hood),
                'address' => trim((string) ($v->address ?? '')),
                // Kapasitas: [min, maks]; salah satunya boleh null kalau tidak diisi, null semua kalau keduanya kosong.
                'cap' => $v->cap_min === null && $v->cap_max === null ? null
                    : [$v->cap_min === null ? null : (int) $v->cap_min, $v->cap_max === null ? null : (int) $v->cap_max],
                'price' => (int) $v->price,
                // Jam operasional "08.00–22.00": hanya kalau dari dan sampai sama-sama diisi.
                'hours' => ($v->open_from ?? null) && ($v->open_to ?? null)
                    ? str_replace(':', '.', substr((string) $v->open_from, 0, 5)).'–'.str_replace(':', '.', substr((string) $v->open_to, 0, 5)) : null,
                'setting' => $v->setting,
                'serviceStyle' => array_values(array_filter(
                    array_map(fn ($s) => trim((string) $s), (array) (is_string($v->service_style) ? json_decode($v->service_style, true) : ($v->service_style ?? []))),
                    fn ($s) => $s !== ''
                )),
                'cateringType' => filled($v->catering_type) ? trim((string) $v->catering_type) : null,
                'serviceStyleText' => filled($v->service_style_text ?? null) ? trim((string) $v->service_style_text) : null,
                'docType' => filled($v->doc_type ?? null) ? trim((string) $v->doc_type) : null,
                'avScope' => filled($v->av_scope ?? null) ? trim((string) $v->av_scope) : null,
                'avOperator' => $v->av_operator === null ? null : (bool) $v->av_operator,
                'souvenirType' => filled($v->souvenir_type ?? null) ? trim((string) $v->souvenir_type) : null,
                'souvenirCustomization' => $v->souvenir_customization === null ? null : (bool) $v->souvenir_customization,
                'entertainmentType' => filled($v->entertainment_type ?? null) ? trim((string) $v->entertainment_type) : null,
                'serviceArea' => filled($v->service_area ?? null) ? trim((string) $v->service_area) : null,
                'stylingType' => filled($v->styling_type ?? null) ? trim((string) $v->styling_type) : null,
                'homeService' => $v->home_service === null ? null : (bool) $v->home_service,
                'decorInstallation' => $v->decor_installation === null ? null : (bool) $v->decor_installation,
                'decorCustomization' => $v->decor_customization === null ? null : (bool) $v->decor_customization,
                'types' => array_map(fn ($o) => $o->slug, $vt),
                'promoted' => (bool) $v->promoted,
                'rank' => (int) $v->rank,
                'rooftop' => (bool) $v->rooftop,
                'cateringBebas' => (bool) $v->catering_bebas,
                'transit' => (bool) $v->transit,
                'parkir' => (int) $v->parkir,
                'bus' => (int) $v->bus,
                'av' => (bool) $v->av,
                'pkp' => (bool) $v->pkp,
                'halal' => $v->halal ?? 'unknown',
                'id' => (int) $v->id,
                'slug' => $v->slug,
                'ref' => $v->ref,
                'wa' => $v->wa,
                'ig' => $v->ig,
                'web' => $v->web,
                'photos' => (int) $v->photos,
                // Ulasan yang sudah dicek: rata-rata, jumlah, dan sebaran 5→1 bintang.
                'rating' => $ratings[$v->id] ?? null,
                // Badge Verified: tanggal cek kalau keempat cek dicentang (kedaluwarsa dihitung saat tampil).
                'verifiedOn' => ($v->verify_visit ?? false) && $v->verify_price && $v->verify_nib && $v->verify_wa && $v->verified_on ? substr((string) $v->verified_on, 0, 10) : null,
                'writeup' => $v->writeup,
                'images' => array_map(fn ($ph) => array_combine($sizes, array_map(fn ($sz) => ImageStore::url($ph->path.'-'.$sz.'.webp'), $sizes))
                    + ['caption' => (string) $ph->caption, 'width' => (int) $ph->width, 'height' => (int) $ph->height], ($photosOf[$v->id] ?? collect())->all()),
                'packages' => array_map(fn ($pk) => ['url' => ImageStore::url($pk->path), 'caption' => (string) $pk->caption], ($packagesOf[$v->id] ?? collect())->all()),
                'videos' => array_values(array_map(fn ($vd) => [
                    'id' => (int) $vd->id,
                    'src' => url('/media/video/'.$vd->id),
                    'poster' => $vd->poster_key ? url('/media/video/'.$vd->id.'/poster') : null,
                    'caption' => (string) ($vd->caption ?? ''),
                    'duration' => (int) ($vd->duration_s ?? 0),
                    'width' => (int) ($vd->width ?? 0),
                    'height' => (int) ($vd->height ?? 0),
                ], ($videosOf[$v->id] ?? collect())->all())),
                'specs' => $v->specs === null ? [] : json_decode($v->specs, true),
                // Teks yang diedit di admin; null = pakai template (Copy, Present).
                'priceNote' => $v->price_note,
                'included' => $v->included === null ? null : array_map(fn ($i) => [$i['label'], $i['note'] ?? ''], json_decode($v->included, true)),
                'faqs' => $v->faqs === null ? null : json_decode($v->faqs, true),
            ];
            $refs[$v->ref] = ['v', $v->slug];
        }

        // Teks pencarian per vendor (Search): hanya baris di $vendors — himpunan yang sama dengan
        // daftar publik — jadi vendor yang tidak tampil di daftar publik tidak pernah punya entri
        // dan tidak pernah cocok. Tidak ikut diekspor ke view/OG; hanya dibaca Search::filter().
        $searchFor = [
            'categories' => array_map(fn ($c) => $c['name'], $cats),
            'areas' => array_map(fn ($a) => ['name' => $a['name'], 'short' => $a['short']], $areas),
        ];
        $search = [];
        foreach ($vendors as $slug => $v) {
            $search[$slug] = Search::text($v, $searchFor);
        }

        $members = DB::table('bundle_members')->orderBy('sort')->get()->groupBy('bundle_id');
        $bundles = [];
        foreach (DB::table('bundles')->orderBy('sort')->orderBy('id')->get() as $b) {
            $bundles[$b->slug] = [
                'slug' => $b->slug,
                'type' => $occasions[$b->occasion_id]->slug,
                'title' => $b->title,
                'area' => $areaRows[$b->area_id]->slug,
                'promoted' => (bool) $b->promoted,
                'eo' => $b->eo_vendor_id ? ($slugOf[$b->eo_vendor_id] ?? null) : null,
                'guests' => (int) $b->guests,
                'minGuests' => $b->min_guests === null ? null : (int) $b->min_guests,
                'priceMin' => (int) $b->price_min,
                'priceMax' => $b->price_max === null ? null : (int) $b->price_max,
                'perHead' => (bool) $b->per_head,
                'members' => array_values(array_filter(array_map(
                    fn ($m) => isset($slugOf[$m->vendor_id]) ? [$categories[$m->category_id]->slug, $slugOf[$m->vendor_id]] : null,
                    ($members[$b->id] ?? collect())->all(),
                ))),
                'included' => json_decode($b->included, true),
                'excluded' => json_decode($b->excluded, true),
                'ref' => $b->ref,
                'wa' => $b->wa,
                'validity' => $b->validity,
            ];
            $refs[$b->ref] = ['b', $b->slug];
        }

        $picks = DB::table('collection_picks')->orderBy('sort')->get()->groupBy('collection_id');
        $collections = [];
        foreach (DB::table('collections')->orderBy('sort')->orderBy('id')->get() as $c) {
            $collections[$c->slug] = [
                'slug' => $c->slug,
                'type' => $occasions[$c->occasion_id]->slug,
                'cat' => $categories[$c->category_id]->slug,
                'area' => $c->area_id ? $areaRows[$c->area_id]->slug : null,
                'title' => $c->title,
                'short' => $c->short,
                'locks' => json_decode($c->locks, true),
                'intro' => $c->intro,
                'picks' => array_values(array_filter(array_map(fn ($p) => $slugOf[$p->vendor_id] ?? null, ($picks[$c->id] ?? collect())->all()))),
                'sponsor' => $c->sponsor,
            ];
        }

        // Foto beranda (diatur di admin → Konten beranda): [url, alt] per tempat.
        // Migrasi lama juga membangun katalog, sebelum tabel/kolom foto ada.
        $photo = fn ($row) => ($row->image ?? null) ? ['url' => ImageStore::url($row->image), 'alt' => (string) $row->image_alt] : null;
        $settings = Schema::hasTable('settings') ? DB::table('settings')->pluck('value', 'key') : collect();
        $images = [
            // Carousel hero: [{url, alt}, …]; 'hero' = foto pertama.
            'heroSlides' => $heroSlides = array_map(fn ($s) => ['url' => ImageStore::url($s['image']), 'alt' => $s['alt']], HeroSlides::fromSettings($settings)),
            'heroInterval' => HeroSlides::interval($settings),
            'hero' => $heroSlides[0] ?? null,
            'occasions' => array_filter($occasions->mapWithKeys(fn ($o) => [$o->slug => $photo($o)])->all()),
            'categories' => array_filter($categories->mapWithKeys(fn ($c) => [$c->slug => $photo($c)])->all()),
            // Banner carousel di halaman daftar vendor per kategori; kategori tanpa foto tidak ada di sini.
            'categoryHeroes' => array_filter($categories->mapWithKeys(fn ($c) => [$c->slug => [
                'slides' => array_map(fn ($s) => ['url' => ImageStore::url($s['image']), 'alt' => $s['alt']], HeroSlides::fromJson($c->hero_slides ?? null)),
                'interval' => HeroSlides::clampInterval($c->hero_interval ?? null),
            ]])->all(), fn ($h) => $h['slides'] !== []),
        ];

        // Pilihan beranda (admin → Konten beranda): id tersimpan sebagai JSON, di sini jadi slug.
        // Kosong = dipilih otomatis. Yang sudah dihapus dilewati.
        $bundleSlug = DB::table('bundles')->pluck('slug', 'id');
        $collectionSlug = DB::table('collections')->pluck('slug', 'id');
        $pick = fn (string $key, $slugs) => array_values(array_filter(array_map(
            fn ($id) => $slugs[$id] ?? null, json_decode($settings['home.'.$key] ?? '[]', true) ?: [])));
        $home = ['vendors' => $pick('vendors', $slugOf), 'bundles' => $pick('bundles', $bundleSlug), 'collections' => $pick('collections', $collectionSlug)];

        // Kamus saran ejaan (card P3c-3, App\Search\Suggest): nama vendor yang tampil di daftar
        // publik (punya minimal satu jenis acara), nama kategori, dan nama area. Dibangun di sini
        // supaya ikut dibangun ulang tiap kali cache katalog dibangun ulang.
        $dictionary = [];
        foreach ($vendors as $v) {
            if ($v['types'] !== []) {
                $dictionary[] = $v['name'];
            }
        }
        foreach ($cats as $c) {
            $dictionary[] = $c['name'];
        }
        foreach ($areas as $a) {
            $dictionary[] = $a['name'];
        }

        return [
            'images' => $images,
            'home' => $home,
            'texts' => json_decode($settings['home.texts'] ?? '[]', true) ?: [],
            'contact' => SiteContact::fromSettings($settings),
            'comingSoon' => \App\Support\ComingSoon::fromSettings($settings),
            'areas' => $areas,
            'types' => $types,
            'categories' => $cats,
            'vendors' => $vendors,
            'search' => $search,
            'suggest' => array_values(array_unique(array_filter($dictionary, fn ($s) => trim((string) $s) !== ''))),
            'bundles' => $bundles,
            'collections' => $collections,
            'refs' => $refs,
        ];
    }

    /**
     * Kamus saran ejaan: nama vendor publik, nama kategori, nama area.
     *
     * @return list<string>
     */
    public static function suggestDictionary(): array
    {
        return self::data()['suggest'] ?? [];
    }

    /**
     * Teks pencarian per slug vendor, dibangun untuk semua vendor yang tampil di daftar publik.
     * Kosong (bukan error) kalau katalog lama belum memilikinya; vendor tanpa entri tidak cocok.
     *
     * @return array<string,string>
     */
    public static function searchText(): array
    {
        return self::data()['search'] ?? [];
    }

    /** Slug yang dipilih admin untuk bagian beranda ('vendors', 'bundles', 'collections'); [] = otomatis. */
    public static function homePicks(string $section): array
    {
        return self::data()['home'][$section] ?? [];
    }

    /** Foto untuk 'hero', atau untuk jenis acara / kategori: ['url' => …, 'alt' => …] atau null. */
    public static function image(string $kind, ?string $slug = null): ?array
    {
        $images = self::data()['images'] ?? [];

        return $slug === null ? ($images[$kind] ?? null) : ($images[$kind][$slug] ?? null);
    }

    public static function areas(): array
    {
        return self::data()['areas'];
    }

    public static function area(?string $slug): ?array
    {
        return $slug === null ? null : (self::data()['areas'][$slug] ?? null);
    }

    public static function types(): array
    {
        return self::data()['types'];
    }

    public static function type(string $slug): ?array
    {
        return self::data()['types'][$slug] ?? null;
    }

    public static function category(string $slug): ?array
    {
        return self::data()['categories'][$slug] ?? null;
    }

    public static function vendor(string $slug): ?array
    {
        return self::data()['vendors'][$slug] ?? null;
    }

    public static function bundles(): array
    {
        return self::data()['bundles'];
    }

    public static function bundle(string $slug): ?array
    {
        return self::data()['bundles'][$slug] ?? null;
    }

    public static function collections(): array
    {
        return self::data()['collections'];
    }

    public static function collection(string $slug): ?array
    {
        return self::data()['collections'][$slug] ?? null;
    }

    /** @return array{0:string,1:array}|null ['v'|'b', item] */
    public static function byRef(string $ref): ?array
    {
        $hit = self::data()['refs'][$ref] ?? null;
        if (! $hit) {
            return null;
        }

        return [$hit[0], $hit[0] === 'v' ? self::vendor($hit[1]) : self::bundle($hit[1])];
    }

    public static function hasCategory(string $type, string $cat): bool
    {
        $t = self::type($type);

        return $t !== null && in_array($cat, $t['cats'], true);
    }

    /**
     * Vendor untuk jenis acara × kategori × (area). $cat = null: semua kategori jenis acara ini,
     * dengan urutan kategori seperti di halaman jenis acara (urutan editorial dijaga di dalamnya).
     * $area boleh satu slug, daftar slug (beberapa area sekaligus), atau null = semua area.
     */
    public static function vendorsOf(string $type, ?string $cat, string|array|null $area = null): array
    {
        $cats = $cat === null ? (self::type($type)['cats'] ?? []) : [$cat];
        $areas = $area === null ? null : (array) $area;
        $out = [];
        foreach ($cats as $c) {
            foreach (self::data()['vendors'] as $v) {
                if ($v['cat'] === $c && in_array($type, $v['types'], true) && ($areas === null || in_array($v['area'], $areas, true))) {
                    $out[] = $v;
                }
            }
        }

        return $out;
    }

    public static function editorialSort(array &$list): void
    {
        $areas = self::areas();
        usort($list, fn ($a, $b) => [$a['rank'], $areas[$a['area']]['order'], $a['id']] <=> [$b['rank'], $areas[$b['area']]['order'], $b['id']]);
    }

    public static function firstEditorial(string $type, string $cat, ?string $area = null): ?array
    {
        $list = self::vendorsOf($type, $cat, $area);
        self::editorialSort($list);

        return $list[0] ?? null;
    }
}
