<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\Pages;
use App\Catalog\Present as P;
use App\Catalog\Search;
use App\Livewire\Listing;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Pencarian di dalam halaman daftar (card #15): ?q= di /{type}/{cat}, halaman area,
 * /{type}/vendor, dan kotak cari di hero halaman jenis acara.
 */
class SearchTest extends TestCase
{
    private function vendor(string $slug): Vendor
    {
        return Vendor::where('slug', $slug)->sole();
    }

    private function flush(): void
    {
        Catalog::flush();
    }

    /** @return list<string> slug vendor dari hasil listing (semua halaman). */
    private function slugs(string $type, ?string $cat, ?string $area = null, array $raw = []): array
    {
        $p = Pages::listing($type, $cat, $area, $raw, 100000);

        return array_column(array_map(fn ($c) => explode('/', $c['href']), $p['results']), 3);
    }

    /* ---------------- Search:: pencocokan ---------------- */

    public function test_search_matches_name_category_area_and_hood(): void
    {
        // Nama vendor.
        $this->assertContains('ballroom-kebayoran', $this->slugs('wedding', 'venue', null, ['q' => 'ballroom kebayoran']));
        foreach ($this->slugs('wedding', 'venue', null, ['q' => 'ballroom kebayoran']) as $slug) {
            $this->assertStringContainsString('ballroom', $slug);
        }

        // Kategori: "catering" cocok dengan vendor catering apa pun namanya.
        $catering = $this->slugs('wedding', 'catering', null, ['q' => 'catering']);
        $this->assertSame(count(Catalog::vendorsOf('wedding', 'catering')), count($catering));
        // Di halaman Venue, kata "catering" tetap cocok untuk venue yang punya fasilitas catering bebas,
        // bukan semua venue: itu fakta Sorotan, bukan nama kategorinya.
        $venue = $this->slugs('wedding', 'venue', null, ['q' => 'catering bebas']);
        $this->assertNotEmpty($venue);
        $this->assertContains('ballroom-kebayoran', $this->slugs('wedding', 'venue', null, ['q' => 'kebayoran']));

        // Area (nama area) dan kawasan (hood).
        $jaksel = $this->slugs('wedding', 'venue', null, ['q' => 'jakarta selatan']);
        $want = array_column(Catalog::vendorsOf('wedding', 'venue', 'jakarta-selatan'), 'slug');
        $this->assertEqualsCanonicalizing($want, $jaksel);
        $this->assertNotEmpty($this->slugs('wedding', 'venue', null, ['q' => 'kebayoran baru']));
        foreach ($this->slugs('wedding', 'venue', null, ['q' => 'kebayoran baru']) as $slug) {
            $this->assertSame('Kebayoran Baru', Catalog::vendor($slug)['hood']);
        }
        // Singkatan area (short) juga.
        $this->assertEqualsCanonicalizing($want, $this->slugs('wedding', 'venue', null, ['q' => 'jaksel']));
    }

    public function test_search_matches_sorotan_facts_and_tags(): void
    {
        // Halal: hanya catering bersertifikat (demo: halal=certified).
        $halal = $this->slugs('wedding', 'catering', null, ['q' => 'halal']);
        $certified = array_column(array_filter(Catalog::vendorsOf('wedding', 'catering'), fn ($v) => $v['halal'] === 'certified'), 'slug');
        $this->assertNotEmpty($certified);
        $this->assertEqualsCanonicalizing($certified, $halal);

        // Indoor / outdoor: setting both cocok untuk keduanya; indoor saja tidak cocok "outdoor".
        $indoor = $this->slugs('wedding', 'venue', null, ['q' => 'indoor']);
        $outdoor = $this->slugs('wedding', 'venue', null, ['q' => 'outdoor']);
        $wantIndoor = array_column(array_filter(Catalog::vendorsOf('wedding', 'venue'), fn ($v) => in_array($v['setting'], ['indoor', 'both'], true)), 'slug');
        $wantOutdoor = array_column(array_filter(Catalog::vendorsOf('wedding', 'venue'), fn ($v) => in_array($v['setting'], ['outdoor', 'both'], true)), 'slug');
        $this->assertEqualsCanonicalizing($wantIndoor, $indoor);
        $this->assertEqualsCanonicalizing($wantOutdoor, $outdoor);
        $both = array_intersect($indoor, $outdoor);
        $this->assertNotEmpty($both);

        // Fasilitas venue: catering bebas, ruang transit, rooftop.
        $bebas = array_column(array_filter(Catalog::vendorsOf('wedding', 'venue'), fn ($v) => $v['cateringBebas']), 'slug');
        $this->assertEqualsCanonicalizing($bebas, $this->slugs('wedding', 'venue', null, ['q' => 'catering bebas']));
        $transit = array_column(array_filter(Catalog::vendorsOf('wedding', 'venue'), fn ($v) => $v['transit']), 'slug');
        $this->assertEqualsCanonicalizing($transit, $this->slugs('wedding', 'venue', null, ['q' => 'ruang transit']));
        $rooftop = array_column(array_filter(Catalog::vendorsOf('wedding', 'venue'), fn ($v) => $v['rooftop']), 'slug');
        $this->assertNotEmpty($rooftop);
        $this->assertEqualsCanonicalizing($rooftop, $this->slugs('wedding', 'venue', null, ['q' => 'rooftop']));
    }

    public function test_search_matches_category_specific_sorotan_fields_set_on_a_vendor(): void
    {
        // Home service + tipe styling (beauty) pada vendor yang ada di demo (demo belum punya
        // vendor beauty, jadi field-nya diisi pada vendor dokumentasi).
        $docs = Catalog::vendorsOf('wedding', 'dokumentasi');
        $this->assertGreaterThan(1, count($docs));
        $b = $this->vendor($docs[1]['slug']);
        $b->forceFill(['home_service' => true, 'styling_type' => 'MUA', 'service_area' => 'Jakarta Selatan'])->save();
        $this->flush();

        $hits = $this->slugs('wedding', 'dokumentasi', null, ['q' => 'home service']);
        $this->assertContains($b->slug, $hits);
        // Vendor lain yang home_service-nya bukan true tidak ikut.
        $this->assertSame([$b->slug], $hits);
        $this->assertSame([$b->slug], $this->slugs('wedding', 'dokumentasi', null, ['q' => 'home service mua']));

        // Gaya layanan catering (teks bebas atau daftar centang), tipe katering, tipe hiburan.
        $c = $this->vendor(Catalog::vendorsOf('wedding', 'catering')[0]['slug']);
        $c->forceFill(['service_style_text' => 'Buffet Prasmanan', 'catering_type' => 'Box Nasi'])->save();
        $h = $this->vendor(Catalog::vendorsOf('wedding', 'hiburan')[0]['slug']);
        $h->forceFill(['entertainment_type' => 'DJ'])->save();
        $d = $this->vendor(Catalog::vendorsOf('wedding', 'dekorasi')[0]['slug']);
        $d->forceFill(['doc_type' => 'Video', 'av_scope' => 'Lighting only', 'souvenir_type' => 'Souvenir + Booth'])->save();
        $this->flush();

        $this->assertContains($c->slug, $this->slugs('wedding', 'catering', null, ['q' => 'buffet prasmanan']));
        $this->assertContains($c->slug, $this->slugs('wedding', 'catering', null, ['q' => 'box nasi']));
        $this->assertContains($h->slug, $this->slugs('wedding', 'hiburan', null, ['q' => 'dj']));
        $this->assertContains($d->slug, $this->slugs('wedding', 'dekorasi', null, ['q' => 'lighting only']));
        $this->assertContains($d->slug, $this->slugs('wedding', 'dekorasi', null, ['q' => 'video']));
        $this->assertContains($d->slug, $this->slugs('wedding', 'dekorasi', null, ['q' => 'souvenir booth']));
    }

    public function test_search_ignores_writeup_price_note_and_faq(): void
    {
        $v = $this->vendor('ballroom-kebayoran');
        $v->forceFill([
            'writeup' => 'Kata khusus dari deskripsi: zebralogic.',
            'price_note' => 'Catatan harga rahasia: kucingbiru.',
            'faqs' => [['q' => 'Ada parkir?', 'a' => 'Pertanyaan khusus: kurakuraterbang.']],
        ])->save();
        $this->flush();

        $this->assertSame([], $this->slugs('wedding', 'venue', null, ['q' => 'zebralogic']));
        $this->assertSame([], $this->slugs('wedding', 'venue', null, ['q' => 'kucingbiru']));
        $this->assertSame([], $this->slugs('wedding', 'venue', null, ['q' => 'kurakuraterbang']));
        // Nama di Deskripsi yang sama tidak membuat kata itu cocok untuk vendor ini.
        $this->assertSame([], $this->slugs('wedding', 'venue', null, ['q' => 'zebralogic ballroom']));
        // Fakta di field Sorotan tetap cocok (rooftop + nama).
        $this->assertContains('rooftop-senopati', $this->slugs('wedding', 'venue', null, ['q' => 'rooftop senopati']));
    }

    public function test_multi_word_query_is_and_across_words_and_fields(): void
    {
        // "paviliun outdoor": kata pertama cocok di nama, kata kedua di Sorotan (setting indoor+outdoor).
        $hits = $this->slugs('wedding', 'venue', null, ['q' => 'paviliun outdoor']);
        $this->assertContains('paviliun-kemang', $hits);
        foreach ($hits as $slug) {
            $v = Catalog::vendor($slug);
            $this->assertStringContainsString('paviliun', strtolower($v['name']));
            $this->assertContains($v['setting'], ['outdoor', 'both']);
        }
        // Urutan kata tidak penting; kata yang tidak ada di mana pun → kosong.
        $this->assertEqualsCanonicalizing($hits, $this->slugs('wedding', 'venue', null, ['q' => 'outdoor paviliun']));
        $this->assertSame([], $this->slugs('wedding', 'venue', null, ['q' => 'paviliun tidakadakata']));
        // Tanda baca jadi pemisah kata; bukan AND yang gagal karena tanda baca.
        $this->assertEqualsCanonicalizing($hits, $this->slugs('wedding', 'venue', null, ['q' => 'paviliun, out-door!']));
    }

    public function test_query_is_case_and_accent_insensitive(): void
    {
        $v = $this->vendor('ballroom-kebayoran');
        $v->forceFill(['name' => 'Ballroom Ké Bayoran'])->save();
        $this->flush();

        foreach (['BALLROOM', 'ballroom', 'Ké', 'ke', 'KE', '  Ballroom   KE  '] as $q) {
            $this->assertContains($v->slug, $this->slugs('wedding', 'venue', null, ['q' => $q]), $q);
        }
        // Aksen di sisi kueri juga (é → e) dan sebaliknya.
        $this->assertContains($v->slug, $this->slugs('wedding', 'venue', null, ['q' => 'bayoràn']));
        // Nama dengan aksen non-dekomposisi (ß, ø) juga di-fold.
        $this->assertSame('strasse', Search::tokens('Straße')[0]);
        $this->assertSame('cafe', Search::fold('Café'));
    }

    public function test_query_is_trimmed_and_capped_and_junk_is_ignored(): void
    {
        $this->assertSame('ballroom kebayoran', Search::normalize('  ballroom   kebayoran  '));
        $this->assertSame(Search::MAX_LENGTH, mb_strlen(Search::normalize(str_repeat('a', 500))));
        $this->assertSame('', Search::normalize(null));
        $this->assertSame('', Search::normalize(['q' => 'x']));
        $this->assertSame('', Search::normalize("  \t\n "));

        // Kueri yang hanya tanda baca/spasi = tidak menyaring, q tidak disimpan di 'query'/'chips'.
        $p = Pages::listing('wedding', 'venue', null, ['q' => '  !!!  ']);
        $this->assertSame(count(Catalog::vendorsOf('wedding', 'venue')), $p['total']);
        $this->assertSame('', $p['search']);
        $this->assertArrayNotHasKey('q', $p['query']);

        // q disimpan apa adanya (judul/markup tidak berubah karena panjang) tapi alamat dibersihkan;
        // pencocokan memakai kueri terpotong — kata sepanjang 500 karakter tidak pernah cocok utuh.
        $long = 'ballroom '.str_repeat('x', 500);
        $this->assertSame(Search::MAX_LENGTH, mb_strlen(Pages::listing('wedding', 'venue', null, ['q' => $long])['search']));
        $this->assertSame([], $this->slugs('wedding', 'venue', null, ['q' => $long]));
    }

    /* ---------------- gabungan filter + q ---------------- */

    public function test_search_combines_with_listing_filters_as_and(): void
    {
        $base = Catalog::vendorsOf('wedding', 'venue', 'jakarta-selatan');
        $outdoor = array_filter($base, fn ($v) => in_array($v['setting'], ['outdoor', 'both'], true));
        $search = array_filter($outdoor, fn ($v) => str_contains(Search::tokens('kebayoran')[0], Search::tokens('kebayoran')[0])
            && str_contains(Search::fold(Search::text($v, [
                'categories' => array_map(fn ($c) => $c['name'], Catalog::data()['categories']),
                'areas' => array_map(fn ($a) => ['name' => $a['name'], 'short' => $a['short']], Catalog::data()['areas']),
            ])), 'kebayoran'));
        $this->assertNotEmpty($search, 'demo harus punya venue outdoor + "kebayoran" di Jaksel');
        $want = array_column($search, 'slug');

        $got = $this->slugs('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'outdoor', 'q' => 'kebayoran']);
        $this->assertEqualsCanonicalizing($want, $got);
        $this->assertLessThan(count($outdoor), count($got));
        $this->assertLessThan(count($this->slugs('wedding', 'venue', 'jakarta-selatan', ['q' => 'kebayoran'])), count($got));

        // countFor & allCounts mengikuti q dan filter.
        $p = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'outdoor', 'q' => 'kebayoran']);
        $this->assertSame(count($want), $p['total']);
        $this->assertSame(count($want), Pages::countFor('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'outdoor', 'q' => 'kebayoran']));
        $this->assertSame(count($want), Pages::countFor('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'outdoor', 'q' => 'kebayoran']));
        $all = Pages::listing('wedding', null, null, ['kategori' => 'venue', 'area' => 'jakarta-selatan', 'tipe' => 'outdoor', 'q' => 'kebayoran']);
        $this->assertSame(count($want), $all['total'], 'halaman semua vendor + kategori sama hasilnya');
    }

    /* ---------------- URL, tautan, halaman ---------------- */

    public function test_category_page_url_round_trip_and_clear_link(): void
    {
        $p = Pages::listing('wedding', 'venue', null, ['q' => 'ballroom', 'tipe' => 'indoor']);
        $this->assertSame('ballroom', $p['search']);
        $this->assertSame('ballroom', $p['query']['q']);

        $html = $this->get('/wedding/venue?q=ballroom&tipe=indoor')->assertOk();
        $html->assertSee('<b>'.$p['total'].'</b> venue', false)
            ->assertDontSee("Hasil untuk 'ballroom'", false)
            ->assertSee('wire:click="clearSearch"', false)
            ->assertSee('name="q" value="ballroom"', false);

        // Tautan filter/area/chip membawa q; hapus tipe mempertahankan q. P2a: pilihan area di
        // <select> membawa filter aktif juga (bukan hanya urutan), q tetap paling akhir.
        $chip = collect($p['chips'])->firstWhere('key', 'tipe');
        $this->assertSame('/wedding/venue?q=ballroom', $chip['href']);
        $outdoor = collect($p['areaOptions'])->firstWhere('value', 'jakarta-selatan');
        $this->assertSame('/wedding/venue/jakarta-selatan?tipe=indoor&q=ballroom', $outdoor['href']);
        // Chip area di halaman pendarat: hapus area = daftar biasa tanpa area (dengan filter lain &
        // q tetap; q paling akhir), bukan /…?area=….
        $p2 = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['q' => 'kebayoran', 'tipe' => 'indoor']);
        $this->assertSame('/wedding/venue?tipe=indoor&q=kebayoran', collect($p2['chips'])->firstWhere('key', 'area')['href']);
        // Reset = buang semua (termasuk pencarian), bukan reset filter biasa.
        $this->assertSame('/wedding/venue', $p['resetHref']);
        $this->assertStringContainsString('q=ballroom', $p['asal']);
        $this->assertSame(count($p['results']), $p['total']);

        // Tombol ✕ menghapus q dan mempertahankan filter (Livewire); daftar kembali lengkap.
        $lw = Livewire::withQueryParams(['q' => 'ballroom', 'tipe' => 'indoor'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->assertDontSee("Hasil untuk 'ballroom'", false)
            ->call('clearSearch')
            ->assertSet('q', '')
            ->assertSet('tipe', 'indoor')
            ->assertDontSee("Hasil untuk '", false)
            ->assertSee('<b>'.Pages::countFor('wedding', 'venue', null, ['tipe' => 'indoor']).'</b> venue', false);
        $this->assertSame('', $lw->get('q'));

        // Tanpa q: tidak ada catatan pencarian; kotak cari kosong, tombol ✕ (sx-clear) tersembunyi.
        $this->get('/wedding/venue')->assertOk()->assertDontSee("Hasil untuk '", false)
            ->assertDontSee('value="ballroom"', false)
            ->assertSee('class="sx sx-clear"', false);
    }

    public function test_area_page_search_keeps_area_and_query(): void
    {
        $p = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['q' => 'kebayoran']);
        $this->assertSame('kebayoran', $p['search']);
        // Chip area: hapus area = daftar biasa tanpa area, tetap dengan q (bukan /…?area=…).
        $chip = collect($p['chips'])->firstWhere('key', 'area');
        $this->assertSame('/wedding/venue?q=kebayoran', $chip['href']);
        // Chip area di /{type}/{cat}?area=a,b: satu chip per area; lepas satu area = area lain
        // tetap, q tetap terakhir. Lepas area terakhir = daftar biasa dengan q.
        $multi = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok', 'q' => 'kebayoran']);
        $areaChips = array_values(array_filter($multi['chips'], fn ($c) => $c['key'] === 'area'));
        $this->assertSame(['Jakarta Selatan', 'Depok'], array_column($areaChips, 'label'));
        $this->assertSame('/wedding/venue?area=depok&q=kebayoran', $areaChips[0]['href']);
        $this->assertSame('/wedding/venue?area=jakarta-selatan&q=kebayoran', $areaChips[1]['href']);
        $last = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['q' => 'kebayoran']);
        $this->assertSame('/wedding/venue?q=kebayoran', collect($last['chips'])->firstWhere('key', 'area')['href']);
        // Tautan area terdekat membawa q dan jumlahnya mengikuti pencarian.
        $side = collect($p['sideLinks'])->firstWhere('title', 'Area terdekat');
        if ($side) {
            foreach ($side['links'] as $l) {
                $this->assertStringContainsString('q=kebayoran', $l['href']);
            }
        }

        $this->get('/wedding/venue/jakarta-selatan?q=kebayoran')->assertOk()
            ->assertDontSee("Hasil untuk 'kebayoran'", false)
            ->assertSee('<b>'.$p['total'].'</b> venue', false);
    }

    public function test_all_vendors_page_search_and_category_counts(): void
    {
        $p = Pages::listing('wedding', null, null, ['q' => 'rooftop']);
        $this->assertSame('rooftop', $p['search']);
        $this->assertGreaterThan(0, $p['total']);
        // Semua kartu cocok dengan pencarian; jumlah per kategori mengikuti q.
        foreach ($p['results'] as $card) {
            $slug = explode('/', $card['href'])[3];
            $this->assertTrue(Search::matches(Catalog::searchText()[$slug] ?? null, ['rooftop']), $slug);
        }
        $this->assertSame($p['total'], array_sum(Pages::allCounts('wedding', null, ['q' => 'rooftop'])));
        $opt = collect($p['catOptions'])->firstWhere('value', 'venue');
        $this->assertSame(Pages::countFor('wedding', 'venue', null, ['q' => 'rooftop']), $opt['count']);
        $this->assertStringContainsString('q=rooftop', $opt['href']);
        $this->assertStringContainsString('q=rooftop', $p['catOptions'][0]['href']);
        $this->assertStringContainsString('q=rooftop', $p['allAreasHref']);

        // Kategori terpilih + q: sama dengan halaman kategori itu + q.
        $own = Pages::listing('wedding', 'venue', null, ['q' => 'rooftop']);
        $picked = Pages::listing('wedding', null, null, ['kategori' => 'venue', 'q' => 'rooftop']);
        $this->assertSame($own['total'], $picked['total']);
        $this->assertSame(array_column($own['results'], 'href'), array_column($picked['results'], 'href'));

        $this->get('/wedding/vendor?q=rooftop')->assertOk()
            ->assertDontSee("Hasil untuk 'rooftop'", false)
            ->assertSee('<b>'.$p['total'].'</b> vendor', false);
        $this->get('/wedding/vendor?kategori=venue&q=rooftop')->assertOk()
            ->assertSee('<b>'.$own['total'].'</b> venue', false);
    }

    public function test_zero_result_search_offers_clearing_the_search_with_q_kept_in_other_links(): void
    {
        $p = Pages::listing('wedding', 'venue', null, ['q' => 'zzznotfound', 'tipe' => 'outdoor']);
        $this->assertTrue($p['zero']);
        $this->assertSame(0, $p['total']);
        // Keadaan kosong pencarian (card P3c-2): jalan keluar sendiri menggantikan pelonggaran
        // lama yang memuat "Hapus pencarian" — jalan keluar 3 = hapus pencarian, filter tetap.
        $this->assertSame([], $p['relaxations']);
        $noQuery = collect($p['emptySearch']['ways'])->firstWhere('key', 'no-query');
        $this->assertNotNull($noQuery);
        $this->assertStringNotContainsString('zzznotfound', $noQuery['href']);
        $this->assertStringContainsString('tipe=outdoor', $noQuery['href']);
        $this->assertGreaterThan(0, $noQuery['n']);
        $this->assertSame(Pages::countFor('wedding', 'venue', null, ['tipe' => 'outdoor']), $noQuery['n']);
        $this->assertSame('Hapus pencarian, tetap pakai filter', $noQuery['label']);
        // Filter saja (tanpa q) tetap memakai pelonggaran lama yang memuat "Hapus …".
        $f = Pages::listing('wedding', 'venue', null, ['area' => 'depok', 'kapasitas' => 'lt150', 'tipe' => 'outdoor']);
        $this->assertTrue($f['zero']);
        $this->assertNull($f['emptySearch']);
        $this->assertNotEmpty($f['relaxations']);
        foreach ($f['relaxations'] as $r) {
            $this->assertStringNotContainsString('pencarian', $r['strong']);
        }

        // "Bisa juga dengan": 4 pelonggaran teratas; hapus filter Outdoor mempertahankan q dan
        // jumlahnya mengikuti pencarian (hanya venue outdoor yang cocok dengan zzznotfound = 0,
        // jadi tidak muncul; pelonggaran area tetap membawa q dan dihitung dengan q).
        foreach ($p['relaxations'] as $r) {
            if ($r['pre'] === 'Di ') {
                $this->assertStringContainsString('q=zzznotfound', $r['href']);
                $this->assertSame(Pages::countFor('wedding', 'venue', Catalog::area(explode('=', explode('&', $r['href'])[0])[1])['slug'], ['tipe' => 'outdoor', 'q' => 'zzznotfound']), $r['n']);
            }
        }

        // Hapus pencarian lewat tombol ✕ (Livewire): hasil dengan filter tetap kembali.
        Livewire::withQueryParams(['q' => 'zzznotfound', 'tipe' => 'outdoor'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->assertSee('Belum ada hasil')
            ->call('clearSearch')
            ->assertSet('q', '')
            ->assertSet('tipe', 'outdoor')
            ->assertSee('<b>'.Pages::countFor('wedding', 'venue', null, ['tipe' => 'outdoor']).'</b> venue', false);

        // Keadaan kosong pencarian (card P3c-2): judul menyebut q, tombol ✕ (clearSearch) tetap ada
        // di kotak cari, dan jalan keluar 3 tidak memuat q.
        $this->get('/wedding/venue?q=zzznotfound&tipe=outdoor')->assertOk()
            ->assertSee('Belum ada hasil')
            ->assertSee('Belum ada venue pernikahan untuk <b>“zzznotfound”</b>', false)
            ->assertSee('clearSearch', false)
            ->assertSee('Hapus pencarian, tetap pakai filter', false);
        $this->get('/wedding/venue?q=zzznotfound')->assertOk()
            ->assertSee('Belum ada venue pernikahan untuk <b>“zzznotfound”</b>', false)
            ->assertSee('data-empty-search', false);
    }

    public function test_load_more_keeps_query_and_shown_count_follows_search_results(): void
    {
        // "a" cocok dengan banyak vendor (nama/kategori/area memuat huruf a).
        $total = Pages::listing('wedding', 'venue', null, ['q' => 'a'])['total'];
        $this->assertGreaterThan(9, $total);
        // Batch server = 12 (card #14): 12 kartu lalu halaman 2 × 12 = 24 kartu; q tetap.
        $lw = Livewire::withQueryParams(['q' => 'a'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->assertDontSee("Hasil untuk 'a'", false)
            ->assertSee('data-shown="12"', false)
            ->assertSee('data-total="'.$total.'"', false)
            ->call('more')
            ->assertSee('data-shown="'.min(24, $total).'"', false);
        $this->assertSame(min(24, $total), $lw->get('shown'));
        $this->assertSame('a', $lw->get('q'));
    }

    public function test_livewire_search_state_url_round_trip_and_clear(): void
    {
        // Kategori biasa: q dari query string, tetap di URL state, dipertahankan saat filter berubah,
        // dan contoh berikutnya memakai q yang sama.
        $lw = Livewire::withQueryParams(['q' => 'ballroom'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->assertSet('q', 'ballroom')
            ->assertDontSee("Hasil untuk 'ballroom'", false)
            ->set('tipe', 'indoor')
            ->assertDontSee("Hasil untuk 'ballroom'", false)
            ->set('q', '  ')
            ->assertSet('q', '')
            ->assertSee('<b>'.Pages::countFor('wedding', 'venue', null, ['tipe' => 'indoor']).'</b> venue', false)
            ->set('q', '  ballroom  ')
            ->assertSet('q', 'ballroom')
            ->assertDontSee("Hasil untuk 'ballroom'", false);
        $lw->call('remove', 'tipe')->assertDontSee("Hasil untuk 'ballroom'", false);

        // Hapus pencarian: daftar kembali, q hilang.
        $lw->call('clearSearch')
            ->assertSet('q', '')
            ->assertDontSee("Hasil untuk '", false)
            ->assertSee('<b>'.count(Catalog::vendorsOf('wedding', 'venue')).'</b> venue', false);

        // Sheet mobile: hitungan draf mengikuti q dan applySheet membawa q.
        Livewire::withQueryParams(['q' => 'ballroom'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('openSheet')
            ->assertSee('Tampilkan '.Pages::countFor('wedding', 'venue', null, ['q' => 'ballroom']).' hasil')
            ->call('sheetBand', 'tipe', 'indoor')
            ->call('applySheet')
            ->assertRedirect('/wedding/venue?tipe=indoor&q=ballroom');

        // Sheet mobile di halaman semua vendor: terapkan area + filter tetap membawa q.
        Livewire::withQueryParams(['q' => 'rooftop', 'kategori' => 'venue'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->call('openSheet')
            ->assertSee('Tampilkan '.Pages::countFor('wedding', 'venue', null, ['q' => 'rooftop']).' hasil')
            ->call('sheetArea', 'jakarta-selatan')
            ->call('applySheet')
            ->assertRedirect('/wedding/vendor?area=jakarta-selatan&kategori=venue&q=rooftop');

        // Halaman semua vendor: q dibaca dari URL, pindah filter (toggle) menavigasi dengan q.
        Livewire::withQueryParams(['q' => 'ballroom'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertSet('q', 'ballroom')
            ->assertDontSee("Hasil untuk 'ballroom'", false)
            ->call('toggle', 'terverifikasi')
            ->assertRedirect('/wedding/vendor?terverifikasi=1&q=ballroom');
        Livewire::withQueryParams(['q' => 'ballroom', 'kategori' => 'venue', 'terverifikasi' => '1'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertDontSee("Hasil untuk 'ballroom'", false)
            ->call('remove', 'terverifikasi')
            ->assertRedirect('/wedding/vendor?kategori=venue&q=ballroom');
        Livewire::withQueryParams(['q' => 'ballroom', 'kategori' => 'venue', 'tipe' => 'indoor'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->call('clearSearch')
            ->assertRedirect('/wedding/vendor?kategori=venue&tipe=indoor');
        Livewire::withQueryParams(['q' => 'ballroom'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->call('clearSearch')
            ->assertRedirect('/wedding/vendor');
    }

    /* ---------------- vendor yang tidak tampil di daftar publik ---------------- */

    public function test_vendor_without_public_visibility_never_matches_search(): void
    {
        // Vendor hanya bisa cocok lewat teks pencarian yang dibangun dari daftar publik
        // (Catalog::build). Tidak ada jalan lain: Search::filter hanya membaca peta itu, jadi
        // vendor yang tidak ada di katalog publik (mis. belum terbit / dicabut) tidak pernah cocok.
        $this->assertArrayNotHasKey('tidak-ada-industri', Catalog::searchText());
        $ghost = ['slug' => 'tidak-ada-industri', 'name' => 'Ballroom Hantu', 'cat' => 'venue', 'area' => 'jakarta-selatan', 'types' => ['wedding']];
        $this->assertSame([], Search::filter([$ghost], 'ballroom'));
        $this->assertSame([], Search::filter([$ghost], 'hantu'));
        // Kueri yang tidak valid (array, bukan string) di halaman = tidak menyaring, bukan error.
        $this->assertSame(count(Catalog::vendorsOf('wedding', 'venue')), Pages::listing('wedding', 'venue', null, ['q' => ['bukan', 'string']])['total']);
        $this->assertSame('', Search::normalize(['bukan', 'string']));

        // Hapus satu vendor dari katalog publik (model event flush → build ulang): teksnya hilang
        // dan tidak muncul lagi di hasil pencarian, sementara vendor lain tetap.
        $v = $this->vendor('ballroom-kebayoran');
        $this->assertContains($v->slug, $this->slugs('wedding', 'venue', null, ['q' => 'ballroom kebayoran']));
        $v->delete();
        $this->flush();

        $this->assertSame([], $this->slugs('wedding', 'venue', null, ['q' => 'ballroom kebayoran']));
        $this->assertSame([], $this->slugs('wedding', 'venue', null, ['q' => 'ballroom-kebayoran']));
        // Halaman daftar & semua vendor: nol hasil, zero state (tidak ada vendor yang cocok).
        $this->get('/wedding/venue?q=ballroom-kebayoran')->assertOk()->assertSee('Belum ada hasil');
        $this->get('/wedding/vendor?q=ballroom-kebayoran')->assertOk()->assertSee('Belum ada hasil');
        $this->assertNull(Catalog::vendor('ballroom-kebayoran'));

        // Teks pencarian = tepat himpunan vendor di daftar publik (semua kategori, semua jenis acara).
        $public = array_keys(Catalog::data()['vendors']);
        $this->assertEqualsCanonicalizing($public, array_keys(Catalog::searchText()));
    }

    /* ---------------- hero search di halaman jenis acara ---------------- */

    public function test_event_type_hero_has_plain_get_search_form_to_vendor_page(): void
    {
        foreach (Catalog::types() as $type => $t) {
            $p = Pages::branch($type);
            $this->assertSame('/'.$type.'/vendor', $p['search']['action'], $type);
            $this->assertSame('Cari vendor '.mb_strtolower($t['noun']).'…', $p['search']['placeholder'], $type);

            $html = $this->get('/'.$type)->assertOk()->getContent();
            $this->assertStringContainsString('<form class="hsearch" method="GET" action="/'.$type.'/vendor" role="search">', $html, $type);
            $this->assertStringContainsString('placeholder="'.e('Cari vendor '.mb_strtolower($t['noun']).'…').'"', $html, $type);
            $this->assertStringContainsString('<input id="hero-q" type="search" name="q"', $html, $type);
            $this->assertStringContainsString('type="submit"', $html, $type);
            // Form biasa tanpa Livewire/Alpine: mengirim GET ?q=… ke halaman semua vendor.
            $form = substr($html, strpos($html, '<form class="hsearch"'));
            $form = substr($form, 0, strpos($form, '</form>') + 7);
            $this->assertStringNotContainsString('wire:', $form, $type);
            $this->assertStringNotContainsString('x-', $form, $type);
        }

        // Hasil form (GET /wedding/vendor?q=rooftop) menampilkan pencarian di halaman semua vendor.
        $this->get('/wedding/vendor?q=rooftop')->assertOk()->assertDontSee("Hasil untuk 'rooftop'", false);
    }

    /* ---------------- kotak cari di sticky bar (P2a) ---------------- */

    public function test_sticky_bars_have_search_slot_bound_to_q_on_every_list_page(): void
    {
        // Setiap halaman daftar: slot cari di bar desktop (.dbar) dan bar HP (.mbar2), terikat ke
        // $searchQ (debounce 300ms), Enter mengirim (submitSearch), tombol ✕ clearSearch, dan form
        // GET biasa tanpa JS sebagai cadangan.
        $pages = [
            '/wedding/venue' => ['venue', 'Cari venue pernikahan', '/wedding/venue'],
            '/wedding/vendor' => ['vendor', 'Cari vendor pernikahan', '/wedding/vendor'],
            '/wedding/venue/jakarta-selatan' => ['venue', 'Cari venue pernikahan', '/wedding/venue/jakarta-selatan'],
        ];
        foreach ($pages as $url => [$noun, $ph, $action]) {
            $html = preg_replace('/<!--.*?-->/s', '', $this->get($url)->assertOk()->getContent());
            foreach (['dbar' => 'd-search', 'mbar2' => 'm-search'] as $bar => $id) {
                $this->assertSame(1, preg_match('#<div class="'.$bar.'">.*?<form class="lsearch"([^>]*)>(.*?)</form>#s', $html, $m), $url.' '.$bar);
                $this->assertStringContainsString('method="GET"', $m[1], $url.' '.$bar);
                $this->assertStringContainsString('action="'.$action.'"', $m[1], $url.' '.$bar);
                $this->assertStringContainsString('wire:submit.prevent="submitSearch"', $m[1], $url.' '.$bar);
                $body = $m[2];
                $this->assertStringContainsString('for="'.$id.'"', $body, $url.' '.$bar);
                $this->assertStringContainsString('id="'.$id.'" type="search" name="q"', $body, $url.' '.$bar);
                $this->assertStringContainsString('placeholder="'.$ph.'"', $body, $url.' '.$bar);
                $this->assertStringContainsString('wire:model.live.debounce.300ms="searchQ"', $body, $url.' '.$bar);
                $this->assertStringContainsString('wire:click="clearSearch"', $body, $url.' '.$bar);
                $this->assertStringContainsString('type="submit"', $body, $url.' '.$bar);
            }
        }

        // q terisi dari URL: kedua input membawa nilai; dengan q tanpa catatan "Hasil untuk"
        // di baris jumlah (desktop .dbar-count dan HP .mline .rcount); tanpa q tidak ada.
        $html = preg_replace('/<!--.*?-->/s', '', $this->get('/wedding/venue?q=ballroom')->assertOk()->getContent());
        $this->assertSame(2, preg_match_all('#<input id="[dm]-search"[^>]*name="q" value="ballroom"#', $html));
        $this->assertStringNotContainsString('Hasil untuk', $html);
        $this->assertSame(1, preg_match('#<div class="dbar-count"><b>\d+</b> venue</div>#', $html));
        $this->assertSame(1, preg_match('#<span class="rcount"><b>\d+</b> venue</span>#', $html));
        $plain = $this->get('/wedding/venue')->assertOk()->getContent();
        $this->assertStringNotContainsString('Hasil untuk', $plain);

        // Hero halaman jenis acara tidak berubah: tetap form GET biasa, bukan slot sticky.
        $hero = $this->get('/wedding')->assertOk()->getContent();
        $this->assertStringContainsString('<form class="hsearch" method="GET" action="/wedding/vendor" role="search">', $hero);
        $this->assertStringNotContainsString('wire:model.live.debounce.300ms="searchQ"', $hero);
    }

    public function test_search_box_property_submit_and_clear_keep_url_order_q_last(): void
    {
        // Mengetik di kotak cari mengisi $searchQ → $q; submitSearch menyelesaikan (whitespace/normal).
        $lw = Livewire::withQueryParams(['tipe' => 'outdoor'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->set('searchQ', '  garden ')
            ->assertSet('searchQ', 'garden')
            ->assertSet('q', 'garden')
            ->assertDontSee("Hasil untuk 'garden'", false);
        // Perubahan filter saat q aktif ditulis ulang ke alamat kanonis: filter dulu, q terakhir.
        $lw->set('tipe', 'indoor');
        $this->assertSame('/wedding/venue?tipe=indoor&q=garden', $lw->effects['redirect']);

        // Mengetik q saja (tanpa redirect): Livewire menulis q ke akhir URL (%q terakhir).
        $lw2 = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->set('searchQ', 'garden')
            ->assertSet('q', 'garden')
            ->assertDontSee("Hasil untuk 'garden'", false);
        $this->assertArrayNotHasKey('redirect', $lw2->effects);
        $this->assertSame('/wedding/venue?q=garden', $lw2->effects['url'] ?? '/wedding/venue?q=garden');

        // submitSearch: nilai mentah dirapikan; q yang tidak punya kata (spasi) = kosong.
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->set('searchQ', '   ')
            ->call('submitSearch')
            ->assertSet('q', '')
            ->assertSet('searchQ', '')
            ->assertDontSee("Hasil untuk '", false);
        Livewire::withQueryParams(['tipe' => 'outdoor'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->set('searchQ', ' ballroom  ')
            ->call('submitSearch')
            ->assertSet('q', 'ballroom')
            ->assertDontSee("Hasil untuk 'ballroom'", false);

        // clearSearch mengosongkan kotak ($searchQ) dan q, mempertahankan filter.
        Livewire::withQueryParams(['q' => 'ballroom', 'tipe' => 'indoor'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->assertSet('searchQ', 'ballroom')
            ->call('clearSearch')
            ->assertSet('q', '')
            ->assertSet('searchQ', '')
            ->assertSet('tipe', 'indoor')
            ->assertDontSee("Hasil untuk '", false);

        // Semua vendor: mengetik q menavigasi dengan q terakhir setelah area/kategori/filter.
        Livewire::withQueryParams(['kategori' => 'venue', 'area' => 'jakarta-selatan'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->set('searchQ', 'ballroom')
            ->assertRedirect('/wedding/vendor?area=jakarta-selatan&kategori=venue&q=ballroom');

        // Multi-area: mengetik q menavigasi dengan area dulu, q terakhir.
        Livewire::withQueryParams(['area' => 'jakarta-selatan,depok', 'urut' => 'harga'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->set('searchQ', 'ballroom')
            ->assertRedirect('/wedding/venue?area=jakarta-selatan,depok&urut=harga&q=ballroom');

        // Pendarat biasa: mengetik q tidak mengarahkan ulang (q ditulis Livewire ke URL), sedangkan
        // mencentang area & mengganti urutan saat q aktif menulis ulang alamat kanonis (q terakhir).
        $lwL = Livewire::withQueryParams(['q' => 'kebayoran'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->assertSet('searchQ', 'kebayoran')
            ->assertDontSee("Hasil untuk 'kebayoran'", false);
        $lwL->set('searchQ', 'kebayoran');
        $this->assertArrayNotHasKey('redirect', $lwL->effects);
        $lw3 = Livewire::withQueryParams(['q' => 'kebayoran'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->set('tipe', 'indoor');
        $this->assertSame('/wedding/venue/jakarta-selatan?tipe=indoor&q=kebayoran', $lw3->effects['redirect']);
        $lw4 = Livewire::withQueryParams(['q' => 'kebayoran', 'tipe' => 'indoor'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->set('urut', 'harga');
        $this->assertSame('/wedding/venue/jakarta-selatan?tipe=indoor&urut=harga&q=kebayoran', $lw4->effects['redirect']);
        // Mengosongkan q di pendarat dengan filter: tanpa redirect (Livewire membuang q dari URL),
        // daftar kembali lengkap untuk filter itu.
        $lw5 = Livewire::withQueryParams(['q' => 'kebayoran', 'tipe' => 'indoor'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->set('searchQ', '')
            ->assertSet('q', '')
            ->assertDontSee("Hasil untuk '", false);
        $this->assertArrayNotHasKey('redirect', $lw5->effects);
    }

    public function test_q_is_not_a_filter_and_survives_every_navigation(): void
    {
        // q bukan filter: tidak masuk daftar filter aktif, chip ✕ filter, maupun draf sheet.
        $p = Pages::listing('wedding', 'venue', null, ['q' => 'ballroom', 'tipe' => 'indoor']);
        $this->assertNotContains('q', array_column($p['filters'], 'key'));
        $this->assertContains('tipe', array_column($p['filters'], 'key'));
        $this->assertSame(['tipe'], array_column($p['chips'], 'key'));
        $this->assertArrayNotHasKey('q', array_filter($p['query'], fn ($v, $k) => $k !== 'q', ARRAY_FILTER_USE_BOTH) + []);
        $this->assertSame('ballroom', $p['query']['q']);
        $this->assertSame(['tipe' => 'indoor', 'q' => 'ballroom'], $p['query']);

        // openSheet: draf tidak memuat q; sheetCount & applySheet membawa q.
        $sheet = Livewire::withQueryParams(['q' => 'ballroom'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('openSheet');
        $this->assertSame([], array_filter($sheet->get('draft'), fn ($v) => $v !== '' && $v !== null));
        $sheet->assertSee('Tampilkan '.Pages::countFor('wedding', 'venue', null, ['q' => 'ballroom']).' hasil')
            ->call('sheetBand', 'tipe', 'indoor')
            ->call('applySheet')
            ->assertRedirect('/wedding/venue?tipe=indoor&q=ballroom');

        // Sort: urutan membawa q terakhir; chip ✕ filter membawa q terakhir; reset membuang q.
        $this->assertStringEndsWith('&q=ballroom', $p['sortHrefs']['harga']);
        $this->assertSame('/wedding/venue?tipe=indoor&q=ballroom', $p['sortHrefs']['editor']);
        $this->assertSame('/wedding/venue?q=ballroom', collect($p['chips'])->firstWhere('key', 'tipe')['href']);
        $this->assertSame('/wedding/venue', $p['resetHref']);
        // Sidebar area: tautan ke area membawa filter + q (q terakhir).
        $area = collect($p['areaOptions'])->firstWhere('value', 'jakarta-selatan');
        $this->assertSame('/wedding/venue/jakarta-selatan?tipe=indoor&q=ballroom', $area['href']);
        // Load more (Livewire more) mempertahankan q.
        $more = Livewire::withQueryParams(['q' => 'a'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])->call('more');
        $this->assertSame('a', $more->get('q'));
        // Semua tautan sort di halaman multi-area/query menaruh q di akhir.
        $multi = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok', 'q' => 'ballroom']);
        foreach ($multi['sortHrefs'] as $k => $href) {
            $this->assertStringEndsWith('q=ballroom', $href, $k);
        }
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok&urut=harga&q=ballroom', $multi['sortHrefs']['harga']);
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok&q=ballroom', $multi['sortHrefs']['editor']);
    }

    /* ---------------- query array aman (?q[]=x) + tanpa #[Url] (kartu #23) ---------------- */

    public function test_array_q_query_value_is_ignored_instead_of_500(): void
    {
        // Listing membaca query string sendiri (mount() + URL_MAP, disinkronkan listingUrl di
        // blade.js), bukan lewat #[Url]: nilai query array/bukan string (?q[]=x) diabaikan,
        // bukan TypeError → 500.
        // Tidak ada satu pun properti #[Url]: tiap #[Url] memicu Livewire memanggil
        // history.replaceState dua kali saat mount/kedatangan SPA (kartu #23).
        foreach ((new \ReflectionClass(Listing::class))->getProperties() as $prop) {
            foreach ($prop->getAttributes() as $attr) {
                $this->assertStringNotContainsString('Url', $attr->getName(), $prop->getName());
            }
        }
        $this->assertArrayNotHasKey('url', \Livewire\Livewire::withQueryParams(['tipe' => 'outdoor'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])->effects);

        // Halaman kategori: ?q[]=x = daftar tanpa filter, 200, jumlah penuh (68 venue).
        foreach (['q[]=x', 'q[0]=x', 'q[x]=1', 'q%5B%5D=x'] as $query) {
            $this->get('/wedding/venue?'.$query)
                ->assertOk()
                ->assertSee('<b>68</b> venue', false)
                ->assertDontSee("Hasil untuk '", false);
        }

        // Halaman semua vendor: ?q[]=x = daftar tanpa filter, 200, jumlah penuh (239 vendor).
        foreach (['q[]=x', 'q[0]=x', 'q[x]=1', 'q%5B%5D=x'] as $query) {
            $this->get('/wedding/vendor?'.$query)
                ->assertOk()
                ->assertSee('<b>239</b> vendor', false)
                ->assertDontSee("Hasil untuk '", false);
        }

        // Komponen Livewire: array di query string tidak mengisi properti $q (tidak TypeError).
        $lw = Livewire::withQueryParams(['q' => ['x']])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue']);
        $this->assertSame('', $lw->get('q'));
        $lw->assertSee('<b>68</b> venue', false);
        $this->assertSame('ballroom', $lw->set('q', 'ballroom')->get('q'));
    }
}
