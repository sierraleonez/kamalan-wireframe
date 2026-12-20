<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\CatalogDefaults;
use App\Catalog\Copy;
use App\Filament\Resources\Vendors\Pages\CreateVendor;
use App\Filament\Resources\Vendors\Pages\EditVendor;
use App\Models\Category;
use App\Models\Occasion;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Sorotan per kategori: Catering, Dokumentasi, Audio Visual, dan Souvenir punya daftar field sendiri yang tetap. */
class SorotanCategoriesTest extends TestCase
{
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
            'name' => 'Sorotan Kategori', 'slug' => 'sorotan-kategori', 'area_id' => 1,
            'occasions' => [Occasion::where('slug', 'wedding')->value('id')],
            'address' => 'Jl. Sorotan 1, Jakarta Selatan', 'price' => '10.000.000', 'wa' => '628120001111',
            'new_photos' => [\Illuminate\Http\UploadedFile::fake()->image('a.jpg', 800, 600)],
        ];
    }

    private function facts(string $html): array
    {
        preg_match_all('#<div class="fact"><div class="k">(.*?)</div><div class="v">(.*?)</div></div>#s', $html, $m, PREG_SET_ORDER);

        return array_map(fn ($x) => [html_entity_decode($x[1]), html_entity_decode($x[2])], $m);
    }

    /** Poin Fasilitas di halaman: [tebal, keterangan]. */
    private function facilities(string $html): array
    {
        if (! preg_match('#<h2 class="display">Fasilitas</h2>.*?<ul class="incl">(.*?)</ul>#s', $html, $sec)) {
            return [];
        }
        preg_match_all('#<b>(.*?)</b>(?: — (.*?))?</span>#s', $sec[1], $m, PREG_SET_ORDER);

        return array_map(fn ($x) => [html_entity_decode($x[1]), html_entity_decode($x[2] ?? '')], $m);
    }

    /**
     * Field yang tampil saat kategori dipilih, diperiksa per bagian: Sorotan harus persis $sorotan,
     * dan field Sorotan kategori lain tidak ikut tampil di bagian Sorotan.
     */
    private function assertSorotanFields(string $slug, array $sorotan): void
    {
        $all = ['halal', 'specs.takeout_max', 'cap_min', 'service_style_text', 'catering_type',
            'entertainment_type', 'specs.duration_min', 'service_area',
            'setting', 'decor_installation', 'decor_customization', 'styling_type', 'home_service',
            'doc_type', 'av_scope', 'cap_max', 'av_operator',
            'souvenir_type', 'specs.min_order', 'souvenir_customization'];

        $lw = Livewire::test(CreateVendor::class)->fillForm(['category_id' => $this->category($slug)->id]);
        $section = collect($lw->instance()->form->getComponents(withHidden: true))
            ->first(fn ($s) => $s instanceof \Filament\Schemas\Components\Section && $s->getHeading() === 'Sorotan');
        // getComponents(withHidden: false) = hanya yang tampil (setelah filter visible()).
        $names = [];
        foreach ($section->getChildSchemas() as $child) {
            foreach ($child->getFlatFields() as $field) {
                $names[] = $field->getName();
            }
        }
        $this->assertEqualsCanonicalizing($sorotan, array_values(array_intersect($all, $names)), "Field Sorotan {$slug}");
        foreach ($sorotan as $field) {
            $lw->assertFormFieldIsVisible($field);
        }
    }

    public function test_catering_sorotan_fields_are_visible_and_saved(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('catering')->id])
            ->assertFormFieldIsVisible('halal')->assertFormFieldIsVisible('specs.takeout_max')->assertFormFieldIsVisible('cap_min')
            ->assertFormFieldIsVisible('service_style_text')
            ->assertFormFieldIsHidden('cap_max')->assertFormFieldIsHidden('specs.duration_min')->assertFormFieldIsHidden('service_area')
            ->assertFormFieldIsHidden('entertainment_type')->assertFormFieldIsHidden('styling_type')
            ->assertSee('Self service')->assertSee('Buffet')->assertSee('Full service')->assertSee('Stall');

        $this->assertSorotanFields('catering', ['halal', 'specs.takeout_max', 'cap_min', 'service_style_text']);
        // Tipe katering ada di Fasilitas, bukan Sorotan.
        $lw = Livewire::test(CreateVendor::class)->fillForm(['category_id' => $this->category('catering')->id]);
        $fasilitas = collect($lw->instance()->form->getComponents(withHidden: true))
            ->first(fn ($s) => $s instanceof \Filament\Schemas\Components\Section && str_starts_with((string) $s->getHeading(), 'Fasilitas'));
        $names = [];
        foreach ($fasilitas->getChildSchemas(withHidden: true) as $child) {
            foreach ($child->getFlatFields(withHidden: true) as $field) {
                $names[] = $field->getName();
            }
        }
        $this->assertContains('catering_type', $names);
        $lw->assertFormFieldIsVisible('catering_type');

        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'catering-sorotan', 'category_id' => $this->category('catering')->id]))
            ->call('create')->assertHasNoFormErrors();

        $vendor = Vendor::where('slug', 'catering-sorotan')->sole();
        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->assertFormFieldExists('catering_type')
            ->fillForm([
                'halal' => 'certified', 'specs.takeout_max' => 250, 'cap_min' => 100, 'catering_type' => 'Prasmanan',
                'service_style_text' => 'Buffet', 'cap_max' => 1000, 'specs.dp_percent' => 30,
            ])
            ->call('save')->assertHasNoFormErrors();

        $vendor->refresh();
        $this->assertSame('certified', $vendor->halal);
        $this->assertSame(250, (int) $vendor->specs['takeout_max']);
        $this->assertSame('Buffet', $vendor->service_style_text);
        $this->assertSame('Prasmanan', $vendor->catering_type);

        $html = $this->get('/wedding/catering/catering-sorotan')->assertOk()->getContent();
        $this->assertSame([
            ['Halal', 'Certified'],
            ['Takeout maksimal', '250 pax'],
            ['Minimum order', '100 pax'],
            ['Service style', 'Buffet'],
        ], $this->facts($html));
        // Tipe katering ada di Fasilitas, bukan di kotak fakta.
        $this->assertContains(['Tipe katering', 'Prasmanan'], $this->facilities($html));

        // Halal unknown tidak ditampilkan di Sorotan.
        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->fillForm(['halal' => 'unknown'])->call('save')->assertHasNoFormErrors();
        $this->assertNotContains('Halal', array_column($this->facts($this->get('/wedding/catering/catering-sorotan')->assertOk()->getContent()), 0));
    }

    public function test_entertainment_sorotan_fields_are_visible_and_saved(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('hiburan')->id])
            ->assertFormFieldIsVisible('entertainment_type')->assertFormFieldIsVisible('specs.duration_min')->assertFormFieldIsVisible('service_area')
            ->assertFormFieldIsHidden('cap_min')->assertFormFieldIsHidden('cap_max')->assertFormFieldIsHidden('halal')
            ->assertFormFieldIsHidden('catering_type')->assertFormFieldIsHidden('av_scope')
            ->assertSee('Band')->assertSee('DJ')->assertSee('MC')->assertSee('Singer');

        $this->assertSorotanFields('hiburan', ['entertainment_type', 'specs.duration_min', 'service_area']);

        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'hiburan-sorotan', 'category_id' => $this->category('hiburan')->id]))
            ->call('create')->assertHasNoFormErrors();
        $vendor = Vendor::where('slug', 'hiburan-sorotan')->sole();

        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->fillForm(['entertainment_type' => 'Band', 'specs.duration_min' => 3, 'service_area' => 'Jabodetabek'])
            ->call('save')->assertHasNoFormErrors();

        $facts = $this->facts($this->get('/wedding/hiburan/hiburan-sorotan')->assertOk()->getContent());
        $this->assertSame([['Tipe', 'Band'], ['Minimal durasi', '3 jam'], ['Area layanan', 'Jabodetabek']], $facts);
    }

    public function test_documentation_sorotan_fields_are_visible_and_saved(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('dokumentasi')->id])
            ->assertFormFieldIsVisible('doc_type')->assertFormFieldIsVisible('service_area')->assertFormFieldIsVisible('specs.duration_min')
            ->assertFormFieldIsHidden('cap_min')->assertFormFieldIsHidden('cap_max')
            ->assertFormFieldIsHidden('catering_type')->assertFormFieldIsHidden('av_scope')
            ->assertSee('Photo')->assertSee('Video')->assertSee('Live streaming')->assertSee('Wedding content creator')->assertSee('Photo + Video');

        $this->assertSorotanFields('dokumentasi', ['doc_type', 'service_area', 'specs.duration_min']);

        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'dok-sorotan', 'category_id' => $this->category('dokumentasi')->id]))
            ->call('create')->assertHasNoFormErrors();
        $vendor = Vendor::where('slug', 'dok-sorotan')->sole();

        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->fillForm(['doc_type' => 'Photo, Video', 'service_area' => 'Mobile', 'specs.duration_min' => 4, 'specs.delivery_days' => 7])
            ->call('save')->assertHasNoFormErrors();

        $vendor->refresh();
        $this->assertSame('Photo, Video', $vendor->doc_type);
        $this->assertSame('Mobile', $vendor->service_area);
        $this->assertSame(4, (int) $vendor->specs['duration_min']);
        $facts = $this->facts($this->get('/wedding/dokumentasi/dok-sorotan')->assertOk()->getContent());
        $this->assertSame([['Tipe', 'Photo, Video'], ['Area layanan', 'Mobile'], ['Minimal durasi', '4 jam']], $facts);
    }

    public function test_audio_visual_sorotan_fields_are_visible_and_saved(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('av-produksi')->id])
            ->assertFormFieldIsVisible('av_scope')->assertFormFieldIsVisible('cap_max')
            ->assertFormFieldIsHidden('cap_min')
            ->assertFormFieldIsVisible('setting')->assertFormFieldIsVisible('av_operator')
            ->assertFormFieldIsHidden('halal')->assertFormFieldIsHidden('doc_type')->assertFormFieldIsHidden('service_area')
            ->assertFormFieldIsHidden('catering_type')
            ->assertSee('Sound only')->assertSee('Lighting only')->assertSee('LED / visual')->assertSee('Staging / rigging')->assertSee('Full AV package')
            ->assertSee('Included')->assertSee('Not included');

        $this->assertSorotanFields('av-produksi', ['av_scope', 'cap_max', 'setting', 'av_operator']);

        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'av-sorotan', 'category_id' => $this->category('av-produksi')->id]))
            ->call('create')->assertHasNoFormErrors();
        $vendor = Vendor::where('slug', 'av-sorotan')->sole();

        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->fillForm(['av_scope' => 'Full AV package', 'cap_min' => 100, 'cap_max' => 500, 'setting' => 'both', 'av_operator' => 'included'])
            ->call('save')->assertHasNoFormErrors();

        $vendor->refresh();
        $this->assertSame('Full AV package', $vendor->av_scope);
        $this->assertEquals(1, $vendor->av_operator);
        $this->assertSame('both', $vendor->setting);

        $facts = $this->facts($this->get('/wedding/av-produksi/av-sorotan')->assertOk()->getContent());
        $this->assertSame([
            ['Layanan', 'Full AV package'],
            ['Kapasitas', '500 tamu'],
            ['Tipe', 'Indoor + outdoor'],
            ['Operator', 'Included'],
        ], $facts);

        // Filter tipe dan kapasitas juga berlaku untuk AV.
        $this->get('/wedding/av-produksi?tipe=indoor')->assertOk()->assertSee('av-sorotan');
        $this->get('/wedding/av-produksi?tipe=outdoor')->assertOk()->assertSee('av-sorotan');
        $this->get('/wedding/av-produksi?kapasitas=150-300')->assertOk()->assertSee('av-sorotan');

        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->fillForm(['av_operator' => 'excluded'])->call('save')->assertHasNoFormErrors();
        $this->assertEquals(0, $vendor->fresh()->av_operator);
        $this->assertContains(['Operator', 'Not included'], $this->facts($this->get('/wedding/av-produksi/av-sorotan')->assertOk()->getContent()));
    }

    public function test_av_scope_is_a_select_and_legacy_value_survives_edit_and_save(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('av-produksi')->id])
            ->assertFormFieldExists('av_scope');

        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'av-lama', 'category_id' => $this->category('av-produksi')->id]))
            ->call('create')->assertHasNoFormErrors();
        $vendor = Vendor::where('slug', 'av-lama')->sole();
        // Nilai lama di luar daftar pilihan bawaan.
        $vendor->update(['av_scope' => 'Sound + Lightning']);

        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->assertFormSet(['av_scope' => 'Sound + Lightning'])
            ->assertSee('Sound + Lightning')
            ->fillForm(['cap_max' => 300, 'setting' => 'indoor'])
            ->call('save')->assertHasNoFormErrors();

        $vendor->refresh();
        $this->assertSame('Sound + Lightning', $vendor->av_scope);
        $this->assertSame(300, (int) $vendor->cap_max);

        $facts = $this->facts($this->get('/wedding/av-produksi/av-lama')->assertOk()->getContent());
        $this->assertContains(['Layanan', 'Sound + Lightning'], $facts);
        $this->assertContains(['Kapasitas', '300 tamu'], $facts);
    }

    public function test_souvenir_sorotan_fields_are_visible_and_saved(): void
    {
        CatalogDefaults::souvenir();

        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('souvenir')->id])
            ->assertFormFieldIsVisible('souvenir_type')->assertFormFieldIsVisible('specs.min_order')->assertFormFieldIsVisible('souvenir_customization')
            ->assertFormFieldIsHidden('cap_min')->assertFormFieldIsHidden('cap_max')
            ->assertFormFieldIsHidden('catering_type')->assertFormFieldIsHidden('av_scope')
            ->assertSee('Souvenir Dikirim')->assertSee('Souvenir + Booth');

        $this->assertSorotanFields('souvenir', ['souvenir_type', 'specs.min_order', 'souvenir_customization']);

        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'souvenir-sorotan', 'category_id' => $this->category('souvenir')->id]))
            ->call('create')->assertHasNoFormErrors();
        $vendor = Vendor::where('slug', 'souvenir-sorotan')->sole();

        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->fillForm(['souvenir_type' => 'Souvenir + Booth', 'specs.min_order' => 50, 'souvenir_customization' => 'yes', 'specs.production_days' => 10])
            ->call('save')->assertHasNoFormErrors();

        $vendor->refresh();
        $this->assertSame('Souvenir + Booth', $vendor->souvenir_type);
        $this->assertEquals(1, $vendor->souvenir_customization);

        $html = $this->get('/wedding/souvenir/souvenir-sorotan')->assertOk()->getContent();
        $this->assertSame([
            ['Tipe', 'Souvenir + Booth'],
            ['Minimum order', '50 pcs'],
            ['Kustomisasi', 'Ya'],
        ], $this->facts($html));
    }

    public function test_only_the_listed_fields_reach_the_fact_box_for_each_category(): void
    {
        $catering = Vendor::where('slug', 'boga-mahardika')->sole();
        $catering->update(['cap_min' => 150, 'cap_max' => 1000, 'halal' => 'certified', 'open_from' => '08:00', 'open_to' => '20:00',
            'catering_type' => 'Prasmanan', 'service_style_text' => 'Buffet', 'specs' => ['takeout_max' => 200, 'waiter_ratio' => 25]]);
        $this->assertSame(
            ['Halal', 'Takeout maksimal', 'Minimum order', 'Service style'],
            array_column(Copy::facts(Catalog::vendor('boga-mahardika')), 0)
        );
        $this->assertContains(['Tipe katering', 'Prasmanan'], Copy::facilities(Catalog::vendor('boga-mahardika')));

        // Tidak ada field Sorotan kategori lain yang bocor ke vendor kategori ini.
        $row = ['setting' => 'indoor', 'serviceArea' => 'X', 'cap' => [100, 500], 'avScope' => 'Sound only', 'docType' => 'Photo',
            'hours' => '08.00–22.00', 'specs' => ['duration_min' => 4]] + Catalog::vendor('selaras-entertainment');
        $this->assertSame(['Tipe', 'Minimal durasi', 'Area layanan'], array_column(Copy::facts(['entertainmentType' => 'DJ'] + $row), 0));
        $this->assertSame(['Layanan', 'Kapasitas', 'Tipe', 'Operator'], array_column(Copy::facts(['cat' => 'av-produksi', 'avOperator' => true] + $row), 0));
        $this->assertSame(['Tipe', 'Area layanan', 'Minimal durasi'], array_column(Copy::facts(['cat' => 'dokumentasi'] + $row), 0));
    }
}
