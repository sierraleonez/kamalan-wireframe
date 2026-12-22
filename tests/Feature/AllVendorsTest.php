<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\Copy;
use App\Catalog\Filters;
use App\Catalog\Pages;
use App\Catalog\Present as P;
use App\Livewire\Listing;
use App\Models\Category;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\CompletesVendors;
use Tests\TestCase;

/** Halaman semua vendor /{type}/vendor: daftar lintas kategori dengan filter kategori sebagai filter pertama. */
class AllVendorsTest extends TestCase
{
    use CompletesVendors;

    /** @return list<string> href kartu (semua hasil, bukan hanya halaman pertama) */
    private function slugs(string $type, ?string $cat, ?string $area = null, array $raw = [], int $shown = 100000): array
    {
        $p = Pages::listing($type, $cat, $area, $raw, $shown);

        return array_column($p['results'], 'href');
    }

    private function verify(string $slug): void
    {
        Vendor::where('slug', $slug)->sole()->update(['verify_visit' => true, 'verify_price' => true, 'verify_nib' => true, 'verify_wa' => true, 'verified_on' => now()->subMonth()]);
        Catalog::flush();
    }

    public function test_every_event_type_has_the_all_vendors_page(): void
    {
        foreach (Catalog::types() as $type => $t) {
            $p = Pages::listing($type, null, null, []);
            $res = $this->get('/'.$type.'/vendor')->assertOk();

            $res->assertSeeInOrder(['<nav class="crumb"', '<a href="/" wire:navigate>Beranda</a>', '<a href="/'.$type.'" wire:navigate>'.e($t['name']).'</a>', '<span class="here">Semua vendor</span>', '</nav>'], false)
                ->assertSee('<h1 class="display">Semua vendor '.e($t['noun']).'</h1>', false)
                ->assertSee('<title>Semua vendor '.e($t['noun']).' — Kamalan Event Hub</title>', false)
                ->assertSee('<link rel="canonical" href="'.url('/'.$type.'/vendor').'">', false)
                ->assertSee('<meta property="og:title" content="Semua vendor '.e($t['noun']).' — Kamalan Event Hub">', false)
                ->assertSee('<meta property="og:url" content="'.url('/'.$type.'/vendor').'">', false)
                ->assertSee('<meta property="og:description" content="Semua vendor '.e($t['noun']).' — Daftar', false);

            // Jumlah = jumlah daftar tiap kategori (semua vendor jenis acara ini).
            $sum = 0;
            foreach ($t['cats'] as $c) {
                $sum += count(Catalog::vendorsOf($type, $c));
            }
            $this->assertSame($sum, $p['total'], $type);
            $res->assertSee('<b>'.$sum.'</b> vendor', false);
        }
    }

    public function test_overall_count_equals_sum_of_category_lists(): void
    {
        foreach (Catalog::types() as $type => $t) {
            $sum = 0;
            foreach ($t['cats'] as $c) {
                $sum += count(Catalog::vendorsOf($type, $c));
                $this->assertSame(count(Catalog::vendorsOf($type, $c)), Pages::allCounts($type, null)[$c]);
            }
            $this->assertSame($sum, Pages::listing($type, null, null, [])['total'], $type);
            $this->assertSame($sum, array_sum(Pages::allCounts($type, null)), $type);
            // Area juga.
            foreach (Catalog::areas() as $a) {
                $in = 0;
                foreach ($t['cats'] as $c) {
                    $in += count(Catalog::vendorsOf($type, $c, $a['slug']));
                }
                $this->assertSame($in, Pages::listing($type, null, null, ['area' => $a['slug']])['total'], $type.' '.$a['slug']);
                $this->assertSame($in, Pages::countFor($type, null, $a['slug'], []));
            }
        }
    }

    public function test_all_vendors_lists_every_vendor_of_the_type_once(): void
    {
        $p = Pages::listing('wedding', null, null, [], 100000);
        $all = $this->slugs('wedding', null);
        $this->assertSame($p['total'], count($all));
        $this->assertSame(count($all), count(array_unique($all)));
        $this->assertSame(239, $p['total']);

        // Semua kategori ada di halaman (kartu bertag kategori).
        foreach (['Venue', 'Catering', 'EO', 'Hiburan', 'Dekorasi', 'Dokumentasi'] as $name) {
            $this->assertContains($name, array_column($p['results'], 'cat'));
        }
    }

