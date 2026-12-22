<?php

namespace App\Catalog;

/**
 * Pencarian di dalam halaman daftar (kategori, area, semua vendor): nama vendor, kategori,
 * area, kawasan, dan fakta Sorotan (halal, indoor/outdoor, home service, gaya layanan, tipe,
 * layanan, …). Sengaja TIDAK memakai Deskripsi, catatan harga, atau FAQ.
 *
 * Teks yang bisa dicari dibangun sekali saat katalog dibangun (Catalog::build → 'search') dari
 * baris yang sama dengan daftar publik, jadi:
 * - hanya vendor yang tampil di daftar publik yang punya teks ini (vendor lain tidak pernah cocok);
 * - tidak ada query tambahan per permintaan dan jalan sama di MySQL maupun SQLite;
 * - tabelnya kecil (satu string pendek per vendor × ~280 vendor), jadi pencocokan substring di
 *   PHP untuk satu kueri < 1 ms dan tidak butuh FULLTEXT (yang tidak mendukung substring/tanda baca).
 *
 * Kueri dipecah per kata; semua kata harus cocok di salah satu field (AND antar kata), tanpa
 * peduli huruf besar/kecil dan aksen/diakritik. Kueri dipangkas dan dibatasi MAX_LENGTH.
 */
final class Search
{
    /** Panjang maksimum kueri yang dicocokkan (kata terakhir bisa terpotong). */
    public const MAX_LENGTH = 80;

    /**
     * Rapikan kueri: string, buang kontrol, spasi berlebih, potong MAX_LENGTH.
     * Mengembalikan '' kalau kosong atau bukan string.
     */
    public static function normalize(mixed $q): string
    {
        if (! is_string($q)) {
            return '';
        }
        $q = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $q) ?? '';
        $q = preg_replace('/\s+/u', ' ', trim($q)) ?? '';
        if (mb_strlen($q) > self::MAX_LENGTH) {
            $q = trim(mb_substr($q, 0, self::MAX_LENGTH));
        }

