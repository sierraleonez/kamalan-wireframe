<?php

namespace App\Search;

use App\Catalog\Catalog;
use App\Catalog\GlobalSearch;
use App\Catalog\Search;

/**
 * Saran ejaan "Maksud kamu: …?" untuk pencarian global (card P3c-3).
 *
 * Kamus = nama vendor yang tampil di daftar publik + nama kategori + nama area, dibangun di
 * Catalog::build (kunci 'suggest') sehingga ikut dibangun ulang tiap kali cache katalog dibangun
 * ulang. Kueri dan kamus dibandingkan dalam bentuk ter-fold (huruf kecil, tanpa aksen, tanda
 * baca/spasi jadi pemisah), lalu levenshtein() PHP dihitung pada:
 * 1. kueri satu kata terhadap entri kamus satu kata ("ballrom" → "ballroom");
 * 2. tiap kata kueri (≥ 4 huruf) terhadap tiap kata/frasa kamus, satu kata dikoreksi
 *    ("depokk" → "Depok", "jakarta selatn" → "jakarta selatan", "jakrta selatan" → "jakarta selatan").
 * Kata < 4 huruf dilewati. Ambang: 1 suntingan untuk 4–6 huruf, 2 untuk ≥ 7 huruf (kata kueri dan
 * kata kamus harus lolos ambangnya masing-masing). Koreksi kueri utuh didahulukan, lalu tiap kata
 * menurut jarak per huruf terkecil (seri = urutan kamus). Nama vendor tidak pernah jadi saran
 * utuh (frasa multi-kata hanya diganti perkataannya).
 *
 * Hasil: kueri utuh yang sudah dikoreksi (maksimal satu saran), hanya kalau (a) berbeda dari kueri
 * asli dan (b) punya ≥ 1 hasil pencarian global (lihat GlobalSearch::search).
 */
final class Suggest
{
    /** Panjang minimum kata yang boleh disarankan. */
    public const MIN_WORD = 4;

    /** Batas kandidat koreksi yang diuji per lingkup (urut prioritas: yang pertama punya hasil menang). */
    public const MAX_CANDIDATES = 5;

    /** Kamus ter-fold untuk isi kamus terakhir: ['key' => isi kamus, 'words' => […], 'byLen' => […]]. */
    private static ?array $dict = null;

    /** Memo hasil "punya hasil?" selama satu panggilan forChip(). */
    private static ?array $hits = null;

    /** Jumlah kandidat yang diuji hasResults() pada panggilan forInScope() terakhir (untuk tes). */
    private static int $probed = 0;

    /** Jumlah kandidat yang diuji hasResults() pada forInScope() terakhir (maks. MAX_CANDIDATES). */
    public static function lastProbeCount(): int
    {
        return self::$probed;
    }

    /**
     * Saran untuk $q, atau null kalau tidak ada. $type = jenis acara terpilih (null = Semua):
     * koreksi harus punya ≥ 1 hasil di lingkup itu (sama seperti aturan chip di panel header).
     */
    public static function for(mixed $q, ?string $type = null): ?string
    {
        $raw = Search::normalize($q);
        $tokens = self::split($raw);
        if ($tokens === [] || mb_strlen(self::foldJoin($tokens)) < self::MIN_WORD) {
            return null;
        }
        $picked = is_string($type) && Catalog::type($type) !== null ? $type : null;

        return self::forInScope($tokens, $raw, $picked, self::dictionary());
    }

    /**
     * Saran untuk kueri tanpa hasil di chip jenis acara $picked: koreksi yang punya hasil di chip
     * itu dulu; kalau semua kandidat hanya punya hasil di jenis acara lain, kandidat terbaik dalam
     * lingkup Semua (halaman /cari lalu menautkan ke chip yang punya hasil).
     */
    public static function forChip(mixed $q, string $picked): ?string
    {
        if (Catalog::type($picked) === null) {
            return null;
        }
        $raw = Search::normalize($q);
        $tokens = self::split($raw);
        if ($tokens === [] || mb_strlen(self::foldJoin($tokens)) < self::MIN_WORD) {
            return null;
        }
        $dict = self::dictionary();
        self::$hits = [];
        try {
            return self::forInScope($tokens, $raw, $picked, $dict)
                ?? self::forInScope($tokens, $raw, null, $dict);
        } finally {
            self::$hits = null;
        }
    }

    /** Ambang suntingan: 1 untuk 4–6 huruf, 2 untuk ≥ 7 huruf, 0 (tidak disarankan) untuk < 4. */
    public static function threshold(int $len): int
    {
        if ($len < self::MIN_WORD) {
            return 0;
        }

        return $len >= 7 ? 2 : 1;
    }

