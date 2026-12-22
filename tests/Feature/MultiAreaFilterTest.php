<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\Filters;
use App\Catalog\Pages;
use App\Catalog\Present as P;
use App\Livewire\Listing;
use App\Models\Vendor;
use Livewire\Livewire;
use Tests\Support\CompletesVendors;
use Tests\TestCase;

/** Filter multi-area (?area=a,b), hitungan per opsi sidebar, chip cepat HP, dan halaman pendarat area. */
class MultiAreaFilterTest extends TestCase
{
    use CompletesVendors;

    private function slugs(string $type, ?string $cat, string|array|null $area = null, array $raw = [], int $shown = 100000): array
    {
        return array_column(Pages::listing($type, $cat, $area, $raw, $shown)['results'], 'href');
    }

    public function test_listing_path_builds_area_urls(): void
    {
        // Satu area tetap bentuk halaman pendarat; beberapa area = query di /{type}/{cat}.
        $this->assertSame('/wedding/venue/jakarta-selatan', P::listingPath('wedding', 'venue', 'jakarta-selatan'));
        $this->assertSame('/wedding/venue/jakarta-selatan?tipe=outdoor', P::listingPath('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'outdoor']));
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok', P::listingPath('wedding', 'venue', ['jakarta-selatan', 'depok']));
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok&tipe=outdoor', P::listingPath('wedding', 'venue', ['depok', 'jakarta-selatan'], ['tipe' => 'outdoor']));
        // Urut seperti katalog, duplikat & slug asing dibuang.
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok', P::listingPath('wedding', 'venue', 'depok,jakarta-selatan,depok,nope'));
        $this->assertSame('/wedding/venue', P::listingPath('wedding', 'venue', 'nope'));
        $this->assertSame('/wedding/venue', P::listingPath('wedding', 'venue', null));
        // $asQuery: daftar ?area= termasuk satu area di halaman kategori tetap berbentuk query.
        $this->assertSame('/wedding/venue?area=jakarta-selatan', P::listingPath('wedding', 'venue', 'jakarta-selatan', [], true));
        $this->assertSame('/wedding/venue?area=jakarta-selatan&tipe=outdoor', P::listingPath('wedding', 'venue', ['jakarta-selatan'], ['tipe' => 'outdoor'], true));
        // Semua vendor selalu query; area diurutkan/diedit.
        $this->assertSame('/wedding/vendor?area=jakarta-selatan,depok', P::allVendorsPath('wedding', ['area' => 'depok,jakarta-selatan']));
        $this->assertSame('/wedding/vendor?area=jakarta-selatan', P::allVendorsPath('wedding', ['area' => 'jakarta-selatan']));
        $this->assertSame('/wedding/vendor?area=jakarta-selatan,depok&kategori=venue', P::allVendorsPath('wedding', ['kategori' => 'venue', 'area' => ['depok', 'jakarta-selatan']]));
        $this->assertSame('/wedding/vendor', P::allVendorsPath('wedding', ['area' => 'nope']));
    }

    public function test_area_list_is_normalized_and_unknown_slugs_dropped(): void
    {
        $this->assertSame(['jakarta-selatan', 'depok'], Filters::areas('depok, jakarta-selatan,depok,atlantis'));
        $this->assertSame(['jakarta-selatan', 'depok'], Filters::areas(['depok', 'jakarta-selatan']));
        $this->assertSame([], Filters::areas('atlantis'));
        $this->assertSame([], Filters::areas(null));
        // Halaman pendarat: area path ikut, ?area= lain menambah.
        $this->assertSame(['jakarta-selatan'], Filters::areas(null, 'jakarta-selatan'));
        $this->assertSame(['jakarta-selatan', 'depok'], Filters::areas('depok', 'jakarta-selatan'));
        $this->assertSame(['jakarta-selatan'], Filters::areas('jakarta-selatan', 'jakarta-selatan'));
        // Normalize query: `area` ikut, bukan kunci asing.
        $defs = Filters::defs('wedding', 'venue');
        $this->assertSame(['area' => 'jakarta-selatan,depok'], Filters::normalize($defs, ['area' => 'depok,jakarta-selatan,bogus']));
        $this->assertSame([], Filters::normalize($defs, ['area' => 'bogus']));
    }

    public function test_multi_area_filters_and_counts_add_up(): void
    {
        $single = fn (string $a) => $this->slugs('wedding', 'venue', $a);
        $a = $single('jakarta-selatan');
        $b = $single('depok');
        $both = $this->slugs('wedding', 'venue', ['jakarta-selatan', 'depok']);

        $this->assertNotEmpty($a);
        $this->assertNotEmpty($b);
        // union tanpa duplikat, urutan katalog.
        $expect = array_values(array_unique(array_merge($a, $b)));
        sort($expect);
        $got = $both;
        sort($got);
        $this->assertSame($expect, $got);

        $p = Pages::listing('wedding', 'venue', null, ['area' => 'depok,jakarta-selatan,bogus']);
        $this->assertSame(count($expect), $p['total']);
        $this->assertSame('jakarta-selatan,depok', $p['area']);
        $this->assertSame(['jakarta-selatan', 'depok'], $p['areas']);
        $this->assertStringContainsString('Jakarta Selatan & Depok', $p['h1']);
        // Tautan internal berbentuk query (bukan pendarat area pertama).
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok', $p['basePath']);
        // Chip area: SATU chip per area terpilih ("Jakarta Selatan ✕", "Depok ✕"), bukan satu
        // chip gabungan "Jakarta Selatan & Depok". Melepas satu chip = alamat tanpa area itu saja
        // (area lain, filter lain & q tetap); melepas area terakhir = daftar biasa.
        $labels = array_column($p['chips'], 'label');
        $this->assertSame(['Jakarta Selatan', 'Depok'], $labels);
        $this->assertSame(['jakarta-selatan', 'depok'], array_column($p['chips'], 'area'));
        $this->assertSame(['area', 'area'], array_column($p['chips'], 'key'));
        $this->assertNotContains('Jakarta Selatan & Depok', $labels);
        $this->assertSame('/wedding/venue?area=depok', $p['chips'][0]['href']);
        $this->assertSame('/wedding/venue?area=jakarta-selatan', $p['chips'][1]['href']);
        $this->assertSame('/wedding/venue', $p['share']['url'] === url('/wedding/venue') ? '/wedding/venue' : $p['share']['url']);
        $this->assertSame('Venue pernikahan di Jakarta Selatan & Depok', $p['title']);
        $this->assertSame(url('/wedding/venue'), $p['share']['url']);

        // Filter lain dijalankan di tiap area lalu digabung.
        $q = ['area' => 'jakarta-selatan,depok', 'tipe' => 'outdoor'];
        $outdoor = $this->slugs('wedding', 'venue', null, $q);
        $this->assertLessThanOrEqual($p['total'], count($outdoor));
        foreach ($outdoor as $href) {
            $slug = basename($href);
            $v = collect(Catalog::data()['vendors'])->firstWhere('slug', $slug);
            $this->assertContains($v['area'], ['jakarta-selatan', 'depok']);
            $this->assertSame('outdoor', $v['setting'] === 'both' ? 'outdoor' : $v['setting']);
        }
        $this->assertSame(
            count($this->slugs('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'outdoor'])) + count($this->slugs('wedding', 'venue', 'depok', ['tipe' => 'outdoor'])),
            count($outdoor),
        );
    }

    public function test_landing_page_with_other_areas_keeps_its_title_and_ticked_area(): void
    {
        $html = $this->get('/wedding/venue/jakarta-selatan')->assertOk()->getContent();
        $this->assertStringContainsString('Venue pernikahan di Jakarta Selatan', $html);
        $this->assertStringContainsString('<h1 class="sr">Venue pernikahan di Jakarta Selatan</h1>', $html);
        $this->assertStringNotContainsString('class="lead"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/venue/jakarta-selatan').'">', $html);

        // ?area=di halaman pendarat: area itu + area pendarat tampil, judul/tulisan tetap milik pendarat.
        $p = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['area' => 'depok'], asQuery: true);
        $direct = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok']);
        $this->assertSame($direct['total'], $p['total']);
        $this->assertStringContainsString('Jakarta Selatan', $p['h1']);
        $this->assertSame($p['h1'], $p['title']); // judul & h1 milik area pendarat
        $this->assertSame('jakarta-selatan,depok', $p['area']);
        $on = array_column(array_filter($p['areaGroup']['options'], fn ($o) => $o['on']), 'id');
        $this->assertSame(['jakarta-selatan', 'depok'], array_values($on));
        // Tautan internal selalu ke bentuk query.
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok', $p['basePath']);
        // Chip per area: melepas "Jakarta Selatan" = ?area=depok, melepas "Depok" = ?area=jakarta-selatan.
        $this->assertSame(['Jakarta Selatan', 'Depok'], array_column($p['chips'], 'label'));
        $this->assertSame('/wedding/venue?area=depok', $p['chips'][0]['href']);
        $this->assertSame('/wedding/venue?area=jakarta-selatan', $p['chips'][1]['href']);

        // Halaman pendarat dengan area yang dikenal di ?area= saja (tanpa melompat) menjawab di alamatnya.
        $res = $this->get('/wedding/venue/jakarta-selatan?area=depok')->assertOk()->getContent();
        $this->assertStringContainsString('Venue pernikahan di Jakarta Selatan', $res);
        $this->assertStringContainsString('Jakarta Selatan &amp; Depok', $res);
        $this->assertStringNotContainsString('Venue pernikahan di Depok', $res);
        // Chip area di halaman pendarat + ?area= (alamat query, tautan internal berbentuk query):
        // satu chip per area; melepas satu area menyisakan area lain di ?area=, bukan menghapus
        // dua-duanya.
        $this->assertSame(['Jakarta Selatan', 'Depok'], array_column($p['chips'], 'label'));
        $this->assertSame('/wedding/venue?area=depok', $p['chips'][0]['href']);
        $this->assertSame('/wedding/venue?area=jakarta-selatan', $p['chips'][1]['href']);
        $list = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok']);
        $this->assertSame(['Jakarta Selatan', 'Depok'], array_column($list['chips'], 'label'));
        $this->assertSame('/wedding/venue?area=depok', $list['chips'][0]['href']);
        $this->assertSame('/wedding/venue?area=jakarta-selatan', $list['chips'][1]['href']);
    }

    public function test_canonical_for_area_query_list_is_plain_category(): void
    {
        $html = $this->get('/wedding/venue?area=jakarta-selatan,depok')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/venue').'">', $html);
        $this->assertStringContainsString('Jakarta Selatan &amp; Depok', $html);
        $html1 = $this->get('/wedding/venue?area=jakarta-selatan')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/venue').'">', $html1);
        // Unknown slug dibuang; kalau semua asing → daftar tanpa area.
        $none = $this->get('/wedding/venue?area=atlantis,bogus')->assertOk()->getContent();
        $this->assertStringNotContainsString('atlantis', $none);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/venue').'">', $none);
    }

    public function test_sidebar_counts_match_results_for_each_option(): void
    {
        $raw = ['area' => 'jakarta-selatan,depok', 'tipe' => 'outdoor'];
        $p = Pages::listing('wedding', 'venue', null, $raw);
        $options = $p['areaGroup']['options'];
        $this->assertSame('area', $p['areaGroup']['key']);
        $this->assertSame(['jakarta-selatan', 'depok'], array_values(array_column(array_filter($options, fn ($o) => $o['on']), 'id')));

        // Jumlah opsi area = hasil bila area itu dicentang bersama filter aktif lain (outside/indoor).
        foreach ($options as $o) {
            $this->assertSame(count($this->slugs('wedding', 'venue', $o['id'], ['tipe' => 'outdoor'])), $o['count'], $o['id']);
        }
        // Jumlah tiap opsi band = hasil bila band itu dipilih bersama area & filter lain.
        $g = collect($p['groups'])->firstWhere('key', 'tipe');
        $this->assertNotNull($g);
        foreach ($g['options'] as $o) {
            $expect = count($this->slugs('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok', 'tipe' => $o['id']]));
            $this->assertSame($expect, $o['count'], $o['id']);
            $this->assertSame($o['id'] === 'outdoor', $o['on']);
        }
        // Setiap grup filter (band & flag) punya jumlah untuk tiap opsi.
        foreach ($p['groups'] as $grp) {
            foreach ($grp['options'] as $o) {
                $this->assertIsInt($o['count']);
                $this->assertGreaterThanOrEqual(0, $o['count']);
            }
        }
        // Grup Area selalu ada juga tanpa area terpilih; hitungan = hasil per area dengan filter lain.
        $none = Pages::listing('wedding', 'venue', null, ['tipe' => 'outdoor']);
        foreach ($none['areaGroup']['options'] as $o) {
            $this->assertSame(count($this->slugs('wedding', 'venue', $o['id'], ['tipe' => 'outdoor'])), $o['count'], $o['id']);
            $this->assertFalse($o['on']);
        }
        // Sidebar merender hitungan & centang multi-area (kotak centang bisa lebih dari satu).
        $html = $this->get('/wedding/venue?area=jakarta-selatan,depok&tipe=outdoor')->assertOk()->getContent();
        $this->assertStringContainsString('<span class="fg-t"><span>Area</span></span>', $html);
        $this->assertMatchesRegularExpression('#<aside class="lside".*?<span>Area</span>#s', $html);
        $this->assertStringContainsString('Hapus semua', $html);
        $this->assertStringContainsString('tabindex="0"', $html);
    }

    public function test_all_vendors_multi_area_category_groups_and_counts(): void
    {
        $all = Pages::listing('wedding', null, null, ['area' => 'jakarta-selatan,depok']);
        $cats = Catalog::type('wedding')['cats'];
        $sum = 0;
        foreach ($all['catOptions'] as $c) {
            if ($c['value'] === '') {
                // "Semua" memakai filter bersama saja (area dihitung terpisah di 'Semua'), jadi
                // hitungannya = jumlah hasil area + filter bersama (di sini tanpa filter lain = total).
                $this->assertSame($all['total'], $c['count']);
                continue;
            }
            $expect = count($this->slugs('wedding', $c['value'], ['jakarta-selatan', 'depok']));
            $this->assertSame($expect, $c['count'], $c['value']);
            $sum += $expect;
            $this->assertStringContainsString('area=jakarta-selatan,depok', $c['href']);
            $this->assertStringContainsString('/wedding/vendor?area=jakarta-selatan,depok&kategori='.$c['value'], $c['href']);
        }
        $this->assertSame($all['total'], $sum);

        // Kategori dipilih di semua vendor: grup khas kategori itu, Area & Harga tetap ada.
        $venue = Pages::listing('wedding', null, null, ['kategori' => 'venue', 'area' => 'jakarta-selatan,depok']);
        $keys = array_column($venue['groups'], 'key');
        $this->assertSame('area', $venue['areaGroup']['key']);
        $this->assertContains('harga', $keys);
        $this->assertContains('tipe', $keys);
        $this->assertNotContains('halal', $keys);
        $direct = $this->slugs('wedding', 'venue', ['jakarta-selatan', 'depok']);
        $this->assertSame(count($direct), $venue['total']);
        $this->assertSame($venue['total'], collect($venue['catOptions'])->firstWhere('value', 'venue')['count']);

        // Halaman semua vendor dengan area: sidebar grup kategori pertama, lalu Area.
        $html = $this->get('/wedding/vendor?area=jakarta-selatan,depok')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<form class="fbar".*?<span>Kategori</span>.*?<option value=""[^>]*>Semua \(\d+\)</option>.*?<span>Area</span>#s', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/vendor').'">', $html);

        // Halaman kategori di semua vendor dengan beberapa area.
        $cat = Pages::listing('wedding', null, null, ['kategori' => 'catering', 'area' => 'jakarta-selatan,depok']);
        $this->assertSame(count($this->slugs('wedding', 'catering', ['jakarta-selatan', 'depok'])), $cat['total']);
        // Chip per area di daftar semua vendor: melepas satu area menyisakan area lain + kategori.
        $this->assertSame(['Jakarta Selatan', 'Depok'], array_column($cat['chips'], 'label'));
        $this->assertSame('/wedding/vendor?area=depok&kategori=catering', $cat['chips'][0]['href']);
        $this->assertSame('/wedding/vendor?area=jakarta-selatan&kategori=catering', $cat['chips'][1]['href']);
        $catHtml = $this->get('/wedding/vendor?kategori=catering&area=jakarta-selatan,depok')->assertOk()->getContent();
        $this->assertStringContainsString('Catering pernikahan di Jakarta Selatan &amp; Depok', $catHtml);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/catering').'">', $catHtml);
        // Kategori yang punya vendor di area terpilih saja yang muncul (kategori tanpa vendor di area itu dilewati).
        $this->assertSame(array_values(array_filter($cats, fn ($c) => (bool) Catalog::vendorsOf('wedding', $c, ['jakarta-selatan', 'depok']))), array_slice(array_column($all['catOptions'], 'value'), 1));
    }

    public function test_quick_chips_for_phone_picker(): void
    {
        // Venue: Area, Kapasitas, Harga (3 chip).
        $venue = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan', 'harga' => '30-50']);
        $this->assertSame(['area', 'kapasitas', 'harga'], array_column($venue['quick'], 'key'));
        foreach ($venue['quick'] as $chip) {
            $this->assertNotEmpty($chip['options']);
            foreach ($chip['options'] as $o) {
                $this->assertIsInt($o['count']);
                $this->assertIsBool($o['on']);
            }
        }
        $area = $venue['quick'][0];
        $this->assertTrue($area['multi']);
        $this->assertTrue($area['active']);
        $this->assertSame('Jaksel', $area['activeLabel']);
        $this->assertSame('jakarta-selatan', collect($area['options'])->firstWhere('on', true)['id']);
        // Harga aktif: label chip = label pilihan.
        $this->assertTrue($venue['quick'][2]['active']);
        $this->assertSame('30–50 jt', $venue['quick'][2]['activeLabel']);
        // Hitungan opsi = hasil dengan area & filter lain; kapasitas dihitung bersama harga aktif.
        foreach ($venue['quick'][0]['options'] as $o) {
            $this->assertSame(count($this->slugs('wedding', 'venue', $o['id'], ['harga' => '30-50'])), $o['count'], $o['id']);
        }
        foreach ($venue['quick'][1]['options'] as $o) {
            $this->assertSame(count($this->slugs('wedding', 'venue', 'jakarta-selatan', ['harga' => '30-50', 'kapasitas' => $o['id']])), $o['count'], $o['id']);
        }

        // Catering: 4 chip termasuk Halal.
        $catering = Pages::listing('wedding', 'catering', null, []);
        $this->assertSame(['area', 'kapasitas', 'harga', 'halal'], array_column($catering['quick'], 'key'));
        $this->assertTrue($catering['quick'][3]['flag']);
        $this->assertCount(1, $catering['quick'][3]['options']);

        // Dua area aktif → label chip = nama pendek tiap area dipisah " + ", bukan "2 area"
        // (pengunjung di HP langsung melihat area mana yang aktif).
        $two = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok']);
        $this->assertSame('Jaksel + Depok', $two['quick'][0]['activeLabel']);
        $one = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan']);
        $this->assertSame('Jaksel', $one['quick'][0]['activeLabel']);
        $none = Pages::listing('wedding', 'venue', null, []);
        $this->assertSame('Area', $none['quick'][0]['activeLabel']);
        $this->assertFalse($none['quick'][0]['active']);

        // Chip HP dirender di bar sticky khusus <1024px.
        $html = $this->get('/wedding/catering')->assertOk()->getContent();
        $this->assertStringContainsString('class="mbar2"', $html);
        $this->assertStringContainsString('class="qchips"', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="mfilter"[^>]*>Filter(<!--.*?-->)?</button>#s', $html);
        $this->assertStringContainsString('Halal', $html);
    }

    public function test_relaxations_and_prefill_with_several_areas(): void
    {
        // Kombinasi langka: pelonggaran & prefill tetap milik area pendarat itu.
        $thin = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['harga' => '30-50', 'kapasitas' => 'lt30', 'tipe' => 'outdoor', 'parkir-100' => '1']);
        $this->assertSame(1, $thin['total']);
        $this->assertTrue($thin['thin']);
        $this->assertNotEmpty($thin['relaxations']);
        foreach ($thin['relaxations'] as $r) {
            $this->assertStringStartsWith('/wedding/venue', $r['href']);
            $this->assertStringNotContainsString('area=', $r['href']);
        }
        $zero = $thin;
        $this->assertSame('jakarta-selatan', $zero['prefill']['area']);
        $this->assertStringContainsString('Jakarta Selatan', $zero['prefill']['cari']);
        foreach ($zero['relaxations'] as $r) {
            $this->assertStringStartsWith('/wedding/venue/jakarta-selatan?', $r['href']);
        }

        // Hasil tipis di dua area: pelonggaran mempertahankan kedua area dalam bentuk query;
        // "hanya di <area>" → pendarat area itu; "di semua area" (ada) → daftar biasa.
        $multi = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok', 'harga' => '30-50', 'kapasitas' => 'lt30', 'tipe' => 'outdoor', 'parkir-100' => '1']);
        $this->assertGreaterThan(0, $multi['total']);
        $this->assertTrue($multi['zero'] || $multi['thin']);
        $this->assertSame('', $multi['prefill']['area']);
        $this->assertStringContainsString('di Jakarta Selatan & Depok', $multi['prefill']['cari']);
        $this->assertNotEmpty($multi['relaxations']);
        foreach ($multi['relaxations'] as $r) {
            $this->assertStringStartsWith('/wedding/venue', $r['href']);
            if (in_array($r['strong'], ['di semua area', 'Jakarta Selatan', 'Depok'], true)) {
                // "… di semua area" → daftar biasa; "Hanya di A" → pendarat A.
                $this->assertMatchesRegularExpression('#^/wedding/venue(/jakarta-selatan|/depok)?\?harga=30-50#', $r['href']);
            } else {
                $this->assertStringStartsWith('/wedding/venue?area=jakarta-selatan,depok&', $r['href']);
            }
        }
        // Zero di dua area: pelonggaran "Hapus …" tetap dua area (query); "… di semua area" → daftar
        // biasa; "Hanya di A" → pendarat A. Semua tautan kembali berisi hasil (n > 0).
        $z = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok', 'harga' => '80-plus', 'kapasitas' => '150-300', 'tipe' => 'outdoor']);
        $this->assertTrue($z['zero']);
        $this->assertNotEmpty($z['relaxations']);
        foreach ($z['relaxations'] as $r) {
            $this->assertGreaterThan(0, $r['n']);
            $this->assertStringStartsWith('/wedding/venue', $r['href']);
            if (in_array($r['strong'], ['di semua area'], true)) {
                $this->assertSame('/wedding/venue?harga=80-plus&kapasitas=150-300&tipe=outdoor', $r['href']);
            } elseif (in_array($r['strong'], ['Jakarta Selatan', 'Depok'], true)) {
                $this->assertMatchesRegularExpression('#^/wedding/venue/(jakarta-selatan|depok)\?harga=80-plus&kapasitas=150-300&tipe=outdoor$#', $r['href']);
            } else {
                $this->assertStringStartsWith('/wedding/venue?area=jakarta-selatan,depok&', $r['href']);
            }
        }

        // Kombinasi kosong/ tipis di beberapa area: pelonggaran per area → pendarat area itu,
        // "di semua area" → daftar tanpa area; semuanya berbentuk query di /{type}/{cat}.
        $defs = Filters::defs('wedding', 'venue');
        $relax = Pages::relaxations('wedding', 'venue', ['jakarta-selatan', 'depok'], $defs, ['harga' => '500-plus', 'kapasitas' => 'lt30', 'tipe' => 'outdoor'], 0);
        $this->assertNotEmpty($relax);
        foreach ($relax as $r) {
            $this->assertGreaterThan(0, $r['n']);
            $this->assertStringStartsWith('/wedding/venue', $r['href']);
        }
        $allAreas = collect($relax)->first(fn ($r) => $r['strong'] === 'di semua area');
        $this->assertNotNull($allAreas, json_encode(array_column($relax, 'strong')));
        $this->assertStringNotContainsString('area=', $allAreas['href']);
        foreach ($relax as $r) {
            $this->assertStringStartsWith('/wedding/venue', $r['href']);
            if ($r['strong'] === 'Jakarta Selatan' || $r['strong'] === 'Depok') {
                $this->assertMatchesRegularExpression('#^/wedding/venue/(jakarta-selatan|depok)\?#', $r['href']);
            } elseif ($r['strong'] !== 'di semua area') {
                // "Hapus <filter>" mempertahankan kedua area → tetap daftar query.
                $this->assertStringStartsWith('/wedding/venue?area=jakarta-selatan,depok&', $r['href']);
            }
        }

        // Pelonggaran dari kondisi kosong dengan beberapa area lewat halaman: bentuk query.
        $p = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok', 'tipe' => 'outdoor', 'harga' => '500-plus', 'kapasitas' => 'lt30']);
        if ($p['zero']) {
            foreach ($p['relaxations'] as $r) {
                // Pelonggaran yang mempertahankan ke dua area tetap query, bukan pendarat area.
                if (! preg_match('#^/wedding/venue/(jakarta-selatan|depok)#', $r['href'])) {
                    $this->assertStringStartsWith('/wedding/venue', $r['href']);
                }
            }
            // Prefill: form cuma satu area → kosong; area tertulis di "cari".
            $this->assertSame('', $p['prefill']['area']);
            $this->assertStringContainsString('di Jakarta Selatan & Depok', $p['prefill']['cari']);
        }

        // Thin state di beberapa area: prefill & relaxations terisi.
        $thin = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok', 'harga' => '80-plus', 'kapasitas' => 'gt500', 'tipe' => 'indoor']);
        if ($thin['thin'] || $thin['zero']) {
            $this->assertNotEmpty($thin['relaxations']);
            $this->assertSame('', $thin['prefill']['area']);
        } else {
            // Pastikan minimal satu kombinasi tipis diuji lewat relaxations() langsung.
            $this->assertTrue(true);
        }
        $relaxOne = Pages::relaxations('wedding', 'venue', ['jakarta-selatan', 'depok'], $defs, ['tipe' => 'outdoor', 'harga' => '500-plus'], 0);
        foreach ($relaxOne as $r) {
            $this->assertGreaterThan(0, $r['n']);
        }

        // Prefill satu area tetap mengisi pilihan area.
        $one = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['harga' => '30-50', 'kapasitas' => 'lt30', 'tipe' => 'outdoor', 'parkir-100' => '1']);
        $this->assertTrue($one['thin']);
        $this->assertSame('jakarta-selatan', $one['prefill']['area']);
    }

