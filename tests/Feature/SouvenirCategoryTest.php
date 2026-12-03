<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\CatalogDefaults;
use App\Filament\Resources\Vendors\Pages\CreateVendor;
use App\Models\Category;
use App\Models\CategoryOccasion;
use App\Models\User;
use App\Models\Vendor;
use Livewire\Livewire;
use Tests\TestCase;

/** Kategori Souvenir: harga per pcs, minimum pesan, waktu produksi; tampil di beranda setelah ada vendornya. */
class SouvenirCategoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CatalogDefaults::souvenir();
        CatalogDefaults::souvenir();   // aman dijalankan ulang
    }

    private function vendor(): Vendor
    {
        $v = Vendor::create([
            'slug' => 'kriya-souvenir', 'name' => 'Kriya Souvenir', 'category_id' => Category::where('slug', 'souvenir')->value('id'),
            'area_id' => 1, 'hood' => 'Kemang', 'price' => 15, 'wa' => '628120000001', 'specs' => ['min_order' => 100, 'production_days' => 14],
        ]);
        $v->occasions()->sync([1]);
        Catalog::flush();

        return $v;
    }

    public function test_category_is_added_once_before_av_for_every_occasion(): void
    {
        $this->assertSame(1, Category::where('slug', 'souvenir')->count());
        $svn = Category::where('slug', 'souvenir')->sole();
        $this->assertSame(Category::where('slug', 'av-produksi')->value('sort') - 1, $svn->sort);
        $this->assertSame(Catalog::types() ? count(Catalog::types()) : 0, CategoryOccasion::where('category_id', $svn->id)->count());
        $this->get('/wedding')->assertDontSee('/wedding/souvenir"', false);   // belum ada vendor: disembunyikan
    }

    public function test_souvenir_vendor_shows_price_per_pcs_and_minimum_order(): void
    {
        $v = $this->vendor();
        $this->assertMatchesRegularExpression('/^SVN-\d{4}$/', $v->fresh()->ref);

        $this->get('/wedding')->assertSee('/wedding/souvenir', false);
        $this->get('/wedding/souvenir')->assertOk()->assertSee('Souvenir pernikahan')->assertSee('Kriya Souvenir')
            ->assertSee('15 rb/pcs')->assertSee('min. 100 pcs');
        $this->get('/wedding/souvenir/kriya-souvenir')->assertOk()->assertSee('Minimum pesan')->assertSee('Waktu produksi')
            ->assertSee('Per pcs untuk desain standar');
    }

    public function test_admin_form_asks_for_minimum_order_and_production_days(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => Category::where('slug', 'souvenir')->value('id')])
            ->assertSee('Minimum pesan')->assertSee('Waktu produksi');
    }
}
