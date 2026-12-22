<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\EmptyState;
use App\Catalog\GlobalSearch;
use App\Catalog\Pages;
use App\Catalog\Search;
use App\Livewire\Listing;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Keadaan kosong pencarian dengan "jalan keluar" (card P3c-2): ?q= dengan 0 hasil di
 * /{type}/{cat}, halaman area /{type}/{cat}/{area}, dan /{type}/vendor.
 */
class EmptySearchStateTest extends TestCase
{
    /** @return list<array<string,mixed>> jalan keluar dari HTML (data-way + href + label). */
    private function ways(string $html): array
    {
        preg_match_all('#<a class="sugg" data-way="([a-z-]+)" href="([^"]+)"[^>]*>(.*?)</a>#s', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $row) {
            $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($row[3]), ENT_QUOTES | ENT_HTML5)));
            $out[] = ['key' => $row[1], 'href' => html_entity_decode($row[2], ENT_QUOTES | ENT_HTML5), 'text' => $text];
        }

        return $out;
    }

    private function emptyBlock(string $html): string
    {
        $start = strpos($html, 'data-empty-search');
        $this->assertNotFalse($start, 'blok keadaan kosong pencarian ada');
        $ends = array_filter([strpos($html, '<div class="nemu open"', $start), strpos($html, '<form class="form demand"', $start)], fn ($x) => $x !== false);
        $end = $ends ? min($ends) : false;

        return substr($html, $start, $end === false ? null : $end - $start);
    }

    /* ---------------- jalan keluar: tampil/sembunyi + jumlah + href ---------------- */

    public function test_ways_out_show_and_hide_with_counts_and_hrefs(): void
    {
        // q yang cocok dengan vendor venue di luar filter (Ballroom Kebayoran ada di Jaksel, bukan
        // di Depok/outdoor): filter menyembunyikannya → 0 hasil dengan filter; tanpa filter ada.
        $noFilter = Pages::countFor('wedding', 'venue', null, ['q' => 'ballroom kebayoran']);
        $this->assertGreaterThan(0, $noFilter);
        $keepN = Pages::countFor('wedding', 'venue', 'depok', ['tipe' => 'outdoor']);
        $this->assertGreaterThan(0, $keepN);

        $p = Pages::listing('wedding', 'venue', 'depok', ['tipe' => 'outdoor', 'q' => 'ballroom kebayoran']);
        $this->assertTrue($p['zero']);
        $es = $p['emptySearch'];
        $this->assertNotNull($es);
        $this->assertSame('ballroom kebayoran', $es['q']);
        $this->assertSame('dengan filter: Depok, Outdoor', $es['filterLine']);
        $this->assertSame(['no-filter', 'global', 'no-query'], array_column($es['ways'], 'key'));

        // Urutan 1 → 2 → 3, label sesuai spesifikasi, jumlah benar.
        $this->assertSame(['no-filter', 'global', 'no-query'], array_column($es['ways'], 'key'));
        [$w1, $w2, $w3] = $es['ways'];
        $this->assertSame('Hapus filter, tetap cari “ballroom kebayoran”', $w1['label']);
        $this->assertSame($noFilter, $w1['n']);
        $this->assertSame('/wedding/venue?q=ballroom%20kebayoran', $w1['href']);
        // Jalan keluar 2 = "Lihat semua" panel cari global: halaman daftar HTML /{type}/vendor?q=…,
        // BUKAN /cari (endpoint JSON). Jumlahnya = total kartu di halaman tujuan itu.
        $this->assertSame('Cari “ballroom kebayoran” di semua vendor', $w2['label']);
        $this->assertSame('/wedding/vendor?q=ballroom%20kebayoran', $w2['href']);
        $this->assertSame(GlobalSearch::search('ballroom kebayoran', 'wedding')['seeAll']['href'], $w2['href']);
        $this->assertArrayNotHasKey('panel', $w2);
        $targetHtml = $this->get($w2['href'])->assertOk();
        $this->assertStringStartsWith('text/html', (string) $targetHtml->headers->get('content-type'));
        $targetRt = $targetHtml->getContent();
        $this->assertSame(Pages::countFor('wedding', null, null, ['q' => 'ballroom kebayoran']), $w2['n']);
        $this->assertSame(Pages::listing('wedding', null, null, ['q' => 'ballroom kebayoran'])['total'], $w2['n']);
        // Kartu hasil di halaman tujuan (tanpa skeleton): jumlahnya = N.
        $this->assertSame($w2['n'], preg_match_all('/class="card(?! skel)/', $targetRt));
        // /{type}/vendor?q=… dijawab halaman daftar dengan kartu (bukan JSON panel /cari).
        $this->assertStringContainsString('data-feed', $targetRt);
        $this->assertStringContainsString('<b>'.$w2['n'].'</b> vendor', $targetRt);
        $this->assertSame('Hapus pencarian, tetap pakai filter', $w3['label']);
        $this->assertSame($keepN, $w3['n']);
        // Area pendarat + filter: bentuk kanonis tautan internal (Present::path: area dulu, q
        // terakhir — sama dengan tautan chip filter di daftar ini).
        $this->assertSame('/wedding/venue/depok?tipe=outdoor', $w3['href']);
        // Dari /{type}/{cat}?area=depok: jalan keluar 3 = /wedding/venue?area=depok&tipe=outdoor.
        // Bentuk kanonis sama dengan tautan chip filter di daftar ini (chips[area].href), area dulu.
        $p0 = Pages::listing('wedding', 'venue', null, ['area' => 'depok', 'tipe' => 'outdoor', 'q' => 'ballroom kebayoran']);
        $this->assertSame('/wedding/venue?tipe=outdoor&q=ballroom%20kebayoran', collect($p0['chips'])->firstWhere('key', 'area')['href']);
        $this->assertSame('/wedding/venue/depok?tipe=outdoor', collect($p0['emptySearch']['ways'])->firstWhere('key', 'no-query')['href']);

        // HTML: judul, baris filter, ketiga jalan keluar (+ jumlah), urutan, href nyata <a>.
        $html = $this->get('/wedding/venue/depok?tipe=outdoor&q=ballroom%20kebayoran')->assertOk()->getContent();
        $block = $this->emptyBlock($html);
        $this->assertStringContainsString('Belum ada venue pernikahan untuk <b>“ballroom kebayoran”</b>', $block);
        $this->assertStringContainsString('dengan filter: Depok, Outdoor', $block);
        $ways = $this->ways($block);
        $this->assertSame(['no-filter', 'global', 'no-query'], array_column($ways, 'key'));
        $this->assertStringContainsString("Hapus filter, tetap cari “ballroom kebayoran” ({$noFilter})", $ways[0]['text']);
        $this->assertStringContainsString("Cari “ballroom kebayoran” di semua vendor ({$w2['n']})", $ways[1]['text']);
        $this->assertStringContainsString("Hapus pencarian, tetap pakai filter ({$keepN})", $ways[2]['text']);
        $this->assertSame($w1['href'], $ways[0]['href']);
        $this->assertSame($w2['href'], $ways[1]['href']);
        $this->assertSame($w3['href'], $ways[2]['href']);
        // href adalah tautan biasa (+ wire:navigate), bukan tombol JS saja.
        $this->assertMatchesRegularExpression('#<a class="sugg" data-way="no-filter" href="/wedding/venue\?q=ballroom%20kebayoran" wire:navigate>#', $block);
        // Tanpa hasil global (q tidak cocok di jenis acara ini) → jalan keluar 2 tidak tampil.
        $this->assertStringNotContainsString('data-way="global"', $this->emptyBlock($this->get('/wedding/venue/depok?tipe=outdoor&q=zzznotfound')->assertOk()->getContent()));
    }

    public function test_way_out_hidden_when_it_gives_zero_results(): void
    {
        // q yang tidak cocok dengan apa pun di jenis acara ini: jalan keluar 1 (hapus filter,
        // tetap q) & 2 (cari global: 0) sembunyi, jalan keluar 3 (filter saja) tetap muncul.
        $p = Pages::listing('wedding', 'venue', 'depok', ['tipe' => 'outdoor', 'q' => 'zzznotfound']);
        $this->assertSame(['no-query'], array_column($p['emptySearch']['ways'], 'key'));
        $this->assertNull(GlobalSearch::search('zzznotfound', 'wedding')['seeAll']);
        $this->assertSame(Pages::countFor('wedding', 'venue', 'depok', ['tipe' => 'outdoor']), $p['emptySearch']['ways'][0]['n']);
        $block = $this->emptyBlock($this->get('/wedding/venue/depok?tipe=outdoor&q=zzznotfound')->assertOk()->getContent());
        $this->assertSame(['no-query'], array_column($this->ways($block), 'key'));
        $this->assertStringNotContainsString('Hapus filter, tetap cari “zzznotfound”', $block);
        $this->assertStringNotContainsString('Cari “zzznotfound” di semua vendor', $block);

        // q "katering" cocok dengan vendor catering (kategori lain, jenis acara sama) tapi tidak
        // dengan satu pun venue → jalan keluar 1 (tetap cari di Venue: 0) sembunyi, jalan keluar 2
        // tampil (jumlah = total halaman /wedding/vendor?q=katering), jalan keluar 3 (filter
        // saja: ada) tetap.
        $q = 'katering';
        $this->assertSame(0, Pages::countFor('wedding', 'venue', null, ['q' => $q]));
        $n2 = Pages::countFor('wedding', null, null, ['q' => $q]);
        $this->assertGreaterThan(0, $n2);
        $p2 = Pages::listing('wedding', 'venue', 'depok', ['tipe' => 'outdoor', 'q' => $q]);
        $this->assertTrue($p2['zero']);
        $this->assertSame(['global', 'no-query'], array_column($p2['emptySearch']['ways'], 'key'));
        $this->assertSame($n2, $p2['emptySearch']['ways'][0]['n']);
        $this->assertSame('/wedding/vendor?q=katering', $p2['emptySearch']['ways'][0]['href']);
        $this->assertSame(Pages::listing('wedding', null, null, ['q' => $q])['total'], $p2['emptySearch']['ways'][0]['n']);

        // Tanpa filter sama sekali (q saja, 0 hasil): q satu-satunya penyaring, jadi jalan keluar
        // "Lihat semua {noun} (N)" = daftar ini tanpa q; N = total daftar itu (Pages::countFor
        // tanpa q), tautannya halaman kategori tanpa q. Bukan /{type}/vendor?q=… (q dibuang).
        $p0 = Pages::listing('wedding', 'venue', null, ['q' => 'zzznotfound']);
        $this->assertNull($p0['emptySearch']['filterLine']);
        $w = $p0['emptySearch']['ways'];
        $this->assertSame(['all'], array_column($w, 'key'));
        $this->assertSame('Lihat semua venue', $w[0]['label']);
        $this->assertSame(Pages::countFor('wedding', 'venue', null, []), $w[0]['n']);
        $this->assertSame(Pages::listing('wedding', 'venue', null, [])['total'], $w[0]['n']);
        $this->assertGreaterThan(0, $w[0]['n']);
        $this->assertSame('/wedding/venue', $w[0]['href']);
        $block = $this->emptyBlock($this->get('/wedding/venue?q=zzznotfound')->assertOk()->getContent());
        $this->assertStringContainsString('Belum ada venue pernikahan untuk <b>“zzznotfound”</b>', $block);
        $this->assertStringNotContainsString('dengan filter:', $block);
        // "Lihat semua venue (N)": label + jumlah dirender di baris jalan keluar.
        $this->assertMatchesRegularExpression('#<a class="sugg" data-way="all" href="/wedding/venue" wire:navigate><span>Lihat semua venue <span class="n">\('.$w[0]['n'].'\)</span></span>#', $block);
        // Tanpa q, jalan keluar ini ke daftar biasa: 200, kartu = N, bukan keadaan kosong.
        $target = $this->get($w[0]['href'])->assertOk()->getContent();
        $this->assertStringNotContainsString('data-empty-search', $target);
        $this->assertStringContainsString('data-total="'.$w[0]['n'].'"', $target);
    }

    public function test_way_out_all_exists_without_filters_on_all_vendors_and_keeps_sort(): void
    {
        // Semua vendor tanpa filter: "Lihat semua vendor (N)" → /{type}/vendor tanpa q, N = total
        // /{type}/vendor tanpa q. Dengan kategori terpilih: /{type}/vendor?kategori=… tanpa q,
        // N = total daftar semua vendor (bukan hanya kategori pilihan, sesuai label "semua").
        $p = Pages::listing('wedding', null, null, ['q' => 'zzznotfound']);
        $w = $p['emptySearch']['ways'][0];
        $this->assertSame(['all'], array_column($p['emptySearch']['ways'], 'key'));
        $this->assertSame('Lihat semua vendor', $w['label']);
        $this->assertSame('/wedding/vendor', $w['href']);
        $this->assertSame(Pages::listing('wedding', null, null, [])['total'], $w['n']);
        $this->assertSame(Pages::countFor('wedding', null, null, []), $w['n']);
        $vk = Pages::listing('wedding', null, null, ['kategori' => 'venue', 'q' => 'zzznotfound']);
        $wk = $vk['emptySearch']['ways'][0];
        $this->assertSame(['all'], array_column($vk['emptySearch']['ways'], 'key'));
        $this->assertSame('Lihat semua venue', $wk['label']);
        $this->assertSame('/wedding/vendor?kategori=venue', $wk['href']);
        $this->assertSame(Pages::listing('wedding', null, null, ['kategori' => 'venue'])['total'], $wk['n']);
        // Render HTTP penuh /wedding/vendor?kategori=venue: komponen Livewire di-mount sebagai
        // halaman semua vendor (cat=''), kategori ?kategori= dibaca dari query — jalan keluarnya
        // tetap /wedding/vendor?kategori=venue (bukan /wedding/venue).
        $htmlK = $this->get('/wedding/vendor?kategori=venue&q=zzznotfound')->assertOk()->getContent();
        $block = $this->emptyBlock($htmlK);
        $this->assertMatchesRegularExpression('#<a class="sugg" data-way="all" href="/wedding/vendor\?kategori=venue" wire:navigate><span>Lihat semua venue <span class="n">\('.$wk['n'].'\)</span></span>#', $block);
        $this->assertStringNotContainsString('/wedding/venue"', $block);
        // Livewire update pada halaman yang sama (ketikan di kotak cari) juga tetap di /wedding/vendor.
        Livewire::withQueryParams(['kategori' => 'venue', 'q' => 'zzznotfound'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertSeeHtml('data-way="all" href="/wedding/vendor?kategori=venue"');
        $this->assertStringContainsString('data-total="'.$wk['n'].'"', $this->get($wk['href'])->assertOk()->getContent());

        // Urutan yang dipilih dipertahankan (href menyalin urut, hitungan sama — urutan tidak
        // mengubah jumlah) dan hal yang sama berlaku untuk halaman area? Area = filter, jadi di
        // /wedding/venue/jakarta-selatan?q=… jalan keluarnya adalah jalan keluar 3 (no-query),
        // bukan jalan keluar tanpa filter: filter & area tetap.
        $s = Pages::listing('wedding', 'venue', null, ['q' => 'zzznotfound', 'urut' => 'harga']);
        $this->assertSame('/wedding/venue?urut=harga', $s['emptySearch']['ways'][0]['href']);
        $this->assertSame(Pages::listing('wedding', 'venue', null, [])['total'], $s['emptySearch']['ways'][0]['n']);
        $this->assertSame('Lihat semua venue', $s['emptySearch']['ways'][0]['label']);

        // Dengan filter aktif: urutan tetap 1, 2, 3 dan TIDAK ada jalan keluar "Lihat semua"
        // terpisah (jalan keluar 3 = hapus pencarian, tetap pakai filter).
        $f = Pages::listing('wedding', 'venue', 'depok', ['tipe' => 'outdoor', 'q' => 'zzznotfound']);
        $this->assertSame(['no-query'], array_column($f['emptySearch']['ways'], 'key'));
        $this->assertNotContains('all', array_column($f['emptySearch']['ways'], 'key'));
        $f2 = Pages::listing('wedding', 'venue', 'depok', ['tipe' => 'outdoor', 'q' => 'ballroom kebayoran']);
        $this->assertSame(['no-filter', 'global', 'no-query'], array_column($f2['emptySearch']['ways'], 'key'));
        // Hitungan jalan keluar 3 di halaman area/filter = daftar dengan filter & area itu tanpa q.
        $n3 = collect($f2['emptySearch']['ways'])->firstWhere('key', 'no-query');
        $this->assertSame(Pages::listing('wedding', 'venue', 'depok', ['tipe' => 'outdoor'])['total'], $n3['n']);

        // Tanpa kata yang bisa dicari (q hanya tanda baca / q kosong): tidak ada keadaan kosong
        // pencarian / jalan keluar "Lihat semua" (bukan sebuah pencarian).
        $this->assertNull(Pages::listing('wedding', 'venue', null, ['q' => '!!!'])['emptySearch']);
        $this->assertNull(Pages::listing('wedding', 'venue', null, [])['emptySearch']);
    }

    public function test_way_out_1_only_when_filters_active_and_way_out_3_only_when_filters_active(): void
    {
        // q cocok di kategori ini (/wedding/venue tanpa filter ada hasil), tapi tidak di area+filter.
        $p = Pages::listing('wedding', 'venue', null, ['area' => 'depok', 'tipe' => 'outdoor', 'q' => 'kebayoran']);
        $this->assertTrue($p['zero']);
        $keys = array_column($p['emptySearch']['ways'], 'key');
        $this->assertContains('no-filter', $keys);
        $this->assertContains('no-query', $keys);
        $this->assertSame(Pages::countFor('wedding', 'venue', null, ['q' => 'kebayoran']), collect($p['emptySearch']['ways'])->firstWhere('key', 'no-filter')['n']);
        $this->assertSame('/wedding/venue?q=kebayoran', collect($p['emptySearch']['ways'])->firstWhere('key', 'no-filter')['href']);
        $this->assertSame('/wedding/venue/depok?tipe=outdoor', collect($p['emptySearch']['ways'])->firstWhere('key', 'no-query')['href']);
        $this->assertSame(Pages::countFor('wedding', 'venue', 'depok', ['tipe' => 'outdoor']), collect($p['emptySearch']['ways'])->firstWhere('key', 'no-query')['n']);
    }

    public function test_ways_out_on_all_vendors_page_and_area_page(): void
    {
        // /{type}/vendor?kategori=venue + filter: sama dengan halaman kategori, tautan berbentuk semua vendor.
        $p = Pages::listing('wedding', null, null, ['kategori' => 'venue', 'area' => 'jakarta-selatan', 'tipe' => 'outdoor', 'q' => 'ballroom kebayoran']);
        $this->assertTrue($p['zero']);
        $es = $p['emptySearch'];
        $this->assertSame('venue', $es['noun'], 'judul menamai kategorinya, bukan "vendor"');
        $this->assertStringContainsString('Belum ada venue pernikahan untuk', $this->emptyBlock($this->get('/wedding/vendor?kategori=venue&area=jakarta-selatan&tipe=outdoor&q=ballroom%20kebayoran')->assertOk()->getContent()));
        // Tanpa kategori: "Belum ada vendor pernikahan …".
        // (kategori 'dekorasi' + area yang tidak ada vendor dekorasi: pakai filter tipe outdoor
        // di kategori eo yang tidak punya kata "katering"? => pakai kategori 'eo' + area depok.)
        $pa = Pages::listing('wedding', null, null, ['kategori' => 'eo', 'area' => 'depok', 'q' => 'katering']);
        $this->assertTrue($pa['zero']);
        $this->assertSame('eo', $pa['emptySearch']['noun'], 'judul menamai kategori yang dipilih');
        // Di semua vendor, q "katering" cocok di semua vendor (tanpa kategori, 13): jalan keluar 1
        // (hapus area Depok, tetap cari) = /wedding/vendor?kategori=eo&q=katering → jumlahnya
        // Pages::countFor($type, null, null, q) = 13 (> 0), jadi jalan keluar 1 ikut tampil;
        // jalan keluar 2 (/wedding/vendor?q=katering) juga 13; jalan keluar 3 (eo + Depok = 3).
        $this->assertSame(['no-filter', 'global', 'no-query'], array_column($pa['emptySearch']['ways'], 'key'));
        $this->assertSame('/wedding/vendor?kategori=eo&q=katering', $pa['emptySearch']['ways'][0]['href']);
        $this->assertSame('/wedding/vendor?q=katering', $pa['emptySearch']['ways'][1]['href']);
        $this->assertSame('dengan filter: Depok', $pa['emptySearch']['filterLine']);
        $blockA = $this->emptyBlock($this->get('/wedding/vendor?kategori=eo&area=depok&q=katering')->assertOk()->getContent());
        $this->assertStringContainsString('Belum ada eo pernikahan untuk <b>“katering”</b>', $blockA);
        // Tanpa kategori di /wedding/vendor + q yang tidak cocok dengan apa pun: "vendor".
        $pv = Pages::listing('wedding', null, null, ['area' => 'depok', 'q' => 'zzznotfound']);
        $this->assertTrue($pv['zero']);
        $this->assertSame('vendor', $pv['emptySearch']['noun']);
        $this->assertStringContainsString('Belum ada vendor pernikahan untuk <b>“zzznotfound”</b>', $this->emptyBlock($this->get('/wedding/vendor?area=depok&q=zzznotfound')->assertOk()->getContent()));
        $this->assertSame(['no-filter', 'global', 'no-query'], array_column($es['ways'], 'key'));
        $this->assertSame('/wedding/vendor?kategori=venue&q=ballroom%20kebayoran', $es['ways'][0]['href']);
        $this->assertSame('/wedding/vendor?q=ballroom%20kebayoran', $es['ways'][1]['href']);
        $this->assertSame('/wedding/vendor?kategori=venue&tipe=outdoor', $es['ways'][2]['href'], 'area ikut dihapus bersama q, seperti chip area di daftar ini');
        $this->assertSame(Pages::countFor('wedding', 'venue', null, ['q' => 'ballroom kebayoran']), $es['ways'][0]['n']);
        // Halaman semua vendor + kategori venue: Pages::countFor($type, null, …) hanya mengenal
        // terverifikasi + area, jadi tipe tidak ikut di hitungan jalan keluar 3 semua vendor.
        $this->assertSame(Pages::countFor('wedding', null, 'jakarta-selatan', []), $es['ways'][2]['n']);
        $this->assertSame('dengan filter: Jakarta Selatan, Outdoor', $es['filterLine']);
        $block = $this->emptyBlock($this->get('/wedding/vendor?kategori=venue&area=jakarta-selatan&tipe=outdoor&q=ballroom%20kebayoran')->assertOk()->getContent());
        $this->assertCount(3, $this->ways($block));

        // Halaman pendarat area /wedding/venue/jakarta-selatan (area di segmen URL): q yang cocok
        // venue indoor Jaksel tapi tersaring ("taman cilandak" = outdoor, kapasitas kecil).
        $a = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'indoor', 'kapasitas' => 'lt150', 'q' => 'taman cilandak']);
        $this->assertTrue($a['zero'], 'venue indoor Jaksel <150 tamu + "taman cilandak" (outdoor) = 0');
        $this->assertSame('/wedding/venue?q=taman%20cilandak', collect($a['emptySearch']['ways'])->firstWhere('key', 'no-filter')['href']);
        $this->assertGreaterThan(0, collect($a['emptySearch']['ways'])->firstWhere('key', 'no-filter')['n']);
        $this->assertSame('/wedding/venue/jakarta-selatan?kapasitas=lt150&tipe=indoor', collect($a['emptySearch']['ways'])->firstWhere('key', 'no-query')['href']);
        $this->assertSame('dengan filter: Jakarta Selatan, Kapasitas: di bawah 150, Indoor', $a['emptySearch']['filterLine']);
        $htmlA = $this->emptyBlock($this->get('/wedding/venue/jakarta-selatan?tipe=indoor&kapasitas=lt150&q=taman%20cilandak')->assertOk()->getContent());
        $this->assertStringContainsString('<a class="sugg" data-way="no-filter" href="/wedding/venue?q=taman%20cilandak" wire:navigate>', $htmlA);
        $this->assertStringContainsString('<a class="sugg" data-way="no-query" href="/wedding/venue/jakarta-selatan?kapasitas=lt150&amp;tipe=indoor" wire:navigate>', $htmlA);
        // pendarat + ?area= lain: tautan tetap berbentuk query di alamat pendaratnya (seperti Pages::listing).
        // Dua area di /wedding/venue?area=a,b: tautan jalan keluar 3 & chip populer berbentuk ?area=a,b.
        $aq = Pages::listing('wedding', 'venue', null, ['area' => 'depok,jakarta-selatan', 'tipe' => 'indoor', 'q' => 'taman cilandak']);
        $this->assertTrue($aq['zero']);
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok&tipe=indoor', collect($aq['emptySearch']['ways'])->firstWhere('key', 'no-query')['href']);
        $this->assertSame('dengan filter: Jakarta Selatan, Depok, Indoor', $aq['emptySearch']['filterLine']);
        // Pendarat + ?area= lain (asQuery): tetap di alamat pendarat dengan ?area=a,b (seperti Present::listingPath).
        $aq2 = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['area' => 'depok', 'tipe' => 'indoor', 'q' => 'taman cilandak'], asQuery: true);
        $this->assertTrue($aq2['zero']);
        $href2 = collect($aq2['emptySearch']['ways'])->firstWhere('key', 'no-query')['href'];
        $this->assertStringStartsWith('/wedding/venue', $href2);
        $this->assertStringContainsString('area=', $href2);
        $this->assertStringNotContainsString('q=', $href2);
        $this->assertStringContainsString('tipe=indoor', $href2);
    }

    /* ---------------- kata populer ---------------- */

    public function test_popular_searches_come_from_config_per_category(): void
    {
        $cfg = config('search.popular');
        foreach (['venue', 'catering', 'eo', 'hiburan', 'dekorasi', 'dokumentasi', 'av-produksi'] as $cat) {
            $this->assertArrayHasKey($cat, $cfg, $cat);
            $this->assertNotEmpty($cfg[$cat], $cat);
            $this->assertLessThanOrEqual(EmptyState::POPULAR_LIMIT, count($cfg[$cat]), $cat);
        }
        // Maks. 6 walau config lebih.
        config(['search.popular.venue' => ['a', 'b', 'c', 'd', 'e', 'f', 'g', '', '!!', 'a']]);
        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f'], EmptyState::popular('venue'));
        // Kategori tanpa daftar → default; config kosong → [].
        config(['search.popular' => ['default' => ['Jakarta Selatan', 'Bandung']]]);
        $this->assertSame(['Jakarta Selatan', 'Bandung'], EmptyState::popular('venue'));
        $this->assertSame(['Jakarta Selatan', 'Bandung'], EmptyState::popular(null));
        config(['search.popular' => []]);
        $this->assertSame([], EmptyState::popular('venue'));
    }

    public function test_popular_chips_run_that_search_and_keep_filters(): void
    {
        // Filter aktif Jaksel + indoor: Ballroom, Rooftop, Indoor, "Jakarta Selatan" semua ≥ 1
        // hasil (aturan Pages::countFor yang sama dengan jalan keluar) → tampil berurutan.
        config()->set('search.popular.venue', ['Ballroom', 'Rooftop', 'Jakarta Selatan', 'Indoor']);
        $n = fn ($term) => Pages::countFor('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'indoor', 'q' => $term]);
        $this->assertGreaterThan(0, $n('Ballroom'));
        $this->assertGreaterThan(0, $n('Rooftop'));
        $this->assertGreaterThan(0, $n('Jakarta Selatan'));
        $this->assertGreaterThan(0, $n('Indoor'));
        $p = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'indoor', 'q' => 'zzznotfound']);
        $popular = $p['emptySearch']['popular'];
        $this->assertSame(['Ballroom', 'Rooftop', 'Jakarta Selatan', 'Indoor'], array_column($popular, 'label'));
        $this->assertSame('/wedding/venue/jakarta-selatan?tipe=indoor&q=Ballroom', $popular[0]['href']);
        $this->assertSame('/wedding/venue/jakarta-selatan?tipe=indoor&q=Jakarta%20Selatan', $popular[2]['href']);
        // Dari /wedding/venue?area=jakarta-selatan&tipe=indoor (bukan pendarat): q tetap terakhir.
        $p0 = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan', 'tipe' => 'indoor', 'q' => 'zzznotfound']);
        $this->assertSame('/wedding/venue/jakarta-selatan?tipe=indoor&q=Ballroom', $p0['emptySearch']['popular'][0]['href']);
        // Chip populer = halaman ini tanpa q + ?q=kata (area & filter & urut tetap).
        $this->assertSame('/wedding/venue/jakarta-selatan?tipe=indoor&q=Ballroom', collect(Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan', 'tipe' => 'indoor', 'q' => 'zzznotfound'])['emptySearch']['popular'])->first()['href']);
        // Urutan & batas ikut config: maks. POPULAR_LIMIT chip tampil.
        $this->assertLessThanOrEqual(EmptyState::POPULAR_LIMIT, count($popular));

        $html = $this->get('/wedding/venue/jakarta-selatan?tipe=indoor&q=zzznotfound')->assertOk()->getContent();
        $block = $this->emptyBlock($html);
        $this->assertStringContainsString('<a class="chip" href="/wedding/venue/jakarta-selatan?tipe=indoor&amp;q=Ballroom" wire:navigate>Ballroom</a>', $block);
        $this->assertStringContainsString('<a class="chip" href="/wedding/venue/jakarta-selatan?tipe=indoor&amp;q=Jakarta%20Selatan" wire:navigate>Jakarta Selatan</a>', $block);
        $this->assertSame(4, substr_count($block, '<a class="chip"'));

        // Klik chip = pencarian sungguhan: /wedding/venue?tipe=indoor&q=Rooftop memakai q ikut
        // URL & kotak cari, hasilnya tampil (bukan keadaan kosong).
        $this->get('/wedding/venue?tipe=indoor&q=Rooftop')->assertOk()
            ->assertDontSee("Hasil untuk 'Rooftop'", false)
            ->assertSee('value="Rooftop"', false)
            ->assertDontSee('data-empty-search', false);
        $this->assertGreaterThan(0, Pages::listing('wedding', 'venue', null, ['tipe' => 'indoor', 'q' => 'Rooftop'])['total']);
    }

    public function test_zero_count_popular_chip_is_hidden(): void
    {
        // Chip hanya tampil bila memberi ≥ 1 hasil dengan filter aktif di halaman ini (aturan
        // Pages::countFor yang sama dengan jalan keluar). Di sini: venue wedding, filter area
        // Jakarta Timur + indoor — "Rooftop" tidak ada di Jaktim (0 → sembunyi), "Tari
        // tradisional" tidak bisa dicocokkan indeks (0 → sembunyi), sisanya tampil.
        config()->set('search.popular.venue', ['Ballroom', 'Rooftop', 'Tari tradisional', 'Indoor', 'Jakarta Timur', 'Aula']);
        $n = fn ($term) => Pages::countFor('wedding', 'venue', 'jakarta-timur', ['tipe' => 'indoor', 'q' => $term]);
        $this->assertSame(0, $n('Ballroom'));
        $this->assertSame(0, $n('Rooftop'));
        $this->assertSame(0, $n('Tari tradisional'));
        $this->assertGreaterThan(0, $n('Indoor'));
        $this->assertGreaterThan(0, $n('Jakarta Timur'));
        $this->assertGreaterThan(0, $n('Aula'));

        $p = Pages::listing('wedding', 'venue', 'jakarta-timur', ['tipe' => 'indoor', 'q' => 'zzznotfound']);
        $popular = $p['emptySearch']['popular'];
        $this->assertSame(['Indoor', 'Jakarta Timur', 'Aula'], array_column($popular, 'label'));
        $this->assertSame('/wedding/venue/jakarta-timur?tipe=indoor&q=Indoor', $popular[0]['href']);
        // Filter aktif dibuang saat menghitung: dari /wedding/venue?area=jakarta-timur&tipe=indoor
        // (bukan pendarat) aturannya sama; di halaman semua vendor area ikut dihitung.
        $p0 = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-timur', 'tipe' => 'indoor', 'q' => 'zzznotfound']);
        $this->assertSame(['Indoor', 'Jakarta Timur', 'Aula'], array_column($p0['emptySearch']['popular'], 'label'));
        // Di halaman semua vendor tanpa kategori: filter tipe bukan filter halaman ini (diabaikan
        // daftar; Pages::countFor($type, null, …) hanya mengenal terverifikasi), Ballroom di Jakbar
        // cocok dengan q -> tampil; urutan config kategori 'default' dipakai.
        $plain = Pages::listing('wedding', null, null, ['q' => 'zzznotfound']);
        foreach ($plain['emptySearch']['popular'] as $c) {
            $this->assertGreaterThan(0, Pages::countFor('wedding', null, null, ['q' => $c['label']]), $c['label']);
        }
        $this->assertContains('Ballroom', array_column($plain['emptySearch']['popular'], 'label'));
        // Tanpa filter area/tipe: Ballroom, Rooftop & Aula kembali tampil (di Jaksel ada) —
        // hitungan mengikuti filter aktif halaman, bukan daftar config semata.
        config()->set('search.popular.venue', ['Ballroom', 'Rooftop', 'Tari tradisional', 'Aula']);
        $free = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['q' => 'zzznotfound']);
        $this->assertSame(['Ballroom', 'Rooftop', 'Aula'], array_column($free['emptySearch']['popular'], 'label'));
        $this->assertSame(0, Pages::countFor('wedding', 'venue', 'jakarta-selatan', ['q' => 'Tari tradisional']));
        foreach ($free['emptySearch']['popular'] as $c) {
            $this->assertGreaterThan(0, Pages::countFor('wedding', 'venue', 'jakarta-selatan', ['q' => $c['label']]), $c['label']);
        }
        // Semua chip di config kosong/hilang: bagian chip tidak dirender.
        config()->set('search.popular.venue', ['Tari tradisional']);
        $none = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['q' => 'zzznotfound']);
        $this->assertSame([], $none['emptySearch']['popular']);
        $this->assertStringNotContainsString('Coba cari', $this->emptyBlock($this->get('/wedding/venue/jakarta-selatan?q=zzznotfound')->assertOk()->getContent()));
    }

    public function test_config_popular_terms_are_real_and_match_the_index(): void
    {
        // Config bawaan: tanpa "Bandung" (di luar Jabodetabek / tidak ada di indeks), maks. 6 per
        // kategori, dan setiap kata cocok di indeks pencarian minimal satu kategori di satu jenis
        // acara (vendor/kategori/area/Sorotan), jadi chip populer benar-benar bisa mengarah ke hasil.
        $cfg = config('search.popular');
        foreach ($cfg as $key => $list) {
            $this->assertLessThanOrEqual(EmptyState::POPULAR_LIMIT, count($list), $key);
            $this->assertNotContains('Bandung', $list, $key);
            foreach ($list as $term) {
                $this->assertNotEmpty(Search::tokens($term), $term);
                $hits = 0;
                foreach (array_keys(Catalog::types()) as $type) {
                    foreach (Catalog::type($type)['cats'] as $cat) {
                        $hits += Pages::countFor($type, $cat, null, ['q' => $term]);
                    }
                }
                $this->assertGreaterThan(0, $hits, "kata populer '$term' ($key) tidak cocok di indeks");
            }
        }
        // Daftar bawaan tiap kategori inti: chip populer muncul di keadaan kosong (≥ 1 dengan
        // tanpa filter lain) untuk halaman kategori itu.
        $p = Pages::listing('wedding', 'venue', 'depok', ['q' => 'zzznotfound']);
        $this->assertNotEmpty($p['emptySearch']['popular']);
        foreach ($p['emptySearch']['popular'] as $c) {
            $this->assertGreaterThan(0, Pages::countFor('wedding', 'venue', 'depok', ['q' => $c['label']]), $c['label']);
        }
    }

    /* ---------------- prefill formulir "Biar kami carikan" ---------------- */

    public function test_demand_form_is_prefilled_with_q_and_active_filters(): void
    {
        $p = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'outdoor', 'q' => 'zzznotfound']);
        $pre = $p['emptySearch']['prefill'];
        $this->assertSame('venue', $pre['kategori']);
        $this->assertSame('wedding', $pre['jenis']);
        $this->assertSame('jakarta-selatan', $pre['area']);
        $this->assertSame('Venue pernikahan, outdoor, di Jakarta Selatan. Mencari: “zzznotfound”.', $pre['cari']);
        // p['prefill'] = prefill biasa (tanpa q): dipakai form di halaman jenis acara; di daftar,
        // komponen memakai emptySearch['prefill'] (dengan q) — form dirender dari situ.
        $this->assertSame('Venue pernikahan, outdoor, di Jakarta Selatan.', $p['prefill']['cari']);

        $html = $this->get('/wedding/venue/jakarta-selatan?tipe=outdoor&q=zzznotfound')->assertOk()->getContent();
        $form = substr($html, strpos($html, '<form class="form demand"'));
        $this->assertStringContainsString('name="kategori" value="venue"', $form);
        $this->assertStringContainsString('<option value="jakarta-selatan" selected>', $form);
        $this->assertStringContainsString('<option value="wedding" selected>Wedding</option>', $form);
        $this->assertMatchesRegularExpression('/<textarea id="zf-cari" name="cari" rows="3"[^>]*>Venue pernikahan, outdoor, di Jakarta Selatan\. Mencari: “zzznotfound”\.<\/textarea>/', $form);
        $this->assertStringContainsString('Atau biar kami yang carikan.', substr($html, strpos($html, 'data-empty-search')));

        // Semua vendor tanpa filter: q tetap di "Yang kamu cari".
        $p2 = Pages::listing('wedding', null, null, ['q' => 'zzznotfound']);
        $this->assertStringContainsString('Mencari: “zzznotfound”.', $p2['emptySearch']['prefill']['cari']);
        // Kapasitas & harga ikut sebagai tamu/budget (prefill biasa).
        $bands = array_column(\App\Catalog\Filters::defs('wedding', 'venue'), 'options', 'key');
        $p3 = Pages::listing('wedding', 'venue', null, ['kapasitas' => 'lt150', 'harga' => $bands['harga'][0]['id'], 'q' => 'zzznotfound']);
        $this->assertSame('di bawah 150', $p3['emptySearch']['prefill']['tamu']);
        $this->assertSame($bands['harga'][0]['label'], $p3['emptySearch']['prefill']['budget']);
        $this->assertStringContainsString('Mencari: “zzznotfound”.', $p3['emptySearch']['prefill']['cari']);
    }

    /* ---------------- filter saja (tanpa q): keadaan kosong lama tidak berubah ---------------- */

    public function test_filters_only_empty_state_is_unchanged(): void
    {
        // Area kecil + kapasitas + tipe tanpa hasil: <150 tamu di Depok, outdoor.
        $raw = ['area' => 'depok', 'kapasitas' => 'lt150', 'tipe' => 'outdoor'];
        $this->assertSame(0, Pages::countFor('wedding', 'venue', 'depok', ['kapasitas' => 'lt150', 'tipe' => 'outdoor']));
        $p = Pages::listing('wedding', 'venue', null, $raw);
        $this->assertTrue($p['zero']);
        $this->assertNull($p['emptySearch']);
        $html = $this->get('/wedding/venue?'.http_build_query($raw))->assertOk()->getContent();
        // q kosong / spasi / hanya tanda baca: bukan pencarian → keadaan kosong lama.
        $this->assertNull(Pages::listing('wedding', 'venue', null, $raw + ['q' => '  '])['emptySearch']);
        $this->assertNull(Pages::listing('wedding', 'venue', null, $raw + ['q' => ' !!! '])['emptySearch']);
        $this->assertStringNotContainsString('data-empty-search', $html);
        $this->assertStringNotContainsString('dengan filter:', $html);
        $this->assertStringContainsString('Gabungan ini belum ada di katalog kami. Coba longgarkan satu filter:', $html);
        $this->assertStringContainsString('Belum ada venue', $html);
        $this->assertMatchesRegularExpression('#</b>(<!--\[if ENDBLOCK\]><!\[endif\]-->) di Depok\.</h2>#', $html);
        $this->assertStringContainsString('di Depok.</h2>', $html);
        $this->assertNotEmpty($p['relaxations']);
        foreach ($p['relaxations'] as $r) {
            $this->assertStringContainsString(e($r['href']), $html);
        }
    }

    /* ---------------- q di-escape ---------------- */

    public function test_q_is_html_escaped_everywhere(): void
    {
        // q <script> di judul, baris jalan keluar 2 (href /cari?q=…), dan prefill formulir: tidak
        // pernah mentah di HTML. q tanda baca saja = tidak bisa dicari → bukan pencarian.
        $evil = '<script>alert(1)</script>"\'&x';
        $p = Pages::listing('wedding', 'venue', null, ['tipe' => 'outdoor', 'q' => $evil]);
        $this->assertTrue($p['zero']);
        $this->assertSame($evil, $p['emptySearch']['q']);
        // Token tanda baca saja tidak dicari (Search::tokens kosong) → jalan keluar 1 & 2 tidak ada.
        $this->assertSame(['no-query'], array_column($p['emptySearch']['ways'], 'key'));

        $html = $this->get('/wedding/venue?tipe=outdoor&q='.rawurlencode($evil))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $block = $this->emptyBlock($html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $block);
        $esc = e($evil);
        $this->assertStringContainsString('untuk <b>“'.$esc.'”</b>', $block, 'judul: q di-escape');
        // Prefill formulir ada di blok CTA di bawah keadaan kosong (bagian halaman yang sama).
        $this->assertMatchesRegularExpression('/<textarea id="zf-cari" name="cari" rows="3"[^>]*>Venue pernikahan, outdoor\. Mencari: “'.preg_quote($esc, '/').'”.<\/textarea>/', $html, 'prefill formulir: q di-escape');
        $this->assertStringNotContainsString('data-q="'.$evil.'"', $block, 'atribut data-q di-escape');

        // q berisi tag + kata yang cocok (token "ballroom") → jalan keluar 2 muncul; href /cari di-escape.
        $q = 'ballroom <b>';
        $this->assertSame(0, Pages::countFor('wedding', 'venue', 'bekasi', ['q' => $q]));
        $this->assertGreaterThan(0, Pages::countFor('wedding', 'venue', null, ['q' => $q]));
        $block = $this->emptyBlock($this->get('/wedding/venue/bekasi?q='.rawurlencode($q))->assertOk()->getContent());
        $this->assertStringContainsString('Belum ada venue pernikahan untuk <b>“'.e($q).'”</b>', $block);
        $this->assertStringContainsString('<a class="sugg" data-way="global" href="/wedding/vendor?q=ballroom%20%3Cb%3E"', $block);
        $this->assertStringNotContainsString('<b>x', $block);

        // Livewire: tulis q berisi skrip langsung di kotak cari → keadaan kosong ikut ter-escape.
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->set('tipe', 'outdoor')
            ->set('q', '<img src=x onerror=alert(1)>')
            ->assertSee('data-empty-search', false)
            ->assertDontSee('<img src=x onerror=alert(1)>', false)
            ->assertSeeHtml('untuk <b>“&lt;img src=x onerror=alert(1)&gt;”</b>')
            ->assertDontSee('data-way="global"', false);
        // q dengan tanda kutip ganda + < >: judul, atribut data-q, label & href tidak di-escape
        // ganda / tidak memecah atribut. Token ganda "x" tidak cocok → hanya jalan keluar 3.
        $q2 = 'venue" onmouseover="alert(1)" <x>';
        $html2 = $this->get('/wedding/venue?tipe=outdoor&q='.rawurlencode($q2))->assertOk()->getContent();
        $block2 = $this->emptyBlock($html2);
        $this->assertStringContainsString('data-q="'.e($q2).'"', $block2, 'atribut data-q di-escape');
        $this->assertStringContainsString('untuk <b>“'.e($q2).'”</b>', $block2);
        $this->assertStringContainsString('Mencari: “'.e($q2).'”.</textarea>', $html2);
        $this->assertStringNotContainsString('" onmouseover="', $block2);
        $this->assertSame(['no-query'], array_column($this->ways($block2), 'key'));

        // q polos yang cocok di luar filter (Taman Cilandak = outdoor Jaksel): jalan keluar 1
        // muncul; href memuat q ter-encode dan tautan tidak memecah atribut.
        $q3 = 'taman';
        $this->assertSame(0, Pages::countFor('wedding', 'venue', 'depok', ['q' => $q3]));
        $this->assertGreaterThan(0, Pages::countFor('wedding', 'venue', null, ['q' => $q3]));
        $html3 = $this->get('/wedding/venue/depok?q='.$q3)->assertOk()->getContent();
        $block3 = $this->emptyBlock($html3);
        $w = $this->ways($block3);
        $this->assertSame('no-filter', $w[0]['key']);
        // Tanda kutip di-escape sebagai &#039; oleh {{ }} (Blade).
        $this->assertStringContainsString('Hapus filter, tetap cari “'.$q3.'”', $block3);
        $this->assertStringContainsString('href="/wedding/venue?q='.$q3.'"', $block3);
        $this->assertStringContainsString('Mencari: “'.$q3.'”.</textarea>', $html3);
    }

    /* ---------------- Livewire: keadaan kosong muncul/hilang mengikuti q ---------------- */

    public function test_livewire_shows_and_hides_search_empty_state_with_q(): void
    {
        $lw = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'depok'])
            ->set('tipe', 'outdoor');
        $this->assertNull($lw->viewData('p')['emptySearch']);
        $lw->set('q', 'zzznotfound')
            ->assertSee('data-empty-search', false)
            ->assertSee('Belum ada venue pernikahan untuk', false)
            ->assertSee('dengan filter: Depok, Outdoor', false)
            ->assertSee('Hapus pencarian, tetap pakai filter', false)
            ->assertSee('Mencari: “zzznotfound”.</textarea>', false);
        $this->assertSame('Venue pernikahan, outdoor, di Depok. Mencari: “zzznotfound”.', $lw->viewData('p')['emptySearch']['prefill']['cari']);
        $this->assertStringNotContainsString('data-way="no-filter"', $lw->html());
        $this->assertStringNotContainsString('data-way="global"', $lw->html());
        // q cocok dengan venue di luar filter (Taman Cilandak = outdoor Jaksel, tidak ada di Depok
        // outdoor) → tetap nol di sini, jalan keluar 1 (hapus filter) muncul dengan jumlahnya.
        $lw->set('q', 'taman cilandak');
        $p = $lw->viewData('p');
        $this->assertTrue($p['zero']);
        $this->assertNotNull($p['emptySearch']);
        $this->assertSame('no-filter', $p['emptySearch']['ways'][0]['key']);
        $this->assertSame(Pages::countFor('wedding', 'venue', null, ['q' => 'taman cilandak']), $p['emptySearch']['ways'][0]['n']);
        $this->assertGreaterThan(0, $p['emptySearch']['ways'][0]['n']);
        $this->assertSame('/wedding/venue?q=taman%20cilandak', $p['emptySearch']['ways'][0]['href']);
        // Kembali ke q yang 0 hasil → muncul lagi.
        $lw->set('q', 'zzznotfound');
        $this->assertNotNull($lw->viewData('p')['emptySearch']);
        // Hapus pencarian: kembali ke daftar (bukan keadaan kosong).
        $lw->call('clearSearch')
            ->assertSet('q', '')
            ->assertSet('tipe', 'outdoor')
            ->assertSee('<b>'.Pages::countFor('wedding', 'venue', 'depok', ['tipe' => 'outdoor']).'</b> venue', false);
        $this->assertNull($lw->viewData('p')['emptySearch']);
        $this->assertFalse($lw->viewData('p')['zero']);
    }

    public function test_livewire_typing_a_matching_query_hides_empty_state(): void
    {
        // Di area tempat q memberi hasil (Jakarta Selatan, outdoor, q="rooftop"): keadaan kosong
        // tidak dirender; ganti ke q kosong → tetap daftar.
        $lw = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->set('tipe', 'outdoor')
            ->set('q', 'rooftop');
        $p = $lw->viewData('p');
        $this->assertFalse($p['zero']);
        $this->assertNull($p['emptySearch']);
        $this->assertGreaterThan(0, $p['total']);
        $this->assertSame(Pages::countFor('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'outdoor', 'q' => 'rooftop']), $p['total']);
        $lw->set('q', 'zzznotfound');
        $p = $lw->viewData('p');
        $this->assertTrue($p['zero']);
        $this->assertSame('/wedding/venue/jakarta-selatan?tipe=outdoor', $p['emptySearch']['ways'][0]['href']);
        $this->assertSame('dengan filter: Jakarta Selatan, Outdoor', $p['emptySearch']['filterLine']);
    }

    public function test_livewire_sheet_category_uses_livewire_state_for_empty_state(): void
    {
        // Semua vendor: alamat tanpa kategori, chip sheet memilih Venue → 0 hasil dengan q.
        $lw = Livewire::withQueryParams(['q' => 'zzznotfound', 'tipe' => 'outdoor'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->call('openSheet')
            ->call('sheetCat', 'venue');
        $block = $this->emptyBlock($lw->html());
        $this->assertStringContainsString('Belum ada venue pernikahan untuk', $block);
        $this->assertStringContainsString('dengan filter: Outdoor', $block);
        $this->assertStringContainsString('name="kategori" value="venue"', $lw->html());
    }

    /* ---------------- tidak ada kueri per vendor (hitungan pakai logika yang sama) ---------------- */

    public function test_empty_state_counts_match_listing_counts(): void
    {
        $q = 'ballroom kebayoran';
        $es = Pages::listing('wedding', 'venue', 'depok', ['tipe' => 'outdoor', 'q' => $q])['emptySearch'];
        // Chip populer = maks. POPULAR_LIMIT, masing-masing ≥ 1 hasil dengan filter aktif (di
        // Depok + outdoor, "Indoor"/"Outdoor" cocok); chip yang 0 hasil (Ballroom, Rooftop,
        // Kebun, Pendopo, Halal) tersembunyi.
        $this->assertLessThanOrEqual(EmptyState::POPULAR_LIMIT, count($es['popular']));
        $this->assertSame(['Indoor', 'Outdoor'], array_column($es['popular'], 'label'));
        foreach ($es['popular'] as $c) {
            $this->assertGreaterThan(0, Pages::countFor('wedding', 'venue', 'depok', ['tipe' => 'outdoor', 'q' => $c['label']]), $c['label']);
        }
        $this->assertSame(Pages::countFor('wedding', 'venue', null, ['q' => $q]), $es['ways'][0]['n']);
        $this->assertSame(Pages::countFor('wedding', 'venue', 'depok', ['tipe' => 'outdoor']), $es['ways'][2]['n']);
        $this->assertSame(Pages::listing('wedding', null, null, ['q' => $q])['total'], $es['ways'][1]['n']);
        // Jalan keluar 1 membawa hasil: halaman tujuannya tidak kosong dan jumlahnya = totalnya.
        $target = Pages::listing('wedding', 'venue', null, ['q' => $q]);
        $this->assertSame($es['ways'][0]['n'], $target['total']);
        $this->assertCount($es['ways'][0]['n'], $target['results']);
        // Jalan keluar 2: jumlahnya = total halaman tujuannya (/{type}/vendor?q=…), dihitung
        // dengan logika daftar (Pages::countFor), bukan GlobalSearch::search. Balasan halaman
        // tujuannya memuat N kartu dan menyatakan total N.
        $global = $es['ways'][1];
        $gt = Pages::listing('wedding', null, null, ['q' => $q]);
        $this->assertSame($gt['total'], $global['n']);
        $this->assertSame(Pages::countFor('wedding', null, null, ['q' => $q]), $global['n']);
        $rt = $this->get($global['href'])->assertOk()->getContent();
        $this->assertStringContainsString('data-total="'.$global['n'].'"', $rt);
        $this->assertSame($global['n'], preg_match_all('/class="card(?! skel)/', $rt));
        $this->assertStringContainsString('<b>'.$global['n'].'</b> vendor', $rt);
        // q yang juga cocok di kategori lain (lighting: venue, eo, av-produksi): N = total semua
        // vendor jenis acara ini, termasuk kartu di luar kategori halaman asal.
        $rq = 'lighting';
        $re = Pages::listing('wedding', 'eo', 'bogor', ['q' => $rq]);
        $this->assertTrue($re['zero'], 'tidak ada vendor EO wedding "lighting" di Bogor');
        $gw = collect($re['emptySearch']['ways'])->firstWhere('key', 'global');
        $this->assertNotNull($gw);
        $grt = Pages::listing('wedding', null, null, ['q' => $rq]);
        $this->assertSame($grt['total'], $gw['n']);
        $this->assertSame('/wedding/vendor?q=lighting', $gw['href']);
        $this->assertGreaterThan(Pages::listing('wedding', 'venue', null, ['q' => $rq])['total'], $gw['n'], 'semua vendor memuat kategori lain');
        $this->assertSame(Pages::countFor('wedding', null, null, ['q' => $rq]), $gw['n']);
        $rrt = $this->get($gw['href'])->assertOk()->getContent();
        $this->assertStringStartsWith('text/html', (string) $this->get($gw['href'])->headers->get('content-type'));
        $this->assertStringContainsString('data-total="'.$gw['n'].'"', $rrt);
        $this->assertStringContainsString('<b>'.$gw['n'].'</b> vendor', $rrt);
        // Batch server pertama (12 kartu) = 12; halaman 2 (24 kartu), 3 (36), 4 (48), 5 (semua 58).
        $this->assertGreaterThan(Pages::BATCH, $gw['n']);
        $this->assertSame(Pages::BATCH, preg_match_all('/class="card(?! skel)/', $rrt));
        $lastPage = (int) ceil($gw['n'] / Pages::BATCH);
        $this->assertSame(5, $lastPage);
        $last = $this->get($gw['href'].'&halaman='.$lastPage)->assertOk()->getContent();
        $this->assertSame($gw['n'], preg_match_all('/class="card(?! skel)/', $last));
        // Halaman asal & jenis acara lain: N selalu total halaman tujuan untuk q itu.
        foreach ([['wedding', 'eo', 'bogor'], ['wedding', 'eo', 'jakarta-barat'], ['wedding', 'eo', 'tangerang-selatan'], ['corporate', 'eo', 'jakarta-selatan'], ['corporate', 'eo', 'bekasi']] as [$t, $c, $a]) {
            $pl = Pages::listing($t, $c, $a, ['q' => $rq]);
            $this->assertTrue($pl['zero'], "$t/$c/$a");
            $w = collect($pl['emptySearch']['ways'])->firstWhere('key', 'global');
            $this->assertNotNull($w, "$t/$c/$a");
            $this->assertSame(Pages::listing($t, null, null, ['q' => $rq])['total'], $w['n'], "$t/$c/$a");
        }
    }


    public function test_all_vendors_count_matches_full_listing_without_pick_and_with_pick(): void
    {
        // Pages::allVendorsCount (dipakai EmptyState::forListing $noQTotal) = jumlah hasil
        // Pages::listing penuh (PHP_INT_MAX, emptySearch: false) halaman semua vendor tanpa q:
        // tanpa kategori terpilih dan dengan ?kategori=… terpilih. 0 bila halaman tujuan kosong.
        foreach (Catalog::types() as $type => $t) {
            $all = Pages::listing($type, null, null, [], PHP_INT_MAX, emptySearch: false);
            $this->assertSame(count($all['results']), $all['total'], $type);
            $this->assertSame(count($all['results']), Pages::allVendorsCount($type), $type.' tanpa kategori');
            $this->assertSame(Pages::countFor($type, null, null, []), Pages::allVendorsCount($type), $type.' tanpa kategori = countFor');
            foreach ($t['cats'] as $c) {
                $picked = Pages::listing($type, null, null, ['kategori' => $c], PHP_INT_MAX, emptySearch: false);
                $this->assertSame(count($picked['results']), $picked['total'], $type.'/'.$c);
                $this->assertSame(count($picked['results']), Pages::allVendorsCount($type, $c), $type.'/'.$c.' dengan kategori');
                $this->assertSame(Pages::countFor($type, $c, null, []), Pages::allVendorsCount($type, $c), $type.'/'.$c.' = countFor');
            }
        }
        // Kategori yang tidak dilayani jenis acara ini diabaikan (seperti Pages::listing):
        // ?kategori=katering di /corporate/vendor = semua vendor corporate.
        $this->assertFalse(Catalog::hasCategory('corporate', 'katering'));
        $this->assertSame(Pages::allVendorsCount('corporate'), Pages::allVendorsCount('corporate', 'katering'));
        $this->assertSame(
            count(Pages::listing('corporate', null, null, ['kategori' => 'katering'], PHP_INT_MAX, emptySearch: false)['results']),
            Pages::allVendorsCount('corporate', 'katering')
        );
        $this->assertGreaterThan(0, Pages::allVendorsCount('corporate', 'katering'));
        // Nilai jalan keluar "Lihat semua {noun}" di keadaan kosong = hitungan yang sama: tanpa
        // kategori (semua vendor) dan dengan kategori terpilih (/wedding/vendor?kategori=venue).
        $w = Pages::listing('wedding', null, null, ['q' => 'zzznotfound'])['emptySearch']['ways'][0];
        $this->assertSame('all', $w['key']);
        $this->assertSame(Pages::allVendorsCount('wedding'), $w['n']);
        $this->assertSame(count(Pages::listing('wedding', null, null, [], PHP_INT_MAX, emptySearch: false)['results']), $w['n']);
        $wk = Pages::listing('wedding', null, null, ['kategori' => 'venue', 'q' => 'zzznotfound'])['emptySearch']['ways'][0];
        $this->assertSame('all', $wk['key']);
        $this->assertSame(Pages::allVendorsCount('wedding', 'venue'), $wk['n']);
        $this->assertSame(count(Pages::listing('wedding', null, null, ['kategori' => 'venue'], PHP_INT_MAX, emptySearch: false)['results']), $wk['n']);
        $this->assertNotSame(Pages::allVendorsCount('wedding'), $wk['n'], 'kategori terpilih: hanya daftar kategori itu');
    }

    public function test_pages_listing_skips_empty_state_when_listing_render_asked(): void
    {
        // Listing::render menghitung keadaan kosong sendiri ($emptySearch: false pada
        // Pages::listing): props 'emptySearch' dari Pages::listing kosong, prefilled form tidak
        // terisi q, — hanya Listing::render yang mengisi keduanya; halaman HTTP biasa tetap
        // mendapat keadaan kosong lengkap sekali.
        $p = Pages::listing('wedding', 'venue', 'depok', ['tipe' => 'outdoor', 'q' => 'zzznotfound'], emptySearch: false);
        $this->assertTrue($p['zero']);
        $this->assertNull($p['emptySearch']);
        $this->assertStringNotContainsString('Mencari:', (string) $p['prefill']['cari']);
        $full = Pages::listing('wedding', 'venue', 'depok', ['tipe' => 'outdoor', 'q' => 'zzznotfound']);
        $this->assertNotNull($full['emptySearch']);

        // Halaman HTTP penuh tetap mendapat keadaan kosong pencarian sekali (dari Listing::render,
        // bukan dari props SiteController).
        $html = $this->get('/wedding/venue/depok?tipe=outdoor&q=zzznotfound')->assertOk()->getContent();
        $this->assertStringContainsString('data-empty-search', $html);
    }

    public function test_site_controller_listing_props_do_not_build_empty_state(): void
    {
        // SiteController::listingProps (render HTTP pertama halaman daftar, termasuk ?halaman=N)
        // memanggil Pages::listing dengan emptySearch: false: komponen Livewire merender keadaan
        // kosong pencariannya sendiri, jadi props halaman HTTP pertama tidak menghitungnya di
        // sini (Pages::listing dengan default true tetap menghitung seperti test di atas).
        // EmptyState di-off-kan dari container: bila listingProps memanggil Pages::listing tanpa
        // emptySearch: false, EmptyState::forListing gagal di-resolve dan test ini gagal.
        $render = new \ReflectionMethod(\App\Http\Controllers\SiteController::class, 'listingProps');
        $ctl = $this->app->make(\App\Http\Controllers\SiteController::class);
        $this->app->offsetUnset(\App\Catalog\EmptyState::class);
        $p = $render->invoke($ctl, 'wedding', 'venue', 'depok', ['tipe' => 'outdoor', 'q' => 'zzznotfound'], false);
        $this->assertTrue($p['zero']);
        $this->assertNull($p['emptySearch']);
        $p2 = $render->invoke($ctl, 'wedding', null, null, ['q' => 'zzznotfound', 'halaman' => '2'], false);
        $this->assertNull($p2['emptySearch']);
    }

    public function test_livewire_render_computes_empty_state_once(): void
    {
        // Satu render Livewire menyusun keadaan kosong sendiri dari state komponen (Pages::listing
        // dilewati lewat emptySearch: false — tidak dihitung dua kali). Dihitung dari event
        // Livewire: satu komponen = satu event 'render' per render.
        $renders = [];
        Livewire::listen('render', function ($component) use (&$renders) {
            if ($component instanceof Listing) {
                $renders[] = spl_object_id($component);
            }
        });
        $lw = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'depok']);
        $this->assertCount(1, $renders, 'mount = satu render');
        $lw->set('tipe', 'outdoor')->set('q', 'zzznotfound');
        $this->assertCount(3, $renders, 'dua update = dua render (satu per event)');
        $p = $lw->viewData('p');
        $this->assertTrue($p['zero']);
        $this->assertNotNull($p['emptySearch']);
        $this->assertSame('zzznotfound', $p['emptySearch']['q']);
        $this->assertSame(['no-query'], array_column($p['emptySearch']['ways'], 'key'));
        $this->assertSame('Venue pernikahan, outdoor, di Depok. Mencari: “zzznotfound”.', $p['emptySearch']['prefill']['cari']);
        $this->assertSame($p['emptySearch']['prefill'], $p['prefill'], 'prefill formulir = prefill keadaan kosong');
        $lw->set('q', '');
        $this->assertNull($lw->viewData('p')['emptySearch']);
        $lw->set('q', 'taman cilandak');
        $this->assertNotNull($lw->viewData('p')['emptySearch']);

        // Semua vendor + chip kategori sheet: keadaan kosong memakai kategori sheet (state
        // Livewire), termasuk kata populer kategori sheet.
        $lw2 = Livewire::withQueryParams(['q' => 'zzznotfound', 'tipe' => 'outdoor'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->call('openSheet')
            ->call('sheetCat', 'venue');
        $block = $this->emptyBlock($lw2->html());
        $this->assertStringContainsString('Belum ada venue pernikahan untuk', $block);
        $this->assertStringContainsString('dengan filter: Outdoor', $block);
        $this->assertNotNull($lw2->viewData('p')['emptySearch']);
    }

    public function test_empty_state_count_does_not_call_global_search(): void
    {
        // Alias GlobalSearch tidak di-resolve sama sekali oleh EmptyState/Pages::listing saat
        // merender keadaan kosong pencarian: hitungan N memakai logika daftar (Search::filter +
        // Catalog::vendorsOf), bukan GlobalSearch::search (yang dipakai jalur pencarian & bisa
        // mencatat miss). Alias-nya dihapus dari container; keadaan kosong tetap lengkap.
        $this->app->offsetUnset('App\Catalog\GlobalSearch');
        $p = Pages::listing('wedding', 'venue', 'depok', ['tipe' => 'outdoor', 'q' => 'ballroom kebayoran']);
        $this->assertTrue($p['zero']);
        $es = $p['emptySearch'];
        $this->assertSame(['no-filter', 'global', 'no-query'], array_column($es['ways'], 'key'));
        $this->assertSame(Pages::countFor('wedding', null, null, ['q' => 'ballroom kebayoran']), $es['ways'][1]['n']);
        $this->assertSame('/wedding/vendor?q=ballroom%20kebayoran', $es['ways'][1]['href']);
        $html = $this->get('/wedding/venue/depok?tipe=outdoor&q=ballroom%20kebayoran')->assertOk()->getContent();
        $this->assertStringContainsString('Cari “ballroom kebayoran” di semua vendor', $this->emptyBlock($html));
    }

    /* ---------------- saran "Maksud kamu" (card P3c-3) ---------------- */

    public function test_did_you_mean_link_replaces_q_and_keeps_page_and_filters(): void
    {
        $html = $this->get('/wedding/venue?q=ballrom')->assertOk()->getContent();
        $block = $this->emptyBlock($html);
        $this->assertMatchesRegularExpression('#Maksud kamu: <b><a data-empty-suggest-link href="/wedding/venue\?q=ballroom"[^>]*>ballroom</a></b>\?#', $block);

        // Filter (area) tetap, q diganti.
        $html = $this->get('/wedding/venue?area=depok&q=ballrom')->assertOk()->getContent();
        $block = $this->emptyBlock($html);
        preg_match('#data-empty-suggest-link href="([^"]+)"#', $block, $m);
        $href = html_entity_decode($m[1] ?? '');
        $this->assertStringContainsString('q=ballroom', $href);
        $this->assertStringContainsString('depok', $href);
        $this->assertStringNotContainsString('ballrom&', $href.'&');

        // Tanpa saran → tidak ada baris.
        $block = $this->emptyBlock($this->get('/wedding/venue?q=zzzzqqqq')->assertOk()->getContent());
        $this->assertStringNotContainsString('Maksud kamu', $block);
    }
}
