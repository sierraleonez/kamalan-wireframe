<?php

namespace Tests\Feature;

use App\Filament\Resources\Bundles\Pages\EditBundle;
use App\Filament\Resources\Collections\Pages\EditCollection;
use App\Filament\Resources\Leads\Pages\ManageLeads;
use App\Filament\Resources\Vendors\Pages\CreateVendor;
use App\Filament\Resources\Vendors\Pages\EditVendor;
use App\Filament\Resources\Vendors\VendorResource;
use App\Models\Bundle;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Lead;
use App\Models\Occasion;
use App\Models\User;
use App\Models\Vendor;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Tests\Support\CompletesVendors;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use CompletesVendors;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->actingAs(User::factory()->create());
        $this->completeVendor(104);
    }

    public function test_guest_is_sent_to_login(): void
    {
        auth()->logout();
        $this->get('/admin/vendors')->assertRedirect('/admin/login');
    }

    public static function pages(): array
    {
        return [['/admin'], ['/admin/vendors'], ['/admin/vendors/create'], ['/admin/bundles'], ['/admin/bundles/create'],
            ['/admin/collections'], ['/admin/collections/create'], ['/admin/areas'], ['/admin/occasions'], ['/admin/categories'], ['/admin/leads']];
    }

    #[DataProvider('pages')]
    public function test_admin_page_renders(string $path): void
    {
        $this->get($path)->assertOk();
    }

    public function test_edit_pages_render(): void
    {
        $this->get('/admin/vendors/104/edit')->assertOk()->assertSee('Ballroom Kebayoran');
        $this->get('/admin/bundles/'.Bundle::first()->id.'/edit')->assertOk();
        $this->get('/admin/collections/'.Collection::first()->id.'/edit')->assertOk();
    }

    public function test_price_edit_in_admin_shows_on_listing(): void
    {
        $this->get('/wedding/venue/jakarta-selatan')->assertSee('Rp 45 jt');

        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['price' => '47.000.000'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(47000000, Vendor::find(104)->price);
        $this->get('/wedding/venue/jakarta-selatan')->assertSee('Rp 47 jt');
    }

    public function test_package_photo_upload_on_edit_saves_once(): void
    {
        $this->assertCount(0, Vendor::find(104)->vendorPackages);

        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['new_package_photos' => [UploadedFile::fake()->image('paket.jpg', 800, 600)]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertCount(1, Vendor::find(104)->vendorPackages);
    }

    public function test_package_photo_upload_on_create(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly([
                'new_package_photos' => [UploadedFile::fake()->image('paket.jpg', 800, 600)],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $v = Vendor::where('slug', 'pendopo-cipete')->sole();
        $this->assertCount(1, $v->vendorPackages);
    }

    public function test_occasion_change_in_admin_updates_vendor_urls(): void
    {
        $this->get('/corporate/venue/ballroom-kebayoran')->assertOk();

        $keep = Occasion::whereIn('slug', ['wedding', 'perayaan'])->pluck('id')->all();
        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['occasions' => $keep])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->get('/corporate/venue/ballroom-kebayoran')->assertNotFound();
        $this->get('/perayaan/venue/ballroom-kebayoran')->assertOk();
    }

    /** Sorotan yang wajib untuk venue. */
    private function highlights(array $extra = []): array
    {
        return array_replace(['open_from' => '08:00', 'open_to' => '22:00', 'cap_max' => 300, 'setting' => 'both', 'specs' => ['duration_hours' => 6]], $extra);
    }

    /** Hanya isian wajib: nama, slug, kategori, area, jenis acara, alamat, harga, WhatsApp, foto (dan Sorotan untuk venue). */
    private function requiredOnly(array $extra = []): array
    {
        $venue = ($extra['category_id'] ?? Category::where('slug', 'venue')->value('id')) === Category::where('slug', 'venue')->value('id');

        return array_replace($venue ? $this->highlights() : [], [
            'name' => 'Pendopo Cipete', 'slug' => 'pendopo-cipete', 'category_id' => Category::where('slug', 'venue')->value('id'), 'area_id' => 1,
            'occasions' => [Occasion::where('slug', 'wedding')->value('id')],
            'address' => 'Jl. Cipete Raya No. 12, Jakarta Selatan', 'price' => '30.000.000', 'wa' => '628120001111',
            'new_photos' => [UploadedFile::fake()->image('depan.jpg', 1600, 1000)],
        ], $extra);
    }

    public function test_vendor_created_in_admin_is_live(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly([
                'hood' => 'Cilandak', 'cap_min' => 100, 'cap_max' => 250, 'setting' => 'both', 'specs' => ['duration_hours' => 6],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $v = Vendor::where('slug', 'pendopo-cipete')->sole();
        $this->assertSame('VNU-'.str_pad((string) $v->id, 4, '0', STR_PAD_LEFT), $v->ref);
        $this->assertSame([], $v->faqs);
        $this->assertSame('', $v->price_note);
        $this->assertSame('', $v->writeup);
        $this->assertSame(6, $v->specs['duration_hours']);
        $this->assertCount(1, $v->vendorPhotos);
        $this->get('/wedding/venue/pendopo-cipete')->assertOk()->assertSee('Pendopo Cipete')
            ->assertDontSee('Kalau hujan bagaimana?')->assertDontSee('Pertanyaan yang sering masuk')->assertDontSee('Boleh bawa catering sendiri?')
            ->assertDontSee('price-n', false)->assertDontSee('Sewa venue 6 jam, belum termasuk')
            ->assertSee('Jl. Cipete Raya No. 12, Jakarta Selatan');
        $this->get('/go/'.$v->ref.'?t=wedding&p=DETAIL')->assertRedirectContains('wa.me/628120001111');
    }

    public static function categories(): array
    {
        return [['venue'], ['catering'], ['eo'], ['hiburan'], ['dekorasi'], ['dokumentasi'], ['beauty'], ['av-produksi'], ['souvenir']];
    }

    /** Tanpa kawasan, kapasitas, suasana, dan teks: halaman, kartu, dan filter tetap jalan, tanpa "null" atau label kosong. */
    #[DataProvider('categories')]
    public function test_vendor_with_only_required_fields_renders_everywhere(string $cat): void
    {
        \App\Catalog\CatalogDefaults::souvenir();
        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly(['category_id' => Category::where('slug', $cat)->value('id'), 'name' => 'Minimal '.$cat, 'slug' => 'minimal-'.$cat]))
            ->call('create')
            ->assertHasNoFormErrors();

        $v = Vendor::where('slug', 'minimal-'.$cat)->sole();
        $this->assertSame('', $v->hood);
        $this->assertNull($v->cap_min);
        $this->assertSame($cat === 'venue' ? 'both' : null, $v->setting);

        // Halaman yang menampilkan vendor, dan halaman yang menyaringnya (kapasitas/suasana kosong: tersaring, tanpa galat).
        $shown = ['/wedding/'.$cat.'/minimal-'.$cat, '/wedding/'.$cat.'/jakarta-selatan'];
        $filtered = ['/wedding/'.$cat, '/wedding/'.$cat.'/jakarta-selatan?urut=kapasitas', '/wedding/'.$cat.'/jakarta-selatan?kapasitas=100-300&tipe=indoor'];
        foreach (array_merge($shown, $filtered) as $url) {
            $res = $this->get($url)->assertOk();
            if (in_array($url, $shown, true)) {
                $this->assertStringContainsString('Minimal '.$cat, $res->getContent(), $url);
            }
            $text = strip_tags(preg_replace('#<script.*?</script>#s', '', $res->getContent()));
            $this->assertStringNotContainsString('null', strtolower($text), $url);
            $this->assertDoesNotMatchRegularExpression('/·\s*·|,\s*,|\bdi\s*[,.]|Di\s*,/u', $text, $url);
        }
    }

    public function test_create_needs_at_least_one_photo_and_an_address(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly(['new_photos' => []]))
            ->call('create')
            ->assertHasFormErrors(['new_photos' => 'required']);

        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly(['address' => '']))
            ->call('create')
            ->assertHasFormErrors(['address' => 'required']);

        $this->assertNull(Vendor::where('slug', 'pendopo-cipete')->first());
    }

    public function test_create_requires_the_other_mandatory_fields_only(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm(['name' => 'Kosong', 'category_id' => Category::where('slug', 'venue')->value('id')])
            ->call('create')
            ->assertHasFormErrors(['area_id' => 'required', 'occasions' => 'required', 'price' => 'required', 'wa' => 'required', 'address' => 'required', 'new_photos' => 'required'])
            ->assertHasFormErrors(['open_from' => 'required', 'open_to' => 'required', 'cap_max' => 'required', 'setting' => 'required', 'specs.duration_hours' => 'required'])
            ->assertHasNoFormErrors(['hood', 'cap_min']);
    }

    public function test_vendor_is_not_created_when_no_photo_can_be_saved(): void
    {
        \Illuminate\Support\Facades\Http::fake(['bad.example.test/*' => \Illuminate\Support\Facades\Http::response('<html>bukan gambar</html>', 200)]);

        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly(['new_photos' => [], 'new_photo_urls' => 'https://bad.example.test/x']))
            ->call('create')
            ->assertHasFormErrors(['new_photos']);

        $this->assertNull(Vendor::where('slug', 'pendopo-cipete')->first());
    }

    public function test_create_shows_every_section_except_the_ones_about_a_saved_record(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => Category::where('slug', 'venue')->value('id')])
            ->assertSee('Teks halaman')->assertSee('Deskripsi')->assertSee('Catatan harga')->assertSee('Tanya jawab')
            ->assertSee('Foto')->assertSee('Verifikasi')->assertSee('Penempatan')
            ->assertDontSee('Statistik')->assertDontSee('Kode referral')->assertDontSee('Panel per jenis acara');

        Livewire::test(EditVendor::class, ['record' => 104])
            ->assertSee('Statistik')->assertSee('Kode referral')->assertSee('Tulis ulang dari rincian')->assertDontSee('Panel per jenis acara');
    }

    public function test_filled_texts_are_kept_exactly_and_not_refilled_on_create(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly([
                'writeup' => "Tulisan saya sendiri.\n\nParagraf kedua.",
                'price_note' => 'Belum termasuk AC.',
                'faqs' => [['q' => 'Ada parkir?', 'a' => 'Ada, luas.']],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $v = Vendor::where('slug', 'pendopo-cipete')->sole();
        $this->assertSame("Tulisan saya sendiri.\n\nParagraf kedua.", $v->writeup);
        $this->assertSame('Belum termasuk AC.', $v->price_note);
        $this->assertSame([['q' => 'Ada parkir?', 'a' => 'Ada, luas.']], $v->faqs);
        $this->assertEmpty($v->included, 'Fasilitas bebas tidak diisi template');
        $this->get('/wedding/venue/pendopo-cipete')->assertSee('Tulisan saya sendiri.')->assertSee('Paragraf kedua.')->assertSee('Belum termasuk AC.')
            ->assertSee('Ada parkir?')->assertSee('Ada, luas.')->assertSee('Pertanyaan yang sering masuk')->assertSee('price-n', false)
            ->assertDontSee('Boleh bawa catering sendiri?');
    }

    public function test_empty_texts_stay_empty_on_create_and_show_nothing_on_the_page(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly(['writeup' => '', 'price_note' => '', 'faqs' => []]))
            ->call('create')
            ->assertHasNoFormErrors();

        $v = Vendor::where('slug', 'pendopo-cipete')->sole();
        $this->assertSame('', $v->writeup);
        $this->assertSame('', $v->price_note);
        $this->assertSame([], $v->faqs);
        // Tersimpan di DB sebagai '' dan [], bukan null.
        $raw = \Illuminate\Support\Facades\DB::table('vendors')->where('id', $v->id)->first();
        $this->assertSame('', $raw->price_note);
        $this->assertSame('', $raw->writeup);
        $this->assertSame('[]', $raw->faqs);

        $html = $this->get('/wedding/venue/pendopo-cipete')->assertOk()->getContent();
        $this->assertStringNotContainsString('Pertanyaan yang sering masuk', $html);
        $this->assertStringNotContainsString('<details class="faq"', $html);
        $this->assertStringNotContainsString('price-n', $html);
        $this->assertStringNotContainsString('<p class="lead">', $html);
        $this->assertStringNotContainsString('Boleh bawa catering sendiri?', $html);
        $this->assertStringNotContainsString('Sewa venue 6 jam, belum termasuk', $html);
        // Meta/OG tetap terisi (tidak kosong) walau deskripsi kosong.
        $this->assertMatchesRegularExpression('/<meta property="og:description" content="Pendopo Cipete — [^"]+"/', $html);
    }

    public function test_clearing_texts_on_edit_keeps_them_empty_with_no_refill(): void
    {
        $undo = Repeater::fake();

        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['writeup' => '', 'price_note' => '', 'faqs' => []])
            ->call('save')
            ->assertHasNoFormErrors();
        $undo();

        $v = Vendor::where('slug', 'ballroom-kebayoran')->sole();
        $this->assertSame('', $v->writeup);
        $this->assertSame('', $v->price_note);
        $this->assertSame([], $v->faqs);
        $this->assertSame('[]', \Illuminate\Support\Facades\DB::table('vendors')->where('id', $v->id)->value('faqs'));

        $html = $this->get('/wedding/venue/ballroom-kebayoran')->assertOk()->getContent();
        $this->assertStringNotContainsString('Pertanyaan yang sering masuk', $html);
        $this->assertStringNotContainsString('price-n', $html);
        $this->assertStringNotContainsString('<p class="lead">', $html);

        // Simpan lagi tanpa mengubah apa pun: tetap kosong (tidak diisi template).
        Livewire::test(EditVendor::class, ['record' => 104])->call('save')->assertHasNoFormErrors();
        $v->refresh();
        $this->assertSame('', $v->writeup);
        $this->assertSame('', $v->price_note);
        $this->assertSame([], $v->faqs);
    }

    public function test_legacy_null_texts_still_show_the_template_and_regenerate_still_works(): void
    {
        // Vendor lama (belum pernah disentuh sejak impor): kolom teks masih null -> template tampil.
        \Illuminate\Support\Facades\DB::table('vendors')->where('id', 104)
            ->update(['writeup' => null, 'price_note' => null, 'faqs' => null]);
        \App\Catalog\Catalog::flush();

        $html = $this->get('/wedding/venue/ballroom-kebayoran')->assertOk()->getContent();
        $this->assertStringContainsString('Pertanyaan yang sering masuk', $html);
        $this->assertStringContainsString('Sewa venue 6 jam, belum termasuk dekorasi', $html);
        $this->assertStringContainsString('<p class="lead">Ballroom Kebayoran ada di Kebayoran Baru.', $html);

        // "Tulis ulang dari rincian" tetap menulis ulang ketiganya.
        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['writeup' => 'Teks lama.', 'price_note' => 'Catatan lama.', 'faqs' => [['q' => 'Lama?', 'a' => 'Ya.']]])
            ->call('save')->assertHasNoFormErrors();
        Livewire::test(EditVendor::class, ['record' => 104])->callAction('regenerate');

        $v = Vendor::where('slug', 'ballroom-kebayoran')->sole();
        $this->assertNotEmpty($v->writeup);
        $this->assertStringContainsString('Sewa venue 6 jam, belum termasuk dekorasi', $v->price_note);
        $this->assertNotSame([['q' => 'Lama?', 'a' => 'Ya.']], $v->faqs);
        $this->assertStringContainsString('Boleh bawa catering sendiri?', json_encode($v->faqs));
        $this->get('/wedding/venue/ballroom-kebayoran')->assertSee('Sewa venue 6 jam, belum termasuk dekorasi')->assertSee('Boleh bawa catering sendiri?')->assertDontSee('Catatan lama.');

        // Setelah ditulis ulang (bukan null, bukan ''), simpan biasa tidak mengosongkan atau mengisi ulang.
        $before = [$v->writeup, $v->price_note, $v->faqs];
        Livewire::test(EditVendor::class, ['record' => 104])->call('save')->assertHasNoFormErrors();
        $v->refresh();
        $this->assertSame($before, [$v->writeup, $v->price_note, $v->faqs]);
    }

    /**
     * Menjalankan skrip Nama (VendorResource::slugFromNameJs()) dengan node, seperti di browser: $state = nama baru,
     * $old = nama sebelumnya (Alpine mengirim nilai awal field pada perubahan pertama), $get/$set untuk field slug.
     */
    private function applySlugJs(string $name, string $old, string $slug): string
    {
        $payload = json_encode(['script' => VendorResource::slugFromNameJs(), 'state' => $name, 'old' => $old, 'slug' => $slug]);
        $script = base_path('tests/Support/slug-from-name.mjs');
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('node not installed: JS slug parity not checked');
        }

        $out = shell_exec('node '.escapeshellarg($script).' '.escapeshellarg($payload).' 2>&1');
        $this->assertNotNull($out, 'Node dibutuhkan untuk menjalankan skrip slug (pasang nodejs di container tes)');

        return trim((string) $out);
    }

    private function jsString(string $s): string
    {
        return json_encode($s);
    }

    public function test_name_does_not_live_update_the_server_and_renders_the_slug_script(): void
    {
        $html = Livewire::test(CreateVendor::class)
            ->html();
        // Input Nama tidak lagi memakai wire:model.live (tidak ada request Livewire per ketikan).
        $nameInput = $this->inputTag($html, 'name');
        $this->assertStringContainsString('wire:model="data.name"', $nameInput);
        $this->assertStringNotContainsString('wire:model.live', $nameInput);
        // Skrip afterStateUpdatedJs milik Nama terpasang di form create (berisi slugify dan penanda nama sebelumnya).
        $this->assertStringContainsString('isStateChanged($state, $old)', $html);
        // Skrip dikirim sebagai string JS (Js::from) lalu di-html-escape di atribut x-init; bandingkan isinya.
        $plain = fn (string $v) => preg_replace('/\s+/', ' ', html_entity_decode($v, ENT_QUOTES));
        $this->assertStringContainsString($plain(Js::from(VendorResource::slugFromNameJs())->toHtml()), $plain($html));

        // Mengisi nama lewat server (mis. fallback) tidak lagi mengisi slug di server.
        Livewire::test(CreateVendor::class)
            ->fillForm(['name' => 'Pendopo Cipete'])
            ->assertFormSet(['slug' => null]);

        // Edit tidak memasang skrip di Nama.
        $editHtml = Livewire::test(EditVendor::class, ['record' => 104])->html();
        $this->assertStringNotContainsString('slugFromNameJs', $editHtml);
        $this->assertStringNotContainsString('normalize(\'NFD\')', $editHtml);
    }

    private function inputTag(string $html, string $field): string
    {
        preg_match('#<input[^>]*wire:model="data\.'.preg_quote($field, '#').'"[^>]*>#', $html, $m);

        return $m[0] ?? '';
    }

    public function test_slug_js_matches_str_slug_on_create_and_respects_manual_edits(): void
    {
        // JS slugify harus sama dengan Str::slug untuk masukan biasa (termasuk '&' dibuang, '@' -> 'at').
        foreach (['Café & Bar Sentosa', 'Cafe & Bar', 'Hotel @ Senayan', 'A_B  C', 'Dekorasi & Catering "Mewah"', '  -- Halo --  ', 'Café&Bar'] as $name) {
            $this->assertSame(Str::slug($name), $this->applySlugJs($name, '', ''), $name);
        }
        $this->assertSame('cafe-bar-sentosa', Str::slug('Café & Bar Sentosa'));
        $this->assertSame('hotel-at-senayan', Str::slug('Hotel @ Senayan'));

        // Slug kosong terisi; slug yang masih sama dengan slugify(nama sebelumnya) ikut berubah.
        $this->assertSame('pendopo-cipete', $this->applySlugJs('Pendopo Cipete', 'Nama Lama', ''));
        $this->assertSame('pendopo-cipete-baru', $this->applySlugJs('Pendopo Cipete Baru!', 'Pendopo Cipete', 'pendopo-cipete'));

        // Slug yang diubah manual tidak disentuh.
        $this->assertSame('slug-saya', $this->applySlugJs('Nama Lain', 'Pendopo Cipete', 'slug-saya'));
    }

    public function test_creating_fills_an_empty_slug_from_the_name_on_the_server(): void
    {
        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly(['name' => 'Café & Bar Sentosa', 'slug' => null]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('cafe-bar-sentosa', Vendor::where('slug', 'cafe-bar-sentosa')->sole()->slug);

        // Slug yang diketik manual dipertahankan.
        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly(['name' => 'Café & Bar Sentosa', 'slug' => 'slug-saya']))
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertNotNull(Vendor::where('slug', 'slug-saya')->first());
    }

    public function test_creating_with_empty_slug_still_validates_duplicate_and_format(): void
    {
        // Duplikat hasil Str::slug(nama) ditolak.
        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly(['name' => 'Ballroom Kebayoran', 'slug' => null]))
            ->call('create')
            ->assertHasFormErrors(['slug']);

        // Format tidak sah (slug manual) ditolak.
        Livewire::test(CreateVendor::class)
            ->fillForm($this->requiredOnly(['name' => 'Vendor Baru', 'slug' => 'Slug Salah!']))
            ->call('create')
            ->assertHasFormErrors(['slug']);
    }

    public function test_slug_never_changes_on_edit(): void
    {
        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['name' => 'Nama Yang Sama Sekali Baru'])
            ->assertFormSet(['slug' => 'ballroom-kebayoran']);
    }

    public function test_address_shows_on_the_public_page_only_when_filled(): void
    {
        $this->get('/wedding/venue/ballroom-kebayoran')->assertSee('Jl. Contoh Raya No. 1, Jakarta Selatan')->assertSee('Alamat:');
        $this->get('/wedding/venue/taman-cilandak')->assertOk()->assertDontSee('Alamat:');
    }

    public function test_occasion_panels_are_gone_but_the_checklist_stays_required(): void
    {
        $this->get('/wedding/venue/ballroom-kebayoran')->assertOk()
            ->assertDontSee('occ-tabs', false)->assertDontSee('occ-pane', false)->assertDontSee('Untuk acara ini');

        Livewire::test(EditVendor::class, ['record' => 104])
            ->assertFormFieldExists('occasions')->assertFormFieldDoesNotExist('occasion_notes')
            ->fillForm(['occasions' => []])
            ->call('save')
            ->assertHasFormErrors(['occasions']);
    }

    public function test_edit_needs_a_photo_and_an_address(): void
    {
        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['address' => ''])
            ->call('save')
            ->assertHasFormErrors(['address' => 'required']);

        Vendor::find(104)->vendorPhotos->each->delete();
        Livewire::test(EditVendor::class, ['record' => 104])
            ->call('save')
            ->assertHasFormErrors(['vendorPhotos']);
    }

    public function test_form_shows_only_the_fields_of_the_chosen_category(): void
    {
        $id = fn (string $slug) => Category::where('slug', $slug)->value('id');

        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $id('venue')])
            ->assertFormFieldIsVisible('specs.duration_hours')->assertFormFieldIsVisible('parkir')->assertFormFieldIsVisible('setting')
            ->assertFormFieldIsHidden('halal')->assertFormFieldIsHidden('specs.duration_min')
            ->fillForm(['category_id' => $id('catering')])
            ->assertFormFieldIsVisible('halal')->assertFormFieldIsVisible('specs.waiter_ratio')->assertFormFieldIsVisible('cap_min')
            ->assertFormFieldIsHidden('parkir')->assertFormFieldIsHidden('rooftop')->assertFormFieldIsHidden('specs.duration_hours')
            ->fillForm(['category_id' => $id('eo')])
            ->assertFormFieldIsVisible('specs.crew_max')->assertFormFieldIsVisible('bus')->assertFormFieldIsHidden('transit')
            ->fillForm(['category_id' => $id('hiburan')])
            ->assertFormFieldIsVisible('specs.duration_min')->assertFormFieldIsHidden('cap_min')->assertFormFieldIsHidden('av')
            ->assertFormFieldIsVisible('pkp')->assertFormFieldIsVisible('specs.dp_percent')
            ->fillForm(['category_id' => $id('dokumentasi')])
            ->assertFormFieldIsVisible('doc_type')->assertFormFieldIsVisible('service_area')->assertFormFieldIsVisible('specs.duration_min')
            ->assertFormFieldIsHidden('specs.setup_hours')
            ->fillForm(['category_id' => $id('av-produksi')])
            ->assertFormFieldIsVisible('av_scope')->assertFormFieldIsVisible('cap_max')->assertFormFieldIsHidden('cap_min')
            ->assertFormFieldIsVisible('setting')->assertFormFieldIsVisible('av_operator')->assertFormFieldIsVisible('specs.duration_min')
            ->assertFormFieldIsHidden('doc_type')->assertFormFieldIsHidden('halal');
        \App\Catalog\CatalogDefaults::souvenir();
        Livewire::test(CreateVendor::class)
            ->fillForm(['category_id' => $id('souvenir')])
            ->assertFormFieldIsVisible('souvenir_type')->assertFormFieldIsVisible('specs.min_order')->assertFormFieldIsVisible('souvenir_customization')
            ->assertFormFieldIsHidden('av_scope')->assertFormFieldIsHidden('cap_max');
    }

    public function test_venue_minimum_hours_updates_facts_and_rewrite_updates_text(): void
    {
        $this->get('/wedding/venue/ballroom-kebayoran')->assertSee('Sewa venue 6 jam');

        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['specs.duration_hours' => 8])
            ->call('save')
            ->assertHasNoFormErrors();

        // Fakta langsung ikut; teks yang sudah disalin tetap sampai ditulis ulang.
        $this->get('/wedding/venue/ballroom-kebayoran')->assertSeeInOrder(['Minimum jam sewa', '8 jam'])->assertSee('Sewa venue 6 jam');

        Livewire::test(EditVendor::class, ['record' => 104])->callAction('regenerate');

        $this->get('/wedding/venue/ballroom-kebayoran')->assertSee('Sewa venue 8 jam')->assertDontSee('Sewa venue 6 jam');
    }

    public function test_page_text_edits_show_on_the_site(): void
    {
        $undo = Repeater::fake();

        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm([
                'price_note' => 'Sewa 8 jam termasuk kursi.',
                'faqs' => [['q' => 'Boleh bawa kembang api?', 'a' => 'Tidak boleh di dalam gedung.']],
                'included' => [['label' => 'Kursi tiffany', 'note' => '300 unit']],
            ])
            ->call('save')
            ->assertHasNoFormErrors();
        $undo();

        $this->get('/wedding/venue/ballroom-kebayoran')
            ->assertSee('Sewa 8 jam termasuk kursi.')
            ->assertSee('Boleh bawa kembang api?')->assertSee('Tidak boleh di dalam gedung.')->assertDontSee('Boleh bawa catering sendiri?')
            ->assertSee('Kursi tiffany');
    }

    public function test_vendor_form_rejects_bad_whatsapp_and_capacity(): void
    {
        Livewire::test(EditVendor::class, ['record' => 104])
            ->fillForm(['wa' => '08123', 'cap_min' => 500, 'cap_max' => 100])
            ->call('save')
            ->assertHasFormErrors(['wa', 'cap_max']);
    }

    public function test_bundle_member_change_shows_on_bundle_page(): void
    {
        $bundle = Bundle::where('slug', 'paket-intimate-wedding-150-pax')->sole();
        $this->get('/wedding/bundle/'.$bundle->slug)->assertSee('Janur Rasa');

        Livewire::test(EditBundle::class, ['record' => $bundle->id])
            ->fillForm(['title' => 'Paket Intimate Wedding 160 pax'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->get('/wedding/bundle/'.$bundle->slug)->assertSee('Paket Intimate Wedding 160 pax');
    }

    public function test_collection_intro_edit_shows_on_collection_page(): void
    {
        $c = Collection::where('slug', 'rooftop-jaksel-dibawah-50jt')->sole();

        Livewire::test(EditCollection::class, ['record' => $c->id])
            ->fillForm(['intro' => 'Pengantar baru dari tim kurasi.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->get('/koleksi/'.$c->slug)->assertSee('Pengantar baru dari tim kurasi.');
    }

    public function test_lead_can_be_marked_handled(): void
    {
        $lead = Lead::create(['jenis' => 'wedding', 'wa' => '081234567890']);

        Livewire::test(ManageLeads::class)
            ->assertCanSeeTableRecords([$lead])
            ->callTableAction('toggleHandled', $lead);

        $this->assertNotNull($lead->fresh()->handled_at);
    }
}
