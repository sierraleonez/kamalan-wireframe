<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\Pages;
use App\Models\Category;
use App\Models\Occasion;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Halaman jenis acara (/{type}): kategori + tautan "Semua vendor", tab Vendor pilihan, tanpa bagian Area. */
class BranchPageTest extends TestCase
{
    /** Kategori yang punya vendor untuk jenis acara ini, urut seperti baris kategori. */
    private function catsWithVendors(string $type): array
    {
        return array_map(fn ($c) => basename($c['href']), Pages::catRow($type));
    }

    public function test_area_section_is_gone_but_area_filter_links_remain_on_list_pages(): void
    {
        $p = Pages::branch('wedding');
        $this->assertArrayNotHasKey('areas', $p);

        $html = $this->get('/wedding')->assertOk()->getContent();
        $this->assertStringNotContainsString('Temukan Venue di Area Pilihanmu', $html);
        $this->assertStringNotContainsString('Area</p>', $html);

        // Area tetap ada sebagai filter di halaman daftar.
        $this->get('/wedding/venue')->assertOk()->assertSee('Jakarta Selatan');
    }

    public function test_kategori_heading_links_to_the_vendor_page_of_this_type(): void
    {
        foreach (array_keys(Catalog::types()) as $type) {
            $noun = Catalog::type($type)['noun'];
            $html = $this->get('/'.$type)->assertOk()->getContent();

            // Tautan ada di kepala bagian Kategori (judul "Temukan Vendor Pilihanmu").
            $this->assertMatchesRegularExpression(
                '#Temukan Vendor Pilihanmu</h2>\s*</div>\s*<a class="more" href="/'.preg_quote($type, '#').'/vendor" wire:navigate>Semua vendor '.preg_quote(e($noun), '#').' →</a>#u',
                $html, $type,
            );
        }
    }

    public function test_vendor_tabs_are_semua_plus_every_category_with_vendors_in_catrow_order(): void
    {
        foreach (array_keys(Catalog::types()) as $type) {
            $p = Pages::branch($type);
            $tabs = $p['vendorTabs'];

            $this->assertSame('semua', $tabs[0]['key'], $type);
            $this->assertSame('Semua', $tabs[0]['label'], $type);
            $this->assertSame('/'.$type.'/vendor', $tabs[0]['href'], $type);
            $this->assertSame('Semua vendor '.Catalog::type($type)['noun'].' →', $tabs[0]['more'], $type);

            $want = $this->catsWithVendors($type);
            $this->assertSame($want, array_column(array_slice($tabs, 1), 'key'), $type);
            $this->assertNotEmpty($want, $type);

            // Tiap tab kategori: tautan ke /{type}/{cat} dan label nama kategori.
            foreach (array_slice($tabs, 1) as $i => $tab) {
                $cat = $want[$i];
                $this->assertSame('/'.$type.'/'.$cat, $tab['href'], $type.'/'.$cat);
                $this->assertSame(Catalog::category($cat)['name'], $tab['label'], $type.'/'.$cat);
                // Nama kategori apa adanya, tanpa diubah ke huruf kecil ("Semua EO →", "Semua AV / produksi →").
                $this->assertSame('Semua '.Catalog::category($cat)['name'].' →', $tab['more'], $type.'/'.$cat);
            }
        }
    }

    public function test_semua_panel_shows_todays_mixed_picks_and_category_panels_show_up_to_four_editorial_picks(): void
    {
        $p = Pages::branch('wedding');
        $semua = $p['vendorTabs'][0];
        $this->assertCount(4, $semua['cards']);
        // Pilihan campuran: lebih dari satu kategori.
        $this->assertGreaterThan(1, count(array_unique(array_column($semua['cards'], 'cat'))));

        foreach (array_slice($p['vendorTabs'], 1) as $tab) {
            $cat = $tab['key'];
            $list = Catalog::vendorsOf('wedding', $cat);
            Catalog::editorialSort($list);
            $want = array_slice($list, 0, 4);

            $this->assertCount(min(4, count($list)), $tab['cards'], $cat);
            $this->assertSame(array_column($want, 'name'), array_column($tab['cards'], 'name'), $cat);
            // Urutan editorial sama dengan halaman daftar (tanpa promosi di depan).
            $this->assertSame(
                array_column($want, 'slug'),
                array_map(fn ($c) => explode('/', $c['href'])[3], $tab['cards']), $cat,
            );
            foreach ($tab['cards'] as $card) {
                $this->assertSame(Catalog::category($cat)['name'], $card['cat'], $cat);
            }
        }
    }

