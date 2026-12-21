<?php

namespace App\Catalog;

use Closure;

/**
 * Definisi filter per jenis acara × kategori (port dari EH.filtersFor di prototipe).
 * Acara non-corporate memilih suasana; corporate mencoret dengan batasan keras.
 */
final class Filters
{
    /** Semua kunci query yang mungkin dipakai filter. */
    public const KEYS = ['kapasitas', 'harga', 'tipe', 'catering-bebas', 'ruang-transit', 'parkir-100', 'halal', 'av', 'bus', 'pkp', 'terverifikasi'];

    public const CAP_BANDS = [
        ['id' => 'lt150', 'label' => 'di bawah 150', 'min' => 0, 'max' => 149],
        ['id' => '150-300', 'label' => '150–300', 'min' => 150, 'max' => 300],
        ['id' => '300-500', 'label' => '300–500', 'min' => 300, 'max' => 500],
        ['id' => '500-plus', 'label' => '500+', 'min' => 500, 'max' => 100000],
    ];

    /**
     * Chip cepat di bar HP (satu baris per kategori): kunci filter + jumlah pilihan yang ditampilkan di
     * bawah sheet "Filter". Grup yang sama di sidebar desktop tetap memakai semua pilihannya.
     */
    public const QUICK = ['area' => 4, 'kapasitas' => 3, 'harga' => 3, 'halal' => 1];

    /** Price bands in full rupiah. */
    private const PRICE_BANDS = [
        'total' => [
            ['id' => 'lt30', 'label' => 'di bawah 30 jt', 'min' => 0, 'max' => 29_999_999],
            ['id' => '30-50', 'label' => '30–50 jt', 'min' => 30_000_000, 'max' => 50_000_000],
            ['id' => '50-80', 'label' => '50–80 jt', 'min' => 50_000_000, 'max' => 80_000_000],
            ['id' => '80-plus', 'label' => '80 jt ke atas', 'min' => 80_000_000, 'max' => 100_000_000_000],
        ],
        'pax' => [
            ['id' => 'lt75', 'label' => 'di bawah 75 rb', 'min' => 0, 'max' => 74_999],
            ['id' => '75-120', 'label' => '75–120 rb', 'min' => 75_000, 'max' => 120_000],
            ['id' => '120-plus', 'label' => '120 rb ke atas', 'min' => 120_000, 'max' => 100_000_000],
        ],
        'pcs' => [
            ['id' => 'lt10', 'label' => 'di bawah 10 rb', 'min' => 0, 'max' => 9_999],
            ['id' => '10-25', 'label' => '10–25 rb', 'min' => 10_000, 'max' => 25_000],
            ['id' => '25-plus', 'label' => '25 rb ke atas', 'min' => 25_000, 'max' => 100_000_000],
        ],
        'small' => [
            ['id' => 'lt15', 'label' => 'di bawah 15 jt', 'min' => 0, 'max' => 14_999_999],
            ['id' => '15-30', 'label' => '15–30 jt', 'min' => 15_000_000, 'max' => 30_000_000],
            ['id' => '30-plus', 'label' => '30 jt ke atas', 'min' => 30_000_000, 'max' => 100_000_000_000],
        ],
    ];

    public const SORTS = [
        'editor' => 'Pilihan editor',
        'harga' => 'Harga terendah',
        'kapasitas' => 'Kapasitas terbesar',
    ];

    public static function priceBands(string $cat): array
    {
        if (in_array(Catalog::category($cat)['unit'], ['pax', 'pcs'], true)) {
            return self::PRICE_BANDS[Catalog::category($cat)['unit']];
        }

        return in_array($cat, ['venue', 'eo', 'dekorasi'], true) ? self::PRICE_BANDS['total'] : self::PRICE_BANDS['small'];
    }

    private static function band(string $key, string $label, array $options, Closure $test, array $extra = []): array
    {
        return ['key' => $key, 'label' => $label, 'kind' => 'band', 'options' => $options, 'test' => $test] + $extra;
    }

    private static function flag(string $key, string $label, string $group, Closure $test): array
    {
        return ['key' => $key, 'label' => $label, 'kind' => 'flag', 'group' => $group, 'test' => $test];
    }