    public function test_picking_a_category_shows_the_same_vendors_as_the_category_list(): void
    {
        foreach (Catalog::types() as $type => $t) {
            foreach ($t['cats'] as $cat) {
                $own = Pages::listing($type, $cat, null, []);
                $picked = Pages::listing($type, null, null, ['kategori' => $cat]);
                $res = $this->get('/'.$type.'/vendor?kategori='.$cat)->assertOk();

                $this->assertSame($own['total'], $picked['total'], "$type/$cat");
                $this->assertSame(array_column($own['results'], 'href'), array_column($picked['results'], 'href'), "$type/$cat");
                $this->assertSame($own['h1'], $picked['h1']);
                $this->assertSame($own['filters'], $picked['filters'], "$type/$cat");
                $res->assertSee('<h1 class="display">'.e($own['h1']).'</h1>', false)
                    ->assertSee('<b>'.$own['total'].'</b> '.e($own['catNoun']), false);
                // Filter khas kategori tampil di baris filter (sama seperti halamannya sendiri).
                foreach ($own['filters'] as $f) {
                    $res->assertSee(e($f['label']), false);
                }
                // Halaman pertama memuat sampai semua vendor bila daftarnya pendek, atau PER_PAGE (9,
                // bawaan Pages::listing tanpa argumen paging — sama untuk kedua daftar).
                $this->assertSame($own['total'] > 9 ? 9 : $own['total'], $picked['shown']);
            }
        }
    }

    public function test_picked_category_meta_points_to_its_own_category_page(): void
    {
        $venueCount = count(Catalog::vendorsOf('wedding', 'venue'));
        $res = $this->get('/wedding/vendor?kategori=venue')->assertOk();

        // Canonical & og:url = halaman kategori Venue, dengan ringkasan khusus Venue + jumlahnya.
        $res->assertSee('<link rel="canonical" href="'.url('/wedding/venue').'">', false)
            ->assertSee('<meta property="og:url" content="'.url('/wedding/venue').'">', false)
            ->assertDontSee('<link rel="canonical" href="'.url('/wedding/vendor').'">', false)
            ->assertSee('<meta property="og:description" content="'.e('Venue pernikahan di Jabodetabek — Daftar '.$venueCount.' venue pernikahan di Jabodetabek. Lihat di Kamalan:').'"', false)
            ->assertDontSee('hingga hiburan');

        // Tanpa kategori yang sah: tetap halaman semua vendor.
        $this->get('/wedding/vendor')->assertOk()
            ->assertSee('<link rel="canonical" href="'.url('/wedding/vendor').'">', false)
            ->assertSee('<meta property="og:url" content="'.url('/wedding/vendor').'">', false)
            ->assertSee('hingga hiburan');
    }

    public function test_category_filter_is_first_and_semua_hides_price_bands(): void
    {
        $raw = $this->get('/wedding/vendor')->assertOk()->getContent();

        // Pilihan kategori pertama di fbar (sebelum Area), Semua terpilih.
        $this->assertMatchesRegularExpression('#<form class="fbar".*?<span>Kategori</span>.*?<option value=""[^>]*>Semua \(\d+\)</option>.*?<span>Area</span>#s', $raw);
        $this->assertStringContainsString('Venue (68)', $raw);
        $this->assertStringContainsString('Dekorasi (31)', $raw);

        // Filter "Semua": Area + Hanya terverifikasi, tanpa harga/kapasitas/in-door.
        $p = Pages::listing('wedding', null, null, []);
        $this->assertSame(['terverifikasi'], array_column($p['filters'], 'key'));
        $this->assertSame(['Hanya terverifikasi'], array_column($p['filters'], 'label'));
        $fbar = $this->fbar($raw);
        $this->assertStringNotContainsString('<span>Harga', $fbar);
        $this->assertStringNotContainsString('<span>Kapasitas', $fbar);
        // Tombol flag di sidebar (P2a: .fopt) atau fbar lama (P1b): label lalu <small> jumlah;
        // (Livewire menaruh komentar BLOCK di antara elemen).
        // Sidebar desktop (P2a): <button class="fopt"><span>label</span><small class="fc">n</small></button>;
        // form fbar lama (P1b): <button class="fpill flag">label</button> + <small>. Jumlah tetap di <small>.
        $this->assertMatchesRegularExpression('#<button[^>]*>(?:<span>)?Hanya terverifikasi(?:</span>)?(?:</button>|<small[^>]*>\d+</small></button>)#', $fbar);
    }

    private function fbar(string $html): string
    {
        $this->assertSame(1, preg_match('#<form class="fbar".*?</form>#s', $html, $m));

        return $m[0];
    }

