<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\CatalogDefaults;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\Vendors\Pages\CreateVendor;
use App\Filament\Resources\Vendors\Pages\EditVendor;
use App\Models\Category;
use App\Models\Occasion;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AssertsSorotanFields;
use Tests\TestCase;

/** Sorotan kategori Dekorasi (tipe, area layanan, installation, customization) dan Beauty and Styling (tipe, area layanan, home service). */
class HighlightCategoriesTest extends TestCase
{
    use AssertsSorotanFields;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
    }

    private function category(string $slug): Category
    {
        return Category::where('slug', $slug)->sole();
    }

    private function base(array $extra = []): array
    {
        return $extra + [
            'name' => 'Sorot Kategori', 'slug' => 'sorot-kategori', 'area_id' => 1,
            'occasions' => [Occasion::where('slug', 'wedding')->value('id')],
            'address' => 'Jl. Sorot 1', 'price' => '10.000.000', 'wa' => '628120001111',
            'new_photos' => [UploadedFile::fake()->image('a.jpg', 800, 600)],
        ];
    }

    public function test_beauty_is_added_once_for_five_occasions_and_not_corporate(): void
    {
        CatalogDefaults::beauty();
        CatalogDefaults::beauty();

        $this->assertSame(1, Category::where('slug', 'beauty')->count());
        $beauty = $this->category('beauty');
        $this->assertSame('Beauty and Styling', $beauty->name);
        $this->assertSame('BTY', $beauty->code);
        $this->assertSame('acara', $beauty->unit);
        $this->assertSame(CatalogDefaults::BEAUTY_OCCASIONS, array_keys(Catalog::category('beauty')['h1']));
        $this->assertNotContains('corporate', Catalog::type('corporate')['cats']);
        $this->assertNotContains('corporate', $beauty->occasionLinks()->pluck('h1')->toArray());
    }

    public function test_decor_is_listed_under_corporate_and_corporate_is_added_to_dekorasi_vendors(): void
    {
        $vendor = Vendor::create([
            'slug' => 'dekor-uji', 'name' => 'Dekor Uji', 'category_id' => $this->category('dekorasi')->id,
            'area_id' => 1, 'hood' => 'Kemang', 'price' => 15000000, 'wa' => '628120000001',
        ]);
        $vendor->occasions()->sync([Occasion::where('slug', 'wedding')->value('id')]);
        Catalog::flush();

        CatalogDefaults::decorCorporate();
        CatalogDefaults::decorCorporate();

        $cats = Catalog::type('corporate')['cats'];
        $this->assertContains('dekorasi', $cats);
        $this->assertSame('hiburan', $cats[array_search('dekorasi', $cats, true) - 1]);
        $this->assertSame('Dekorasi acara kantor', Catalog::category('dekorasi')['h1']['corporate']);
        $this->assertContains('corporate', $vendor->fresh()->occasions()->pluck('slug')->all());
        $this->assertSame(1, $vendor->fresh()->occasions()->where('slug', 'corporate')->count());
        // Semua vendor dekorasi (termasuk yang sudah ada) ikut terhubung ke acara corporate.
        $this->assertSame(0, Vendor::whereHas('category', fn ($q) => $q->where('slug', 'dekorasi'))
            ->whereDoesntHave('occasions', fn ($q) => $q->where('slug', 'corporate'))->count());

        // Listing corporate memuat vendor yang sudah ada (halaman pertama 9 vendor).
        $this->get('/corporate/dekorasi')->assertOk()->assertSee('Dekorasi acara kantor')->assertSee('/corporate/dekorasi/janur-rasa', false);
        $this->get('/corporate/dekorasi/dekor-uji')->assertOk()->assertSee('Dekor Uji');
    }

    public function test_dekorasi_highlights_are_visible_with_default_options(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('dekorasi')->id])
            ->assertFormFieldIsVisible('setting')->assertFormFieldIsVisible('service_area')
            ->assertFormFieldIsVisible('decor_installation')->assertFormFieldIsVisible('decor_customization')
            ->assertFormFieldIsHidden('entertainment_type')->assertFormFieldIsHidden('styling_type')->assertFormFieldIsHidden('home_service')
            ->assertFormFieldIsHidden('halal')->assertFormFieldIsHidden('specs.takeout_max')->assertFormFieldIsHidden('cap_min')
            ->assertFormFieldIsHidden('cap_max')
            ->assertFormFieldIsHidden('catering_type')->assertFormFieldIsHidden('doc_type')->assertFormFieldIsHidden('av_scope')
            ->assertFormFieldIsHidden('av_operator')->assertFormFieldIsHidden('souvenir_type')
            ->assertFormFieldIsHidden('specs.min_order')->assertFormFieldIsHidden('souvenir_customization')
            ->assertSee('Indoor')
            ->assertSee('Pemasangan')->assertSee('Termasuk')->assertSee('Tidak termasuk')
            ->assertDontSee('Included')->assertDontSee('Excluded');

        $this->assertSorotanFields('dekorasi', ['service_area', 'setting', 'decor_installation', 'decor_customization']);
    }

    public function test_switching_category_swaps_the_sorotan_fields(): void
    {
        $id = fn (string $slug) => $this->category($slug)->id;

        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $id('hiburan')])
            ->assertFormFieldIsVisible('entertainment_type')->assertFormFieldIsVisible('specs.duration_min')->assertFormFieldIsVisible('service_area')
            ->assertFormFieldDoesNotExist('setting')->assertFormFieldDoesNotExist('decor_installation')
            ->fillForm(['category_id' => $id('dekorasi')])
            ->assertFormFieldIsVisible('setting')->assertFormFieldIsVisible('service_area')
            ->assertFormFieldIsVisible('decor_installation')->assertFormFieldIsVisible('decor_customization')
            ->assertFormFieldDoesNotExist('entertainment_type')
            ->fillForm(['category_id' => $id('beauty')])
            ->assertFormFieldIsVisible('styling_type')->assertFormFieldIsVisible('service_area')->assertFormFieldIsVisible('home_service')
            ->assertFormFieldDoesNotExist('setting')->assertFormFieldDoesNotExist('decor_installation')
            ->fillForm(['category_id' => $id('venue')])
            ->assertFormFieldIsVisible('setting')->assertFormFieldIsVisible('specs.duration_hours')
            ->assertFormFieldDoesNotExist('service_area')->assertFormFieldDoesNotExist('decor_customization');
    }

    public function test_beauty_highlights_are_visible_with_datalist_and_home_service(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('beauty')->id])
            ->assertFormFieldIsVisible('styling_type')->assertFormFieldIsVisible('service_area')->assertFormFieldIsVisible('home_service')
            ->assertFormFieldIsHidden('setting')->assertFormFieldIsHidden('entertainment_type')
            ->assertFormFieldIsHidden('decor_installation')->assertFormFieldIsHidden('decor_customization')
            ->assertFormFieldIsHidden('halal')->assertFormFieldIsHidden('specs.takeout_max')->assertFormFieldIsHidden('cap_min')
            ->assertFormFieldIsHidden('cap_max')
            ->assertFormFieldIsHidden('catering_type')->assertFormFieldIsHidden('doc_type')->assertFormFieldIsHidden('av_scope')
            ->assertFormFieldIsHidden('av_operator')->assertFormFieldIsHidden('souvenir_type')
            ->assertFormFieldIsHidden('specs.min_order')->assertFormFieldIsHidden('souvenir_customization')
            ->assertSee('MUA')->assertSee('Sewa pakaian')->assertSee('Salon');

        $this->assertSorotanFields('beauty', ['styling_type', 'service_area', 'home_service']);
    }

    public function test_dekorasi_highlights_are_saved_and_rendered_as_facts(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'dekor-highlight', 'category_id' => $this->category('dekorasi')->id]))
            ->call('create')
            ->assertHasNoFormErrors();

        $vendor = Vendor::where('slug', 'dekor-highlight')->sole();
        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->fillForm([
                'setting' => 'outdoor', 'service_area' => 'Jakarta Selatan, Depok',
                'decor_installation' => 'included', 'decor_customization' => 'yes',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $vendor->refresh();
        $this->assertSame('outdoor', $vendor->setting);
        $this->assertSame('Jakarta Selatan, Depok', $vendor->service_area);
        $this->assertTrue($vendor->decor_installation);
        $this->assertTrue($vendor->decor_customization);

        $html = $this->get('/wedding/dekorasi/dekor-highlight')->assertOk()->getContent();
        preg_match_all('#<div class="fact"><div class="k">(.*?)</div><div class="v">(.*?)</div></div>#s', $html, $m, PREG_SET_ORDER);
        $facts = array_map(fn ($x) => [html_entity_decode($x[1]), html_entity_decode($x[2])], $m);
        $this->assertContains(['Tipe', 'Outdoor'], $facts);
        $this->assertContains(['Area layanan', 'Jakarta Selatan, Depok'], $facts);
        $this->assertContains(['Pemasangan', 'Termasuk'], $facts);
        $this->assertContains(['Kustomisasi', 'Ya'], $facts);

        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->fillForm(['decor_installation' => 'excluded', 'decor_customization' => 'no'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertFalse($vendor->fresh()->decor_installation);
        $this->assertFalse($vendor->fresh()->decor_customization);

        $html = $this->get('/wedding/dekorasi/dekor-highlight')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<div class="k">Pemasangan</div><div class="v">Tidak termasuk</div>#', $html);
        $this->assertMatchesRegularExpression('#<div class="k">Kustomisasi</div><div class="v">Tidak</div>#', $html);
    }

    public function test_beauty_highlights_are_saved_and_rendered_as_facts(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'beauty-highlight', 'category_id' => $this->category('beauty')->id]))
            ->call('create')
            ->assertHasNoFormErrors();

        $vendor = Vendor::where('slug', 'beauty-highlight')->sole();
        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->fillForm(['styling_type' => 'MUA', 'service_area' => 'Jakarta Pusat', 'home_service' => 'yes'])
            ->call('save')
            ->assertHasNoFormErrors();

        $vendor->refresh();
        $this->assertSame('MUA', $vendor->styling_type);
        $this->assertSame('Jakarta Pusat', $vendor->service_area);
        $this->assertTrue($vendor->home_service);

        $html = $this->get('/wedding/beauty/beauty-highlight')->assertOk()->getContent();
        preg_match_all('#<div class="fact"><div class="k">(.*?)</div><div class="v">(.*?)</div></div>#s', $html, $m, PREG_SET_ORDER);
        $facts = array_map(fn ($x) => [html_entity_decode($x[1]), html_entity_decode($x[2])], $m);
        $this->assertContains(['Tipe', 'MUA'], $facts);
        $this->assertContains(['Home service', 'Ya'], $facts);
        $this->assertContains(['Area layanan', 'Jakarta Pusat'], $facts);

        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->fillForm(['home_service' => 'no'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertFalse($vendor->fresh()->home_service);
        $this->assertMatchesRegularExpression('#<div class="k">Home service</div><div class="v">Tidak</div>#', $this->get('/wedding/beauty/beauty-highlight')->assertOk()->getContent());
    }

    public function test_beauty_listing_uses_category_name_when_h1_missing(): void
    {
        $vendor = Vendor::create([
            'slug' => 'mua-uji', 'name' => 'MUA Uji', 'category_id' => $this->category('beauty')->id,
            'area_id' => 1, 'hood' => 'Kemang', 'price' => 2000000, 'wa' => '628120000001', 'styling_type' => 'MUA',
        ]);
        $vendor->occasions()->sync([Occasion::where('slug', 'wedding')->value('id')]);
        Catalog::flush();

        $this->get('/wedding/beauty')->assertOk()->assertSee('Beauty and Styling')->assertSee('MUA Uji');
        $this->get('/wedding/beauty/mua-uji')->assertOk()->assertSee('MUA Uji');
        $this->get('/wedding')->assertSee('/wedding/beauty', false);
        $this->get('/')->assertSee('/wedding/beauty', false);
    }

    public function test_category_highlights_override_default_options(): void
    {
        $beauty = $this->category('beauty');
        Livewire::test(ManageCategories::class)
            ->callTableAction('edit', $beauty, data: ['highlights' => [
                'styling_type' => [' MUA ', '', 'Hairdo', 'Makeup adat'],
            ]])
            ->assertHasNoTableActionErrors();
        $this->assertSame(['styling_type' => ['MUA', 'Hairdo', 'Makeup adat']], $beauty->fresh()->highlights);

        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $beauty->id])
            ->assertSee('Makeup adat');
        $this->assertArrayNotHasKey('Sewa pakaian', array_flip(\App\Filament\Resources\Vendors\VendorResource::highlightOptions($beauty->fresh())['styling_type']));

        // Kosongkan lagi: kembali ke bawaan.
        Livewire::test(ManageCategories::class)
            ->callTableAction('edit', $beauty, data: ['highlights' => ['styling_type' => []]])
            ->assertHasNoTableActionErrors();
        $this->assertNull($beauty->fresh()->highlights);
        $this->assertSame(['MUA', 'Sewa pakaian', 'Salon'], \App\Filament\Resources\Vendors\VendorResource::highlightOptions($beauty->fresh())['styling_type']);
    }

    public function test_dekorasi_listing_filters_by_setting(): void
    {
        $cat = $this->category('dekorasi');
        $occ = Occasion::where('slug', 'wedding')->value('id');
        foreach ([['dekor-outdoor', 'outdoor'], ['dekor-indoor', 'indoor'], ['dekor-both', 'both']] as [$slug, $setting]) {
            $v = Vendor::create(['slug' => $slug, 'name' => $slug, 'category_id' => $cat->id, 'area_id' => 1, 'hood' => 'Kemang', 'price' => 12000000, 'wa' => '628120000001', 'setting' => $setting]);
            $v->occasions()->sync([$occ]);
        }
        Catalog::flush();

        $this->get('/wedding/dekorasi?tipe=indoor')->assertOk()->assertSee('dekor-indoor')->assertSee('dekor-both')->assertDontSee('dekor-outdoor');
    }
}
