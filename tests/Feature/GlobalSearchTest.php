<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\GlobalSearch;
use App\Catalog\Pages;
use App\Catalog\Search;
use App\Filament\Pages\ComingSoonSettings;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Pencarian global di header (card #16, P3b): GET /cari (JSON baca saja), panel header di
 * semua halaman publik, aturan sama dengan pencarian daftar (App\Catalog\Search, card #15).
 */
class GlobalSearchTest extends TestCase
{
    private function searchJson(string $query, ?string $type = null): array
    {
        $url = '/cari?'.http_build_query(array_filter(['q' => $query, 'type' => $type ?? ''], fn ($v) => $v !== ''));

        return $this->getJson($url)->assertOk()->json();
    }

    /* ---------------- struktur & pengelompokan ---------------- */

    public function test_endpoint_returns_grouped_results_with_limits(): void
    {
        $res = $this->getJson('/cari?q=jakarta%20selatan')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Content-Type', 'application/json');
        $d = $res->json();

        $this->assertSame('jakarta selatan', $d['q']);
        $this->assertNull($d['type']);
        $this->assertFalse($d['hidden']);
        // Semua: satu grup per jenis acara yang punya hasil, urutan jenis acara di katalog.
        $this->assertSame(['wedding', 'corporate', 'ulang-tahun', 'baby-kids', 'social-gathering', 'perayaan'], array_column($d['groups'], 'type'));
        foreach ($d['groups'] as $g) {
            $this->assertLessThanOrEqual(GlobalSearch::GROUP_LIMIT, count($g['rows']));
            foreach ($g['rows'] as $r) {
                $this->assertContains($r['kind'], ['cat', 'area']);
                $this->assertGreaterThan(0, $r['meta']);
                $this->assertStringContainsString('/'.$g['type'].'/vendor?', $r['href']);
                $this->assertStringContainsString('q=jakarta%20selatan', $r['href']);
            }
        }
        // "Venue di Wedding · 16" → /wedding/vendor?kategori=venue&q=… (jalur daftar yang sama).
        $w = $d['groups'][0];
        $venue = $w['rows'][0];
        $this->assertSame('Venue di Wedding', $venue['label']);
        $this->assertSame(16, $venue['meta']);
        $this->assertSame('/wedding/vendor?kategori=venue&q=jakarta%20selatan', $venue['href']);
        $this->assertSame(count(Catalog::vendorsOf('wedding', 'venue', 'jakarta-selatan')), $venue['meta']);
        // Area: "Area · Jakarta Selatan · 22" → /wedding/vendor?area=jakarta-selatan&q=… (semua kategori).
        // Di tab Semua baris dipotong GROUP_LIMIT (kategori dulu), jadi baris area dilihat lewat satu jenis acara.
        $one = $this->searchJson('jakarta selatan', 'wedding');
        $area = collect($one['groups'][0]['rows'])->firstWhere('kind', 'area');
        $this->assertSame('Area · Jakarta Selatan', $area['label']);
        $this->assertSame(count(Search::filter(Catalog::vendorsOf('wedding', null, 'jakarta-selatan'), 'jakarta selatan')), $area['meta']);
        $this->assertSame('/wedding/vendor?area=jakarta-selatan&q=jakarta%20selatan', $area['href']);

        // Vendor: maksimum 5, nama + kategori + area, tautan ke halaman vendor.
        $this->assertCount(GlobalSearch::VENDOR_LIMIT, $d['vendors']);
        foreach ($d['vendors'] as $v) {
            $vendor = Catalog::vendor($v['slug']);
            $this->assertNotNull($vendor);
            $this->assertSame($vendor['name'], $v['name']);
            $this->assertSame(Catalog::category($vendor['cat'])['name'], $v['cat']);
            $this->assertSame(Catalog::area($vendor['area'])['name'], $v['area']);
            $this->assertSame('/'.$v['type'].'/'.$vendor['cat'].'/'.$v['slug'], $v['href']);
        }
        $this->assertLessThanOrEqual(GlobalSearch::BUNDLE_LIMIT, count($d['bundles']));
    }

    public function test_vendor_limit_is_exactly_five_and_group_rows_follow_counts(): void
    {
        $d = $this->searchJson('ballroom');
        $total = 0;
        foreach ($d['groups'] as $g) {
            $total += $g['total'];
        }
        $ordered = array_map(fn ($v) => Catalog::vendor($v['slug'])['id'], $d['vendors']);
        $this->assertCount(5, $d['vendors']);

        // Grup kategori "Venue di Wedding" = semua venue wedding yang cocok dengan q (Search::filter).
        $wedding = $d['groups'][0];
        $this->assertSame('Venue di Wedding', $wedding['rows'][0]['label']);
        $this->assertSame(count(Search::filter(Catalog::vendorsOf('wedding', 'venue'), 'ballroom')), $wedding['rows'][0]['meta']);
        // Jumlah baris area = potongan dari total per area; tiap baris area menunjuk ?area=…&q=
        foreach (array_slice($wedding['rows'], 1) as $r) {
            $this->assertSame('area', $r['kind']);
            parse_str(parse_url($r['href'], PHP_URL_QUERY), $qs);
            $this->assertArrayHasKey('area', $qs);
            $this->assertArrayNotHasKey('kategori', $qs);
            $this->assertSame('ballroom', $qs['q']);
            $this->assertSame(count(Search::filter(Catalog::vendorsOf('wedding', null, $qs['area']), 'ballroom')), $r['meta']);
        }
    }

    public function test_bundle_group_has_at_most_three() : void
    {
        // "wedding" cocok dengan bundle berjenis wedding (judul).
        $d = $this->searchJson('wedding', 'wedding');
        $this->assertCount(GlobalSearch::BUNDLE_LIMIT, $d['bundles']);
        foreach ($d['bundles'] as $b) {
            $bundle = Catalog::bundle($b['slug']);
            $this->assertNotNull($bundle);
            $this->assertSame($bundle['title'], $b['name']);
            $this->assertSame('/'.$bundle['type'].'/bundle/'.$bundle['slug'], $b['href']);
            $this->assertStringContainsString('oleh ', $b['meta']);
        }
        // Bundles are returned for Semua too (judul paket mengandung "wedding").
        $all = $this->searchJson('wedding');
        $this->assertLessThanOrEqual(GlobalSearch::BUNDLE_LIMIT, count($all['bundles']));
        $this->assertSame($all['bundles'][0]['slug'], $d['bundles'][0]['slug']);
    }

    /* ---------------- penyempitan jenis acara & lihat semua ---------------- */

    public function test_type_narrows_the_results(): void
    {
        $all = $this->searchJson('ballroom');
        $corp = $this->searchJson('ballroom', 'corporate');
        $this->assertSame('corporate', $corp['type']);
        $this->assertSame(['corporate'], array_column($corp['groups'], 'type'));
        $this->assertSame('Venue di Corporate', $corp['groups'][0]['rows'][0]['label']);
        $this->assertNotSame($all['groups'], $corp['groups']);
        foreach ($corp['vendors'] as $v) {
            $this->assertSame('corporate', $v['type']);
            $this->assertContains('corporate', Catalog::vendor($v['slug'])['types']);
            $this->assertStringStartsWith('/corporate/', $v['href']);
        }
        // One type: up to 20 group rows (tidak dipotong 6).
        $this->assertLessThanOrEqual(GlobalSearch::GROUP_LIMIT_ONE, count($corp['groups'][0]['rows']));
        $this->assertGreaterThanOrEqual(GlobalSearch::GROUP_LIMIT, count($corp['groups'][0]['rows']));
        // Type tidak dikenal = Semua.
        $bad = $this->searchJson('ballroom', 'tidak-ada');
        $this->assertNull($bad['type']);
        $this->assertCount(count($all['groups']), $bad['groups']);
        // Hanya jenis acara pilihan untuk bundle.
        $this->assertTrue(collect($this->searchJson('wedding', 'corporate')['bundles'])->every(fn ($b) => $b['type'] === 'corporate'));
    }

    public function test_see_all_targets_chosen_type_or_type_with_most_results(): void
    {
        // Semua: jenis acara dengan hasil terbanyak = jumlah vendor terbanyak.
        $d = $this->searchJson('ballroom');
        $totals = array_column($d['groups'], 'total', 'type');
        $max = max($totals);
        $this->assertSame($max, $d['best']['count']);
        $this->assertSame(array_search($max, $totals, true), $d['best']['type']);
        $this->assertSame('/'.$d['best']['type'].'/vendor?q=ballroom', $d['seeAll']['href']);
        $this->assertSame(Catalog::type($d['best']['type'])['name'], $d['seeAll']['name']);

        // Jenis acara dipilih: lihat semua ke jenis acara itu.
        $corp = $this->searchJson('ballroom', 'corporate');
        $this->assertSame('/corporate/vendor?q=ballroom', $corp['seeAll']['href']);

        // Tanpa hasil: tidak ada lihat semua.
        $none = $this->searchJson('zzzz-tidak-ada-vendor');
        $this->assertSame([], $none['groups']);
        $this->assertSame([], $none['vendors']);
        $this->assertSame([], $none['bundles']);
        $this->assertNull($none['seeAll']);
        $this->assertNull($none['best']);
    }

    public function test_see_all_target_is_a_working_listing_page_with_q(): void
    {
        $d = $this->searchJson('ballroom');
        $path = $d['seeAll']['href'];
        $this->get($path)->assertOk()->assertSee('Hasil untuk', false);
        parse_str(parse_url($path, PHP_URL_QUERY), $qs);
        $this->assertSame('ballroom', $qs['q']);
        [$type] = explode('/', trim($path, '/'));
        $p = Pages::listing($type, null, null, $qs, 1000);
        $this->assertGreaterThan(0, $p['total']);
        $this->assertSame($d['best']['count'], $p['total']);
    }

    public function test_matching_is_the_same_as_the_list_search(): void
    {
        // Satu pencocok: jumlah & daftar vendor per grup = Search::filter di daftar, tanpa pencocok kedua.
        foreach (['catering halal', 'kebayoran', 'rooftop', 'jaksel', 'indoor outdoor'] as $q) {
            $d = $this->searchJson($q, 'wedding');
            $want = array_column(Search::filter(Catalog::vendorsOf('wedding', null), $q), 'slug');
            $this->assertNotEmpty($want, $q);
            $this->assertSame(count($want), $d['groups'][0]['total'], $q);
            // Jumlah per kategori & per area di baris = hitungan Search::filter yang sama.
            foreach ($d['groups'][0]['rows'] as $r) {
                parse_str(parse_url($r['href'], PHP_URL_QUERY), $qs);
                $n = count(Search::filter(Catalog::vendorsOf('wedding', $qs['kategori'] ?? null, $qs['area'] ?? null), $q));
                $this->assertSame($n, $r['meta'], $q.' '.$r['label']);
            }
            // Vendor yang tampil lebih dulu = vendor pertama hasil Search::filter.
            $this->assertSame(array_slice($want, 0, count($d['vendors'])), array_column($d['vendors'], 'slug'), $q);
        }
        // Kueri tanpa peduli huruf besar/kecil dan spasi berlebih = hasil sama.
        $this->assertSame(
            array_map(fn ($g) => [array_column($g['rows'], 'meta'), array_column($g['rows'], 'label')], $this->searchJson('BALLROOM')['groups']),
            array_map(fn ($g) => [array_column($g['rows'], 'meta'), array_column($g['rows'], 'label')], $this->searchJson('  ballroom  ')['groups']),
        );
        $this->assertCount(GlobalSearch::VENDOR_LIMIT, $this->searchJson('BALLROOM')['vendors']);
        // Vendor yang cocok hanya lewat teks deskripsi tidak muncul (Search sengaja tidak memakai deskripsi).
        $this->assertSame([], $this->searchJson('zzzz-deskripsi-vendor')['groups']);
    }

    /* ---------------- q kosong, cap panjang, keamanan ---------------- */

    public function test_blank_or_missing_q_returns_empty_results(): void
    {
        foreach (['', '   ', '/', '///', '!!'] as $q) {
            $res = $this->getJson('/cari?'.http_build_query(['q' => $q]));
            $res->assertOk();
            $d = $res->json();
            // Bentuk JSON selalu sama; token kosong = tanpa hasil.
            $this->assertSame([], $d['groups']);
            $this->assertSame([], $d['vendors']);
            $this->assertSame([], $d['bundles']);
            $this->assertNull($d['seeAll']);
        }
        foreach (['', '   '] as $q) {
            $d = $this->getJson('/cari?'.http_build_query(['q' => $q]))->json();
            $this->assertSame('', $d['q']);
            $this->assertSame([], $d['groups']);
            $this->assertSame([], $d['vendors']);
            $this->assertSame([], $d['bundles']);
            $this->assertNull($d['seeAll']);
        }
        $this->getJson('/cari')->assertOk()->assertJsonPath('q', '');
    }

    public function test_q_is_capped_to_search_max_length(): void
    {
        $long = str_repeat('a', 200);
        $d = $this->searchJson($long);
        $this->assertSame(Search::MAX_LENGTH, mb_strlen($d['q']));
        $this->assertSame(str_repeat('a', Search::MAX_LENGTH), $d['q']);
        // Kata di belakang batas tidak ikut dicari: "ballroom" setelah 200 huruf tidak membuat hasil.
        $d2 = $this->searchJson('ballroom '.str_repeat('x', 200));
        $this->assertSame(Search::MAX_LENGTH, mb_strlen($d2['q']));
        $this->assertSame([], $d2['groups']);
        // Tanda kontrol dibuang, sama dengan Search::normalize.
        // Tanda kontrol jadi spasi (Search::normalize), spasi di ujung dipangkas.
        $this->assertSame('ball room', $this->searchJson("  ball\u{0007}room \n")['q']);
        $this->assertSame(Search::normalize("  ball\u{0007}room \n"), $this->searchJson("  ball\u{0007}room \n")['q']);
    }

    public function test_endpoint_is_read_only_and_rate_limited(): void
    {
        // Hanya GET/HEAD.
        $this->post('/cari', ['q' => 'ballroom'])->assertStatus(405);
        $this->put('/cari', ['q' => 'ballroom'])->assertStatus(405);
        $this->delete('/cari')->assertStatus(405);

        // 60/menit per IP; ke-61 dapat 429.
        $ip = '203.0.113.7';
        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/cari?q=ballroom')->assertOk();
        }
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/cari?q=ballroom')->assertStatus(429);
        // IP lain tetap bisa.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])->getJson('/cari?q=ballroom')->assertOk();
    }

    public function test_result_labels_are_returned_as_plain_data_for_escaping(): void
    {
        // Nama vendor berisi HTML: endpoint mengirimnya sebagai data JSON (di-escape untuk <script>
        // oleh flag JSON_HEX_*), dan panel merender label dengan x-text — tidak pernah x-html.
        $v = Vendor::where('slug', 'ballroom-kebayoran')->sole();
        $v->forceFill(['name' => '<img src=x onerror=alert(1)> "Ballroom"'])->save();
        Catalog::flush();
        $res = $this->get('/cari?q=ballroom', ['Accept' => 'application/json'])->assertOk();
        $raw = $res->getContent();
        // < > & ' " di data di-escape jadi \\u003C … (JSON_HEX_*): tidak bisa memutus <script>/atribut.
        $this->assertStringNotContainsString('<img', $raw);
        $this->assertStringNotContainsString('onerror=alert(1)>', $raw);
        preg_match('/"name":"([^"]*?)"/', $raw, $m);
        // < > " di-escape oleh flag JSON_HEX_TAG/JSON_HEX_QUOT (& dan ' oleh JSON_HEX_AMP/APOS):
        // tidak bisa memutus <script>/atribut. $res->json() mengembalikan teks aslinya.
        $this->assertSame('\\u003Cimg src=x onerror=alert(1)\\u003E \\u0022Ballroom\\u0022', $m[1]);
        $hit = collect($res->json('vendors'))->firstWhere('slug', 'ballroom-kebayoran');
        $this->assertSame('<img src=x onerror=alert(1)> "Ballroom"', $hit['name']);
        $this->assertSame('Venue', $hit['cat']);
        $this->assertStringContainsString('application/json', $res->headers->get('Content-Type'));

        // Panel header tidak pernah menaruh label lewat x-html: hanya x-text, dan nama vendor tidak ada
        // di HTML awal halaman (dirender klik via textContent/x-text setelah /cari dijawab).
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString($v->name, $html);
        $this->assertStringNotContainsString('onerror=alert(1)>', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        foreach (['partials/nav-search.blade.php', 'partials/nav-search-input.blade.php'] as $file) {
            $partial = file_get_contents(base_path('resources/views/'.$file));
            preg_match_all('/x-html="([^"]*)"/', $partial, $m);
            foreach ($m[1] as $expr) {
                $this->assertStringContainsString('icons[', $expr, $file);
            }
        }
        $js = file_get_contents(base_path('resources/js/blade.js'));
        $gs = substr($js, strpos($js, "Alpine.data('globalSearch'"));
        $this->assertStringNotContainsString('innerHTML', $gs);
        $this->assertStringNotContainsString('x-html', $gs);
    }

    /* ---------------- visibilitas: hanya vendor yang tampil di daftar publik ---------------- */

    public function test_unpublished_vendors_and_vendors_without_type_never_appear(): void
    {
        // Vendor yang dihapus dari semua jenis acara (tidak tampil di daftar publik mana pun) tidak
        // pernah muncul di pencarian global, walau namanya cocok.
        $v = Vendor::where('slug', 'ballroom-kebayoran')->sole();
        $v->forceFill(['name' => 'Ballroom Zebra Tersembunyi'])->save();
        DB::table('occasion_vendor')->where('vendor_id', $v->id)->delete();
        Catalog::flush();
        $this->assertNotContains('ballroom-kebayoran', array_column(Catalog::vendorsOf('wedding', null), 'slug'));
        $d = $this->searchJson('zebra tersembunyi');
        $this->assertSame([], $d['groups']);
        $this->assertSame([], $d['vendors']);
        $this->assertNull($d['seeAll']);
        $all = $this->searchJson('ballroom');
        $this->assertNotContains('ballroom-kebayoran', array_column($all['vendors'], 'slug'));
        foreach ($all['groups'] as $g) {
            $this->assertArrayNotHasKey('ballroom-kebayoran', $g);
        }

        // Vendor yang hanya terdaftar di corporate: muncul di Semua (grup corporate), tidak saat
        // disaring ke wedding.
        $v->forceFill(['name' => 'Zebra Khusus Ballroom'])->save();
        DB::table('occasion_vendor')->insert(['vendor_id' => $v->id, 'occasion_id' => DB::table('occasions')->where('slug', 'corporate')->value('id')]);
        Catalog::flush();
        $all = $this->searchJson('zebra khusus ballroom');
        $this->assertSame(['corporate'], array_column($all['groups'], 'type'));
        $this->assertSame(['ballroom-kebayoran'], array_column($all['vendors'], 'slug'));
        $wedding = $this->searchJson('zebra khusus ballroom', 'wedding');
        $this->assertSame([], $wedding['groups']);
        $this->assertSame([], $wedding['vendors']);
    }

    /* ---------------- mode Segera hadir ---------------- */

    public function test_coming_soon_gate_covers_search(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(ComingSoonSettings::class)
            ->fillForm(['enabled' => true, 'title' => 'Sebentar lagi!', 'text' => 'Kami sedang bersiap.', 'launch' => ''])
            ->call('save')->assertHasNoFormErrors();
        auth()->logout();

        // Pengunjung: endpoint 404 tanpa data katalog apa pun.
        $res = $this->get('/cari?q=ballroom');
        $res->assertNotFound();
        $this->assertSame(['message' => 'Not found.'], $res->json());
        $this->assertStringNotContainsString('ballroom', strtolower($res->getContent()));
        $this->getJson('/cari?q=ballroom')->assertNotFound()->assertJsonMissingPath('groups');
        $this->get('/cari?q=ballroom&segera-hadir=1')->assertNotFound();
        // Halaman Segera hadir tidak memuat header/pencarian.
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('soon-copy', $html);
        $this->assertStringNotContainsString('data-gs', $html);
        $this->assertStringNotContainsString('globalSearch', $html);
        // GlobalSearch::search sendiri juga mengembalikan kosong saat mode ini aktif.
        $this->assertTrue(GlobalSearch::search('ballroom')['hidden']);
        $this->assertSame([], GlobalSearch::search('ballroom')['vendors']);
        $this->assertSame([], GlobalSearch::header());

        // Admin tetap bisa memakai pencarian (pratinjau situs); admin yang meminta layar pratinjau tetap 404.
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin);
        $this->getJson('/cari?q=ballroom')->assertOk()->assertJsonPath('seeAll.type', 'corporate')
            ->assertJsonCount(5, 'vendors');
        $this->getJson('/cari?q=ballroom&segera-hadir=1')->assertNotFound();
        // Halaman biasa untuk admin memuat panel cari (bukan layar Segera hadir; pita pengingat admin saja).
        $html = $this->get('/wedding')->assertOk()->getContent();
        $this->assertStringContainsString('soon-admin-bar', $html);
        $this->assertStringNotContainsString('soon-copy', $html);
        $this->assertStringContainsString('data-gs-form', $html);
    }

    /* ---------------- header di halaman publik ---------------- */

    public function test_header_has_the_search_on_every_public_page(): void
    {
        // Halaman hijau hanya untuk pengunjung; saat Segera hadir aktif panel cari tidak dirender untuk pengunjung.
        $this->assertFalse(\App\Support\ComingSoon::active());
        foreach (['/', '/wedding', '/wedding/venue', '/wedding/venue/jakarta-selatan', '/wedding/venue/ballroom-kebayoran',
            '/wedding/bundle/paket-intimate-wedding-150-pax', '/bundle', '/koleksi', '/tersimpan', '/kasih-tau-kami', '/privasi'] as $path) {
            // Fixture halaman vendor byte-identik: panel cari ada di template JSON #gs-tpl (dipasang JS ke
            // .nav-right) — markup halaman itu sendiri tidak berubah.
            $html = $this->get($path)->assertOk()->getContent();
            $tpl = $this->headerTemplate($html, $path);
            // Pemicu HP (ikon kaca pembesar), aria, form GET biasa (tanpa JS) ke /{type-default}/vendor?q=.
            $this->assertStringContainsString('data-gs-open', $tpl, $path);
            $this->assertStringContainsString('openPhone($event)', $tpl, $path);
            $this->assertStringContainsString('<form class="nsearch-form" data-gs-form method="GET" action="/wedding/vendor" role="search"', $tpl, $path);
            $this->assertStringContainsString('name="q"', $tpl, $path);
            $this->assertStringContainsString('data-gs-input', $tpl, $path);
            $this->assertStringContainsString('role="combobox"', $tpl, $path);
            $this->assertStringContainsString('aria-controls="gs-list"', $tpl, $path);
            $this->assertStringContainsString('role="listbox"', $tpl, $path);
            $this->assertStringContainsString('data-gs-chips', $tpl, $path);
            // 44px target + populer dari config.
            $this->assertStringContainsString('class="gs-term"', $tpl, $path);
            $this->assertStringContainsString('>Populer</span>', $tpl, $path);
            // Tanpa JS: fallback <noscript> menampilkan form GET dan menyembunyikan tombol ikon.
            $this->assertStringContainsString('<noscript data-gs-noscript>', $html, $path);
            $this->assertStringContainsString('.nsearch[data-gs="noscript"] .nsearch-form{display:flex}', $html, $path);
            // Elemen .nsearch tidak pernah dirender langsung di dalam .nav-right (halaman tetap sama).
            $this->assertDoesNotMatchRegularExpression('/<div class="nav-right">\s*<div class="nsearch"/', $html, $path);
        }
    }

    public function test_popular_searches_come_from_config(): void
    {
        $this->assertFalse(\App\Support\ComingSoon::active());
        $this->assertSame(config('catalog.search.popular'), GlobalSearch::popular());
        $tpl = $this->headerTemplate($this->get('/')->getContent());
        foreach (GlobalSearch::popular() as $term) {
            $this->assertStringContainsString(e($term), $tpl);
        }
        $this->assertNotEmpty(GlobalSearch::popular());
    }

    public function test_layout_renders_the_header_even_without_the_model_in_the_page_props(): void
    {
        // Halaman detail vendor: props $p tidak membawa 'search'; partial tetap dirender layout.
        $tpl = $this->headerTemplate($this->get('/wedding/venue/ballroom-kebayoran')->assertOk()->getContent());
        $this->assertStringContainsString('data-gs-form', $tpl);
        $this->assertStringContainsString('data-gs-chips', $tpl);
    }

    public function test_global_search_template_appears_exactly_once_on_a_vendor_page(): void
    {
        // Halaman detail vendor: #gs-tpl muncul tepat sekali (satu panel, tanpa duplikat dari layout/props).
        $html = $this->get('/wedding/venue/ballroom-kebayoran')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'id="gs-tpl"'), '#gs-tpl harus muncul tepat sekali');
        $this->assertSame(1, substr_count($html, 'id="gs-tpl">'), '#gs-tpl harus muncul tepat sekali');
        $this->assertStringNotContainsString('<div class="nsearch"', $html, 'panel tidak dirender langsung di HTML (hanya di #gs-tpl)');
        // Mobile & desktop: partial yang sama juga satu-satunya sumber x-data globalSearch().
        $this->assertSame(1, substr_count($html, 'globalSearch()'), 'globalSearch() dirujuk sekali (di dalam #gs-tpl)');
        $tpl = $this->headerTemplate($html, '/wedding/venue/ballroom-kebayoran');
        $this->assertStringContainsString('data-gs', $tpl);
    }

    /** Ambil template panel cari (#gs-tpl) dari HTML halaman dan pastikan berisi markup nsearch. */
    private function headerTemplate(string $html, string $path = '/'): string
    {
        $start = strpos($html, '<script type="application/json" id="gs-tpl">');
        $this->assertNotFalse($start, $path.' tanpa #gs-tpl');
        $from = $start + strlen('<script type="application/json" id="gs-tpl">');
        $end = strpos($html, '</script>', $from);
        $this->assertNotFalse($end, $path.' #gs-tpl tidak ditutup');
        $tpl = json_decode(substr($html, $from, $end - $from));
        $this->assertIsString($tpl, $path.' #gs-tpl bukan JSON string');
        $this->assertStringContainsString('<div class="nsearch"', $tpl, $path);
        $this->assertStringContainsString('x-data="globalSearch()"', $tpl, $path);
        return $tpl;
    }
}
