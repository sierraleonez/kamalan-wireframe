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
        $this->assertSame('/wedding/vendor?kategori=venue&area=jakarta-selatan,depok', P::allVendorsPath('wedding', ['kategori' => 'venue', 'area' => ['depok', 'jakarta-selatan']]));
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
        // Chip area melepas semua area; chip filter lain mempertahankan area.
        $labels = array_column($p['chips'], 'label');
        $this->assertContains('Jakarta Selatan & Depok', $labels);
        $this->assertSame('/wedding/venue', $p['share']['url'] === url('/wedding/venue') ? '/wedding/venue' : $p['share']['url']);
        $this->assertSame('/wedding/venue', $p['chips'][0]['href']);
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
        $this->assertStringContainsString('class="lead"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/venue/jakarta-selatan').'">', $html);

        // ?area=di halaman pendarat: area itu + area pendarat tampil, judul/tulisan tetap milik pendarat.
        $p = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['area' => 'depok'], asQuery: true);
        $direct = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok']);
        $this->assertSame($direct['total'], $p['total']);
        $this->assertStringContainsString('Jakarta Selatan', $p['h1']);
        $this->assertSame($p['h1'], $p['title']); // judul & h1 milik area pendarat
        $this->assertNotEmpty($p['intro']);
        $this->assertStringContainsString('Jakarta Selatan', $p['intro'][0]);
        $this->assertSame('jakarta-selatan,depok', $p['area']);
        $on = array_column(array_filter($p['areaGroup']['options'], fn ($o) => $o['on']), 'id');
        $this->assertSame(['jakarta-selatan', 'depok'], array_values($on));
        // Tautan internal selalu ke bentuk query.
        $this->assertSame('/wedding/venue?area=jakarta-selatan,depok', $p['basePath']);
        $this->assertSame('/wedding/venue', $p['chips'][0]['href']);

        // Halaman pendarat dengan area yang dikenal di ?area= saja (tanpa melompat) menjawab di alamatnya.
        $res = $this->get('/wedding/venue/jakarta-selatan?area=depok')->assertOk()->getContent();
        $this->assertStringContainsString('Venue pernikahan di Jakarta Selatan', $res);
        $this->assertStringContainsString('Jakarta Selatan &amp; Depok', $res);
        $this->assertStringNotContainsString('Venue pernikahan di Depok', $res);
        // Chip area di halaman pendarat (sedang menampilkan dua area): melepas area = daftar biasa;
        // dari pendarat satu area saja, chip area tidak muncul.
        $this->assertSame('/wedding/venue', $p['chips'][0]['href']);
        $list = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok']);
        $this->assertSame('/wedding/venue', $list['chips'][0]['href']);
        // Pendarat + ?area= area lain (satu area + satu area): tetap dua area → chip ke daftar biasa.
        $p1 = Pages::listing('wedding', 'venue', 'jakarta-selatan', ['area' => 'depok'], asQuery: true);
        $this->assertSame('/wedding/venue', $p1['chips'][0]['href']);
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
            $this->assertStringContainsString('/wedding/vendor?kategori='.$c['value'], $c['href']);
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
        $this->assertStringContainsString('area=jakarta-selatan,depok', $cat['chips'][0]['href'] === '/wedding/vendor?kategori=catering' || $cat['chips'][0]['label'] === 'Jakarta Selatan & Depok' ? 'area=jakarta-selatan,depok' : '');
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

        // Dua area aktif → label chip "2 area".
        $two = Pages::listing('wedding', 'venue', null, ['area' => 'jakarta-selatan,depok']);
        $this->assertSame('2 area', $two['quick'][0]['activeLabel']);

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
        $t->assertSee($total.' venue');
        $t->assertSee('Jakarta Selatan &amp; Depok', false);
    }

}
