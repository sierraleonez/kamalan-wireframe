<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\Present;
use App\Filament\Resources\Vendors\Pages\CreateVendor;
use App\Filament\Resources\Vendors\Pages\EditVendor;
use App\Filament\Resources\Vendors\Pages\ListVendors;
use App\Filament\Resources\Vendors\VendorResource;
use App\Models\Category;
use App\Models\Occasion;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorPhoto;
use Filament\Forms\Components\Repeater;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\CompletesVendors;
use Tests\TestCase;

/** Formulir vendor bagian B: Sorotan (kotak fakta), Fasilitas (dari Rincian), vendor lama yang belum lengkap, dan kapasitas separuh. */
class VendorHighlightsTest extends TestCase
{
    use CompletesVendors;

    private const PAGE = '/wedding/venue/ballroom-kebayoran';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');   // unggahan sementara Livewire
        $this->actingAs(User::factory()->create());
        $this->completeVendor(104);
    }

    private function venue(): Vendor
    {
        return Vendor::findOrFail(104);
    }

    /** Label dan nilai kotak fakta di halaman. */
    private function facts(string $path = self::PAGE): array
    {
        preg_match_all('#<div class="fact"><div class="k">(.*?)</div><div class="v">(.*?)</div></div>#s', $this->get($path)->assertOk()->getContent(), $m, PREG_SET_ORDER);

        return array_map(fn ($x) => [html_entity_decode($x[1]), html_entity_decode($x[2])], $m);
    }

    /** Poin Fasilitas di halaman: [tebal, keterangan]. */
    private function facilities(string $path = self::PAGE): array
    {
        $html = $this->get($path)->assertOk()->getContent();
        if (! preg_match('#<h2 class="display">Fasilitas</h2>.*?<ul class="incl">(.*?)</ul>#s', $html, $sec)) {
            return [];
        }
        preg_match_all('#<b>(.*?)</b>(?: — (.*?))?</span>#s', $sec[1], $m, PREG_SET_ORDER);

        return array_map(fn ($x) => [html_entity_decode($x[1]), html_entity_decode($x[2] ?? '')], $m);
    }

    /** Venue demo tanpa satu pun rincian Fasilitas. */
    private function bareVenue(array $extra = []): void
    {
        $this->venue()->update(array_replace(['specs' => [], 'parkir' => 0, 'bus' => 0, 'rooftop' => false, 'transit' => false, 'catering_bebas' => false,
            'av' => false, 'pkp' => false, 'halal' => false, 'included' => null], $extra));
    }

    // ---- Sorotan -----------------------------------------------------------

    public function test_highlights_are_required_for_venue_only(): void
    {
        $base = ['name' => 'Sorot Baru', 'slug' => 'sorot-baru', 'area_id' => 1, 'occasions' => [Occasion::where('slug', 'wedding')->value('id')],
            'address' => 'Jl. Sorot 1', 'price' => '10.000.000', 'wa' => '628120001111', 'new_photos' => [UploadedFile::fake()->image('a.jpg', 800, 600)]];

        Livewire::test(CreateVendor::class)
            ->fillForm($base + ['category_id' => Category::where('slug', 'venue')->value('id')])
            ->call('create')
            ->assertHasFormErrors(['open_from' => 'required', 'open_to' => 'required', 'cap_max' => 'required', 'setting' => 'required', 'specs.duration_hours' => 'required']);

        // Kategori lain: bagian Sorotan tampil tapi boleh kosong; jam operasional hanya untuk venue.
        Livewire::test(CreateVendor::class)
            ->fillForm($base + ['category_id' => Category::where('slug', 'hiburan')->value('id')])
            ->assertFormFieldIsHidden('open_from')->assertFormFieldIsHidden('open_to')
            ->assertFormFieldIsHidden('setting')->assertFormFieldIsVisible('entertainment_type')
            ->assertFormFieldIsHidden('specs.duration_hours')
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertNull(Vendor::where('slug', 'sorot-baru')->sole()->open_from);

        Livewire::test(CreateVendor::class)
            ->fillForm(['name' => 'Sorot Dekorasi', 'category_id' => Category::where('slug', 'dekorasi')->value('id')])
            ->assertFormFieldIsVisible('setting')->assertFormFieldIsVisible('service_area')
            ->assertFormFieldIsVisible('decor_installation')->assertFormFieldIsVisible('decor_customization')
            ->assertFormFieldIsHidden('entertainment_type')->assertFormFieldIsHidden('styling_type')->assertFormFieldIsHidden('home_service');
        $this->assertNull(Vendor::where('slug', 'sorot-baru')->sole()->setting);
    }

    public function test_opening_hours_come_as_a_pair_for_venue(): void
    {
        // Venue: jam operasional wajib berpasangan.
        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['open_from' => '09:00', 'open_to' => null])
            ->call('save')
            ->assertHasFormErrors(['open_to' => 'required']);

        // Kategori lain tidak punya jam operasional di form; isian format miringnya diabaikan.
        $id = Vendor::whereHas('category', fn ($q) => $q->where('slug', 'hiburan'))->value('id');
        $this->completeVendor($id);
        Livewire::test(EditVendor::class, ['record' => $id])
            ->assertFormFieldIsHidden('open_from')->assertFormFieldIsHidden('open_to')
            ->fillForm(['open_from' => '09:00', 'open_to' => '17:00'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull(Vendor::find($id)->open_from);
        $this->assertNull(Vendor::find($id)->open_to);
    }

    public function test_facts_box_shows_exactly_the_filled_highlights(): void
    {
        $this->venue()->update(['open_from' => '08:00', 'open_to' => '22:30', 'cap_min' => 100, 'cap_max' => 450, 'setting' => 'both', 'specs' => ['duration_hours' => 5]]);
        $this->assertSame([
            ['Jam operasional', '08.00–22.30'], ['Kapasitas', '100–450 orang'], ['Tipe', 'Indoor + outdoor'], ['Minimum jam sewa', '5 jam'],
        ], $this->facts());

        // Hanya yang terisi: tanpa jam operasional dan tanpa jam sewa, tanpa baris kosong.
        $this->venue()->update(['open_from' => null, 'open_to' => null, 'specs' => []]);
        $this->assertSame([['Kapasitas', '100–450 orang'], ['Tipe', 'Indoor + outdoor']], $this->facts());

        // Hanya kapasitas maksimal: "Kapasitas maksimal". Jam operasional baru tampil kalau dari dan sampai sama-sama ada.
        $this->venue()->update(['open_from' => '08:00', 'cap_min' => null]);
        $this->assertSame([['Kapasitas maksimal', '450 orang'], ['Tipe', 'Indoor + outdoor']], $this->facts());
    }

    public function test_hours_save_from_the_admin_form_and_show_on_the_page(): void
    {
        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['open_from' => '07:30', 'open_to' => '23:00', 'setting' => 'outdoor', 'cap_min' => 100, 'cap_max' => 250, 'specs.duration_hours' => 4])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([['Jam operasional', '07.30–23.00'], ['Kapasitas', '100–250 orang'], ['Tipe', 'Outdoor'], ['Minimum jam sewa', '4 jam']], $this->facts());
    }

    public function test_non_venue_shows_only_its_own_sorotan_fields(): void
    {
        $slug = 'selaras-entertainment';
        $vendor = Vendor::where('slug', $slug)->sole();
        $vendor->update(['open_from' => '10:00', 'open_to' => '23:00', 'entertainment_type' => 'Band', 'specs' => ['duration_min' => 3, 'dp_percent' => 30]]);
        // Jam operasional, DP, dan fakta lain di luar daftar Sorotan hiburan tidak ikut kotak fakta.
        $this->assertSame([
            ['Tipe', 'Band'],
            ['Minimal durasi', '3 jam'],
        ], $this->facts('/wedding/hiburan/'.$slug));

        $vendor->update(['entertainment_type' => null, 'specs' => []]);
        $this->assertSame([], $this->facts('/wedding/hiburan/'.$slug));
    }

    public function test_catering_and_eo_show_only_their_listed_sorotan_fields(): void
    {
        $catering = Vendor::where('slug', 'boga-mahardika')->sole();
        $catering->update(['cap_min' => 150, 'cap_max' => 1000, 'halal' => 'certified', 'catering_type' => 'Prasmanan',
            'service_style_text' => 'Buffet', 'specs' => ['takeout_max' => 200, 'waiter_ratio' => 25, 'dp_percent' => 30]]);
        // Halal Certified, minimum order, service style; tipe katering ada di Fasilitas, kapasitas biasa/DP tidak ikut.
        $this->assertSame([
            ['Halal', 'Certified'],
            ['Minimum order', '150 pax'],
            ['Service style', 'Buffet'],
        ], $this->facts('/wedding/catering/boga-mahardika'));
        $this->assertContains(['Tipe katering', 'Prasmanan'], $this->facilities('/wedding/catering/boga-mahardika'));

        // Halal "unknown" tidak ditampilkan.
        $catering->update(['halal' => 'unknown']);
        $this->assertNotContains('Halal', array_column($this->facts('/wedding/catering/boga-mahardika'), 0));
        $catering->update(['halal' => 'no']);
        $this->assertContains(['Halal', 'No'], $this->facts('/wedding/catering/boga-mahardika'));

        $eo = Vendor::where('slug', 'gita-event')->sole();
        $eo->update(['cap_min' => null, 'cap_max' => 800, 'av' => true, 'pkp' => true]);
        $this->assertSame([], $this->facts('/wedding/eo/gita-event'));
    }

    public function test_overnight_hours_render_as_entered(): void
    {
        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['open_from' => '22:00', 'open_to' => '02:00'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertContains(['Jam operasional', '22.00–02.00'], $this->facts());
    }

    // ---- Fasilitas ---------------------------------------------------------

    public function test_facilities_are_built_from_the_old_detail_fields(): void
    {
        $this->bareVenue(['parkir' => 40, 'bus' => 2, 'rooftop' => true, 'specs' => ['corkage' => 30, 'overtime' => 4.5, 'dp_percent' => 25]]);

        $this->assertSame([
            ['Parkir', '40 mobil, 2 bus'],
            ['Rooftop', 'Ada area rooftop'],
            ['Bawa catering sendiri', 'Dikenakan biaya Rp 30 rb per pax'],
            ['Overtime', 'Rp 4,5 jt per jam di luar jam sewa'],
            ['DP', '25% untuk mengunci tanggal'],
        ], $this->facilities());
    }

    public function test_toggles_become_lines_and_off_or_empty_ones_are_hidden(): void
    {
        $this->bareVenue(['transit' => true, 'catering_bebas' => true, 'av' => true, 'pkp' => true, 'specs' => ['corkage' => 30]]);
        $labels = array_column($this->facilities(), 0);
        // Catering bebas menggantikan biaya bawa catering sendiri.
        $this->assertSame(['Ruang transit', 'Catering bebas', 'Sound & lighting', 'Faktur pajak'], $labels);

        $this->venue()->update(['transit' => false, 'av' => false]);
        $this->assertSame(['Catering bebas', 'Faktur pajak'], array_column($this->facilities(), 0));

        // Parkir hanya mobil, atau hanya bus.
        $this->venue()->update(['parkir' => 10, 'bus' => 0]);
        $this->assertContains(['Parkir', '10 mobil'], $this->facilities());
        $this->venue()->update(['parkir' => 0, 'bus' => 3]);
        $this->assertContains(['Parkir', '3 bus'], $this->facilities());
    }

    public function test_other_categories_have_their_own_lines(): void
    {
        $catering = Vendor::where('slug', 'boga-mahardika')->sole();
        $catering->update(['halal' => 'certified', 'pkp' => false, 'specs' => ['waiter_ratio' => 20, 'tasting_people' => 3]]);
        // Halal, service style, dan minimum order ada di Sorotan; tipe katering ada di Fasilitas.
        $this->assertSame([['Pramusaji', 'Satu pramusaji untuk setiap 20 tamu'], ['Tes rasa', 'Gratis untuk 3 orang']],
            $this->facilities('/wedding/catering/boga-mahardika'));
    }

    public function test_catering_type_shows_in_facilities_and_service_style_in_highlights(): void
    {
        $catering = Vendor::where('slug', 'boga-mahardika')->sole();
        $catering->update(['catering_type' => 'Prasmanan', 'service_style' => ['Buffet', 'Stall']]);

        $this->assertContains(['Service style', 'Buffet, Stall'], $this->facts('/wedding/catering/boga-mahardika'));
        $this->assertNotContains('Tipe katering', array_column($this->facts('/wedding/catering/boga-mahardika'), 0));
        $this->assertContains(['Tipe katering', 'Prasmanan'], $this->facilities('/wedding/catering/boga-mahardika'));
    }

    public function test_admin_can_fill_catering_type_and_service_style(): void
    {
        $this->completeVendor(520);
        $slug = Vendor::find(520)->slug;

        Livewire::test(EditVendor::class, ['record' => 520])
            ->assertFormFieldExists('catering_type')
            ->assertFormFieldExists('service_style_text')
            ->fillForm(['catering_type' => 'Box', 'service_style_text' => 'Self service'])
            ->call('save')
            ->assertHasNoFormErrors();

        $catering = Vendor::find(520);
        $this->assertSame('Box', $catering->catering_type);
        $this->assertSame('Self service', $catering->service_style_text);
        $this->assertContains(['Service style', 'Self service'], app(\App\Catalog\Copy::class)::facts(Catalog::vendor($slug)));
        $this->assertContains(['Tipe katering', 'Box'], app(\App\Catalog\Copy::class)::facilities(Catalog::vendor($slug)));
        $this->assertNotContains('Tipe katering', array_column(app(\App\Catalog\Copy::class)::facts(Catalog::vendor($slug)), 0));
    }

    // ---- Bagian Harga (setelah Sorotan) --------------------------------------

    public function test_price_fields_are_in_their_own_section_after_sorotan(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => Category::where('slug', 'venue')->value('id')])
            ->assertFormFieldIsVisible('price')->assertFormFieldIsVisible('price_note');

        // Tanpa kategori dipilih, bagian Harga tersembunyi.
        Livewire::test(CreateVendor::class)->assertFormFieldIsHidden('price')->assertFormFieldIsHidden('price_note');

        // Urutan bagian: Harga langsung setelah Sorotan, dan harga tidak lagi di dalam Sorotan.
        $lw = Livewire::test(CreateVendor::class)->fillForm(['category_id' => Category::where('slug', 'venue')->value('id')]);
        $form = $lw->instance()->form;
        $sections = array_values(array_filter($form->getComponents(withHidden: true), fn ($c) => $c instanceof \Filament\Schemas\Components\Section));
        $titles = array_map(fn ($s) => $s->getHeading(), $sections);
        $sorotan = array_search('Sorotan', $titles, true);
        $this->assertSame('Harga', $titles[$sorotan + 1]);
        $inFields = fn ($section) => array_map(fn ($c) => $c instanceof \Filament\Forms\Components\Field ? $c->getName() : null,
            $section->getChildComponents());
        $this->assertNotContains('price', $inFields($sections[$sorotan]));
        $this->assertNotContains('price_note', $inFields($sections[$sorotan]));
        $this->assertContains('price', $inFields($sections[$sorotan + 1]));
        $this->assertContains('price_note', $inFields($sections[$sorotan + 1]));
    }

    public function test_creating_a_vendor_still_requires_a_price(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm($this->newVendorData(['price' => '']))
            ->call('create')
            ->assertHasFormErrors(['price' => 'required']);
    }

    public function test_free_form_points_come_after_the_derived_lines(): void
    {
        $this->bareVenue(['parkir' => 10, 'included' => [['label' => 'Kursi tiffany', 'note' => '300 unit'], ['label' => 'Genset', 'note' => '']]]);

        $this->assertSame([['Parkir', '10 mobil'], ['Kursi tiffany', '300 unit'], ['Genset', '']], $this->facilities());
    }

    public function test_empty_facilities_hide_the_whole_section_including_its_note(): void
    {
        $this->bareVenue();

        $this->get(self::PAGE)->assertOk()->assertDontSee('Fasilitas</h2>', false)->assertDontSee('Rincian dari pengelola')->assertDontSee('Yang termasuk');

        $this->venue()->update(['rooftop' => true]);
        $this->get(self::PAGE)->assertSee('Fasilitas</h2>', false)->assertSee('Rincian dari pengelola');
    }

    public function test_admin_shows_facilities_with_the_old_details_and_the_repeater(): void
    {
        Livewire::test(EditVendor::class, ['record' => 104])
            ->assertSee('Fasilitas')->assertSee('Sorotan')->assertDontSee('Yang termasuk')->assertDontSee('Rincian Venue')
            ->assertFormFieldExists('included')->assertFormFieldExists('parkir')->assertFormFieldExists('rooftop')->assertFormFieldExists('specs.corkage');
    }

    public function test_free_form_facility_saved_in_the_admin_shows_on_the_page(): void
    {
        $this->bareVenue();
        $undo = Repeater::fake();
        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['included' => [['label' => 'Kursi tiffany', 'note' => '300 unit']], 'parkir' => 25, 'rooftop' => true, 'specs.duration_hours' => 6])
            ->call('save')
            ->assertHasNoFormErrors();
        $undo();

        $this->assertSame([['Parkir', '25 mobil'], ['Rooftop', 'Ada area rooftop'], ['Kursi tiffany', '300 unit']], $this->facilities());
        // Rincian yang dikosongkan tidak diisi default lagi.
        $this->assertArrayNotHasKey('corkage', Vendor::find(104)->specs ?? []);
    }

    public function test_filters_and_tags_still_read_the_same_fields(): void
    {
        $this->venue()->update(['catering_bebas' => true, 'transit' => true, 'parkir' => 150, 'setting' => 'indoor']);
        $this->get('/wedding/venue/jakarta-selatan?catering-bebas=1&ruang-transit=1&parkir-100=1&tipe=indoor')->assertOk()->assertSee('Ballroom Kebayoran');
        $this->get(self::PAGE)->assertSee('<span class="tag">Catering bebas</span>', false)->assertSee('<span class="tag">Ruang transit</span>', false)->assertSee('<span class="tag">Indoor</span>', false);
        $this->venue()->update(['parkir' => 50]);
        $this->get('/wedding/venue/jakarta-selatan?parkir-100=1')->assertDontSee('Ballroom Kebayoran');
    }

    // ---- Vendor lama yang belum lengkap -------------------------------------

    public function test_incomplete_filter_and_icon_find_vendors_without_address_or_photo(): void
    {
        $done = $this->venue();
        // Vendor demo semuanya belum lengkap; lengkapi semua dulu, lalu bolongi tiga.
        Vendor::query()->update(['address' => 'Jl. Contoh No. 1']);
        Vendor::whereHas('category', fn ($q) => $q->where('slug', 'venue'))->get()->each->update([
            'open_from' => '08:00', 'open_to' => '22:00', 'setting' => 'indoor', 'cap_max' => 300, 'specs' => ['duration_hours' => 6],
        ]);
        VendorPhoto::insert(Vendor::whereDoesntHave('vendorPhotos')->pluck('id')->map(fn ($id) => ['vendor_id' => $id, 'path' => 'content/vendors/'.$id.'/seed', 'width' => 900, 'height' => 600, 'sort' => 1])->all());
        [$a, $b, $c] = Vendor::where('id', '!=', 104)->orderBy('id')->limit(3)->pluck('id')->all();
        $noAddress = Vendor::findOrFail($a);
        $noAddress->update(['address' => null]);
        $noPhoto = Vendor::findOrFail($b);
        $noPhoto->vendorPhotos()->delete();
        $noBoth = Vendor::findOrFail($c);
        $noBoth->update(['address' => '']);
        $noBoth->vendorPhotos()->delete();

        Livewire::test(ListVendors::class)
            ->filterTable('incomplete', true)
            ->assertCanSeeTableRecords([$noAddress, $noPhoto, $noBoth])
            ->assertCanNotSeeTableRecords([$done, Vendor::where('id', '>', $c)->where('id', '!=', 104)->first()])
            ->assertCountTableRecords(3)
            ->assertTableColumnStateSet('incomplete', true, $noAddress)
            ->assertTableColumnStateSet('incomplete', true, $noPhoto)
            ->assertTableColumnStateSet('incomplete', true, $noBoth);

        $this->assertSame([], VendorResource::missing($done->loadCount('vendorPhotos')));

        // Venue: Sorotan wajib yang kosong juga membuatnya "belum lengkap" (daftar dan filter sejalan).
        $done->update(['open_from' => null, 'setting' => null, 'cap_max' => null, 'specs' => []]);
        $this->assertSame(['jam operasional', 'kapasitas maksimal', 'tipe', 'minimum jam sewa'], VendorResource::missing($done->fresh()->loadCount('vendorPhotos')));
        Livewire::test(ListVendors::class)->filterTable('incomplete', true)->assertCanSeeTableRecords([$done, $noAddress])->assertCountTableRecords(4);
        $done->update(['open_from' => '08:00', 'setting' => 'indoor', 'cap_max' => 300, 'specs' => ['duration_hours' => 6]]);
        Livewire::test(ListVendors::class)->filterTable('incomplete', true)->assertCountTableRecords(3);
        $done->update(['specs' => ['corkage' => 25]]);   // tanpa minimum jam sewa saja
        $this->assertSame(['minimum jam sewa'], VendorResource::missing($done->fresh()->loadCount('vendorPhotos')));
        Livewire::test(ListVendors::class)->filterTable('incomplete', true)->assertCountTableRecords(4);
        $done->update(['specs' => ['duration_hours' => 6]]);
        $this->assertSame(['alamat'], VendorResource::missing($noAddress->loadCount('vendorPhotos')));
        $this->assertSame(['foto'], VendorResource::missing($noPhoto->loadCount('vendorPhotos')));
        $this->assertSame(['alamat', 'foto'], VendorResource::missing($noBoth->loadCount('vendorPhotos')));
    }

    // ---- Kapasitas separuh ---------------------------------------------------

    public function test_half_filled_capacity_reads_min_or_max(): void
    {
        $v = fn () => Catalog::vendor('ballroom-kebayoran');

        $this->venue()->update(['cap_min' => 120, 'cap_max' => null]);
        $this->assertSame('min. 120 pax', Present::capText($v(), 'wedding'));
        $this->get('/wedding/venue/jakarta-selatan')->assertSee('min. 120 pax');

        $this->venue()->update(['cap_min' => null, 'cap_max' => 480]);
        $this->assertSame('s.d. 480 pax', Present::capText($v(), 'wedding'));
        $this->get('/wedding/venue/jakarta-selatan')->assertSee('s.d. 480 pax');

        $this->venue()->update(['cap_min' => 120, 'cap_max' => 480]);
        $this->assertSame('120–480 pax', Present::capText($v(), 'wedding'));

        // Hanya cap_max terisi lolos validasi formulir.
        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['cap_min' => null, 'cap_max' => 400])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_vendor_without_capacity_is_left_out_of_a_capacity_filtered_listing(): void
    {
        $other = Vendor::where('slug', 'taman-cilandak')->sole();
        $other->update(['cap_min' => 100, 'cap_max' => 400, 'area_id' => $this->venue()->area_id]);
        $this->venue()->update(['cap_min' => 100, 'cap_max' => 400]);

        $url = '/wedding/venue/jakarta-selatan?kapasitas=300-500';
        $this->get($url)->assertSee('Ballroom Kebayoran')->assertSee('Taman Cilandak');

        $this->venue()->update(['cap_min' => null, 'cap_max' => null]);
        $this->get($url)->assertOk()->assertDontSee('Ballroom Kebayoran')->assertSee('Taman Cilandak');

        // Tanpa filter ia tetap ada, tanpa teks kapasitas.
        $this->get('/wedding/venue/jakarta-selatan')->assertSee('Ballroom Kebayoran');

        // Separuh kosong dianggap terbuka di sisi yang kosong, jadi tetap lolos.
        $this->venue()->update(['cap_min' => null, 'cap_max' => 450]);
        $this->get($url)->assertSee('Ballroom Kebayoran');
    }

    // ---- Foto sementara saat membuat vendor (rollback) -----------------------

    /** Unggahan sementara dari kotak foto (TemporaryUploadedFile). */
    private function tempUpload($livewire): \Livewire\Features\SupportFileUploads\TemporaryUploadedFile
    {
        return array_values($livewire->get('data.new_photos'))[0];
    }

    public function test_rollback_keeps_the_temporary_uploads_and_sends_no_notification(): void
    {
        // Foto sudah ditulis ke disk media, lalu ada yang gagal sebelum commit.
        VendorPhoto::created(fn () => throw new \LogicException('gagal setelah foto tersimpan'));
        \Illuminate\Support\Facades\Http::fake(['bad.example.test/*' => \Illuminate\Support\Facades\Http::response('<html>bukan gambar</html>', 200)]);

        $lw = Livewire::test(CreateVendor::class)
            ->fillForm($this->newVendorData(['new_photos' => [UploadedFile::fake()->image('depan.jpg', 1200, 800)], 'new_photo_urls' => 'https://bad.example.test/x']));
        $tmp = $this->tempUpload($lw);
        $this->assertTrue($tmp->exists());

        try {
            $lw->call('create');
            $this->fail('Seharusnya melempar');
        } catch (\LogicException) {
        }

        $this->assertNull(Vendor::where('slug', 'sorot-baru')->first(), 'vendor di-rollback');
        $this->assertTrue($tmp->exists(), 'unggahan sementara masih ada untuk dicoba lagi');
        $lw->assertNotNotified();
    }

    public function test_temporary_uploads_are_deleted_and_notice_sent_after_a_successful_create(): void
    {
        \Illuminate\Support\Facades\Http::fake(['bad.example.test/*' => \Illuminate\Support\Facades\Http::response('<html>bukan gambar</html>', 200)]);

        $lw = Livewire::test(CreateVendor::class)
            ->fillForm($this->newVendorData(['new_photos' => [UploadedFile::fake()->image('depan.jpg', 1200, 800)], 'new_photo_urls' => 'https://bad.example.test/x']));
        $tmp = $this->tempUpload($lw);
        $this->assertTrue($tmp->exists());

        $lw->call('create')->assertHasNoFormErrors()->assertNotified('Sebagian foto tidak tersimpan');

        $this->assertSame(1, Vendor::where('slug', 'sorot-baru')->sole()->vendorPhotos()->count());
        $this->assertFalse($tmp->exists(), 'dibuang setelah commit');
    }

    private function newVendorData(array $extra = []): array
    {
        return array_replace(['name' => 'Sorot Baru', 'slug' => 'sorot-baru', 'category_id' => Category::where('slug', 'hiburan')->value('id'), 'area_id' => 1,
            'occasions' => [Occasion::where('slug', 'wedding')->value('id')], 'address' => 'Jl. Sorot 1', 'price' => '10.000.000', 'wa' => '628120001111'], $extra);
    }

    // ---- Rincian kosong tidak jadi fakta -------------------------------------

    public function test_new_vendor_with_blank_specs_states_no_unconfirmed_figures(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm($this->newVendorData(['category_id' => Category::where('slug', 'venue')->value('id'), 'open_from' => '08:00', 'open_to' => '22:00',
                'cap_max' => 300, 'setting' => 'indoor', 'specs' => ['duration_hours' => 6], 'new_photos' => [UploadedFile::fake()->image('a.jpg', 800, 600)]]))
            ->call('create')
            ->assertHasNoFormErrors();

        $v = Vendor::where('slug', 'sorot-baru')->sole();
        $this->assertSame(['duration_hours' => 6], $v->specs);
        // Teks halaman yang dikosongkan tetap kosong (tidak diisi template).
        $this->assertSame('', $v->writeup);
        $this->assertSame('', $v->price_note);
        $this->assertSame([], $v->faqs);
        // Template (Copy) untuk vendor lama tetap tidak menyebut angka yang belum dikonfirmasi.
        $row = ['specs' => ['duration_hours' => 6], 'writeup' => null] + Catalog::vendor('sorot-baru');
        $texts = Present::priceNote($row).' '.json_encode(\App\Catalog\Copy::faqs($row), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Sewa venue 6 jam', Present::priceNote($row));
        $this->assertStringNotContainsString('DP', $texts);
        $this->assertStringNotContainsString('25 rb', $texts);
        $this->assertStringNotContainsString('rb per pax', $texts);

        // Tanpa minimum jam sewa pun, catatan harga tidak menyebut jam.
        $page = $this->get('/wedding/venue/sorot-baru')->assertOk();
        $this->assertStringNotContainsString('DP ', strip_tags($page->getContent()));
        $this->assertStringNotContainsString('price-n', $page->getContent());
        $this->assertStringNotContainsString('Pertanyaan yang sering masuk', $page->getContent());
        $this->assertStringNotContainsString('<p class="lead">', $page->getContent());
        $this->assertSame([], $this->facilities('/wedding/venue/sorot-baru'));
    }

    public function test_texts_skip_lines_for_blank_specs_but_backfilled_vendors_are_unchanged(): void
    {
        $row = ['specs' => [], 'cat' => 'souvenir'] + Catalog::vendor('ballroom-kebayoran');
        $this->assertSame('', Present::capText($row, 'wedding'));
        $this->assertSame([], \App\Catalog\Copy::facts(['cap' => null, 'setting' => null, 'hours' => null] + $row));
        $this->assertSame(['Bisa cetak nama dan tanggal acara?'], array_column(\App\Catalog\Copy::faqs($row), 'q'));

        $row['specs'] = ['min_order' => 50, 'production_days' => 10];
        $this->assertSame('min. 50 pcs', Present::capText($row, 'wedding'));
        $this->assertSame([['Minimum order', '50 pcs']], \App\Catalog\Copy::facts($row));
        $this->assertContains('Berapa lama produksinya?', array_column(\App\Catalog\Copy::faqs($row), 'q'));
    }

    // ---- Daftar "Yang termasuk" lama -------------------------------------------

    public function test_migration_clears_template_lists_and_keeps_hand_edited_ones(): void
    {
        $template = [
            ['label' => 'Sewa 6 jam', 'note' => 'termasuk waktu loading dan bongkar'],
            ['label' => 'Kapasitas', 'note' => '180 round table · 240 teater · 300 berdiri'],
            ['label' => 'Sound system dan lighting dasar', 'note' => 'untuk band atau presentasi besar, bawa vendor AV'],
            ['label' => 'Parkir 40 mobil', 'note' => 'ditambah 2 bus'],
            ['label' => 'Catering dari 4 rekanan', 'note' => 'atau bawa sendiri dengan biaya 25 rb / pax'],
            ['label' => 'Overtime Rp 3,6 jt / jam', 'note' => 'di luar 6 jam sewa'],
        ];
        $venue = $this->venue();
        $venue->update(['cap_min' => 100, 'cap_max' => 300, 'price' => 45000000, 'av' => false, 'parkir' => 40, 'bus' => 2, 'catering_bebas' => false,
            'specs' => ['duration_hours' => 6, 'corkage' => 25, 'overtime' => 3.6], 'included' => $template]);

        $edited = Vendor::where('slug', 'boga-mahardika')->sole();
        $edited->update(['included' => [['label' => 'Minimum 150 pax', 'note' => 'diedit tim']]]);
        $other = Vendor::where('slug', 'gita-event')->sole();
        $other->update(['included' => [['label' => 'Rapat teknis dan rundown', 'note' => 'dua kali sebelum hari-H']]]);   // tidak sama utuh
        $stale = Vendor::where('slug', 'taman-cilandak')->sole();
        $stale->update(['included' => $template]);   // template dari angka lain: tidak cocok

        $migration = require database_path('migrations/2026_12_17_000004_clear_template_included_lists.php');
        $migration->up();
        $migration->up();   // aman diulang

        $this->assertNull($venue->fresh()->getRawOriginal('included'));
        $this->assertSame([['label' => 'Minimum 150 pax', 'note' => 'diedit tim']], $edited->fresh()->included);
        $this->assertNotNull($other->fresh()->included);
        $this->assertNotNull($stale->fresh()->included);
        $this->get(self::PAGE)->assertDontSee('Sewa 6 jam');
    }
}