        return $q;
    }

    /**
     * Pecah kueri menjadi kata yang bisa dicocokkan: huruf kecil, aksen dibuang, tanda baca
     * jadi pemisah. Token kosong diabaikan.
     *
     * @return list<string>
     */
    public static function tokens(string $query): array
    {
        $norm = self::fold($query);
        if ($norm === '') {
            return [];
        }
        $parts = preg_split('/[^a-z0-9]+/', $norm, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique($parts));
    }

    /** Huruf kecil tanpa aksen/diakritik, untuk pencocokan. */
    public static function fold(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($n)) {
                $s = preg_replace('/\p{Mn}+/u', '', $n) ?? $n;
            }
        }
        // Huruf yang tidak terurai lewat NFD.
        $s = strtr($s, ['ß' => 'ss', 'ø' => 'o', 'æ' => 'ae', 'œ' => 'oe', 'ł' => 'l', 'đ' => 'd', 'ð' => 'd', 'þ' => 'th']);
        if (! class_exists(\Normalizer::class)) {
            // Tanpa intl: transliterasi ASCII sebagai jaring pengaman.
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if (is_string($t) && $t !== '') {
                $s = strtolower($t);
            }
        }

        return $s;
    }

    /**
     * Teks yang bisa dicari untuk satu vendor: nama, kategori, area, kawasan, dan fakta
     * Sorotan. Deskripsi (writeup), catatan harga (price_note), dan FAQ sengaja tidak ikut.
     * Hasilnya sudah di-fold (huruf kecil, tanpa aksen).
     *
     * @param  array  $v  vendor dalam bentuk Catalog
     * @param  array  $search  ['categories' => [slug => nama], 'areas' => [slug => [name, short]]]
     */
    public static function text(array $v, array $search): string
    {
        $parts = [
            $v['name'],
            $search['categories'][$v['cat']] ?? '',
            $search['areas'][$v['area']]['name'] ?? '',
            $search['areas'][$v['area']]['short'] ?? '',
            $v['hood'] ?? '',
        ];

        // ---- Fakta Sorotan (field yang tampil di kotak fakta halaman vendor) ----
        // Indoor / outdoor: 'both' cocok untuk keduanya.
        $parts[] = match ($v['setting'] ?? null) {
            'indoor' => 'indoor',
            'outdoor' => 'outdoor',
            'both' => 'indoor outdoor',
            default => '',
        };
        // Fasilitas yang tampil sebagai tag / poin di kartu & halaman.
        if (! empty($v['cateringBebas'])) {
            $parts[] = 'catering bebas';
        }
        if (! empty($v['transit'])) {
            $parts[] = 'ruang transit';
        }
        if (! empty($v['rooftop'])) {
            $parts[] = 'rooftop';
        }
        if (! empty($v['av'])) {
            $parts[] = 'av in-house sound lighting';
        }
        if (! empty($v['pkp'])) {
            $parts[] = 'pkp faktur pajak';
        }
        if (! empty($v['decorInstallation'])) {
            $parts[] = 'pemasangan termasuk';
        }
        if (! empty($v['decorCustomization'])) {
            $parts[] = 'kustomisasi';
        }
        if (! empty($v['homeService'])) {
            $parts[] = 'home service';
        }
        if (! empty($v['souvenirCustomization'])) {
            $parts[] = 'kustomisasi';
        }
        if (! empty($v['avOperator'])) {
            $parts[] = 'operator included';
        }
        if (($v['bus'] ?? 0) > 0) {
            $parts[] = 'parkir bus';
        }
        if (($v['parkir'] ?? 0) >= 100) {
            $parts[] = 'parkir 100 mobil';
        }
        // Halal: hanya yang bersertifikat yang tampil sebagai fakta "Halal Certified"
        // (Copy::highlights); 'no'/'unknown' tidak diiklankan sebagai halal.
        if (($v['halal'] ?? 'unknown') === 'certified') {
            $parts[] = 'halal certified bersertifikat';
        }

        // Gaya layanan catering: teks bebas kalau diisi, kalau tidak daftar centangnya.
        if (filled($v['serviceStyleText'] ?? null)) {
            $parts[] = (string) $v['serviceStyleText'];
        }
        foreach ((array) ($v['serviceStyle'] ?? []) as $s) {
            $parts[] = (string) $s;
        }
        $parts[] = (string) ($v['cateringType'] ?? '');
        // Tipe / layanan khas kategori.
        $parts[] = (string) ($v['docType'] ?? '');
        $parts[] = (string) ($v['avScope'] ?? '');
        $parts[] = (string) ($v['souvenirType'] ?? '');
        $parts[] = (string) ($v['entertainmentType'] ?? '');
        $parts[] = (string) ($v['stylingType'] ?? '');
        $parts[] = (string) ($v['serviceArea'] ?? '');

        $clean = array_filter(array_map(fn ($s) => trim((string) $s), $parts), fn ($s) => $s !== '');

        return self::fold(implode(' | ', $clean));
    }

    /**
     * Semua kata di $tokens muncul di teks pencarian vendor? Kueri kosong (tanpa token) = semua lolos.
     *
     * @param  string|null  $search  teks pencarian vendor (Search::text, sudah di-fold)
     * @param  list<string>  $tokens
     */
    public static function matches(?string $search, array $tokens): bool
    {
        if ($tokens === []) {
            return true;
        }
        if ($search === null || $search === '') {
            return false;
        }
        foreach ($tokens as $t) {
            if (! str_contains($search, $t)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Saring daftar vendor (bentuk Catalog) dengan kueri. Urutan dipertahankan; kueri kosong
     * mengembalikan daftar apa adanya.
     *
     * @param  list<array>  $vendors
     * @return list<array>
     */
    public static function filter(array $vendors, ?string $query): array
    {
        $tokens = self::tokens((string) $query);
        if ($tokens === []) {
            return array_values($vendors);
        }
        $search = Catalog::searchText();
        $out = [];
        foreach ($vendors as $v) {
            if (self::matches($search[$v['slug']] ?? null, $tokens)) {
                $out[] = $v;
            }
        }

        return $out;
    }
}
