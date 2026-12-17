<?php

namespace Tests\Feature;

use App\Filament\Pages\HomeContent;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\Occasions\Pages\ManageOccasions;
use App\Models\Bundle;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Occasion;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vendor;
use Filament\Forms\Components\Repeater;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Foto beranda: hero di Konten beranda, sampul di Jenis acara, foto kotak di Kategori. */
class HomeContentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->actingAs(User::factory()->create());
    }

    private function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($im);

        return ob_get_clean();
    }

    private function newOccasion(array $extra = []): array
    {
        return $extra + [
            'name' => 'Lamaran', 'slug' => 'lamaran', 'guest' => 'tamu', 'noun' => 'lamaran', 'phrase' => 'acara lamaran',
            'pane' => 'Untuk lamaran', 'blurb' => 'Seserahan, makan bersama keluarga, dan dokumentasi.',
            'image' => UploadedFile::fake()->image('lamaran.jpg', 2000, 1300), 'image_alt' => 'Keluarga berkumpul',
            'categoryLinks' => [['category_id' => Category::where('slug', 'venue')->value('id'), 'h1' => 'Venue lamaran']],
        ];
    }

    public function test_home_content_page_has_hero_and_section_pickers(): void
    {
        $this->get('/admin/konten-beranda')->assertOk()->assertSee('Hero')->assertSee('Vendor Terbaik')->assertSee('Best Deals (paket bundle)')->assertDontSee('Kategori vendor');
        $this->get('/')->assertSee('foto acara')->assertDontSee('/storage/content/');
    }

    /** @return array<string, mixed> isian satu foto hero di repeater (FileUpload berisi [uuid => file]) */
    private function slide(array $fields): array
    {
        if (isset($fields['image'])) {
            $fields['image'] = ['f1' => $fields['image']];
        }

        return $fields + ['image' => [], 'image_url' => null, 'image_alt' => null];
    }

    private function slides(): array
    {
        return json_decode(Setting::value('home.hero_slides') ?? '[]', true);
    }

    public function test_uploaded_hero_is_resized_to_webp_and_shown(): void
    {
        $undo = Repeater::fake();
        Livewire::test(HomeContent::class)
            ->fillForm(['hero_slides' => [$this->slide(['image' => UploadedFile::fake()->image('hero.jpg', 3000, 2000), 'image_alt' => 'Resepsi di taman'])], 'hero_interval' => 5])
            ->call('save')
            ->assertHasNoErrors()->assertNotified('Konten beranda disimpan');
        $undo();

        $path = $this->slides()[0]['image'];
        $this->assertMatchesRegularExpression('#^content/beranda-hero-[0-9a-f]{10}\.webp$#', $path);
        $this->assertSame(1600, getimagesizefromstring(Storage::disk('public')->get($path))[0]);
        $this->assertSame([$path], Storage::disk('public')->allFiles('content'), 'upload asli dihapus');
        $this->get('/')->assertSee('/storage/'.$path)->assertSee('Resepsi di taman')->assertDontSee('foto acara')
            ->assertDontSee('heroCarousel')->assertDontSee('hero-dots');   // satu foto: tanpa carousel
    }

    public function test_hero_from_link_and_bad_link(): void
    {
        Http::fake([
            'img.example.test/*' => Http::response($this->png(1200, 800), 200, ['Content-Type' => 'image/png']),
            'bad.example.test/*' => Http::response('<html>bukan gambar</html>', 200),
        ]);
        $undo = Repeater::fake();

        Livewire::test(HomeContent::class)->fillForm(['hero_slides' => [$this->slide(['image_url' => 'https://bad.example.test/x'])]])->call('save')->assertNotified('Foto tidak tersimpan');
        $this->assertSame([], $this->slides());

        Livewire::test(HomeContent::class)->fillForm(['hero_slides' => [$this->slide(['image_url' => 'https://img.example.test/a.png'])]])->call('save')
            ->assertNotified('Konten beranda disimpan');
        $undo();
        Storage::disk('public')->assertExists($this->slides()[0]['image']);
    }

    public function test_hero_carousel_with_several_photos_dots_arrows_and_interval(): void
    {
        $disk = Storage::disk('public');
        foreach (['a', 'b', 'c'] as $n) {
            $disk->put("content/beranda-hero-$n.webp", 'x');
        }
        // Situs lama: satu foto di home.hero_image, jadi foto pertama di form.
        Setting::put('home.hero_image', 'content/beranda-hero-a.webp');
        Setting::put('home.hero_alt', 'Foto lama');
        Setting::put('home.hero_slides', null);
        $this->get('/')->assertSee('/storage/content/beranda-hero-a.webp');

        $undo = Repeater::fake();
        $lw = Livewire::test(HomeContent::class);
        $this->assertSame('Foto lama', array_values($lw->get('data.hero_slides'))[0]['image_alt']);
        $undo();

        // Tiga foto tersimpan; admin menghapus c, menukar urutan, dan mengganti selang waktu.
        Setting::put('home.hero_slides', json_encode([['image' => 'content/beranda-hero-a.webp', 'alt' => 'Foto lama'], ['image' => 'content/beranda-hero-b.webp', 'alt' => ''], ['image' => 'content/beranda-hero-c.webp', 'alt' => '']]));
        $undo = Repeater::fake();
        $lw = Livewire::test(HomeContent::class)
            ->set('data.hero_slides', [
                'x' => $this->slide(['image' => 'content/beranda-hero-b.webp', 'image_alt' => 'Kedua']),
                'y' => $this->slide(['image' => 'content/beranda-hero-a.webp', 'image_alt' => 'Foto lama']),
            ])
            ->fillForm(['hero_interval' => 7]);
        $lw->call('save')->assertHasNoErrors()->assertNotified('Konten beranda disimpan');
        $undo();

        $this->assertSame([['image' => 'content/beranda-hero-b.webp', 'alt' => 'Kedua'], ['image' => 'content/beranda-hero-a.webp', 'alt' => 'Foto lama']], $this->slides());
        $this->assertNull(Setting::value('home.hero_image'));
        $disk->assertMissing('content/beranda-hero-c.webp');   // dikeluarkan dari carousel → filenya dihapus
        $disk->assertExists('content/beranda-hero-a.webp');

        $this->get('/')->assertOk()
            ->assertSee('heroCarousel(2, 7)', false)
            ->assertSeeInOrder(['beranda-hero-b.webp', 'fetchpriority="high"', 'beranda-hero-a.webp', 'loading="lazy"'], false)
            ->assertSee('aria-label="Foto berikutnya"', false)
            ->assertSee('aria-label="Foto 2 dari 2"', false);
    }

    public function test_new_occasion_with_cover_goes_live(): void
    {
        $undo = Repeater::fake();
        Livewire::test(ManageOccasions::class)->callAction('create', data: $this->newOccasion())->assertHasNoActionErrors();
        $undo();

        $o = Occasion::where('slug', 'lamaran')->sole();
        $this->assertMatchesRegularExpression('#^content/acara-lamaran-[0-9a-f]{10}\.webp$#', $o->image);
        $this->assertSame(6, $o->sort); // setelah enam jenis acara awal (sort 0–5)

        $this->get('/')->assertSee('Lamaran')->assertSee('/storage/'.$o->image)->assertSee('Keluarga berkumpul');
        $this->get('/lamaran')->assertOk();

        // Vendor yang ditandai untuk jenis acara baru tampil di listing-nya.
        Vendor::find(104)->occasions()->attach($o->id);
        \App\Catalog\Catalog::flush();
        $this->get('/lamaran/venue')->assertOk()->assertSee('Venue lamaran')->assertSee('Ballroom Kebayoran');
        $this->get('/lamaran/venue/ballroom-kebayoran')->assertOk();
    }

    public function test_new_occasion_requires_a_cover_and_a_free_slug(): void
    {
        $undo = Repeater::fake();
        Livewire::test(ManageOccasions::class)
            ->callAction('create', data: $this->newOccasion(['image' => null]))
            ->assertHasActionErrors(['image' => 'required']);
        Livewire::test(ManageOccasions::class)
            ->callAction('create', data: $this->newOccasion(['slug' => 'koleksi']))
            ->assertHasActionErrors(['slug']);
        Livewire::test(ManageOccasions::class)
            ->callAction('create', data: $this->newOccasion(['slug' => 'wedding']))
            ->assertHasActionErrors(['slug']);
        $undo();

        $this->assertFalse(Occasion::where('slug', 'lamaran')->exists());
        $this->get('/lamaran')->assertNotFound();
    }

    public function test_existing_occasion_cover_is_set_in_its_form(): void
    {
        $wedding = Occasion::where('slug', 'wedding')->sole();
        Livewire::test(ManageOccasions::class)
            ->callTableAction('edit', $wedding, data: ['image' => UploadedFile::fake()->image('w.jpg', 1500, 1000)])
            ->assertHasNoTableActionErrors();

        $this->assertNotNull($path = $wedding->fresh()->image);
        $this->get('/')->assertSee('/storage/'.$path);
    }

    public function test_occasion_in_use_by_bundles_cannot_be_deleted_but_a_new_one_can(): void
    {
        $this->assertFalse(\App\Filament\Resources\Occasions\OccasionResource::canDelete(Occasion::where('slug', 'wedding')->sole()));

        $undo = Repeater::fake();
        Livewire::test(ManageOccasions::class)->callAction('create', data: $this->newOccasion());
        $undo();
        $o = Occasion::where('slug', 'lamaran')->sole();
        Livewire::test(ManageOccasions::class)->callTableAction('delete', $o);

        $this->assertNull($o->fresh());
        $this->get('/lamaran')->assertNotFound();
    }

    public function test_category_photo_is_set_in_its_form_and_can_be_removed(): void
    {
        $catering = Category::where('slug', 'catering')->sole();
        Livewire::test(ManageCategories::class)
            ->callTableAction('edit', $catering, data: ['image' => UploadedFile::fake()->image('c.jpg', 800, 600), 'image_alt' => 'Prasmanan'])
            ->assertHasNoTableActionErrors();
        $path = $catering->fresh()->image;
        $this->assertSame(500, getimagesizefromstring(Storage::disk('public')->get($path))[0]);
        $this->get('/')->assertSee('/storage/'.$path)->assertSee('Prasmanan');
        $this->get('/wedding')->assertSee('/storage/'.$path);

        Livewire::test(ManageCategories::class)->callTableAction('edit', $catering, data: ['image' => null])->assertHasNoTableActionErrors();
        $this->assertNull($catering->fresh()->image);
        Storage::disk('public')->assertMissing($path);
    }

    /** Isi repeater seperti dari browser: satu baris per pilihan. */
    private function rows(array $ids): array
    {
        return array_combine(array_map(fn ($i) => 'r'.$i, array_keys($ids)), array_map(fn ($id) => ['id' => $id], $ids));
    }

    public function test_admin_picks_which_vendors_bundles_and_collections_show_on_home(): void
    {
        $catering = Vendor::where('slug', 'boga-mahardika')->first();      // bukan venue
        $venue = Vendor::where('slug', 'taman-cilandak')->first();
        $bundle = Bundle::orderByDesc('id')->first();
        $collection = Collection::orderByDesc('id')->first();

        Livewire::test(HomeContent::class)
            ->fillForm(['vendors' => $this->rows([$catering->id, $venue->id]), 'bundles' => $this->rows([$bundle->id]), 'collections' => $this->rows([$collection->id])])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(json_encode([$catering->id, $venue->id]), Setting::value('home.vendors'));

        $html = $this->get('/')->assertOk()->getContent();
        $vendors = substr($html, strpos($html, 'Vendor Terbaik'));
        $this->assertSame(2, substr_count(substr($vendors, 0, strpos($vendors, '</div>'."\n".'</div>') ?: strlen($vendors)), 'class="card'));
        $this->assertStringContainsString('Boga Mahardika', $vendors);
        $this->get('/')->assertSeeInOrder(['Best Deals', $bundle->title, 'Vendor Terbaik', 'Boga Mahardika', 'Taman Cilandak', 'Sudah Kami Kurasi', '/koleksi/'.$collection->slug], false);

        // Reload form shows the saved picks; a deleted vendor is skipped on the site.
        $this->assertSame([$catering->id, $venue->id], array_column(array_values(Livewire::test(HomeContent::class)->get('data.vendors')), 'id'));
        $catering->delete();
        $this->get('/')->assertDontSee('Boga Mahardika')->assertSee('Taman Cilandak');
    }

    public function test_empty_picks_fall_back_to_automatic_selection(): void
    {
        Setting::put('home.vendors', json_encode([Vendor::where('slug', 'taman-cilandak')->value('id')]));
        Livewire::test(HomeContent::class)->fillForm(['vendors' => []])->call('save')->assertHasNoFormErrors();

        $this->assertNull(Setting::value('home.vendors'));
        $this->get('/')->assertOk()->assertSee('Vendor Terbaik')->assertSee('Ballroom Kebayoran');
    }

    public function test_home_texts_are_edited_in_admin_and_empty_boxes_fall_back(): void
    {
        $this->get('/admin/konten-beranda')->assertSee('Teks beranda')->assertSee('Daftarkan usaha →')->assertSee('Kosong: tidak ditampilkan');

        Livewire::test(HomeContent::class)
            ->fillForm([
                'texts.hero_title' => "Acara Rapi,\r\nHati Tenang",
                'texts.vendors_title' => 'Pilihan <b>Tim</b>',
                'texts.band_button' => '',                          // kosong → bawaan
                'texts.cats_title' => 'Kebutuhan Acaramu',          // sama dengan bawaan → tidak disimpan
            ])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(['hero_title' => "Acara Rapi,\nHati Tenang", 'vendors_title' => 'Pilihan <b>Tim</b>'], json_decode(Setting::value('home.texts'), true));
        $this->get('/')->assertOk()
            ->assertSee('<h1 class="display">Acara Rapi,<br>'."\n".'Hati Tenang</h1>', false)
            ->assertSee('Pilihan &lt;b&gt;Tim&lt;/b&gt;', false)
            ->assertSee('Daftarkan usaha →')
            ->assertDontSee('Vendor Terpercaya,');

        // Form memuat ubahan dan teks bawaan sisanya.
        Livewire::test(HomeContent::class)->assertFormSet(['texts.vendors_title' => 'Pilihan <b>Tim</b>', 'texts.band_button' => 'Daftarkan usaha →']);
    }

    public function test_hero_texts_saved_empty_stay_empty_and_are_not_shown(): void
    {
        $empty = ['texts.hero_eyebrow' => '', 'texts.hero_title' => '', 'texts.hero_lead' => '', 'texts.hero_button' => ''];
        Livewire::test(HomeContent::class)->fillForm($empty)->call('save')->assertHasNoFormErrors();

        $this->assertSame(['hero_eyebrow' => '', 'hero_title' => '', 'hero_lead' => '', 'hero_button' => ''], json_decode(Setting::value('home.texts'), true));
        Livewire::test(HomeContent::class)->assertFormSet(['texts.hero_title' => '', 'texts.hero_button' => '']);

        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('Vendor Terpercaya,', $html);
        $this->assertStringNotContainsString('Mulai jelajahi', $html);
        $this->assertStringNotContainsString('People · Ideas', $html);
    }

    public function test_home_hero_with_only_some_texts_renders_just_those(): void
    {
        Livewire::test(HomeContent::class)
            ->fillForm(['texts.hero_title' => '', 'texts.hero_button' => ''])
            ->call('save')->assertHasNoFormErrors();

        $html = $this->get('/')->assertOk()
            ->assertSee('<p class="eyebrow">People · Ideas · Places · Possibilities</p>', false)
            ->assertSee('<p class="lead">', false)
            ->assertSee('class="hero-copy"', false)
            ->assertDontSee('class="display">Vendor Terpercaya', false)
            ->assertDontSee('Mulai jelajahi')
            ->assertDontSee('hero-art--full')
            ->getContent();

        // Judul kosong: tidak ada h1 yang terlihat, tapi tetap satu h1 (nama situs) untuk pembaca layar.
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('<h1 class="sr-only">Kamalan Event Hub</h1>', $html);
        $this->assertStringNotContainsString('<a class="btn btn-navy" href="#branch">', $html);
    }

    public function test_home_hero_without_any_text_hides_the_copy_block(): void
    {
        Livewire::test(HomeContent::class)
            ->fillForm(['texts.hero_eyebrow' => '', 'texts.hero_title' => '', 'texts.hero_lead' => '', 'texts.hero_button' => ''])
            ->call('save')->assertHasNoFormErrors();

        $html = $this->get('/')->assertOk()
            ->assertDontSee('class="hero-copy"', false)
            ->assertDontSee('People · Ideas', false)
            ->assertDontSee('<p class="lead">', false)
            ->assertDontSee('href="#branch"', false)
            ->assertSee('hero-art--full', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('<h1 class="sr-only">Kamalan Event Hub</h1>', $html);
        // Bagian lain beranda tetap tampil.
        $this->assertStringContainsString('Pilih Acaramu', $html);
    }

    public function test_hero_script_can_be_empty_and_the_photo_stands_alone(): void
    {
        Livewire::test(HomeContent::class)
            ->fillForm(['texts.hero_script' => '', 'texts.hero_eyebrow' => '', 'texts.hero_title' => '', 'texts.hero_lead' => '', 'texts.hero_button' => ''])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame('', json_decode(Setting::value('home.texts'), true)['hero_script']);
        Livewire::test(HomeContent::class)->assertFormSet(['texts.hero_script' => '']);

        $html = $this->get('/')->assertOk()
            ->assertDontSee('class="script"', false)
            ->assertDontSee('Momen yang', false)
            ->assertDontSee('class="hero-copy"', false)
            ->assertSee('hero-art--full', false)
            ->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    public function test_hero_script_alone_keeps_the_copy_block_hidden_and_shows_the_text_on_photo(): void
    {
        Livewire::test(HomeContent::class)
            ->fillForm(['texts.hero_eyebrow' => '', 'texts.hero_title' => '', 'texts.hero_lead' => '', 'texts.hero_button' => '', 'texts.hero_script' => 'Akad di taman'])
            ->call('save')->assertHasNoFormErrors();

        $this->get('/')->assertOk()
            ->assertSee('<div class="script">Akad di taman</div>', false)
            ->assertDontSee('class="hero-copy"', false)
            ->assertSee('hero-art--full', false);
    }

    public function test_footer_contact_column_is_set_in_admin_and_hidden_when_empty(): void
    {
        $this->get('/')->assertDontSee('Hubungi kami')->assertDontSee('Kasih tau kami')
            ->assertSee('<p>Venue, catering, EO, dan hiburan di Jabodetabek.</p>', false);   // footer tanpa kalimat kedua

        Livewire::test(HomeContent::class)
            ->fillForm(['contact.wa' => '0812-3456-789', 'contact.email' => 'halo@kamalan.id', 'contact.ig' => '@kamalan.id', 'contact.address' => ''])
            ->call('save')->assertHasNoErrors()->assertNotified('Konten beranda disimpan');

        $this->get('/wedding')->assertOk()->assertSeeInOrder(['Hubungi kami', 'href="https://wa.me/628123456789"', 'aria-label="WhatsApp 0812-3456-789"', 'href="mailto:halo@kamalan.id"', 'aria-label="Email halo@kamalan.id"', 'href="https://instagram.com/kamalan.id"', 'aria-label="Instagram @kamalan.id"'], false)
            ->assertSee('aria-label="Instagram @kamalan.id" title="Instagram @kamalan.id" target="_blank" rel="noopener"', false)
            ->assertDontSee('href="mailto:halo@kamalan.id" target', false)
            ->assertDontSee('WhatsApp 0812-3456-789</a>', false);   // hanya ikon, teks tidak lagi jadi tautan

        // Alamat tetap teks (bukan tautan), di bawah deretan ikon; kolom kosong tidak tampil.
        Livewire::test(HomeContent::class)
            ->fillForm(['contact.wa' => '', 'contact.email' => 'halo@kamalan.id', 'contact.ig' => '', 'contact.address' => 'Jl. Melati No. 1, Jakarta'])
            ->call('save')->assertHasNoErrors();
        $this->get('/')->assertOk()->assertSee('Jl. Melati No. 1, Jakarta', false)->assertSee('aria-label="Email halo@kamalan.id"', false)
            ->assertDontSee('wa.me', false)->assertDontSee('instagram.com', false)
            ->assertDontSee('href="Jl. Melati', false)->assertDontSee('>Jl. Melati No. 1, Jakarta</a>', false);

        Livewire::test(HomeContent::class)->assertFormSet(['contact.email' => 'halo@kamalan.id'])
            ->fillForm(['contact.wa' => '', 'contact.email' => '', 'contact.ig' => '', 'contact.address' => ''])->call('save');
        $this->assertNull(Setting::value('site.contact'));
        $this->get('/')->assertDontSee('Hubungi kami');

        Livewire::test(HomeContent::class)->fillForm(['contact.email' => 'bukan email', 'contact.wa' => 'abc'])->call('save')
            ->assertHasFormErrors(['contact.email', 'contact.wa']);
    }
}
