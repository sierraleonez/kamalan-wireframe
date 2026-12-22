<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\Pages;
use App\Models\Bundle;
use App\Models\Lead;
use App\Models\Vendor;
use Tests\TestCase;

class CatalogDatabaseTest extends TestCase
{
    /** Katalog dari database sama persis dengan indeks demo-catalog.json (selain kunci opsional bernilai kosong). */
    public function test_built_catalog_matches_the_json_export(): void
    {
        $raw = json_decode(file_get_contents(base_path('tests/fixtures/demo-catalog.json')), true);
        $built = Catalog::build();

        // Perubahan sengaja sejak ekspor prototipe: AV / produksi ada di semua jenis acara, Dekorasi
        // ditambahkan ke corporate (setelah Hiburan), dan kategori Beauty and Styling ditambahkan
        // sebelum AV / produksi (CatalogDefaults). Urutan tautan mengikuti kolom sort di database.
        $expectedTypes = [];
        foreach ($raw['types'] as $t) {
            $cats = $t['cats'];
            if ($t['slug'] === 'corporate') {
                array_splice($cats, (int) array_search('hiburan', $cats, true) + 1, 0, ['dekorasi']);
            } else {
                // beauty (CatalogDefaults::beauty) menyisip sebelum tautan AV.
                $cats[] = 'beauty';
                $cats[] = 'av-produksi';
            }
            $t['cats'] = array_values($cats);
            $expectedTypes[$t['slug']] = $t;
        }
        $actualTypes = json_decode(json_encode($built['types']), true);
        // JSON equal, supaya diff (kalau gagal) urutannya bisa dipercaya.
        $this->assertSame(json_encode($expectedTypes), json_encode($actualTypes));

        foreach ($raw['vendors'] as $i => $v) {
            if ($v['cat'] === 'av-produksi') {
                $raw['vendors'][$i]['types'] = array_keys($expectedTypes);
            }
            if ($v['cat'] === 'dekorasi') {
                // Vendor dekorasi kini juga melayani corporate (CatalogDefaults::decorCorporate).
                $types = $raw['vendors'][$i]['types'];
                $at = (int) array_search('corporate', $types, true);
                array_splice($types, $at + 1, 0, ['corporate']);
                $raw['vendors'][$i]['types'] = array_values($types);
            }
        }
        $strip = fn (array $row) => array_filter($row, fn ($v) => $v !== null && $v !== false);
        $bySlug = fn (array $list) => array_column($list, null, 'slug');

        $cats = $built['categories'];
        unset($cats['beauty']);
        foreach ($cats as $slug => $c) {
            $expected = $raw['categories'][$slug];
            $h1 = $expected['h1'];
            if ($slug === 'av-produksi') {
                // Tautan AV untuk semua jenis acara diisi CatalogDefaults::avEverywhere (hanya corporate di ekspor lama).
                $h1 = [];
                $h1['wedding'] = 'AV dan produksi pernikahan';
                $h1['corporate'] = 'AV dan produksi acara';
                $h1['ulang-tahun'] = 'AV dan produksi ulang tahun';
                $h1['baby-kids'] = 'AV dan produksi acara bayi & anak';
                $h1['social-gathering'] = 'AV dan produksi kumpul-kumpul';
                $h1['perayaan'] = 'AV dan produksi perayaan';
            }
            if ($slug === 'dekorasi') {
                // Tautan baru ke corporate (CatalogDefaults::decorCorporate) berada setelah wedding.
                $h1 = array_slice($h1, 0, 1, true) + ['corporate' => 'Dekorasi acara kantor'] + array_slice($h1, 1, null, true);
            }
            $expected['h1'] = $c['h1'];
            $this->assertSame($expected, $c, "categories.$slug");
            // Kunci h1 berurutan sesuai urutan tautan jenis acara di database (mirror: categories.*.h1).
            $this->assertSame(json_encode(array_filter($h1, fn ($v) => $v !== null)), json_encode(array_filter($c['h1'], fn ($v) => $v !== null)), "categories.$slug.h1");
        }
        $this->assertSame(['slug' => 'beauty', 'name' => 'Beauty and Styling', 'code' => 'BTY', 'unit' => 'acara'],
            array_intersect_key($built['categories']['beauty'], array_flip(['slug', 'name', 'code', 'unit'])));
        $this->assertSame('Beauty and Styling pernikahan', $built['categories']['beauty']['h1']['wedding']);
        $this->assertArrayNotHasKey('corporate', $built['categories']['beauty']['h1']);
        foreach ($raw['areas'] as $i => $a) {
            $this->assertSame($a + ['order' => $i], $built['areas'][$a['slug']]);
        }

        foreach (['vendors', 'bundles', 'collections'] as $kind) {
            $old = $bySlug($raw[$kind]);
            $this->assertSame(array_keys($old), array_keys($built[$kind]), $kind.' order');
            foreach ($old as $slug => $row) {
                // Hanya kolom ekspor lama; kolom baru (teks vendor, rincian) diuji terpisah.
                $this->assertEquals($strip($row), $strip(array_intersect_key($built[$kind][$slug], $row)), "$kind.$slug");
            }
        }
    }