    /**
     * Susun kandidat koreksi untuk token kueri ter-fold, urut prioritas, lalu kembalikan yang
     * pertama berbeda dari kueri asli dan punya ≥ 1 hasil di lingkup $picked.
     *
     * @param  list<string>  $tokens
     * @param  array{key:string, words:array<string,string>, byLen:array<int, list<array{0:string,1:string}>>}  $dict
     */
    private static function forInScope(array $tokens, string $raw, ?string $picked, array $dict): ?string
    {
        self::$probed = 0;
        $folded = self::foldJoin($tokens);
        $rawFold = Search::fold($raw);

        /** @var list<array{0:float,1:int,2:list<string>,3:int,4:?string}> $cands */
        $cands = [];

        // 1) Kueri satu kata terhadap entri kamus satu kata ("ballrom" → "ballroom").
        if (count($tokens) === 1) {
            $maxQ = self::threshold(mb_strlen($folded));
            if ($maxQ > 0) {
                foreach ($dict['byLen'][1] ?? [] as [$orig, $fold]) {
                    $d = levenshtein($folded, $fold);
                    if ($d > 0 && $d <= min($maxQ, self::threshold(mb_strlen($fold)))) {
                        $cands[] = [0.0, 0, [$fold], -1, $orig];
                    }
                }
            }
        }

        // 2) Tiap kata (≥ 4 huruf) terhadap tiap kata/frasa kamus: satu token dikoreksi, token
        //    lain dibiarkan. Jarak dinormalisasi per huruf (0..1) supaya koreksi kueri utuh di
        //    poin 1 bisa bersaing adil dengan koreksi satu kata yang kebetulan jaraknya sama.
        foreach ($tokens as $i => $tok) {
            $maxQ = self::threshold(mb_strlen($tok));
            if ($maxQ === 0) {
                continue;
            }
            foreach ($dict['words'] as $word => $orig) {
                $maxE = self::threshold(mb_strlen($word));
                $limit = min($maxQ, $maxE);
                if ($limit === 0 || $word === $tok || abs(mb_strlen($word) - mb_strlen($tok)) > $limit) {
                    continue;
                }
                $d = levenshtein($tok, $word);
                if ($d > 0 && $d <= $limit) {
                    $fixed = $tokens;
                    array_splice($fixed, $i, 1, [$word]);
                    $cands[] = [$d / max(1, mb_strlen($tok)), 1, $fixed, $i, $orig];
                }
            }
        }

        usort($cands, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        // Hanya MAX_CANDIDATES kandidat teratas yang dicek ke pencarian global (tiap cek = satu
        // panggilan GlobalSearch::search penuh): kandidat teratas sudah yang paling dekat.
        $seen = [];
        $tried = 0;
        foreach ($cands as [, , $fixed, $at, $orig]) {
            if ($tried >= self::MAX_CANDIDATES) {
                break;
            }
            if ($at >= 0 && $orig !== null) {
                // Satu token dikoreksi: pakai ejaan asli entri kamus (frasa kamus dipecah per kata).
                $parts = self::split($orig);
                array_splice($fixed, $at, 1, $parts);
                $cand = implode(' ', $fixed);
            } else {
                $cand = implode(' ', $fixed);
            }
            $cand = Search::normalize($cand);
            $key = Search::fold($cand);
            if ($cand === '' || $key === $rawFold || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $tried++;
            self::$probed = $tried;
            if (self::hasResults($cand, $picked)) {
                return $cand;
            }
        }

        return null;
    }

    /**
     * Kueri $q punya ≥ 1 hasil global di lingkup $picked? (lihat GlobalSearch::search)
     * log: false — menguji kandidat koreksi tidak pernah mencatat baris search_misses; hanya
     * kueri yang benar-benar diketik pengunjung yang boleh tercatat (satu baris, di GlobalSearch::search).
     */
    private static function hasResults(string $q, ?string $picked): bool
    {
        $key = $q."\x1f".($picked ?? '');
        if (self::$hits !== null && array_key_exists($key, self::$hits)) {
            return self::$hits[$key];
        }
        $ok = GlobalSearch::search($q, $picked, log: false)['seeAll'] !== null;
        if (self::$hits !== null) {
            self::$hits[$key] = $ok;
        }

        return $ok;
    }

    /**
     * Pecah teks jadi kata ter-fold (huruf kecil, tanpa aksen, hanya a-z0-9).
     *
     * @return list<string>
     */
    private static function split(string $q): array
    {
        $folded = Search::fold($q);

        return array_values(array_filter(preg_split('/[^a-z0-9]+/', $folded, -1, PREG_SPLIT_NO_EMPTY) ?: [], fn ($w) => $w !== ''));
    }

    private static function foldJoin(array $tokens): string
    {
        return implode(' ', $tokens);
    }

    /**
     * Kamus ter-fold, di-memo per isi kamus (katalog dibangun ulang → isi berubah → dihitung lagi):
     * - words: kata ter-fold → ejaan kamus yang dipakai balik. Nama satu kata memakai ejaan
     *   aslinya ("iBox"); frasa multi-kata menambah dirinya sendiri sebagai kata (frasa ter-fold,
     *   mis. "jakarta selatan") supaya bisa jadi koreksi satu token.
     * - byLen: entri kamus per jumlah kata (untuk koreksi kueri utuh).
     *
     * @return array{key:string, words:array<string,string>, byLen:array<int, list<array{0:string,1:string}>>}
     */
    private static function dictionary(): array
    {
        $list = Catalog::suggestDictionary();
        $key = implode("\x1f", $list);
        if (self::$dict !== null && self::$dict['key'] === $key) {
            return self::$dict;
        }
        $words = [];
        $whole = [];
        $byLen = [];
        foreach ($list as $name) {
            $name = trim((string) $name);
            $toks = self::split($name);
            if ($toks === [] || count($toks) > 8) {
                continue;
            }
            $fold = self::foldJoin($toks);
            if (count($toks) === 1) {
                $words[$toks[0]] ??= $name;
            } else {
                foreach ($toks as $t) {
                    $words[$t] ??= $t;
                }
                $words[$fold] ??= $fold;
            }
            if (! isset($whole[$fold])) {
                $whole[$fold] = true;
                $byLen[count($toks)][] = [$name, $fold];
            }
        }

        return self::$dict = ['key' => $key, 'words' => $words, 'byLen' => $byLen];
    }
}
