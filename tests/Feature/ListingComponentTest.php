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
}