    public function test_semua_filters_area_and_verified_only(): void
    {
        $p = Pages::listing('wedding', null, null, ['area' => 'jakarta-selatan']);
        $this->assertSame(36, $p['total']);
        $this->assertSame('Semua vendor pernikahan di Jakarta Selatan', $p['h1']);
        $html = preg_replace('/<!--.*?-->/s', '', $this->get('/wedding/vendor?area=jakarta-selatan')->assertOk()->getContent());
        $this->assertStringContainsString('Semua vendor pernikahan di Jakarta Selatan', $html);
        $this->assertStringContainsString('<b>36</b> vendor', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/vendor').'">', $html);
        $this->assertSame('Semua vendor pernikahan di Jakarta Selatan', $p['h1']);

        // Area dipertahankan saat ganti ke kategori di halaman yang sama.
        $opt = collect(Pages::listing('wedding', null, null, ['area' => 'jakarta-selatan'])['catOptions'])->firstWhere('value', 'venue');
        $this->assertStringContainsString('area=jakarta-selatan', $opt['href']);

        // Hanya terverifikasi.
        $this->verify('ballroom-kebayoran');
        $verified = array_values(array_filter(Catalog::vendorsOf('wedding', null), fn ($v) => P::verified($v)));
        $this->assertSame(1, count($verified));
        $p2 = Pages::listing('wedding', null, null, ['terverifikasi' => '1']);
        $this->assertSame(count($verified), $p2['total']);
        $this->assertSame('Hanya terverifikasi', $p2['chips'][0]['label']);
        $this->assertSame('/wedding/vendor', $p2['chips'][0]['href']);
        $this->assertSame([P::vendorPath($verified[0], 'wedding')], array_column($p2['results'], 'href'));
    }

    public function test_switching_category_through_livewire_shows_that_category_and_its_filters(): void
    {
        // Halaman Semua: filter "Semua" saja, kategori Semua yang terpilih.
        $lw = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertSee('239</b> vendor', false)
            ->assertSee('Kategori')
            ->assertSee('Hanya terverifikasi')
            ->assertDontSee('<span>Kapasitas</span>', false)
            ->assertDontSee('<span>Kisaran harga</span>', false);
        // data-href di $p['catOptions'] (blade @foreach mengeluarkan komentar BLOCK di antaranya).
        $this->assertStringContainsString('<option value="" data-href="/wedding/vendor" selected>Semua (239)</option>', $lw->html());
        $this->assertSame('/wedding/vendor', Pages::listing('wedding', null, null, [])['catOptions'][0]['href']);
        $html = preg_replace('/<!--.*?-->/s', '', $lw->html());
        $this->assertStringContainsString('<option value="" data-href="/wedding/vendor" selected>Semua (239)</option>', $html);
        $this->assertStringContainsString('<option value="venue" data-href="/wedding/vendor?kategori=venue#daftar" >Venue (68)</option>', $html);
        $this->assertStringContainsString('<option value="catering" data-href="/wedding/vendor?kategori=catering#daftar" >Catering (39)</option>', $html);

        // Pilih Venue di pilihan kategori (select) → alamat kategori itu (navigasi penuh).
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->set('kategori', 'venue')
            ->assertRedirect('/wedding/vendor?kategori=venue#daftar');

        // Halaman dengan kategori terpilih: filter khas Venue muncul, hasil = daftar Venue.
        $own = Pages::listing('wedding', 'venue', null, []);
        Livewire::withQueryParams(['kategori' => 'venue'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertSee('Kapasitas')
            ->assertSee('Indoor')
            ->assertSee('<b>'.$own['total'].'</b> venue', false);
        $this->assertSame(
            array_column($own['results'], 'href'),
            array_column(Pages::listing('wedding', null, null, ['kategori' => 'venue'])['results'], 'href'),
        );

        // Urutan & filter di Venue pindah lewat alamat (navigasi), bukan properti lepas.
        Livewire::withQueryParams(['kategori' => 'venue'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->set('tipe', 'outdoor')
            ->assertRedirect('/wedding/vendor?kategori=venue&tipe=outdoor');
        $lw = Livewire::withQueryParams(['kategori' => 'venue'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertSee('<b>'.count(Catalog::vendorsOf('wedding', 'venue')).'</b> venue', false)
            ->call('remove', 'tipe')
            ->assertRedirect('/wedding/vendor?kategori=venue');
        $this->assertSame('', $lw->get('tipe'));
        $lw = Livewire::withQueryParams(['kategori' => 'venue', 'tipe' => 'outdoor'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertSee('<b>'.count(Filters::apply(Catalog::vendorsOf('wedding', 'venue'), Filters::defs('wedding', 'venue'), ['tipe' => 'outdoor'])).'</b> venue', false)
            ->call('toggle', 'terverifikasi')
            ->assertRedirect('/wedding/vendor?kategori=venue&tipe=outdoor&terverifikasi=1');
    }

    public function test_sheet_category_chip_counts_and_applies_that_category(): void
    {
        // Pilihan kategori di sheet mobile: pilih Dekorasi, hitung hasilnya, terapkan → alamat kategori itu.
        $lws = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => '']);
        $lws->call('openSheet')
            ->assertSee('Kategori');
        $lws->call('sheetCat', 'dekorasi');
        $this->assertSame('dekorasi', $lws->get('sheetPicked'));
        $lws->assertSee('Tampilkan '.count(Catalog::vendorsOf('wedding', 'dekorasi')).' hasil');
        $lws->call('applySheet')
            ->assertRedirect('/wedding/vendor?kategori=dekorasi');
    }

    public function test_category_switch_keeps_shared_filters_and_area_and_drops_category_ones(): void
    {
        // Dari Semua dengan area + terverifikasi → Venue: area & terverifikasi ikut.
        $p = Pages::listing('wedding', null, null, ['kategori' => 'venue', 'area' => 'jakarta-selatan', 'terverifikasi' => '1', 'halal' => 'certified']);
        $this->assertSame('1', $p['query']['terverifikasi'] ?? null);
        $this->assertArrayNotHasKey('halal', $p['query']);

        // Filter Venue (tipe=outdoor) lalu pindah ke Catering: tipe tidak dikenal Catering, ikut dibuang.
        $p2 = Pages::listing('wedding', null, null, ['kategori' => 'catering', 'tipe' => 'outdoor']);
        $this->assertArrayNotHasKey('tipe', $p2['query']);

        // Area tetap ada di tautan pilihan kategori.
        $p3 = Pages::listing('wedding', null, null, ['area' => 'jakarta-selatan']);
        $opt = collect($p3['catOptions'])->firstWhere('value', 'venue');
        $this->assertSame('/wedding/vendor?area=jakarta-selatan&kategori=venue#daftar', $opt['href']);
        $this->assertSame(16, $opt['count']);
        $semua = $p3['catOptions'][0];
        $this->assertSame('Semua', $semua['label']);
        $this->assertSame(36, $semua['count']);
        $this->assertSame('/wedding/vendor?area=jakarta-selatan#daftar', $semua['href']);
        $this->assertNull(collect(Pages::listing('wedding', null, null, ['kategori' => 'venue', 'area' => 'jakarta-selatan'])['catOptions'])->firstWhere('value', 'venue')['href']);

        // Di Venue, "Semua" mengembalikan ke Semua (dengan area tetap).
        $p4 = Pages::listing('wedding', null, null, ['kategori' => 'venue', 'area' => 'jakarta-selatan']);
        $this->assertSame('/wedding/vendor?area=jakarta-selatan#daftar', $p4['catOptions'][0]['href']);
        // Tanpa area & filter: /wedding/vendor (bukan /wedding/vendor#daftar).
        $this->assertSame('/wedding/vendor', Pages::listing('wedding', null, null, ['kategori' => 'venue'])['catOptions'][0]['href']);
    }

    public function test_category_specific_filters_apply_on_all_vendors_with_a_picked_category(): void
    {
        // Regresi: di /{type}/vendor?kategori=X filter khas kategori X tidak boleh diabaikan.
        // Total = total halaman kategorinya /{type}/{cat} dengan filter yang sama.
        $cat = count(Catalog::vendorsOf('wedding', 'catering'));
        $halal = Pages::listing('wedding', 'catering', null, ['halal' => '1']);
        $this->assertSame(39, $cat);
        $this->assertSame(31, $halal['total']);
        $p = Pages::listing('wedding', null, null, ['kategori' => 'catering', 'halal' => '1']);
        $this->assertSame($halal['total'], $p['total']);
        $this->assertSame($halal['total'], count($this->slugs('wedding', null, null, ['kategori' => 'catering', 'halal' => '1'])));
        $this->assertSame(['halal' => '1'], $p['query']);
        $this->assertSame(['Halal bersertifikat'], array_column($p['chips'], 'label'));
        $this->get('/wedding/vendor?kategori=catering&halal=1')->assertOk()->assertSee('<b>31</b> catering', false);
        $this->get('/wedding/catering?halal=1')->assertOk()->assertSee('<b>31</b> catering', false);

        // Area + filter kategori: sama dengan halaman pendarat area /wedding/venue/depok?tipe=outdoor.
        $landing = Pages::listing('wedding', 'venue', 'depok', ['tipe' => 'outdoor']);
        $vp = Pages::listing('wedding', null, null, ['kategori' => 'venue', 'area' => 'depok', 'tipe' => 'outdoor']);
        $this->assertSame($landing['total'], $vp['total']);
        $this->assertSame(array_column($landing['results'], 'href'), array_column($vp['results'], 'href'));
        $this->assertSame(['tipe' => 'outdoor'], array_intersect_key($vp['query'], ['tipe' => 1]));
        $this->get('/wedding/vendor?kategori=venue&area=depok&tipe=outdoor')->assertOk()->assertSee('<b>'.$landing['total'].'</b> venue', false);
        $this->get('/wedding/venue/depok?tipe=outdoor')->assertOk()->assertSee('<b>'.$landing['total'].'</b> venue', false);

        // Pindah kategori (catering → venue) membuang filter khas kategori lama (halal).
        $p2 = Pages::listing('wedding', null, null, ['kategori' => 'venue', 'area' => 'jakarta-selatan', 'halal' => '1']);
        $this->assertArrayNotHasKey('halal', $p2['query']);
        $this->assertSame(count(Catalog::vendorsOf('wedding', 'venue', 'jakarta-selatan')), $p2['total']);
        // Pilihan kategori & tautan area di halaman catering+halal tidak membawa halal ke kategori lain.
        $cp = Pages::listing('wedding', null, null, ['kategori' => 'catering', 'halal' => '1']);
        foreach ($cp['catOptions'] as $o) {
            if ($o['value'] === '') {
                $this->assertSame('/wedding/vendor', $o['href']);
                $this->assertSame(239, $o['count']);
            } elseif ($o['value'] === 'catering') {
                $this->assertNull($o['href']);
                // Jumlah Catering di pilihan kategori = semua catering (39), bukan hasil berfilter.
                $this->assertSame(39, $o['count']);
            } else {
                $this->assertStringNotContainsString('halal', (string) $o['href']);
                $this->assertSame(count(Catalog::vendorsOf('wedding', $o['value'])), $o['count'], $o['value']);
            }
        }
    }

    public function test_livewire_sheet_band_applies_category_filter_on_all_vendors_with_picked_category(): void
    {
        // cat='' (halaman semua vendor) + ?kategori=catering: sheetBand('halal','1') mengganti
        // total ke jumlah halal (31), bukan tetap 39 (semua catering).
        $cat = count(Catalog::vendorsOf('wedding', 'catering'));
        $halal = Pages::listing('wedding', 'catering', null, ['halal' => '1'])['total'];
        $this->assertSame(39, $cat);
        $this->assertSame(31, $halal);
        $lw = Livewire::withQueryParams(['kategori' => 'catering'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertSet('kategori', 'catering')
            ->assertSee('<b>'.$cat.'</b> catering', false)
            ->assertSee('Halal bersertifikat')
            ->call('sheetBand', 'halal', '1')
            ->assertSet('halal', '1')
            ->assertRedirect('/wedding/vendor?kategori=catering&halal=1');
        // Render ulang setelah halal terset (sebelum navigasi): total = jumlah halal, bukan semua catering.
        $lw->call('$refresh')->assertSee('<b>'.$halal.'</b> catering', false)->assertDontSee('<b>'.$cat.'</b> catering', false);
        // Komponen dengan halal=1 sejak awal: daftar halal.
        Livewire::withQueryParams(['kategori' => 'catering', 'halal' => '1'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertSet('halal', '1')
            ->assertSee('<b>'.$halal.'</b> catering', false)
            ->call('sheetBand', 'halal', '1')
            ->assertRedirect('/wedding/vendor?kategori=catering');
    }

    public function test_thin_and_zero_states_are_reused_on_semua(): void
    {
        // Terverifikasi + area kecil tanpa vendor terverifikasi bisa 0: pakai area yang tidak punya vendor.
        // Tipis: satu vendor terverifikasi di satu area → pelonggaran "Semua area" ditawarkan.
        $this->verify('ballroom-kebayoran');
        $p = Pages::listing('wedding', null, null, ['area' => 'jakarta-selatan', 'terverifikasi' => '1']);
        $this->assertSame(1, $p['total']);
        $this->assertTrue($p['thin']);
        $this->assertNotEmpty($p['relaxations']);
        // Pelonggaran dari area: area terdekat dengan area yang sama; atau hapus verifikasi.
        $this->assertNotEmpty($p['relaxations']);
        foreach ($p['relaxations'] as $r) {
            $this->assertStringStartsWith('/wedding/vendor?', $r['href']);
            $this->assertGreaterThan(1, $r['n']);
        }
        // Pelonggaran "Hapus hanya terverifikasi" ada di tempat pertama.
        $this->assertSame('Hapus ', $p['relaxations'][0]['pre']);
        $this->assertSame('/wedding/vendor?area=jakarta-selatan', $p['relaxations'][0]['href']);
        $this->assertSame(36, $p['relaxations'][0]['n']);
        $this->get('/wedding/vendor?area=jakarta-selatan&terverifikasi=1')->assertOk()
            ->assertSee('Hasilnya tipis')->assertSee('<b>1</b> vendor', false);
        $lw = Livewire::withQueryParams(['area' => 'jakarta-selatan', 'terverifikasi' => '1'])->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->call('openSheet')
            ->assertSee('Tampilkan 1 hasil');
        $this->assertSame('1', $lw->get('draft')['terverifikasi'] ?? null);

        // Tidak ada yang terverifikasi: zero state dengan pelonggaran menghapus filter, form terisi.
        Vendor::query()->update(['verified_on' => null]);
        Catalog::flush();
        $p0 = Pages::listing('wedding', null, null, ['terverifikasi' => '1']);
        $this->assertTrue($p0['zero']);
        $this->assertSame(0, $p0['total']);
        $this->assertNotEmpty($p0['relaxations']);
        $this->assertSame('/wedding/vendor', $p0['relaxations'][0]['href']);
        $this->assertNotNull($p0['prefill']);
        $this->assertSame('', $p0['prefill']['kategori']);
        $res = $this->get('/wedding/vendor?terverifikasi=1')->assertOk();
        $res->assertSee('Belum ada hasil')->assertSee('Hapus <b>hanya terverifikasi</b>', false);
    }

    public function test_load_more_on_all_vendors(): void
    {
        // Batch server = 12 (card #14): halaman pertama 12 kartu; lebih() = halaman 2 × 12 = 24.
        $lw = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertSee('239</b> vendor', false)
            ->assertSee('data-shown="12"', false)
            ->assertSee('Halaman berikutnya', false)
            ->call('more')
            ->assertSee('data-shown="24"', false)
            ->assertSee('Halaman berikutnya', false);
        $this->assertSame(24, $lw->get('shown'));
        $this->assertSame(2, $lw->get('page'));
    }

    public function test_vendor_slug_and_unknown_category(): void
    {
        // /{type}/vendor/{x} bukan rute: jatuh ke {cat}=vendor → bukan kategori → 404.
        $this->get('/wedding/vendor/venue')->assertNotFound();
        $this->get('/wedding/vendor/jakarta-selatan')->assertNotFound();
        $this->get('/wedding/vendor/ballroom-kebayoran')->assertNotFound();

        // Kategori tak dikenal di query diabaikan (tampil Semua), bukan 404.
        $p = Pages::listing('wedding', null, null, ['kategori' => 'vendor']);
        $this->assertNull($p['cat']);
        $this->assertSame(239, $p['total']);
        $this->get('/wedding/vendor?kategori=vendor')->assertOk()->assertSee('Semua vendor pernikahan');

        // Kategori yang bukan milik jenis acara ini diabaikan.
        $p2 = Pages::listing('baby-kids', null, null, ['kategori' => 'eo']);
        $this->assertNull($p2['cat']);
        $this->assertGreaterThan(0, $p2['total']);
        $counts = Pages::allCounts('baby-kids', null);
        $opts = collect(array_slice($p2['catOptions'], 1))->pluck('count', 'value')->filter(fn ($n, $c) => $n > 0)->all();
        foreach ($counts as $c => $n) {
            if ($n > 0) {
                $this->assertSame($n, $opts[$c] ?? null);
            }
        }
    }

    public function test_array_query_values_behave_like_an_invalid_filter_instead_of_500(): void
    {
        // #12: ?kategori[]=venue dulu 500 (Listing::$kategori string diisi array oleh #[Url]).
        // Nilai non-string sekarang diabaikan: daftar tanpa filter, kanonik /{type}/vendor, 200.
        $all = Pages::listing('wedding', null, null, []);
        $this->assertSame(239, $all['total']);
        foreach (['kategori[]=venue', 'kategori[0]=venue', 'kategori[venue]=1', 'kategori[x]=1', 'kategori=venue&kategori[]=catering', 'kategori%5B%5D=venue'] as $q) {
            $res = $this->get('/wedding/vendor?'.$q)->assertOk();
            $res->assertSee('<link rel="canonical" href="'.url('/wedding/vendor').'">', false)
                ->assertSee('Semua vendor pernikahan')
                ->assertSee('<b>239</b> vendor', false);
            $this->assertSame(array_column($all['results'], 'href'), array_column(Pages::listing('wedding', null, null, ['kategori' => ['venue']])['results'], 'href'), $q);
        }
        // Parameter lain yang string tetap dipakai: ?kategori[]=venue&tipe=outdoor = ?tipe=outdoor saja.
        $p = Pages::listing('wedding', null, null, ['kategori' => ['venue'], 'tipe' => 'outdoor']);
        $want = Pages::listing('wedding', null, null, ['tipe' => 'outdoor']);
        $this->assertNull($p['cat']);
        $this->assertSame($want['total'], $p['total']);
        $this->assertSame(array_column($want['results'], 'href'), array_column($p['results'], 'href'));
        $this->get('/wedding/vendor?kategori[]=venue&tipe=outdoor')->assertOk()->assertSee('<b>'.$want['total'].'</b> vendor', false);

        // Semua properti #[Url] lain di Listing (kapasitas, harga, tipe, catering-bebas, ruang-transit,
        // parkir-100, halal, av, bus, pkp, terverifikasi, urut) juga tidak boleh 500 saat diberi array.
        $keys = ['kapasitas', 'harga', 'tipe', 'catering-bebas', 'ruang-transit', 'parkir-100', 'halal', 'av', 'bus', 'pkp', 'terverifikasi', 'urut'];
        foreach ($keys as $k) {
            $this->get('/wedding/vendor?'.$k.'[]=1')->assertOk()->assertSee('<b>239</b> vendor', false);
            // Listing kategori: filter tak sah = daftar tanpa filter juga (200, jumlah penuh).
            $this->get('/wedding/venue?'.$k.'[]=1')->assertOk()->assertSee('<b>68</b> venue', false);
        }
        // Urutan array di halaman listing juga diabaikan (dulu TypeError di Pages::listingQuery).
        $this->get('/wedding/venue?urut[]=harga')->assertOk()->assertSee('<b>68</b> venue', false);
        $this->get('/wedding/vendor?urut[]=harga&kapasitas[]=lt150&terverifikasi[]=1')->assertOk()->assertSee('<b>239</b> vendor', false);

        // Komponen Livewire: nilai array dari query string tidak mengisi properti (tidak TypeError).
        $lw = Livewire::withQueryParams(['kategori' => ['venue']])->test(Listing::class, ['type' => 'wedding', 'cat' => '']);
        $this->assertSame('', $lw->get('kategori'));
        $lw->assertSee('<b>239</b> vendor', false);
        $lw->set('tipe', 'outdoor');
        $this->assertSame('outdoor', $lw->get('tipe'));

        // Nilai array di query halaman biasa juga diabaikan (Pages::listingQuery).
        $this->get('/kasih-tau-kami?kategori[]=venue&jenis[]=wedding')->assertOk();
    }

    public function test_vendor_slug_is_reserved_for_categories(): void
    {
        $this->assertContains('vendor', Catalog::RESERVED_CATEGORY);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('vendor');
        $c = new Category;
        $c->forceFill(['slug' => 'vendor', 'name' => 'Vendor', 'code' => 'VND', 'unit' => 'total', 'sort' => 99]);
        $c->save();
    }

    public function test_a_stray_vendor_category_row_never_shadows_the_all_vendors_page(): void
    {
        // Seandainya ada baris kategori ber-slug "vendor" (mis. impor lama), katalog menolaknya:
        // rutenya tetap halaman semua vendor.
        $id = DB::table('categories')->insertGetId(['slug' => 'vendor', 'name' => 'Vendor', 'code' => 'VND', 'unit' => 'total', 'sort' => 99]);
        DB::table('category_occasion')->insert(['category_id' => $id, 'occasion_id' => DB::table('occasions')->where('slug', 'wedding')->value('id'), 'sort' => 99, 'h1' => 'Vendor']);
        Catalog::flush();

        $this->assertFalse(Catalog::hasCategory('wedding', 'vendor'));
        $this->assertNull(Catalog::category('vendor'));
        $this->assertNotContains('vendor', Catalog::type('wedding')['cats']);
        $this->get('/wedding/vendor')->assertOk()->assertSee('Semua vendor pernikahan');
        $this->assertSame(239, Pages::listing('wedding', null, null, [])['total']);
    }

    public function test_card_shows_category_tag_and_category_highlights_line(): void
    {
        $html = $this->get('/wedding/vendor')->assertOk()->getContent();
        $clean = preg_replace('/<!--.*?-->/s', '', $html);
        $this->assertStringContainsString('<div class="ct"><a href="/wedding/venue" wire:navigate>Venue</a></div>', $clean);
        // Halaman lanjutan (urutan editor: Venue dulu, 68 kartu) memuat kartu kategori lain
        // dengan tagnya sendiri, bukan tag Venue.
        $pages = Pages::listing('wedding', null, null, ['urut' => 'editor'], 100000);
        $firstOther = 0;
        foreach ($pages['results'] as $i => $card) {
            if ($card['cat'] !== 'Venue') {
                $firstOther = $i;
                break;
            }
        }
        $this->assertGreaterThan(0, $firstOther);
        $p = Pages::listing('wedding', null, null, ['urut' => 'editor'], $firstOther + 1);
        $otherName = $p['results'][$firstOther]['cat'];
        $otherCat = 'catering';
        $this->assertSame('Catering', $otherName);
        $lw = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertDontSee('href="/wedding/'.$otherCat.'"', false)
            ->call('more')
            ->call('more')
            ->call('more')
            ->call('more')
            ->call('more')
            ->call('more')
            ->call('more')
            ->call('more')
            ->assertSee('<a href="/wedding/'.$otherCat.'" wire:navigate>'.$otherName.'</a>', false);

        // Baris fakta kartu memakai Sorotan kategorinya sendiri (Copy::highlights, nilai atau
        // labelnya) + wilayah; tag kategori = nama kategorinya.
        $seen = [];
        foreach (Catalog::type('wedding')['cats'] as $cat) {
            foreach (Catalog::vendorsOf('wedding', $cat) as $v) {
                $h = array_values(array_filter(Copy::highlights($v), fn ($f) => $f[1] !== ''));
                if (! $h) {
                    continue;
                }
                $card = P::vendorCard($v, 'wedding');
                $this->assertSame(Catalog::category($cat)['name'], $card['cat']);
                $this->assertSame('/wedding/'.$cat, $card['catHref']);
                $this->assertStringContainsString($v['hood'], $card['meta'], $v['slug']);
                // Kartu memakai satuan umumnya ("pax") dan tulisan ringkas ("halal"); nilainya sama.
                // Durasi/area layanan tidak ada di baris meta kartu (tetap di baris Sorotan).
                if ($cat === 'catering' && $h[0][0] === 'Halal') {
                    $this->assertSame(str_contains($card['meta'], 'halal'), $h[0][1] === 'Certified', $v['slug']);
                } elseif (! in_array($h[0][0], ['Minimal durasi', 'Area layanan'], true)) {
                    $want = preg_replace('/ (orang|pax|peserta|tamu)$/', '', $h[0][1]);
                    $this->assertStringContainsString($want, $card['meta'], $v['slug'].': '.$card['meta'].' vs '.json_encode($h));
                }
                $seen[$cat] = ($seen[$cat] ?? 0) + 1;
            }
        }
        $this->assertNotEmpty($seen);
        // Tag kategori di kartu mengarah ke daftar kategori itu.
        $this->assertSame('/wedding/venue', P::vendorCard(Catalog::vendorsOf('wedding', 'venue')[0], 'wedding')['catHref']);
    }

    public function test_category_page_does_not_show_category_tag(): void
    {
        $this->get('/wedding/venue')->assertOk()->assertDontSee('<div class="ct">', false);
    }

    public function test_listing_filters_still_work_with_demo_price_units(): void
    {
        // Harga dan kapasitas memakai rentang kategorinya sendiri saat kategori dipilih.
        $this->assertSame(['kapasitas', 'harga', 'tipe', 'catering-bebas', 'ruang-transit', 'parkir-100', 'terverifikasi'], array_column(Filters::defs('wedding', 'venue'), 'key'));
        $this->assertSame(['terverifikasi'], array_column(Filters::defs('wedding', null), 'key'));
    }
}
