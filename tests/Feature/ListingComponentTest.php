<?php

namespace Tests\Feature;

use App\Livewire\Listing;
use Livewire\Livewire;
use Tests\TestCase;

class ListingComponentTest extends TestCase
{
    public function test_filters_update_results_and_url_state(): void
    {
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->assertSee('16</b> venue', false)
            ->set('tipe', 'outdoor')
            ->assertSee('10</b> venue', false)
            ->assertSeeHtml("wire:click=\"remove('tipe')\">Outdoor")
            ->call('remove', 'tipe')
            ->assertSee('16</b> venue', false);
    }

    public function test_sheet_counts_draft_and_applies_via_navigation(): void
    {
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->call('openSheet')
            ->assertSee('Tampilkan 16 hasil')
            ->call('sheetBand', 'tipe', 'outdoor')
            ->assertSee('Tampilkan 10 hasil')
            ->call('applySheet')
            ->assertRedirect('/wedding/venue/jakarta-selatan?tipe=outdoor');
    }

    public function test_load_more(): void
    {
        // Muat-otomatis (card #14): tanpa ?halaman server merender batch server penuh (12 kartu);
        // muat berikutnya = halaman 2 × 12 (semua 16 kartu area ini). Tombol "Muat lebih banyak"
        // diganti observer + tautan pager ?halaman=N untuk tanpa JS.
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->assertSee('16</b> venue', false)
            ->assertSee('data-shown="12"', false)
            ->assertSee('Halaman berikutnya', false)
            ->call('more')
            ->assertSee('data-shown="16"', false)
            ->assertSee('Sudah semua', false)
            ->assertDontSee('Halaman berikutnya', false);
    }

    public function test_filters_and_search_are_read_from_query_string_on_mount_without_url_attribute(): void
    {
        // Kartu #23: Listing tidak lagi memakai #[Url] (yang memicu 2 replaceState per properti
        // saat mount). Nilai query tetap mengisi properti lewat mount() → URL bisa dibagikan
        // dan dimuat ulang dengan keadaan yang sama.
        $lw = Livewire::withQueryParams(['tipe' => 'outdoor', 'q' => 'kebayoran'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->assertSet('tipe', 'outdoor')
            ->assertSet('q', 'kebayoran')
            ->assertSet('searchQ', 'kebayoran');
        $this->assertArrayNotHasKey('url', $lw->effects);

        Livewire::withQueryParams(['tipe' => 'outdoor', 'urut' => 'harga'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue', 'area' => 'jakarta-selatan'])
            ->assertSet('tipe', 'outdoor')
            ->assertSet('urut', 'harga')
            ->assertSee('10</b> venue', false)
            ->assertSeeHtml("wire:click=\"remove('tipe')\">Outdoor");

        Livewire::withQueryParams(['kategori' => 'venue', 'kapasitas' => 'lt150'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->assertSet('kategori', 'venue')
            ->assertSet('kapasitas', 'lt150');

        // Nilai query non-string diabaikan, bukan TypeError.
        Livewire::withQueryParams(['tipe' => ['outdoor'], 'halal' => ['1'], 'q' => ['x']])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->assertSet('tipe', '')
            ->assertSet('halal', '')
            ->assertSet('q', '');
    }

    public function test_url_map_is_the_fourteen_shareable_keys_and_never_paging_state(): void
    {
        // Kartu #23 + #14: URL_MAP hanya berisi kunci query yang boleh dibagikan (14 kunci).
        // Kedalaman gulir (halaman / page / batch / shown, kartu #14) TIDAK PERNAH masuk
        // URL_MAP — listingUrl tidak menulisnya ke alamat; ?halaman=N hanya dibaca server di
        // mount() untuk paging tanpa JS dan dijepit Page::pageParam.
        $this->assertCount(14, Listing::URL_MAP);
        $this->assertSame([
            'kategori' => 'kategori', 'kapasitas' => 'kapasitas', 'harga' => 'harga', 'tipe' => 'tipe',
            'cateringBebas' => 'catering-bebas', 'ruangTransit' => 'ruang-transit', 'parkir100' => 'parkir-100',
            'halal' => 'halal', 'av' => 'av', 'bus' => 'bus', 'pkp' => 'pkp', 'terverifikasi' => 'terverifikasi',
            'urut' => 'urut', 'q' => 'q',
        ], Listing::URL_MAP);
        foreach (['halaman', 'page', 'batch', 'shown', 'areaSel', 'area'] as $forbidden) {
            $this->assertNotContains($forbidden, Listing::URL_MAP, "$forbidden tidak boleh disinkron ke URL");
            $this->assertNotContains($forbidden, array_keys(Listing::URL_MAP), "$forbidden tidak boleh disinkron ke URL");
        }

        // ?halaman=2 tetap dibaca server (paging tanpa JS): 24 kartu, dan tetap tidak ada efek url.
        $lw = Livewire::withQueryParams(['halaman' => '2'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->assertSet('page', 2)
            ->assertSet('shown', 24)
            ->assertDontSee('data-page="1"', false);
        $this->assertArrayNotHasKey('url', $lw->effects);
    }
}