    private static function find(array $options, ?string $id): ?array
    {
        foreach ($options as $o) {
            if ($o['id'] === $id) {
                return $o;
            }
        }

        return null;
    }

    /**
     * Filter halaman semua vendor /{type}/vendor saat kategori belum dipilih ("Semua"): Area
     * (dipilih terpisah lewat $area) plus "Hanya terverifikasi". Tanpa harga dan kapasitas karena
     * satuannya beda per kategori (juta per acara, ribu per pax, ribu per pcs).
     */
    public static function allDefs(): array
    {
        return [self::flag('terverifikasi', 'Hanya terverifikasi', 'Kamalan', fn ($v) => Present::verified($v))];
    }

    /** Semua kunci band yang dikenal (semua kategori), untuk bawa-pilihan antarhalaman. */
    public static function allBandKeys(): array
    {
        return ['kapasitas', 'harga', 'tipe'];
    }

    public static function defs(string $type, ?string $cat): array
    {
        if ($cat === null) {
            return self::allDefs();
        }

        $f = [];

        if (in_array($cat, ['venue', 'catering', 'eo', 'av-produksi'], true)) {
            $f[] = self::band('kapasitas', $type === 'corporate' ? 'Jumlah peserta' : 'Kapasitas', self::CAP_BANDS,
                function (array $v, string $id) {
                    $b = self::find(self::CAP_BANDS, $id);

                    // Kapasitas kosong = tidak bisa dicocokkan dengan rentang; separuh kosong dianggap terbuka di sisi itu.
                    return ! $b || ($v['cap'] && ($v['cap'][0] ?? 0) <= $b['max'] && ($v['cap'][1] ?? PHP_INT_MAX) >= $b['min']);
                });
        }

        $pb = self::priceBands($cat);
        $f[] = self::band('harga', 'Kisaran harga', $pb, function (array $v, string $id) use ($pb) {
            $b = self::find($pb, $id);

            return ! $b || ($v['price'] >= $b['min'] && $v['price'] <= $b['max']);
        }, ['ordered' => true]);

        if ($type !== 'corporate' && in_array($cat, ['venue', 'dekorasi', 'av-produksi'], true)) {
            $f[] = self::band('tipe', 'Indoor / outdoor', [['id' => 'indoor', 'label' => 'Indoor'], ['id' => 'outdoor', 'label' => 'Outdoor']],
                fn (array $v, string $id) => $v['setting'] === 'both' || $v['setting'] === $id, ['plain' => true]);
        }

        if ($type !== 'corporate' && $cat === 'venue') {
            $f[] = self::flag('catering-bebas', 'Catering bebas', 'Fasilitas', fn ($v) => (bool) $v['cateringBebas']);
            $f[] = self::flag('ruang-transit', 'Ruang transit', 'Fasilitas', fn ($v) => (bool) $v['transit']);
            $f[] = self::flag('parkir-100', 'Parkir 100+ mobil', 'Fasilitas', fn ($v) => $v['parkir'] >= 100);
        }

        if ($type !== 'corporate' && $cat === 'catering') {
            $f[] = self::flag('halal', 'Halal bersertifikat', 'Fasilitas', fn ($v) => $v['halal'] === 'certified');
        }

        if ($type === 'corporate') {
            if ($cat === 'venue' || $cat === 'eo') {
                $f[] = self::flag('av', 'AV / produksi in-house', 'Syarat', fn ($v) => (bool) $v['av']);
            }
            if ($cat === 'venue') {
                $f[] = self::flag('bus', 'Parkir bus', 'Syarat', fn ($v) => $v['bus'] >= 3);
            }
            if ($cat === 'eo') {
                $f[] = self::flag('bus', 'Venue rekanan dengan parkir bus', 'Syarat', fn ($v) => $v['bus'] > 0);
            }
            if ($cat === 'catering') {
                $f[] = self::flag('halal', 'Halal bersertifikat', 'Syarat', fn ($v) => $v['halal'] === 'certified');
            }
            $f[] = self::flag('pkp', 'Faktur pajak (PKP)', 'Syarat', fn ($v) => (bool) $v['pkp']);
        }

        // Semua halaman listing: hanya vendor dengan badge Verified yang masih berlaku.
        $f[] = self::flag('terverifikasi', 'Hanya terverifikasi', 'Kamalan', fn ($v) => Present::verified($v));

        return $f;
    }

