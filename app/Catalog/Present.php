<?php

namespace App\Catalog;

use Illuminate\Support\Carbon;

/**
 * Format tampilan dan model kartu. Semua teks siap-tampil dibentuk di sini,
 * view Blade hanya merender.
 */
final class Present
{
    /** Penempatan tombol WhatsApp, ikut di kode referral: VNU-0104-DETAIL. */
    public const PLACEMENTS = ['HOME', 'LIST', 'DETAIL', 'KOLEKSI', 'SAVED', 'BUNDLE'];

    /** Durasi video "m:ss" (mis. 84 → "1:24", 180 → "3:00"); 0/kosong → "". */
    public static function duration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '';
        }

        return intdiv($seconds, 60).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    public static function num(int|float $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    public static function guestWord(string $type): string
    {
        return $type === 'corporate' ? 'peserta' : 'pax';
    }

    public static function unit(array $v): string
    {
        return Catalog::category($v['cat'])['unit'];
    }

    /** Harga singkat: "Rp 1 jt", "Rp 95 rb", "Rp 3 M". */
    public static function priceFrom(array $v): string
    {
        return self::formatPrice((int) $v['price'], short: true);
    }

    /** Harga panjang: "Rp 1 juta", "Rp 95 ribu". */
    public static function priceLong(array $v): string
    {
        return self::formatPrice((int) $v['price'], short: false);
    }

    /** Format angka rupiah penuh ke teks. */
    private static function formatPrice(int $price, bool $short): string
    {
        if ($price >= 1_000_000_000) {
            $val = $price / 1_000_000_000;

            return 'Rp '.self::num($val).($short ? ' M' : ' milyar');
        }
        if ($price >= 1_000_000) {
            $val = $price / 1_000_000;

            return 'Rp '.self::num($val).($short ? ' jt' : ' juta');
        }
        if ($price >= 1_000) {
            $val = $price / 1_000;

            return 'Rp '.self::num($val).($short ? ' rb' : ' ribu');
        }

        return 'Rp '.self::num($price);
    }

    /** Yang belum termasuk: harga tidak pernah tampil tanpa pengecualiannya. */
    public static function priceNote(array $v): string
    {
        $area = Catalog::area($v['area'])['name'];

        return match ($v['cat']) {
            'venue' => ($hours = Specs::given($v, 'duration_hours')) !== null
                ? ($v['cateringBebas']
                    ? 'Sewa venue '.self::num($hours).' jam, belum termasuk catering dan dekorasi'
                    : 'Sewa venue '.self::num($hours).' jam, belum termasuk dekorasi; catering dari rekanan dihitung terpisah')
                : ($v['cateringBebas']
                    ? 'Belum termasuk catering dan dekorasi'
                    : 'Belum termasuk dekorasi; catering dari rekanan dihitung terpisah'),
            'catering' => 'Per pax untuk menu standar, belum termasuk stall tambahan',
            'eo' => 'Jasa koordinasi, belum termasuk venue dan vendor lain',
            'souvenir' => 'Per pcs untuk desain standar, belum termasuk kemasan khusus dan ongkos kirim',
            default => 'Harga dasar, belum termasuk transport di luar '.$area,
        };
    }

    public static function capText(array $v, string $type): string
    {
        if ($v['cat'] === 'souvenir') {
            $min = Specs::given($v, 'min_order');

            return $min === null ? '' : 'min. '.self::num($min).' pcs';
        }
        if ($v['cat'] === 'beauty') {
            return (string) ($v['stylingType'] ?? '');
        }
        [$min, $max] = [$v['cap'][0] ?? null, $v['cap'][1] ?? null];
        if ($min === null && $max === null) {
            return '';
        }
        $guests = fn () => self::guestWord($type);

        return match ($v['cat']) {
            'venue' => match (true) {
                $min !== null && $max !== null => self::num($min).'–'.self::num($max).' '.$guests(),
                $min !== null => 'min. '.self::num($min).' '.$guests(),
                default => 's.d. '.self::num($max).' '.$guests(),
            },
            'catering' => $min !== null ? 'min. '.self::num($min).' pax' : 's.d. '.self::num($max).' pax',
            'av-produksi' => match (true) {
                $min !== null && $max !== null => self::num($min).'–'.self::num($max).' '.$guests(),
                $min !== null => 'min. '.self::num($min).' '.$guests(),
                default => 's.d. '.self::num($max).' '.$guests(),
            },
            'eo' => $max !== null ? 's.d. '.self::num($max).' '.($type === 'corporate' ? 'peserta' : 'tamu') : 'dari '.self::num($min).' '.($type === 'corporate' ? 'peserta' : 'tamu'),
            default => '',
        };
    }

    /** Lokasi singkat "Kawasan, Area"; kawasan boleh kosong. */
    public static function place(array $v, bool $short = false): string
    {
        $area = Catalog::area($v['area']);

        return implode(', ', array_filter([$v['hood'] ?? '', $short ? $area['short'] : $area['name']]));
    }

    public static function settingText(?string $s): string
    {
        return match ($s) {
            null, '' => '',
            'indoor' => 'Indoor',
            'outdoor' => 'Outdoor',
            default => 'Indoor + outdoor',
        };
    }

    /** Batasan yang dicari pembeli corporate, dan fakta pendek lain untuk meta kartu. */
    public static function extras(array $v, string $type): array
    {
        $e = [];
        if ($v['cat'] === 'venue') {
            if ($type === 'corporate') {
                if ($v['av']) {
                    $e[] = 'AV in-house';
                }
                if ($v['bus'] >= 3) {
                    $e[] = 'parkir '.$v['bus'].' bus';
                }
                if ($v['pkp']) {
                    $e[] = 'PKP';
                }
            } elseif ($v['cateringBebas']) {
                $e[] = 'catering bebas';
            }
        } elseif ($v['cat'] === 'eo' && $type === 'corporate') {
            $e[] = $v['av'] ? 'AV in-house' : 'AV sewa';
            $e[] = $v['pkp'] ? 'PKP' : 'non-PKP';
        } elseif ($v['cat'] === 'catering' && $v['halal'] === 'certified') {
            $e[] = 'halal';
        }

        return $e;
    }

    public static function bundlePrice(array $b): string
    {
        $min = $b['perHead'] ? 'Rp '.self::num($b['priceMin']).' rb / peserta' : 'Rp '.self::num($b['priceMin']).' – '.self::num($b['priceMax']).' jt';

        return $min;
    }

    /** Gradien placeholder foto, stabil per slug. */
    public static function tone(string $slug, string $set = 't', int $n = 5): string
    {
        return $set.(crc32($slug) % $n + 1);
    }

    /* ---------- path ---------- */

    public static function vendorPath(array $v, string $type): string
    {
        return '/'.$type.'/'.$v['cat'].'/'.$v['slug'];
    }

    public static function bundlePath(array $b): string
    {
        return '/'.$b['type'].'/bundle/'.$b['slug'];
    }

    /**
     * Alamat listing kategori. Satu area = halaman pendarat /{type}/{cat}/{area} (judul & tulisan
     * sendiri). Beberapa area, atau $asQuery = true, = /{type}/{cat}?area=a,b (query dinormalkan:
     * urut daftar area, duplikat & slug tak dikenal dibuang). Tanpa area & filter: /{type}/{cat}.
     *
     * @param  string|array|null  $area  satu slug, daftar slug, atau null
     * @param  array  $q  filter lain di query string; nilai kosong dibuang
     */
    public static function listingPath(string $type, string $cat, string|array|null $area = null, array $q = [], bool $asQuery = false): string
    {
        $areas = Filters::areas($area);
        $seg = null;
        if (count($areas) === 1 && ! $asQuery) {
            $seg = $areas[0];
        } elseif ($areas !== []) {
            $q = ['area' => implode(',', $areas)] + $q;
        }

        return self::path('/'.$type.'/'.$cat.($seg ? '/'.$seg : ''), $q);
    }

    /**
     * Alamat dengan query string. Nilai kosong/null dibuang. Area (daftar koma ?area=a,b) selalu
     * ditulis lebih dulu, halaman daftar (?halaman=N) setelah filter/urut, pencarian (q) selalu
     * paling akhir supaya tautan stabil (mis. ?area=a,b&tipe=indoor&halaman=2&q=…).
     */
    private static function path(string $base, array $q): string
    {
        $q = array_filter($q, fn ($v) => $v !== null && $v !== '');
        $ordered = [];
        if (isset($q['area'])) {
            $ordered['area'] = $q['area'];
            unset($q['area']);
        }
        // Halaman daftar (?halaman=N, card #14): setelah area & filter/urut, sebelum pencarian
        // (q tetap paling akhir supaya tautan stabil: ?area=a,b&tipe=indoor&halaman=2&q=…).
        if (isset($q['halaman'])) {
            $halaman = $q['halaman'];
            unset($q['halaman']);
            if (isset($q['q'])) {
                $search = $q['q'];
                unset($q['q']);
                $ordered += $q;
                $ordered['halaman'] = $halaman;
                $ordered['q'] = $search;
            } else {
                $ordered += $q;
                $ordered['halaman'] = $halaman;
            }
        } elseif (isset($q['q'])) {
            $search = $q['q'];
            unset($q['q']);
            $ordered += $q;
            $ordered['q'] = $search;
        } else {
            $ordered += $q;
        }
        $qs = self::query($ordered);

        return $base.($qs !== '' ? '?'.$qs : '');
    }

    /** Query string RFC 3986, tapi koma pada daftar area (?area=a,b) dibiarkan supaya URL rapi. */
    private static function query(array $q): string
    {
        $qs = http_build_query($q, '', '&', PHP_QUERY_RFC3986);

        return isset($q['area']) && is_string($q['area']) && str_contains($q['area'], ',')
            ? str_replace('area='.rawurlencode($q['area']), 'area='.str_replace('%2C', ',', rawurlencode($q['area'])), $qs)
            : $qs;
    }

    /**
     * Alamat halaman semua vendor /{type}/vendor. Halaman ini hanya satu, jadi area dan filter
     * dibawa di query string: ?area=jakarta-selatan&kategori=venue&… (area beberapa: ?area=a,b).
     *
     * @param  array  $q  kunci query (kategori, area, filter, urut); nilai kosong dibuang
     * @param  string|null  $anchor  bagian yang dituju, mis. 'daftar' sesudah ganti kategori
     */
    public static function allVendorsPath(string $type, array $q = [], ?string $anchor = null): string
    {
        if (isset($q['area'])) {
            $areas = Filters::areas($q['area']);
            if ($areas !== []) {
                $q['area'] = implode(',', $areas);
            } else {
                unset($q['area']);
            }
        }
        $path = self::path('/'.$type.'/vendor', $q);

        return $path.(str_contains($path, '?') && $anchor ? '#'.$anchor : '');
    }

    /* ---------- WhatsApp ---------- */

    public static function refCode(string $ref, string $placement): string
    {
        return $ref.'-'.(in_array($placement, self::PLACEMENTS, true) ? $placement : 'LIST');
    }

    public static function waMessage(string $name, string $type, string $ref, string $placement): string
    {
        return 'Halo, saya dari Kamalan — ref '.self::refCode($ref, $placement).'. Saya lihat '.$name.' untuk '.Catalog::type($type)['phrase'].'.';
    }

    public static function waUrl(string $number, string $text): string
    {
        return 'https://wa.me/'.$number.'?text='.rawurlencode($text);
    }

    /** Tautan internal yang meneruskan ke wa.me (tempat pencatatan klik nanti). */
    public static function goHref(string $ref, string $type, string $placement): string
    {
        return '/go/'.$ref.'?t='.$type.'&p='.$placement;
    }

    /* ---------- kartu ---------- */

    public static function savedKey(string $kind, string $type, string $slug): string
    {
        return $kind.':'.$type.':'.$slug;
    }

    /** Masa berlaku badge Verified sejak tanggal cek. */
    public const VERIFIED_MONTHS = 12;

    /** Badge Verified masih berlaku hari ini? */
    public static function verified(array $v): bool
    {
        return ! empty($v['verifiedOn']) && Carbon::parse($v['verifiedOn'])->addMonths(self::VERIFIED_MONTHS)->isFuture();
    }

    /** "Oktober 2026" untuk "dicek …"; null kalau tidak Verified. */
    public static function verifiedMonth(array $v): ?string
    {
        return self::verified($v) ? Carbon::parse($v['verifiedOn'])->locale('id')->translatedFormat('F Y') : null;
    }

    /** Rata-rata di kartu tampil mulai dari sekian ulasan yang sudah dicek. */
    public const RATING_MIN = 3;

    /** "4,8" (koma desimal). */
    public static function ratingText(float $avg): string
    {
        return number_format($avg, 1, ',', '');
    }

    /** Rating untuk kartu: ['avg' => '4,8', 'count' => 12] kalau sudah ≥ RATING_MIN ulasan, selain itu null. */
    public static function cardRating(array $v): ?array
    {
        $r = $v['rating'] ?? null;

        return $r && $r['count'] >= self::RATING_MIN ? ['avg' => self::ratingText($r['avg']), 'count' => $r['count']] : null;
    }

    /** URL foto sampul vendor (foto pertama) di ukuran card/gallery/full; null = belum ada foto. */
    public static function cover(array $v, string $size = 'card'): ?string
    {
        return $v['images'][0][$size] ?? null;
    }

    /** Sampul paket: foto sampul vendor anggota pertama yang punya foto. */
    public static function bundleCover(array $b, string $size = 'card'): ?string
    {
        foreach ($b['members'] as [, $slug]) {
            if ($slug && ($v = Catalog::vendor($slug)) && ($url = self::cover($v, $size))) {
                return $url;
            }
        }

        return null;
    }

    public static function vendorCard(array $v, string $type, bool $promo = false, string $placement = 'LIST'): array
    {
        return [
            'key' => self::savedKey('v', $type, $v['slug']),
            'slug' => $v['slug'],
            'name' => $v['name'],
            'href' => self::vendorPath($v, $type),
            'tone' => self::tone($v['slug']),
            'img' => self::cover($v),
            'verified' => self::verified($v),
            'verifiedMonth' => self::verifiedMonth($v),
            'rating' => self::cardRating($v),
            'cat' => Catalog::category($v['cat'])['name'],
            'catHref' => '/'.$type.'/'.$v['cat'],
            'chip' => $v['cat'] === 'venue' && $v['setting'] ? self::settingText($v['setting']) : Catalog::category($v['cat'])['name'],
            'meta' => implode(' · ', array_filter(array_merge([$v['hood'], self::capText($v, $type)], self::extras($v, $type)))),
            // Tanpa chip foto (kartu "serupa" di halaman detail), suasana pindah ke meta.
            'metaNoChip' => implode(' · ', array_filter(array_merge([$v['hood'], self::capText($v, $type), $v['cat'] === 'venue' ? self::settingText($v['setting']) : null], self::extras($v, $type)))),
            'price' => 'Mulai '.self::priceFrom($v),
            'wa' => self::goHref($v['ref'], $type, $placement),
            'cta' => 'WhatsApp',
            'promo' => $promo,
        ];
    }

    public static function bundleCard(array $b, bool $promo = false, string $placement = 'LIST'): array
    {
        $eo = Catalog::vendor($b['eo'] ?? '');
        $parts = implode(' + ', array_map(fn ($m) => $m[0] === 'av-produksi' ? 'AV' : mb_strtolower(Catalog::category($m[0])['name']), $b['members']));

        return [
            'key' => self::savedKey('b', $b['type'], $b['slug']),
            'slug' => 'bundle-'.$b['type'].'-'.$b['slug'],
            'name' => $b['title'],
            'href' => self::bundlePath($b),
            'tone' => self::tone($b['slug']),
            'img' => self::bundleCover($b),
            'chip' => null,
            'meta' => ($eo ? 'oleh '.$eo['name'].' · ' : '').$parts,
            'metaNoChip' => ($eo ? 'oleh '.$eo['name'].' · ' : '').$parts,
            'price' => self::bundlePrice($b).($b['perHead'] ? ' · min. '.$b['minGuests'] : ''),
            'wa' => self::goHref($b['ref'], $b['type'], $placement),
            'cta' => 'Hubungi EO',
            'promo' => $promo,
        ];
    }

    public static function collectionTile(array $c): array
    {
        return ['href' => '/koleksi/'.$c['slug'], 'label' => $c['short'], 'sponsor' => $c['sponsor'] ?? null, 'tone' => self::tone($c['slug'], 'k', 3)];
    }

    public static function crumb(array $parts): array
    {
        return array_map(fn ($p) => ['label' => $p[0], 'href' => $p[1] ?? null], $parts);
    }
}