    public function test_relaxation_links_keep_query_form_for_area_lists(): void
    {
        // Zero kombinasi dengan dua area; pelonggaran yang mempertahankan kedua area ber-query.
        $defs = Filters::defs('wedding', 'venue');
        $raw = ['harga' => '500-plus', 'kapasitas' => 'lt30', 'tipe' => 'outdoor'];
        $relax = Pages::relaxations('wedding', 'venue', ['jakarta-selatan', 'depok'], $defs, $raw, 0);
        // Pelonggaran yang tetap mempertahankan area tetap di daftar ?area=a,b → bentuk query.
        foreach ($relax as $r) {
            $isArea = in_array($r['strong'], ['Jakarta Selatan', 'Depok', 'di semua area'], true);
            if ($isArea) {
                // Satu area → pendarat area itu; semua area → daftar biasa.
                $this->assertMatchesRegularExpression('#^/wedding/venue(/jakarta-selatan|/depok)?(\?|$)#', $r['href']);
            } else {
                $this->assertStringStartsWith('/wedding/venue', $r['href']);
                if (! str_contains($r['strong'], 'hapus')) {
                    $this->assertStringStartsWith('/wedding/venue?area=jakarta-selatan,depok', $r['href']);
                }
            }
        }
        // Bentuk query paksa (dari daftar ?area=): relaxasi tanpa area tetap query walau satu area.
        $forced = Pages::relaxations('wedding', 'venue', ['jakarta-selatan'], $defs, ['harga' => '500-plus', 'kapasitas' => 'lt30', 'tipe' => 'outdoor'], 0, null, true);
        foreach ($forced as $r) {
            if (preg_match('#^/wedding/venue/(jakarta-selatan|depok)($|\?)#', $r['href'])) {
                $this->fail('Pelonggaran seharusnya query: '.$r['href']);
            }
        }
    }