    /**
     * Buang kunci yang tidak dikenal filter halaman ini dan nilai yang tidak sah. Kunci `area`
     * (beberapa area, "a,b") ikut dinormalkan: urut seperti daftar area, duplikat & slug tak dikenal dibuang.
     */
    public static function normalize(array $defs, array $q): array
    {
        $out = [];
        foreach ($defs as $d) {
            $val = $q[$d['key']] ?? null;
            if ($d['kind'] === 'flag' && ($val === '1' || $val === 1 || $val === true)) {
                $out[$d['key']] = '1';
            } elseif ($d['kind'] === 'band' && is_string($val) && self::find($d['options'], $val)) {
                $out[$d['key']] = $val;
            }
        }
        if (array_key_exists('area', $q) && ($areas = self::areas($q['area'])) !== []) {
            $out['area'] = implode(',', $areas);
        }
        
        return $out;
    }

    /**
     * Nilai ?area= (satu slug, atau daftar dipisah koma; boleh array dari PHP) → daftar slug area yang
     * sah, unik, urut seperti urutan area di katalog. Kosong = semua area. Di halaman kategori
     * ({type}/{cat}/{area}), area dari path ($base) ikut dihitung: ?area= lain menambah area,
     * dan ?area= yang sama atau kosong tetap area pendarat itu.
     *
     * @return list<string>
     */
    public static function areas(mixed $raw, mixed $base = null): array
    {
        // Daftar area bisa berupa: string dipisah koma ("a,b"), daftar slug, atau campurannya;
        // $base (satu slug atau daftar slug) ditambahkan sebelum normalisasi. Pakai variadic
        // (mixed ...$base): argumen array $base yang di-unpack (...$fq) terpecah jadi beberapa
        // parameter; `array $base` ber-tipe hanya menangkap yang pertama sehingga sisanya hilang.
        $base = func_get_args();
        array_shift($base);
        $queue = [$raw];
        foreach ($base as $b) {
            $queue[] = $b;
        }
        $parts = [];
        while ($queue !== []) {
            $x = array_shift($queue);
            if (is_array($x)) {
                array_push($queue, ...array_values($x));
            } elseif (is_string($x) || is_int($x)) {
                foreach (explode(',', (string) $x) as $piece) {
                    $parts[] = $piece;
                }
            }
        }
        $want = [];
        $valid = Catalog::areas();
        foreach ($parts as $p) {
            $p = is_string($p) ? trim($p) : null;
            if ($p !== null && isset($valid[$p])) {
                $want[$p] = true;
            }
        }

        // Urutan katalog. Jangan pakai isset($want[$slug]): kunci numerik ('0' dari slug angka) tidak bisa dibedakan dari indeks array_keys().
        return array_values(array_filter(array_map('strval', array_keys($valid)), fn ($slug) => isset($want[$slug])));
    }

    /** Label area untuk teks: "Jakarta Selatan", "Jakarta Selatan & Depok", … (kosong = semua area). */
    public static function areaLabel(array $areas, string $fallback = 'Jabodetabek'): string
    {
        $names = array_map(fn ($a) => Catalog::area($a)['name'], array_values(array_filter($areas, fn ($a) => Catalog::area($a))));
        if (! $names) {
            return $fallback;
        }

        return count($names) === 1 ? $names[0] : implode(', ', array_slice($names, 0, -1)).' & '.end($names);
    }

    /**
     * Apakah vendor ada di salah satu area terpilih? $area: slug, daftar slug, atau null = semua area.
     * (Vendor tanpa area hanya cocok saat semua area dipilih.)
     */
    public static function inAreas(array $v, string|array|null $area): bool
    {
        return $area === null || $area === '' || in_array($v['area'] ?? null, (array) $area, true);
    }

    /** Filter yang aktif; `area` dihitung aktif kalau ada minimal satu area terpilih. */
    public static function active(array $defs, array $q): array
    {
        $out = array_values(array_filter($defs, fn ($d) => isset(self::normalize([$d], $q)[$d['key']])));
        if (array_key_exists('area', $q) && self::areas($q['area']) !== []) {
            $out[] = ['key' => 'area', 'kind' => 'area'];
        }

        return $out;
    }