    /** Cache katalog lama (tanpa kunci 'search') dianggap basi: dibangun ulang, bukan membuat pencarian selalu kosong. */
    public function test_stale_catalog_cache_without_search_key_is_rebuilt(): void
    {
        $file = base_path('bootstrap/cache/catalog.php');
        $backup = is_file($file) ? file_get_contents($file) : null;
        config(['catalog.file_cache' => true]);

        try {
            // Cache basi: katalog lama yang dibangun sebelum P3a (tanpa kunci 'search').
            $stale = Catalog::build();
            unset($stale['search']);
            Catalog::flush(); // lupakan data di memori; flush() juga menghapus file, jadi tulis sesudahnya.
            file_put_contents($file, '<?php return '.var_export($stale, true).';');
            $this->assertArrayNotHasKey('search', require $file);

            // Dibaca lewat file cache: kunci 'search' hilang → dianggap basi, dibangun ulang.
            $data = Catalog::data();
            $this->assertArrayHasKey('search', $data);
            $this->assertNotEmpty($data['search']);
            // File cache di disk ikut ditulis ulang dengan kunci 'search' untuk semua vendor.
            $fresh = require $file;
            $this->assertArrayHasKey('search', $fresh);
            $this->assertSame(array_keys($fresh['vendors']), array_keys($fresh['search']));
            $this->assertSame($fresh['search'], Catalog::searchText());

            // Pencarian bekerja, bukan nol hasil: langsung di Pages::listing dan lewat halaman.
            $slugs = array_map(fn ($c) => explode('/', $c['href'])[3], Pages::listing('wedding', 'venue', null, ['q' => 'ballroom kebayoran'])['results']);
            $this->assertContains('ballroom-kebayoran', $slugs);
            $this->get('/wedding/venue?q=ballroom%20kebayoran')->assertOk()->assertDontSee("Hasil untuk 'ballroom kebayoran'", false);
        } finally {
            Catalog::flush();
            if ($backup === null) {
                @unlink($file);
            } else {
                file_put_contents($file, $backup);
            }
            Catalog::flush();
        }
    }

    public function test_form_submission_is_saved_as_a_lead(): void
    {
        $this->post('/kasih-tau-kami', [
            'jenis' => 'wedding', 'wa' => '0812 3456 7890', 'kategori' => 'venue', 'area' => 'jakarta-selatan',
            'tamu' => '300', 'cari' => 'Venue outdoor dengan rencana hujan',
        ])->assertRedirect('/kasih-tau-kami/terkirim');

        $lead = Lead::sole();
        $this->assertSame('wedding', $lead->jenis);
        $this->assertSame('081234567890', $lead->wa);
        $this->assertSame('Venue outdoor dengan rencana hujan', $lead->cari);
        $this->assertNull($lead->handled_at);
    }

    public function test_invalid_form_saves_nothing(): void
    {
        $this->post('/kasih-tau-kami', ['jenis' => 'wedding', 'wa' => '123'])->assertSessionHasErrors('wa');
        $this->assertSame(0, Lead::count());
    }

    public function test_vendor_edit_shows_on_the_site(): void
    {
        $this->get('/wedding/venue/ballroom-kebayoran')->assertSee('Ballroom Kebayoran');

        Vendor::where('slug', 'ballroom-kebayoran')->sole()->update([
            'name' => 'Ballroom Kebayoran Raya',
            'writeup' => "Paragraf pertama dari tim.\n\nParagraf kedua dari tim.",
        ]);

        $this->get('/wedding/venue/ballroom-kebayoran')
            ->assertSee('Ballroom Kebayoran Raya')
            ->assertSee('Paragraf pertama dari tim.')
            ->assertSee('Paragraf kedua dari tim.');
    }

    public function test_deleted_vendor_disappears_and_its_bundle_still_renders(): void
    {
        Vendor::where('slug', 'taman-cilandak')->sole()->delete();

        $this->get('/wedding/venue/taman-cilandak')->assertNotFound();
        $this->get('/wedding/bundle/paket-intimate-wedding-150-pax')->assertOk();
    }

    public function test_new_vendor_gets_a_referral_code_from_its_category(): void
    {
        $v = Vendor::create([
            'slug' => 'gedung-baru', 'name' => 'Gedung Baru', 'category_id' => 1, 'area_id' => 1, 'hood' => 'Kebayoran Baru',
            'cap_min' => 100, 'cap_max' => 300, 'price' => 40, 'setting' => 'indoor', 'wa' => '628120000000',
        ]);
        $v->occasions()->sync([1]);
        Catalog::flush();

        $this->assertMatchesRegularExpression('/^VNU-\d{4}$/', $v->fresh()->ref);
        $this->get('/wedding/venue/gedung-baru')->assertOk()->assertSee('Gedung Baru');
    }

    public function test_existing_referral_links_still_redirect(): void
    {
        $this->get('/go/VNU-0104?t=corporate&p=DETAIL')
            ->assertRedirectContains('wa.me/628122247750')
            ->assertRedirectContains('VNU-0104-DETAIL');

        $bundle = Bundle::where('slug', 'paket-intimate-wedding-150-pax')->sole();
        $this->get('/go/'.$bundle->ref.'?p=BUNDLE')->assertRedirectContains('wa.me/'.$bundle->wa);
        $this->get('/go/VNU-9999')->assertNotFound();
    }

    public function test_av_is_listed_under_every_occasion(): void
    {
        foreach (array_keys(Catalog::types()) as $type) {
            $this->get('/'.$type.'/av-produksi')->assertOk()->assertSee('Karsa Sound &amp; Light', false);
            $this->get('/'.$type.'/av-produksi/karsa-sound-dan-light')->assertOk();
            $this->get('/'.$type)->assertSee('/'.$type.'/av-produksi');
        }
        $this->get('/wedding/av-produksi')->assertSee('AV dan produksi pernikahan');
    }
}