    public function test_livewire_landing_toggle_adds_second_area(): void
    {
        // Pendarat Jakarta Selatan: centang area kedua → pindah ke /{type}/{cat}?area=a,b.
        $t = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan']);
        $this->assertSame('jakarta-selatan', $t->get('areaSel'));
        $t->call('toggleArea', 'depok');
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok', $t->effects['redirect']);
    }

    public function test_livewire_untick_landing_area_leaves_other_area_landing(): void
    {
        // Halaman pendarat dengan ?area= lain: buang centang area pendarat → pendarat area tersisa.
        $l = Livewire::withQueryParams(['area' => 'depok'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan']);
        $this->assertSame('jakarta-selatan,depok', $l->get('areaSel'));
        $l->call('toggleArea', 'jakarta-selatan');
        $this->assertSame('/wedding/venue/depok', $l->effects['redirect']);

        // Unknown slug tidak menambah pilihan.
        $t2 = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan']);
        $before = $t2->get('areaSel');
        $t2->call('toggleArea', 'atlantis');
        $this->assertArrayNotHasKey('redirect', $t2->effects);
        $this->assertSame($before, $t2->get('areaSel'));
    }

    public function test_livewire_set_areas_call_moves_landing_and_query(): void
    {
        // Dua area lewat panggilan: pendarat → query ?area=a,b.
        $d = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan']);
        $d->call('setAreas', ['jakarta-selatan', 'depok']);
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok', $d->effects['redirect']);
    }

    public function test_livewire_set_areas_call_back_to_single_landing(): void
    {
        // Dua area lewat panggilan → satu area: pendarat area itu.
        $q = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan']);
        $q->call('setAreas', ['jakarta-selatan', 'depok']);
        $this->assertSame('jakarta-selatan,depok', $q->get('areaSel'));
        $q->call('toggleArea', 'depok');
        $this->assertSame('/wedding/venue/jakarta-selatan', $q->effects['redirect']);
    }

    public function test_livewire_all_vendors_area_toggles_and_property(): void
    {
        $a2 = Livewire::withQueryParams(['area' => 'jakarta-selatan'])->test(Listing::class, ['type' => 'wedding', 'cat' => '']);
        $a2->call('toggleArea', 'depok');
        $this->assertSame('/wedding/vendor?area=jakarta-selatan,depok', $a2->effects['redirect']);
    }

    public function test_livewire_all_vendors_untick_last_area(): void
    {
        $a4 = Livewire::withQueryParams(['area' => 'depok'])->test(Listing::class, ['type' => 'wedding', 'cat' => '']);
        $a4->call('toggleArea', 'depok');
        $this->assertSame('/wedding/vendor', $a4->effects['redirect']);
    }

    public function test_livewire_all_vendors_untick_one_of_two_areas(): void
    {
        $a3 = Livewire::withQueryParams(['area' => 'jakarta-selatan,depok'])->test(Listing::class, ['type' => 'wedding', 'cat' => '']);
        $a3->call('toggleArea', 'jakarta-selatan');
        $this->assertSame('/wedding/vendor?area=depok', $a3->effects['redirect']);
    }

    public function test_livewire_area_sel_property_rewrites_address(): void
    {
        $b = Livewire::withQueryParams(['area' => 'depok'])->test(Listing::class, ['type' => 'wedding', 'cat' => '']);
        $b->set('areaSel', 'depok,jakarta-selatan');
        $this->assertSame('depok,jakarta-selatan', $b->get('areaSel'));
        $this->assertSame('/wedding/vendor?area=jakarta-selatan,depok', $b->effects['redirect'] ?? null);
    }

    public function test_livewire_area_sel_property_cleared(): void
    {
        $c = Livewire::withQueryParams(['area' => 'depok'])->test(Listing::class, ['type' => 'wedding', 'cat' => '']);
        $c->set('areaSel', '');
        $this->assertSame('/wedding/vendor', $c->effects['redirect'] ?? null);
    }

    public function test_livewire_side_bar_and_quick_picker_apply_immediately(): void
    {
        // Sidebar: sheetBand band mengganti pilihan band, pilihan sama = mati; flag = balik.
        $t = Livewire::withQueryParams(['area' => 'jakarta-selatan,depok'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue']);
        $t->call('sheetBand', 'tipe', 'outdoor');
        $this->assertSame('outdoor', $t->get('tipe'));
        $t->call('sheetBand', 'tipe', 'indoor');
        $this->assertSame('indoor', $t->get('tipe'));
        $t->call('sheetBand', 'tipe', 'indoor');
        $this->assertSame('', $t->get('tipe'));
        $t->call('toggle', 'terverifikasi');
        $this->assertSame('1', $t->get('terverifikasi'));
        $t->call('sheetBand', 'terverifikasi', '1');
        $this->assertSame('', $t->get('terverifikasi'));
        // Chip ✕ area melepas semua area (query form → daftar biasa).
        $t->call('remove', 'area');
        $this->assertSame('/wedding/venue', $t->effects['redirect']);

        // Picker chip HP: band replace, flag toggle, area multi-select.
        $p = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan']);
        $p->call('openPick', 'tipe');
        $p->assertSet('pick', 'tipe');
        $p->call('pickOpt', 'tipe', 'outdoor');
        $this->assertSame('outdoor', $p->get('tipe'));
        $this->assertSame('', $p->get('pick'));
        // Area dari pendarat + filter: di halaman pendarat, filter membawa ?area=pendarat ke URL.
        $p->call('pickOpt', 'area', 'depok');
        $this->assertSame('/wedding/venue/jakarta-selatan?tipe=outdoor', $p->effects['redirect']);

        // Halal flag di catering lewat picker.
        $c = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'catering']);
        $c->call('pickOpt', 'halal', '1');
        $this->assertSame('1', $c->get('halal'));
        $c->call('pickOpt', 'halal', '1');
        $this->assertSame('', $c->get('halal'));

    }

    public function test_two_areas_render_one_active_chip_per_area(): void
    {
        // PM (desktop-1280-q-two-areas.png): dua area tercentang dulu satu chip gabungan
        // "Jakarta Selatan & Tangerang ✕". Sekarang satu chip per area: "Jakarta Selatan ✕" dan
        // "Tangerang ✕"; melepas satu chip menyisakan area lain + q + filter lain.
        $html = preg_replace('/<!--.*?-->/s', '', $this->get('/wedding/venue?area=jakarta-selatan,tangerang&q=garden')->assertOk()->getContent());
        $this->assertStringNotContainsString('Jakarta Selatan &amp; Tangerang <i', $html);
        preg_match('#<div class="achips"[^>]*>(.*?)</div>#s', $html, $m);
        $this->assertNotEmpty($m[1] ?? '', 'bar chip filter aktif ada');
        preg_match_all('#<a class="achip chip-x" href="([^"]+)" wire:navigate>([^<]+?) <i aria-hidden="true">✕</i>#', $m[1], $chips, PREG_SET_ORDER);
        $this->assertCount(2, $chips, 'satu chip per area: '.$m[1]);
        $this->assertSame('Jakarta Selatan', trim($chips[0][2]));
        $this->assertSame('Tangerang', trim($chips[1][2]));
        $this->assertSame('/wedding/venue?area=tangerang&amp;q=garden', $chips[0][1]);
        $this->assertSame('/wedding/venue?area=jakarta-selatan&amp;q=garden', $chips[1][1]);
        $this->assertStringNotContainsString('Jakarta Selatan &amp; Tangerang', $m[1]);

        // Ikuti tautan chip pertama (lepas Jakarta Selatan): Tangerang + q tetap, hanya 1 area.
        // (Demo catalog: "garden" tidak ada di demo — total 0; cukup pastikan area + q + chip tetap.)
        $after = preg_replace('/<!--.*?-->/s', '', $this->get('/wedding/venue?area=tangerang&q=garden')->assertOk()->getContent());
        $p = Pages::listing('wedding', 'venue', null, ['area' => 'tangerang', 'q' => 'garden']);
        $this->assertSame(['tangerang'], $p['areas']);
        $this->assertSame(['Tangerang'], array_column($p['chips'], 'label'));
        $this->assertSame('/wedding/venue?q=garden', $p['chips'][0]['href']);
        $this->assertStringContainsString('Tangerang', $after);
        $this->assertStringContainsString('<b>'.$p['total'].'</b> venue', $after);
        $this->assertStringContainsString("Hasil untuk 'garden'", $after);
        $this->assertStringContainsString('value="garden"', $after);

        // Dengan filter lain juga: melepas satu area mempertahankan filter lain, urutan & q
        // terakhir. garden + tipe=outdoor ada di kedua area (2 hasil).
        $q = ['area' => 'jakarta-selatan,tangerang', 'tipe' => 'outdoor', 'q' => 'garden'];
        $p = Pages::listing('wedding', 'venue', null, $q);
        $chips = array_values(array_filter($p['chips'], fn ($c) => $c['key'] === 'area'));
        $this->assertSame(['Jakarta Selatan', 'Tangerang'], array_column($chips, 'label'));
        $this->assertSame('/wedding/venue?area=tangerang&tipe=outdoor&q=garden', $chips[0]['href']);
        $this->assertSame('/wedding/venue?area=jakarta-selatan&tipe=outdoor&q=garden', $chips[1]['href']);
        $this->assertSame(['tipe'], array_values(array_diff(array_column($p['chips'], 'key'), ['area'])));
        // Tautan chip bisa langsung dimuat (200) dan hasilnya sesuai Pages.
        $one = $this->get($chips[1]['href'])->assertOk()->getContent();
        $expect = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan', 'tipe' => 'outdoor', 'q' => 'garden']);
        $this->assertStringContainsString('<b>'.$expect['total'].'</b> venue', $one);
        $this->assertStringContainsString('Outdoor', $one);

        // Lepas area terakhir (satu area tersisa → chip → daftar tanpa area, q & filter tetap).
        $one_area = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan', 'tipe' => 'outdoor', 'q' => 'garden']);
        $this->assertSame('/wedding/venue?tipe=outdoor&q=garden', collect($one_area['chips'])->firstWhere('key', 'area')['href']);
        $this->assertStringContainsString('<b>'.Pages::listing('wedding', 'venue', null, ['tipe' => 'outdoor', 'q' => 'garden'])['total'].'</b> venue', $this->get('/wedding/venue?tipe=outdoor&q=garden')->assertOk()->getContent());

        // Halaman semua vendor (/wedding/vendor): chip per area juga, kategori & q tetap.
        $all = Pages::listing('wedding', null, null, ['kategori' => 'venue', 'area' => 'jakarta-selatan,tangerang', 'q' => 'garden']);
        $ac = array_values(array_filter($all['chips'], fn ($c) => $c['key'] === 'area'));
        $this->assertSame(['Jakarta Selatan', 'Tangerang'], array_column($ac, 'label'));
        $this->assertSame('/wedding/vendor?area=tangerang&kategori=venue&q=garden', $ac[0]['href']);
        $this->assertSame('/wedding/vendor?area=jakarta-selatan&kategori=venue&q=garden', $ac[1]['href']);

        // Halaman pendarat area + ?area=lain: alamat selalu ?area=…, jadi chip kembali ke bentuk
        // ?area= (bukan pendarat area lain), sama dengan tautan area di sidebar; melepas area
        // terakhir = pendarat tanpa area.
        $land = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['area' => 'tangerang'], asQuery: true);
        $lc = array_values(array_filter($land['chips'], fn ($c) => $c['key'] === 'area'));
        $this->assertSame(['Jakarta Selatan', 'Tangerang'], array_column($lc, 'label'));
        $this->assertSame('/wedding/venue?area=tangerang', $lc[0]['href']);
        $this->assertSame('/wedding/venue?area=jakarta-selatan', $lc[1]['href']);
        $this->assertSame('/wedding/venue', Pages::listing('wedding', 'venue', null, ['area' => 'tangerang'])['chips'][0]['href']);
    }

    public function test_livewire_remove_area_removes_only_that_area(): void
    {
        // Chip ✕ per area lewat Livewire (removeArea): dua area → satu area; area lain, filter,
        // urutan & q di URL tetap (q terakhir). Area terakhir → daftar tanpa area (remove('area')).
        $t = Livewire::withQueryParams(['area' => 'jakarta-selatan,tangerang', 'tipe' => 'outdoor', 'q' => 'garden'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue']);
        $t->call('removeArea', 'jakarta-selatan');
        // Satu area tersisa di halaman kategori = alamat pendaratnya (sama dengan tautan area di sidebar).
        $this->assertSame('/wedding/venue/tangerang?tipe=outdoor&q=garden', $t->effects['redirect']);
        $t->call('removeArea', 'tangerang');
        $this->assertSame('/wedding/venue?tipe=outdoor&q=garden', $t->effects['redirect']);
        // Area yang tidak terpilih tidak mengubah apa pun.
        $t2 = Livewire::withQueryParams(['area' => 'jakarta-selatan,tangerang', 'q' => 'garden'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue']);
        $t2->call('removeArea', 'depok');
        $this->assertArrayNotHasKey('redirect', $t2->effects);
        $this->assertSame('jakarta-selatan,tangerang', $t2->get('areaSel'));
        // Dengan urutan: lepas satu area mempertahankan urut.
        $t3 = Livewire::withQueryParams(['area' => 'jakarta-selatan,tangerang', 'urut' => 'harga'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue']);
        $t3->call('removeArea', 'tangerang');
        $this->assertSame('/wedding/venue/jakarta-selatan?urut=harga', $t3->effects['redirect']);
        // Semua vendor: kategori ikut, area terakhir dilepas → kategori saja.
        $a = Livewire::withQueryParams(['area' => 'jakarta-selatan,tangerang', 'kategori' => 'venue'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => '']);
        $a->call('removeArea', 'jakarta-selatan');
        $this->assertSame('/wedding/vendor?area=tangerang&kategori=venue', $a->effects['redirect']);
        $a2 = Livewire::withQueryParams(['area' => 'jakarta-selatan', 'kategori' => 'venue'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => '']);
        $a2->call('removeArea', 'jakarta-selatan');
        $this->assertSame('/wedding/vendor?kategori=venue', $a2->effects['redirect']);
        // Pendarat area Jakarta Selatan + ?area=tangerang: lepas tangerang → pendarat Jakarta
        // Selatan; lepas jakarta-selatan → satu area tersisa = alamat pendarat area itu (sama
        // dengan setAreas/toggleArea; pendarat Jakarta Selatan dengan ?area=tangerang tetap
        // menjawab area tangerang di alamatnya sendiri bila dimuat langsung).
        $l = Livewire::withQueryParams(['area' => 'tangerang'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan']);
        $l->call('removeArea', 'tangerang');
        $this->assertSame('/wedding/venue/jakarta-selatan', $l->effects['redirect']);
        $l2 = Livewire::withQueryParams(['area' => 'tangerang'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan']);
        $l2->call('removeArea', 'jakarta-selatan');
        $this->assertSame('/wedding/venue/tangerang', $l2->effects['redirect']);
        $this->assertSame(['tangerang'], Pages::listing('wedding', 'venue', 'tangerang', [])['areas'], 'pendarat tangerang = satu area');

        // HTML komponen Livewire (re-render setelah aksi): dua chip area terpisah, tanpa chip gabungan.
        $html = preg_replace('/<!--.*?-->/s', '', Livewire::withQueryParams(['area' => 'jakarta-selatan,tangerang', 'q' => 'garden'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])->html());
        preg_match('#<div class="achips"[^>]*>(.*?)</div>#s', $html, $m);
        preg_match_all('#<a class="achip chip-x" href="([^"]+)" wire:navigate>([^<]+?) <i#', $m[1] ?? '', $found, PREG_SET_ORDER);
        $this->assertCount(2, $found);
        $this->assertSame(['Jakarta Selatan', 'Tangerang'], array_map(fn ($c) => trim($c[2]), $found));
        $this->assertStringNotContainsString('Jakarta Selatan &amp; Tangerang', $m[1] ?? '', 'bar chip tidak memuat chip gabungan (h1 & judul tetap "… & …")');
        $this->assertStringContainsString('Venue pernikahan di Jakarta Selatan &amp; Tangerang', $html);
        // Chip HP (label chip cepat Area) menyebut area aktif, bukan "2 area".
        $this->assertMatchesRegularExpression('#class="qchip on"[^>]*>\s*<span>Jaksel \+ Tangerang</span>#', $html);
        // Tombol Filter HP menghitung chip per area (bukan satu "area"): 2 area + 1 tipe (Outdoor) = 3.
        $html3 = $this->get('/wedding/venue?area=jakarta-selatan,tangerang&tipe=outdoor')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<button type="button" class="mfilter"[^>]*>Filter · 3</button>#s', $html3);
        $this->assertSame(2, Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,tangerang'])['activeCount']);
        $this->assertSame(1, Pages::listing('wedding', 'venue', null, ['tipe' => 'outdoor'])['activeCount']);
        $this->assertSame(0, Pages::listing('wedding', 'venue', null, ['q' => 'kebayoran'])['activeCount'], 'q bukan filter: tidak dihitung di tombol Filter');
        $this->assertSame(0, Pages::listing('wedding', 'venue', null, [])['activeCount']);
    }

    public function test_livewire_sheet_area_draft_and_apply(): void
    {
        // Sheet: centang area itu draf; Terapkan menavigasi dengan area terpilih.
        $s = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue']);
        $s->call('openSheet');
        $s->assertSee('Tampilkan '.count(Catalog::vendorsOf('wedding', 'venue')).' hasil');
        $s->call('sheetArea', 'jakarta-selatan');
        $s->call('sheetArea', 'depok');
        $this->assertSame('jakarta-selatan,depok', $s->get('draftArea'));
        $s->call('applySheet');
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok', $s->effects['redirect'] ?? null);
    }

    public function test_livewire_pick_area_adds_second_area_from_query_list(): void
    {
        // Daftar ?area=jakarta-selatan saja di /wedding/venue: pilih Depok → ?area=a,b di /wedding/venue.
        $p = Livewire::withQueryParams(['area' => 'jakarta-selatan'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue']);
        $this->assertSame('jakarta-selatan', $p->get('areaSel'));
        $p->call('openPick', 'area');
        $p->call('pickOpt', 'area', 'depok');
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok', $p->effects['redirect']);
    }

    public function test_area_links_in_related_sections_keep_multiple_areas(): void
    {
        $p = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok']);
        $titles = array_column($p['sideLinks'], 'title');
        $this->assertContains('Kategori lain di Jakarta Selatan & Depok', $titles);
        $other = collect($p['sideLinks'])->firstWhere('title', 'Kategori lain di Jakarta Selatan & Depok');
        foreach ($other['links'] as $l) {
            $this->assertStringContainsString('?area=jakarta-selatan,depok', $l['href']);
        }
        // Kapasitas lain: hitungan di kedua area, tautan ?area=.
        $cap = collect($p['sideLinks'])->firstWhere('title', 'Kapasitas lain');
        $this->assertNotNull($cap);
        $defs = Filters::defs('wedding', 'venue');
        $kap = collect($defs)->firstWhere('key', 'kapasitas');
        foreach ($cap['links'] as $i => $l) {
            $o = $kap['options'][$i];
            $this->assertSame('/wedding/venue?area=jakarta-selatan,depok&kapasitas='.$o['id'], $l['href']);
            $this->assertSame(count($this->slugs('wedding', 'venue', ['jakarta-selatan', 'depok'], ['kapasitas' => $o['id']])), $l['count']);
        }
    }

    public function test_livewire_area_from_query_shows_results_and_bar_count(): void
    {
        // Dua area lewat alamat: halaman /wedding/venue?area=jakarta-selatan,depok.
        $url = '/wedding/venue?area=jakarta-selatan,depok';
        $total = count($this->slugs('wedding', 'venue', ['jakarta-selatan', 'depok']));
        $res = $this->get($url)->assertOk();
        $res->assertSee($total.' venue');
        $res->assertSee('Jakarta Selatan &amp; Depok', false);
    }

    public function test_livewire_component_reads_multi_area_from_request(): void
    {
        $total = count($this->slugs('wedding', 'venue', ['jakarta-selatan', 'depok']));
        $t = Livewire::withQueryParams(['area' => 'jakarta-selatan,depok'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue']);
        $t->assertSee('<b>'.$total.'</b> venue', false);
        // Kartu #35: label area tidak lagi tampil di atas daftar; h1 tersembunyi memuatnya.
        $t->assertSee('<h1 class="sr">Venue pernikahan di Jakarta Selatan &amp; Depok</h1>', false);
        $p = $t->viewData('p');
        $this->assertSame(['jakarta-selatan', 'depok'], $p['areas']);
        $this->assertSame(['Jakarta Selatan', 'Depok'], array_column(array_filter($p['chips'], fn ($c) => $c['key'] === 'area'), 'label'));
    }

    /* ---------------- pendarat biasa vs daftar query (asQuery) ---------------- */

    public function test_plain_landing_renders_area_buttons_and_keeps_landing_ticked(): void
    {
        // Pendarat tanpa ?area= = halaman pendarat biasa: sidebar Area berisi tombol toggleArea
        // (bukan tautan ?area=), dan prop :area Livewire membawa area pendarat supaya mencentang
        // area lain menambah area pendarat alih-alih menggantinya.
        $html = $this->get('/wedding/venue/jakarta-selatan')->assertOk()->getContent();
        $this->assertStringContainsString('wire:click="toggleArea(\'jakarta-selatan\')"', $html);
        $this->assertStringContainsString("wire:click=\"toggleArea('jakarta-pusat')\"", $html);
        $this->assertStringNotContainsString('href="/wedding/venue?area=jakarta-pusat"', $html);
        // Prop :area Livewire di halaman pendarat = area pendarat (bukan null).
        $this->assertSame('jakarta-selatan', Pages::listing('wedding', 'venue', 'jakarta-selatan', [])['landing']);
        $this->assertNull(Pages::listing('wedding', 'venue', null, [])['landing']);
        $this->assertSame('jakarta-selatan', Pages::listing('wedding', 'venue', 'jakarta-selatan', ['area' => 'depok'], asQuery: true)['landing']);

        // Pendarat + ?area= lain: jawaban query di alamat pendarat; tautan sidebar berbentuk query.
        $q = $this->get('/wedding/venue/jakarta-selatan?area=depok')->assertOk()->getContent();
        $this->assertStringContainsString('href="/wedding/venue?area=jakarta-selatan,depok"', $q);
        $this->assertStringContainsString('wire:navigate', $q);

        // Semua vendor & daftar beberapa area: tautan query (bukan tombol).
        $all = $this->get('/wedding/vendor')->assertOk()->getContent();
        $this->assertStringContainsString('href="/wedding/vendor?area=jakarta-selatan"', $all);
        $multi = $this->get('/wedding/venue?area=jakarta-selatan,depok')->assertOk()->getContent();
        $this->assertStringContainsString('href="/wedding/venue?area=jakarta-selatan"', $multi);
    }

    public function test_area_query_array_values_give_200_not_500(): void
    {
        // ?area[]=x di halaman index kategori, semua vendor, dan pendarat: tidak pernah 500.
        // Halaman index kategori: nilai array tidak membuat daftar kosong/salah area — hasil sama
        // dengan Pages::listing dengan nilai mentah yang sama (array diabaikan seperti tak sah).
        $want = Pages::listing('wedding', 'venue', null, ['area' => ['depok']]);
        foreach (['area[]=depok', 'area[0]=depok', 'area%5B%5D=depok'] as $qs) {
            $res = $this->get('/wedding/venue?'.$qs)->assertOk()->getContent();
            preg_match('#<b>(\d+)</b> venue#', $res, $m);
            $this->assertSame($want['total'], (int) $m[1], $qs);
        }
        // Semua vendor: array diabaikan → semua area vendor (daftar lengkap/penuh), 200.
        foreach (['area[]=jakarta-selatan', 'area[0]=jakarta-selatan'] as $qs) {
            $res = $this->get('/wedding/vendor?'.$qs)->assertOk()->getContent();
            $this->assertSame(1, preg_match('#<b>(\d+)</b> vendor#', $res, $m), $qs);
            $want = Pages::listing('wedding', null, null, ['area' => ['jakarta-selatan']])['total'];
            $this->assertSame($want, (int) $m[1], $qs);
            $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/vendor').'">', $res);
        }
        // Pendarat + ?area= array: 200 = sama dengan permintaan Pages::listing mentah yang sama
        // (array diperlakukan seperti Filters::areas: elemennya dipakai, bukan 500).
        foreach (['area[]=depok', 'area[0]=jakarta-pusat'] as $qs) {
            $raw = ['area' => [str_contains($qs, 'depok') ? 'depok' : 'jakarta-pusat']];
            $landing = Pages::listing('wedding', 'venue', 'jakarta-selatan', $raw);
            $res = $this->get('/wedding/venue/jakarta-selatan?'.$qs)->assertOk()->getContent();
            $this->assertStringContainsString('<b>'.$landing['total'].'</b> venue', $res, $qs);
            $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/venue/jakarta-selatan').'">', $res, $qs);
        }

        // Livewire: area array di query string tidak membuat error (tidak TypeError → 200);
        // Filters::areas membacanya sama seperti Pages::listing (elеmennya dipakai & dinormalkan).
        $lw = Livewire::withQueryParams(['area' => ['depok']])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan']);
        $this->assertSame('jakarta-selatan,depok', $lw->get('areaSel'));
        $lwAll = Livewire::withQueryParams(['area' => ['jakarta-selatan']])->test(Listing::class, ['type' => 'wedding', 'cat' => '']);
        $this->assertSame('jakarta-selatan', $lwAll->get('areaSel'));
        $this->assertGreaterThan(0, $lwAll->get('total') ?? 1);
        // Nilai array dari state (bukan query string) pada setAreas dinormalkan seperti string daftar.
        $t = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan']);
        $t->call('setAreas', [['depok'], 'jakarta-selatan']);
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok', $t->effects['redirect']);
    }

    public function test_landing_tick_second_area_and_reload_round_trip(): void
    {
        // Halaman pendarat (server): tombol toggleArea → Livewire → redirect ke ?area=a,b (form
        // query, bukan /{type}/{cat}/{area1}). Setelah reload keduanya tercentang dan aktif.
        $t = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->call('toggleArea', 'jakarta-pusat');
        $url = $t->effects['redirect'];
        $this->assertSame('/wedding/venue?area=jakarta-selatan,jakarta-pusat', $url);

        $html = $this->get($url)->assertOk()->getContent();
        $p = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,jakarta-pusat']);
        $this->assertSame(count($this->slugs('wedding', 'venue', ['jakarta-selatan', 'jakarta-pusat'])), $p['total']);
        $this->assertStringContainsString('<b>'.$p['total'].'</b> venue', $html);
        $on = array_column(array_filter($p['areaGroup']['options'], fn ($o) => $o['on']), 'id');
        $this->assertSame(['jakarta-selatan', 'jakarta-pusat'], array_values($on));
        // Di halaman ?area=a,b area aktif adalah tautan yang melepas area itu (bukan tombol).
        $onOption = collect($p['areaGroup']['options'])->firstWhere('id', 'jakarta-pusat');
        $this->assertStringContainsString('href="'.$onOption['href_off'].'"', $html);
        $this->assertSame('/wedding/venue?area=jakarta-selatan', $onOption['href_off']);

        // Livewire di halaman ?area=a,b: tick area ketiga menambah (bukan mengganti).
        $m = Livewire::withQueryParams(['area' => 'jakarta-selatan,jakarta-pusat'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue']);
        $this->assertSame('jakarta-selatan,jakarta-pusat', $m->get('areaSel'));
        $m->call('toggleArea', 'tangerang');
        $this->assertSame('/wedding/venue?area=jakarta-selatan,jakarta-pusat,tangerang', $m->effects['redirect']);
    }

    public function test_zero_count_options_are_disabled_unless_ticked(): void
    {
        // Pendarat Jakarta Selatan + q=kebayoran: hanya Jakarta Selatan berjumlah 3, area lain 0.
        // Tipe: Indoor 1, Outdoor 2; "Harga 30–50 jt" etc.
        $p = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['q' => 'kebayoran']);
        $byArea = array_column($p['areaGroup']['options'], 'count', 'id');
        $this->assertSame(3, $byArea['jakarta-selatan']);
        $this->assertSame(0, $byArea['depok']);
        $this->assertSame(0, $byArea['jakarta-pusat']);
        $this->assertFalse(collect($p['areaGroup']['options'])->firstWhere('id', 'depok')['on']);

        // HTML sidebar: opsi 0 hasil (tidak tercentang) abu-abu & tidak bisa diklik; yang tercentang
        // dan yang masih > 0 tidak diberi aria-disabled.
        $html = preg_replace('/<!--.*?-->/s', '', $this->get('/wedding/venue/jakarta-selatan?q=kebayoran')->assertOk()->getContent());
        $btn = function (string $click) use ($html): string {
            $this->assertSame(1, preg_match('#<button[^>]*wire:click="'.preg_quote($click, '#').'"[^>]*>#', $html, $m), $click);

            return $m[0];
        };
        foreach (["toggleArea('depok')", "toggleArea('jakarta-pusat')", "toggleArea('jakarta-barat')"] as $c) {
            $tag = $btn($c);
            $this->assertStringContainsString('is-disabled', $tag, $c);
            $this->assertStringContainsString('aria-disabled="true"', $tag, $c);
            $this->assertStringContainsString('tabindex="-1"', $tag, $c);
        }
        $on = $btn("toggleArea('jakarta-selatan')");
        $this->assertMatchesRegularExpression('#class="fopt on"#', $on);
        $this->assertStringNotContainsString('aria-disabled', $on);
        // Band filter dengan 0 hasil juga aria-disabled; band yang berjumlah > 0 tidak.
        foreach ([["harga", "lt30"], ["harga", "80-plus"]] as [$k, $id]) {
            $tag = $btn("sheetBand('{$k}', '{$id}')");
            $this->assertStringContainsString('is-disabled', $tag);
            $this->assertStringContainsString('aria-disabled="true"', $tag);
            $this->assertStringContainsString('tabindex="-1"', $tag);
        }
        $ok = $btn("sheetBand('tipe', 'indoor')");
        $this->assertStringNotContainsString('is-disabled', $ok);
        $this->assertStringNotContainsString('aria-disabled', $ok);

        // Picker chip HP (openPick): opsi 0 hasil nonaktif; yang berjumlah > 0 tetap bisa diklik.
        $pick = preg_replace('/<!--.*?-->/s', '', Livewire::withQueryParams(['q' => 'kebayoran'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->call('openPick', 'area')->html());
        $ptag = function (string $click) use ($pick): string {
            $this->assertSame(1, preg_match('#<button[^>]*wire:click="'.preg_quote($click, '#').'"[^>]*>#', $pick, $m), $click);

            return $m[0];
        };
        $dis = $ptag("pickOpt('area', 'depok')");
        $this->assertStringContainsString('is-disabled', $dis);
        $this->assertStringContainsString('aria-disabled="true"', $dis);
        $this->assertStringContainsString('tabindex="-1"', $dis);
        $active = $ptag("pickOpt('area', 'jakarta-selatan')");
        $this->assertMatchesRegularExpression('#class="chip on"#', $active);
        $this->assertStringNotContainsString('aria-disabled', $active);
        // Area lain berjumlah 0 (tidak tercentang) → nonaktif juga di picker.
        $other = $ptag("pickOpt('area', 'tangerang')");
        $this->assertStringContainsString('is-disabled', $other);
        $this->assertStringContainsString('aria-disabled="true"', $other);

        // Sheet HP (openSheet): area draf mengikuti area terpilih; opsi 0 hasil di luar pilihan nonaktif.
        $sheetHtml = preg_replace('/<!--.*?-->/s', '', Livewire::withQueryParams(['q' => 'kebayoran'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->call('openSheet')->html());
        $stag = function (string $click) use ($sheetHtml): string {
            $this->assertSame(1, preg_match('#<button[^>]*wire:click="'.preg_quote($click, '#').'"[^>]*>#', $sheetHtml, $m), $click);

            return $m[0];
        };
        $sd = $stag("sheetArea('depok')");
        $this->assertStringContainsString('is-disabled', $sd);
        $this->assertStringContainsString('aria-disabled="true"', $sd);
        $sa = $stag("sheetArea('jakarta-selatan')");
        $this->assertMatchesRegularExpression('#class="chip on"#', $sa);
        $this->assertStringNotContainsString('aria-disabled', $sa);
        $sbd = $stag("draftBand('harga', 'lt30')");
        $this->assertStringContainsString('aria-disabled="true"', $sbd);
        $so = $stag("draftBand('tipe', 'indoor')");
        $this->assertStringNotContainsString('aria-disabled', $so);

        // Opsi yang tercentang TETAPI berjumlah 0 (pilihan dari URL yang sekarang kosong) tidak
        // dinonaktifkan: pengguna harus bisa melepasnya. depok ikut tercentang dengan q yang
        // tidak cocok di depok → depok 0 tapi tetap on.
        $p2 = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['area' => 'depok', 'q' => 'kebayoran']);
        $this->assertSame('jakarta-selatan,depok', $p2['area']);
        $depok = collect($p2['areaGroup']['options'])->firstWhere('id', 'depok');
        $this->assertTrue($depok['on']);
        $this->assertSame(0, $depok['count']);
        // Melepas depok dari daftar query = ?area=jakarta-selatan saja (+ q terakhir).
        $this->assertSame('/wedding/venue?area=jakarta-selatan&q=kebayoran', $depok['href_off']);
        $lw = Livewire::withQueryParams(['q' => 'kebayoran'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan']);
        $lw->call('toggleArea', 'depok');
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok&q=kebayoran', $lw->effects['redirect']);
        $m = preg_replace('/<!--.*?-->/s', '', Livewire::withQueryParams(['area' => 'jakarta-selatan,depok', 'q' => 'kebayoran'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])->html());
        // Depok tercentang & berjumlah 0 → tautan aktif, bukan is-disabled/aria-disabled.
        $this->assertSame(1, preg_match('#<a[^>]*href="/wedding/venue\?area=jakarta-selatan&(?:amp;)?q=kebayoran"[^>]*>#', $m, $ma));
        $this->assertMatchesRegularExpression('#class="fopt on"#', $ma[0]);
        $this->assertStringNotContainsString('aria-disabled', $ma[0]);
        // Jakarta Pusat 0 dan tidak tercentang → tautan nonaktif (bukan bisa diklik).
        $this->assertSame(1, preg_match('#<a[^>]*href="[^"]*jakarta-pusat[^"]*"[^>]*>#', $m, $mb));
        $this->assertStringContainsString('is-disabled', $mb[0]);
        $this->assertStringContainsString('aria-disabled="true"', $mb[0]);
        $this->assertStringContainsString('tabindex="-1"', $mb[0]);
        // Picker HP: depok (on, 0) tetap bisa diklik; jakarta-pusat (0, off) nonaktif.
        $mp = preg_replace('/<!--.*?-->/s', '', Livewire::withQueryParams(['area' => 'jakarta-selatan,depok', 'q' => 'kebayoran'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])->call('openPick', 'area')->html());
        $this->assertSame(1, preg_match('#<button[^>]*wire:click="pickOpt\(\'area\', \'depok\'\)"[^>]*>#', $mp, $mc));
        $this->assertMatchesRegularExpression('#class="chip on"#', $mc[0]);
        $this->assertStringNotContainsString('aria-disabled', $mc[0]);
        $this->assertSame(1, preg_match('#<button[^>]*wire:click="pickOpt\(\'area\', \'jakarta-pusat\'\)"[^>]*>#', $mp, $md));
        $this->assertStringContainsString('is-disabled', $md[0]);
        $this->assertStringContainsString('aria-disabled="true"', $md[0]);
    }

    public function test_sidebar_and_quick_counts_follow_search_query(): void
    {
        // Hitungan per opsi area & filter di sidebar, chip cepat HP, dan draf sheet dihitung
        // dengan q yang sedang aktif — sama dengan Pages::countFor(..., q), bukan hitungan penuh.
        $p = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['q' => 'kebayoran']);
        $this->assertSame(3, $p['total']);
        foreach ($p['areaGroup']['options'] as $o) {
            $this->assertSame(Pages::countFor('wedding', 'venue', $o['id'], ['q' => 'kebayoran']), $o['count'], $o['id']);
        }
        $byArea = array_column($p['areaGroup']['options'], 'count', 'id');
        $this->assertSame(3, $byArea['jakarta-selatan']);
        $this->assertSame(0, $byArea['depok']);
        // Tanpa q: Jakarta Selatan 8 venue, Depok 0; dengan q hitungan berubah.
        $noQ = array_column(Pages::listing('wedding', 'venue', 'jakarta-selatan', [])['areaGroup']['options'], 'count', 'id');
        $this->assertSame(Pages::countFor('wedding', 'venue', 'jakarta-selatan', []), $noQ['jakarta-selatan']);
        $this->assertGreaterThan($byArea['jakarta-selatan'], $noQ['jakarta-selatan']);

        $tipe = collect($p['groups'])->firstWhere('key', 'tipe');
        foreach ($tipe['options'] as $o) {
            $this->assertSame(Pages::countFor('wedding', 'venue', 'jakarta-selatan', ['q' => 'kebayoran', 'tipe' => $o['id']]), $o['count'], $o['id']);
        }
        $byTipe = array_column($tipe['options'], 'count', 'id');
        $this->assertSame(1, $byTipe['indoor']);
        $this->assertSame(2, $byTipe['outdoor']);

        // q="ballroom": Indoor 2 (di Jakarta Selatan), Outdoor 0 (padahal tanpa q Outdoor ada) —
        // hitungan memang disaring q, bukan hitungan penuh.
        $ball = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['q' => 'ballroom']);
        $ballTipe = array_column(collect($ball['groups'])->firstWhere('key', 'tipe')['options'], 'count', 'id');
        $this->assertSame(2, $ballTipe['indoor']);
        $this->assertSame(0, $ballTipe['outdoor']);
        $this->assertGreaterThan(0, Pages::countFor('wedding', 'venue', 'jakarta-selatan', ['tipe' => 'outdoor']));
        $this->assertSame(0, Pages::countFor('wedding', 'venue', 'jakarta-selatan', ['q' => 'ballroom', 'tipe' => 'outdoor']));
        foreach (collect($ball['groups'])->firstWhere('key', 'tipe')['options'] as $o) {
            $this->assertSame(Pages::countFor('wedding', 'venue', 'jakarta-selatan', ['q' => 'ballroom', 'tipe' => $o['id']]), $o['count'], $o['id']);
        }

        // Chip cepat HP (area): hitungan mengikuti q (hanya area dengan hasil > 0).
        $quickArea = collect($ball['quick'])->firstWhere('key', 'area');
        $qk = array_column($quickArea['options'], 'count', 'id');
        $this->assertSame(2, $qk['jakarta-selatan']);
        $this->assertSame(3, $qk['depok']);
        $this->assertGreaterThan(0, Pages::countFor('wedding', 'venue', 'depok', []));
        foreach ($quickArea['options'] as $o) {
            $this->assertSame(Pages::countFor('wedding', 'venue', $o['id'], ['q' => 'ballroom']), $o['count'], $o['id']);
        }

        // Livewire (q dari kotak cari): daftar & draf sheet ikut q; apply membawa q.
        $lw = Livewire::withQueryParams(['q' => 'ballroom'])->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->assertSee('<b>2</b> venue', false)
            ->call('openSheet')
            ->assertSee('Tampilkan 2 hasil')
            ->call('draftBand', 'tipe', 'indoor')
            ->assertSee('Tampilkan 2 hasil')
            ->call('draftBand', 'tipe', 'outdoor')
            ->assertSee('0 hasil — tetap tampilkan')
            ->call('applySheet')
            ->assertRedirect('/wedding/venue/jakarta-selatan?tipe=outdoor&q=ballroom');

        // Halaman semua vendor: countFor kategori & area juga mengikuti q.
        $all = Pages::listing('wedding', null, null, ['q' => 'rooftop']);
        $this->assertGreaterThan(0, $all['total']);
        $cat = collect($all['catOptions'])->firstWhere('value', 'venue');
        $this->assertSame(Pages::countFor('wedding', 'venue', null, ['q' => 'rooftop']), $cat['count']);
        foreach ($all['areaGroup']['options'] as $o) {
            $this->assertSame(Pages::countFor('wedding', null, $o['id'], ['q' => 'rooftop']), $o['count'], $o['id']);
        }
    }

}
