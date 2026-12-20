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
use Tests\Support\AssertsSorotanFields;
use Tests\Support\CompletesVendors;
use Tests\TestCase;

/** Sorotan per kategori: Catering, Dokumentasi, Audio Visual, dan Souvenir punya daftar field sendiri yang tetap. */
class SorotanCategoriesTest extends TestCase
{
    use AssertsSorotanFields;
    use CompletesVendors;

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

    public function test_venue_and_eo_sorotan_fields_are_exactly_as_before(): void
    {
        // Venue: jam operasional, kapasitas, tipe, minimum jam sewa, kapasitas dari.
        $this->assertSorotanFields('venue', ['open_from', 'open_to', 'cap_max', 'setting', 'specs.duration_hours', 'cap_min']);
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('venue')->id])
            ->assertFormFieldIsVisible('open_from')->assertFormFieldIsVisible('open_to')
            ->assertFormFieldIsVisible('cap_max')->assertFormFieldIsVisible('cap_min')
            ->assertFormFieldIsVisible('setting')->assertFormFieldIsVisible('specs.duration_hours')
            ->assertFormFieldIsHidden('halal')->assertFormFieldIsHidden('av_scope');

        // EO: hanya Skala acara dari (cap_min).
        $this->assertSorotanFields('eo', ['cap_min']);
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('eo')->id])
            ->assertFormFieldIsVisible('cap_min')
            ->assertFormFieldIsHidden('open_from')->assertFormFieldIsHidden('open_to')
            ->assertFormFieldIsHidden('cap_max')->assertFormFieldIsHidden('setting');
    }

    public function test_catering_sorotan_fields_are_visible_and_saved(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('catering')->id])
            ->assertFormFieldIsVisible('halal')->assertFormFieldIsVisible('cap_min')
            ->assertFormFieldIsVisible('service_style_text')
            ->assertFormFieldDoesNotExist('specs.takeout_max')
            ->assertFormFieldIsHidden('cap_max')->assertFormFieldIsHidden('specs.duration_min')->assertFormFieldIsHidden('service_area')
            ->assertFormFieldIsHidden('entertainment_type')->assertFormFieldIsHidden('styling_type')
            ->assertSee('Self service')->assertSee('Buffet')->assertSee('Full service')->assertSee('Stall');

        $this->assertSorotanFields('catering', ['halal', 'cap_min', 'service_style_text']);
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
                'halal' => 'certified', 'cap_min' => 100, 'catering_type' => 'Prasmanan',
                'service_style_text' => 'Buffet', 'cap_max' => 1000, 'specs.dp_percent' => 30,
            ])
            ->call('save')->assertHasNoFormErrors();

        $vendor->refresh();
        $this->assertSame('certified', $vendor->halal);
        $this->assertSame('Buffet', $vendor->service_style_text);
        $this->assertSame('Prasmanan', $vendor->catering_type);

        $html = $this->get('/wedding/catering/catering-sorotan')->assertOk()->getContent();
        $this->assertSame([
            ['Halal', 'Certified'],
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

    public function test_saving_a_catering_vendor_keeps_a_stored_takeout_max(): void
    {
        $vendor = Vendor::where('slug', 'boga-mahardika')->sole();
        $this->completeVendor($vendor);
        $vendor->update(['specs' => ['takeout_max' => 200, 'waiter_ratio' => 25, 'dp_percent' => 30]]);

        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->assertFormFieldDoesNotExist('specs.takeout_max')
            ->fillForm(['cap_min' => 150, 'service_style_text' => 'Buffet'])
            ->call('save')->assertHasNoFormErrors();

        $vendor->refresh();
        $this->assertSame(200, (int) $vendor->specs['takeout_max'], 'specs.takeout_max tersimpan tetap ada');
        $this->assertSame(25, (int) $vendor->specs['waiter_ratio']);
        $this->assertSame(150, (int) $vendor->cap_min);
        // Takeout maksimal tidak tampil di kotak fakta (Sorotan) maupun Fasilitas.
        $this->assertNotContains('Takeout maksimal', array_column(Copy::facts(Catalog::vendor('boga-mahardika')), 0));
        $this->assertNotContains('Takeout maksimal', array_column(Copy::facilities(Catalog::vendor('boga-mahardika')), 0));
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
            ->assertFormFieldIsVisible('specs.duration_min')
            ->assertFormFieldIsHidden('halal')->assertFormFieldIsHidden('doc_type')->assertFormFieldIsHidden('service_area')
            ->assertFormFieldIsHidden('catering_type')
            ->assertSee('Sound only')->assertSee('Lighting only')->assertSee('LED / visual')->assertSee('Staging / rigging')->assertSee('Full AV package')
            ->assertSee('Included')->assertSee('Not included')
            ->assertSee('Minimal durasi')->assertSee('Lama sewa minimum yang sudah termasuk di harga mulai.');

        $this->assertSorotanFields('av-produksi', ['av_scope', 'cap_max', 'setting', 'av_operator', 'specs.duration_min']);

        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'av-sorotan', 'category_id' => $this->category('av-produksi')->id]))
            ->call('create')->assertHasNoFormErrors();
        $vendor = Vendor::where('slug', 'av-sorotan')->sole();

        Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->fillForm(['av_scope' => 'Full AV package', 'cap_min' => 100, 'cap_max' => 500, 'setting' => 'both', 'av_operator' => 'included', 'specs.duration_min' => 5])
            ->call('save')->assertHasNoFormErrors();

        $vendor->refresh();
        $this->assertSame('Full AV package', $vendor->av_scope);
        $this->assertEquals(1, $vendor->av_operator);
        $this->assertSame('both', $vendor->setting);
        $this->assertSame(5, (int) $vendor->specs['duration_min']);

        $html = $this->get('/wedding/av-produksi/av-sorotan')->assertOk()->getContent();
        $facts = $this->facts($html);
        $this->assertSame([
            ['Layanan', 'Full AV package'],
            ['Kapasitas', '500 tamu'],
            ['Tipe', 'Indoor + outdoor'],
            ['Operator', 'Included'],
        ], $facts);
        // Minimal durasi AV tampil di Fasilitas (Durasi standar), bukan di kotak fakta.
        $this->assertContains(['Durasi standar', 'Mulai 5 jam, tambahan jam dihitung per jam'], $this->facilities($html));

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
        // Opsi adalah pasangan nilai => label: KEY array = nilai yang dikirim browser.
        $expected = ['Sound only', 'Lighting only', 'LED / visual', 'Staging / rigging', 'Full AV package'];
        $this->assertSame(array_combine($expected, $expected), \App\Filament\Resources\Vendors\VendorResource::avScopeOptions($this->category('av-produksi')));
        $withLegacy = \App\Filament\Resources\Vendors\VendorResource::avScopeOptions($this->category('av-produksi'), 'Sound + Lightning');
        $this->assertSame([...$expected, 'Sound + Lightning'], array_keys($withLegacy));
        $this->assertSame([...$expected, 'Sound + Lightning'], array_values($withLegacy));

        $lw = Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $this->category('av-produksi')->id])
            ->assertFormFieldExists('av_scope');
        $options = $lw->instance()->form->getComponent('av_scope')->getOptions();
        $this->assertSame(array_combine($expected, $expected), $options);
        $this->assertSame(array_keys($options), array_values($options));

        // Memilih opsi bawaan: tersimpan apa adanya dan lolos validasi.
        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'av-pilihan', 'category_id' => $this->category('av-produksi')->id]))
            ->call('create')->assertHasNoFormErrors();
        $picked = Vendor::where('slug', 'av-pilihan')->sole();
        Livewire::test(EditVendor::class, ['record' => $picked->id])
            ->fillForm(['av_scope' => 'Sound only'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('Sound only', $picked->fresh()->av_scope);
        $this->assertContains(['Layanan', 'Sound only'], $this->facts($this->get('/wedding/av-produksi/av-pilihan')->assertOk()->getContent()));

        // Nilai di luar daftar ditolak validasi.
        Livewire::test(EditVendor::class, ['record' => $picked->id])
            ->fillForm(['av_scope' => 'Not an option'])
            ->call('save')
            ->assertHasFormErrors(['av_scope']);
        $this->assertSame('Sound only', $picked->fresh()->av_scope);

        // Nilai lama di luar daftar pilihan bawaan.
        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'av-lama', 'category_id' => $this->category('av-produksi')->id]))
            ->call('create')->assertHasNoFormErrors();
        $vendor = Vendor::where('slug', 'av-lama')->sole();
        $vendor->update(['av_scope' => 'Sound + Lightning']);

        $edit = Livewire::test(EditVendor::class, ['record' => $vendor->id])
            ->assertFormSet(['av_scope' => 'Sound + Lightning'])
            ->assertSee('Sound + Lightning');
        $legacyOptions = $edit->instance()->form->getComponent('av_scope')->getOptions();
        $this->assertSame([...$expected, 'Sound + Lightning'], array_keys($legacyOptions));
        $this->assertSame([...$expected, 'Sound + Lightning'], array_values($legacyOptions));
        $this->assertArrayHasKey('Sound + Lightning', $legacyOptions);
        // Simpan tanpa menyentuh av_scope: nilai lama tetap.
        $edit->fillForm(['cap_max' => 300, 'setting' => 'indoor'])
            ->call('save')->assertHasNoFormErrors();

        $vendor->refresh();
        $this->assertSame('Sound + Lightning', $vendor->av_scope);
        $this->assertSame(300, (int) $vendor->cap_max);

        $facts = $this->facts($this->get('/wedding/av-produksi/av-lama')->assertOk()->getContent());
        $this->assertContains(['Layanan', 'Sound + Lightning'], $facts);
        $this->assertContains(['Kapasitas', '300 tamu'], $facts);
    }

    public function test_av_vendor_with_duration_min_shows_duration_standard_in_facilities_not_facts(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm($this->base(['slug' => 'av-durasi', 'category_id' => $this->category('av-produksi')->id]))
            ->call('create')->assertHasNoFormErrors();
        $vendor = Vendor::where('slug', 'av-durasi')->sole();
        $vendor->update(['av_scope' => 'Sound only', 'specs' => ['duration_min' => 4, 'duration_max' => 6]]);

        $row = Catalog::vendor('av-durasi');
        $this->assertNotEmpty($row['specs']['duration_min'] ?? null);
        $this->assertContains(['Durasi standar', '4–6 jam, tambahan jam dihitung per jam'], Copy::facilities($row));
        $this->assertNotContains('Minimal durasi', array_column(Copy::facts($row), 0));

        $html = $this->get('/wedding/av-produksi/av-durasi')->assertOk()->getContent();
        $this->assertContains(['Durasi standar', '4–6 jam, tambahan jam dihitung per jam'], $this->facilities($html));
        $this->assertSame([['Layanan', 'Sound only']], $this->facts($html));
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
            ['Halal', 'Minimum order', 'Service style'],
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