    public function test_every_tab_panel_is_rendered_server_side_with_tabs_a11y_and_category_tags(): void
    {
        foreach (array_keys(Catalog::types()) as $type) {
            $p = Pages::branch($type);
            $html = $this->get('/'.$type)->assertOk()->getContent();
            $tabs = $p['vendorTabs'];

            $this->assertStringContainsString('role="tablist"', $html, $type);
            // Satu tombol tab per tab, dengan aria-controls ke panelnya.
            $this->assertSame(count($tabs), substr_count($html, 'class="vtab" role="tab"'), $type);
            foreach ($tabs as $i => $tab) {
                $this->assertStringContainsString('id="vt-'.$tab['key'].'" aria-controls="vp-'.$tab['key'].'"', $html, $type);
                $this->assertStringContainsString('aria-selected="'.($i === 0 ? 'true' : 'false').'" tabindex="'.($i === 0 ? '0' : '-1').'"', $html, $type);
                $this->assertStringContainsString('role="tabpanel" id="vp-'.$tab['key'].'"', $html, $type);
                $this->assertStringContainsString('aria-labelledby="vt-'.$tab['key'].'"', $html, $type);
            }
            // Panel pertama tampil; sisanya x-show + x-cloak sampai tab-nya dipilih.
            foreach ($tabs as $i => $tab) {
                $panel = 'role="tabpanel" id="vp-'.$tab['key'].'"  aria-labelledby="vt-'.$tab['key'].'"  x-show="i === '.$i.'" ';
                if ($i === 0) {
                    $this->assertStringContainsString($panel.">\n", $html, $type);
                } else {
                    $this->assertStringContainsString($panel.' x-cloak >', $html, $type);
                }
            }
            // Semua kartu panel membawa tag kategori (.ct).
            $cards = array_sum(array_map(fn ($t) => count($t['cards']), $tabs));
            $this->assertSame($cards, substr_count($html, '<div class="ct">'), $type);
            // Judul bagian memakai judul + tautan yang mengikuti tab: x-text (bukan x-bind:text)
            // mengganti teks yang terlihat, wire:navigate seperti tautan sec-head statis, dan teks
            // awal tetap dirender server untuk no-JS.
            $this->assertStringContainsString('wire:navigate x-bind:href="tabs[i].href" x-text="tabs[i].more" href="/'.$type.'/vendor">Semua vendor '.e(Catalog::type($type)['noun']).' →</a>', $html, $type);
            $this->assertStringNotContainsString('x-bind:text', $html, $type);
            // Tidak ada wire:key ganda dalam satu halaman: tiap panel punya awalan kuncinya sendiri.
            preg_match_all('/wire:key="([^"]+)"/', $html, $m);
            $this->assertSame(array_unique($m[1]), $m[1], $type);
            foreach ($tabs as $tab) {
                foreach ($tab['cards'] as $c) {
                    $this->assertStringContainsString('wire:key="'.$tab['key'].':'.e($c['key']).'"', $html, $type);
                }
            }
        }
    }

    public function test_links_for_every_tab_follow_the_tab_and_never_point_to_venue_only(): void
    {
        foreach (array_keys(Catalog::types()) as $type) {
            $tabs = Pages::branch($type)['vendorTabs'];
            $this->assertSame('/'.$type.'/vendor', $tabs[0]['href']);
            foreach (array_slice($tabs, 1) as $tab) {
                $this->assertSame('/'.$type.'/'.$tab['key'], $tab['href'], $type.' '.$tab['key']);
                $this->assertSame('Semua '.$tab['label'].' →', $tab['more'], $type.' '.$tab['key']);
            }
        }
        // Tab kategori corporate: Catering → /corporate/catering (bukan venue) dan AV / produksi.
        $corporate = Pages::branch('corporate')['vendorTabs'];
        $this->assertSame('/corporate/catering', $corporate[2]['href']);
        $this->assertSame('/corporate/av-produksi', $corporate[4]['href']);
        $this->assertSame('AV / produksi', $corporate[4]['label']);
        $this->assertSame('Semua AV / produksi →', $corporate[4]['more']);
    }