    /** Terapkan filter aktif ke daftar vendor. `area` (bila ada di $q) menyaring beberapa area sekaligus. */
    public static function apply(array $vendors, array $defs, array $q): array
    {
        $act = self::active($defs, $q);
        $areas = self::areas($q['area'] ?? null);

        return array_values(array_filter($vendors, function ($v) use ($act, $q, $areas) {
            foreach ($act as $d) {
                if ($d['key'] === 'area') {
                    if (! self::inAreas($v, $areas)) {
                        return false;
                    }
                    continue;
                }
                if (! ($d['test'])($v, (string) $q[$d['key']])) {
                    return false;
                }
            }

            return true;
        }));
    }

    public static function valueLabel(array $d, array $q): string
    {
        if ($d['kind'] === 'area') {
            return implode(', ', array_map(fn ($a) => Catalog::area($a)['name'], self::areas($q['area'] ?? null)));
        }
        if ($d['kind'] === 'flag') {
            return $d['label'];
        }

        return self::find($d['options'], $q[$d['key']] ?? null)['label'] ?? '';
    }

    public static function chipLabel(array $d, array $q): string
    {
        if ($d['kind'] === 'area') {
            return self::valueLabel($d, $q);
        }

        return $d['kind'] === 'flag' || ! empty($d['plain'])
            ? self::valueLabel($d, $q)
            : $d['label'].': '.self::valueLabel($d, $q);
    }

    /**
     * Opsi chip cepat untuk bar HP: Area (selalu ada) + grup lain yang dikenal kategori ini
     * (Kapasitas, Kisaran harga; Halal untuk catering), maksimal beberapa opsi per chip.
     * Nilai opsi: flag → ['id' => '1', 'label' => label].
     *
     * @return list<array{key:string,label:string,short:string,flag:bool,options:list<array{id:string,label:string}>}>
     */
    public static function quick(string $type, ?string $cat): array
    {
        $out = [];
        $defs = $cat === null ? [] : self::defs($type, $cat);
        foreach (self::QUICK as $key => $cap) {
            if ($key === 'area') {
                $out[] = [
                    'key' => 'area', 'label' => 'Area', 'short' => 'Area', 'flag' => false, 'multi' => true,
                    'options' => array_map(fn ($a) => ['id' => $a['slug'], 'label' => $a['short']], Catalog::areas()),
                ];
                continue;
            }
            foreach ($defs as $d) {
                if ($d['key'] !== $key) {
                    continue;
                }
                $short = match ($key) {
                    'harga' => 'Harga',
                    'kapasitas' => 'Kapasitas',
                    default => $d['label'],
                };
                if ($d['kind'] === 'flag') {
                    $out[] = ['key' => $key, 'label' => $d['label'], 'short' => $short, 'flag' => true, 'multi' => false, 'options' => [['id' => '1', 'label' => $d['label']]]];
                } else {
                    $out[] = [
                        'key' => $key, 'label' => $d['label'], 'short' => $short, 'flag' => false, 'multi' => false,
                        'options' => array_map(fn ($o) => ['id' => $o['id'], 'label' => $o['label']], array_slice($d['options'], 0, $cap)),
                    ];
                }
            }
        }

        return $out;
    }

    public static function sort(array &$list, string $sort): void
    {
        match ($sort) {
            'harga' => usort($list, fn ($a, $b) => $a['price'] <=> $b['price']),
            'kapasitas' => usort($list, fn ($a, $b) => ($b['cap'][1] ?? 0) <=> ($a['cap'][1] ?? 0)),
            default => Catalog::editorialSort($list),
        };
    }

    /** Definisi tanpa closure, untuk dikirim ke view / props. */
    public static function public(array $defs, array $q): array
    {
        return array_map(fn ($d) => [
            'key' => $d['key'],
            'label' => $d['label'],
            'kind' => $d['kind'],
            'group' => $d['group'] ?? null,
            'options' => array_map(fn ($o) => ['id' => $o['id'], 'label' => $o['label']], $d['options'] ?? []),
            'value' => $q[$d['key']] ?? '',
        ], $defs);
    }
}