    public function test_category_tab_link_keeps_the_category_display_name_as_is(): void
    {
        // EO dan AV / produksi punya singkatan/kapital yang tidak boleh diubah ke huruf kecil.
        $wedding = Pages::branch('wedding')['vendorTabs'];
        $this->assertSame('Semua vendor '.Catalog::type('wedding')['noun'].' →', $wedding[0]['more']);
        $eo = collect($wedding)->firstWhere('key', 'eo');
        $this->assertSame('EO', $eo['label']);
        $this->assertSame('Semua EO →', $eo['more']);

        $corporate = Pages::branch('corporate')['vendorTabs'];
        $this->assertSame('Semua vendor '.Catalog::type('corporate')['noun'].' →', $corporate[0]['more']);
        $av = collect($corporate)->firstWhere('key', 'av-produksi');
        $this->assertSame('AV / produksi', $av['label']);
        $this->assertSame('Semua AV / produksi →', $av['more']);
        $this->assertSame('Semua EO →', collect($corporate)->firstWhere('key', 'eo')['more']);

        // Teks awal server (no-JS) adalah tautan tab "Semua"; teks tiap tab dikirim ke Alpine
        // lewat tabVendor(JSON.parse('…')) apa adanya (JSON di dalam string JS, di-escape @js).
        // Buka lapis string JS-nya dulu seperti browser, lalu baca entri "more" apa adanya.
        foreach (['wedding' => ['Semua EO →'], 'corporate' => ['Semua AV / produksi →', 'Semua EO →']] as $type => $wants) {
            $html = $this->get('/'.$type)->assertOk()->getContent();
            $this->assertStringContainsString('>Semua vendor '.Catalog::type($type)['noun'].' →</a>', $html, $type);
            $this->assertStringContainsString('tabVendor(JSON.parse(', $html, $type);
            preg_match("/tabVendor\(JSON\.parse\('(.*?)'\)/s", $html, $m);
            $json = json_decode('"'.$m[1].'"');
            $tabs = json_decode($json, true);
            $this->assertIsArray($tabs, $type);
            $more = array_column($tabs, 'more', 'key');
            foreach ($wants as $want) {
                $this->assertContains($want, $more, $type);
            }
            $this->assertNotContains('Semua eo →', $more, $type);
            $this->assertNotContains('Semua av / produksi →', $more, $type);
        }
    }

    public function test_category_with_zero_vendors_never_gets_a_tab(): void
    {
        // Dengan katalog demo penuh, semua tab punya minimal satu vendor.
        foreach (array_keys(Catalog::types()) as $type) {
            foreach (array_slice(Pages::branch($type)['vendorTabs'], 1) as $tab) {
                $this->assertNotEmpty(Catalog::vendorsOf($type, $tab['key']), $type.'/'.$tab['key']);
                $this->assertNotEmpty($tab['cards']);
            }
        }

        // Hapus semua vendor catering untuk ulang tahun dari tabel pivot.
        $occ = Occasion::where('slug', 'ulang-tahun')->sole();
        $cat = Category::where('slug', 'catering')->sole();
        DB::table('occasion_vendor')->where('occasion_id', $occ->id)
            ->whereIn('vendor_id', Vendor::where('category_id', $cat->id)->pluck('id'))->delete();
        Catalog::flush();

        $p = Pages::branch('ulang-tahun');
        $keys = array_column($p['vendorTabs'], 'key');
        $this->assertNotContains('catering', $keys);
        $this->assertNotContains('catering', $this->catsWithVendors('ulang-tahun'));

        $html = $this->get('/ulang-tahun')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="vt-catering"', $html);
        $this->assertStringNotContainsString('href="/ulang-tahun/catering"', $html);
    }

    public function test_tab_spacing_and_touch_target_are_scoped_to_the_branch_page(): void
    {
        $css = file_get_contents(resource_path('css/site.css'));
        // Jarak bagian hanya di halaman jenis acara; .sec global tidak berubah.
        $this->assertStringContainsString(".page-branch .sec{padding-block:0;margin-block:clamp(24px,3.2vw,40px)}\n", $css);
        $this->assertStringContainsString(".sec{padding-block:clamp(40px,6vw,72px)}\n", $css);
        // Tab bisa digeser ke samping dan sasaran sentuhnya minimal 44px.
        $this->assertMatchesRegularExpression('/\.vtabs\{[^}]*overflow-x:auto/', $css);
        $this->assertMatchesRegularExpression('/\.vtab\{[^}]*min-height:44px/', $css);
    }

    public function test_bundles_collections_and_nemu_stay_and_spacing_is_tighter_on_this_page_only(): void
    {
        $html = $this->get('/corporate')->assertOk()->getContent();
        $this->assertStringContainsString('Biaya Sesuai Jumlah Peserta', $html);
        $this->assertStringContainsString('Sudah Kami Kurasi', $html);
        $this->assertStringContainsString('Belum Menemukan yang Cocok?', $html);
        $this->assertStringContainsString('<body class="page-branch">', $html);

        // Halaman lain tidak memakai kelas page-branch dan tidak tersentuh.
        $this->get('/')->assertOk()->assertSee('<body class="page-home">', false);
        $this->get('/wedding/bundle')->assertOk()->assertSee('<body class="page-bundles">', false);
    }
}
