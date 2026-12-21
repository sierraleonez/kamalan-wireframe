<?php

namespace Tests\Feature;

use App\Filament\Resources\SearchMisses\Pages\ManageSearchMisses;
use App\Models\SearchMiss;
use App\Livewire\Listing;
use App\Models\User;
use App\Search\SearchMissLog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/** P3c-1: log pencarian tanpa hasil + halaman admin "Pencarian tanpa hasil". */
class SearchMissTest extends TestCase
{
    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    /**
     * Request pengunjung yang sudah membawa cookie sesi (guard bot: tanpa cookie sesi → tidak
     * dicatat). Cookie dikirim sebagai cookie permintaan biasa (tidak terenkripsi) seperti
     * yang dilakukan middleware EncryptCookies.
     */
    private function visit(string $uri, bool $json = false): \Illuminate\Testing\TestResponse
    {
        $cookie = [(string) config('session.cookie') => 'test-session-id'];

        // Cookie dikirim langsung (tidak lewat enkripsi tes) — sama seperti cookie permintaan asli.
        return $this->call('GET', $uri, [], $cookie, [], $json ? ['HTTP_ACCEPT' => 'application/json'] : []);
    }

    /** Formulir Livewire dengan query string (cookie sesi ikut dikirim). */
    private function livewire(array $params, array $props): \Livewire\Features\SupportTesting\Testable
    {
        $cookie = [(string) config('session.cookie') => 'test-session-id'];

        return Livewire::withCookies($cookie)->withQueryParams($params)->test(Listing::class, $props);
    }

    /** Panggilan langsung SearchMissLog::record dari dalam tes: request membawa cookie sesi. */
    private function log(string $q, string $scope, array $filters = []): void
    {
        $this->call('GET', '/', [], [(string) config('session.cookie') => 'test-session-id']);
        SearchMissLog::record($q, $scope, $filters);
    }

    private function withoutSessionCookie(): void
    {
        request()->cookies->remove((string) config('session.cookie'));
    }

    private function miss(string $query, string $scope, \DateTimeInterface $at): SearchMiss
    {
        $m = new SearchMiss(['query' => $query, 'scope' => $scope]);
        $m->created_at = $at;
        $m->save();

        return $m;
    }

    /* ---------------- pencatatan ---------------- */

    public function test_listing_search_with_zero_results_is_logged(): void
    {
        $this->visit('/wedding/venue?q=zzzznotfound')->assertOk();
        $row = SearchMiss::sole();
        $this->assertSame('zzzznotfound', $row->query);
        $this->assertSame('wedding/venue', $row->scope);
        $this->assertNull($row->filters);
    }

    public function test_listing_search_with_results_is_not_logged(): void
    {
        $res = $this->visit('/wedding/venue?q=ballroom')->assertOk();
        $this->assertSame(0, SearchMiss::count());
        $this->assertContains(200, [$res->getStatusCode()]);
    }

    public function test_listing_all_vendors_scope_and_filters(): void
    {
        // Halaman semua vendor dengan filter kategori; ?area= juga ikut ke filters.
        $this->livewire(['kategori' => 'venue', 'q' => 'zzzznotfound', 'area' => 'depok'], ['type' => 'wedding', 'cat' => ''])
            ->assertOk();
        $row = SearchMiss::sole();
        $this->assertSame('wedding/vendor', $row->scope);
        $this->assertSame(['area' => 'depok'], $row->filters);
    }

    public function test_global_search_with_zero_groups_is_logged(): void
    {
        $this->visit('/cari?q=zzzznotfound', json: true)->assertOk();
        $row = SearchMiss::sole();
        $this->assertSame('zzzznotfound', $row->query);
        $this->assertSame('global', $row->scope);
    }

    public function test_global_search_with_results_is_not_logged(): void
    {
        $this->visit('/cari?q=jakarta%20selatan', json: true)->assertOk();
        $this->assertSame(0, SearchMiss::count());
    }

    public function test_same_session_rerender_does_not_log_twice(): void
    {
        $this->visit('/wedding/venue?q=zzzznotfound')->assertOk();
        $this->visit('/wedding/venue?q=ZZZZNotFound')->assertOk(); // kueri sama setelah dirapikan
        $this->assertSame(1, SearchMiss::count());

        // Sesi lain (cookie lain) tetap dicatat sekali.
        $this->flushSession();
        $this->call('GET', '/wedding/venue?q=zzzznotfound', [], [(string) config('session.cookie') => 'other-session-id'])->assertOk();
        $this->assertSame(2, SearchMiss::count());
    }

    public function test_dedupe_expires_after_ten_minutes(): void
    {
        $this->visit('/wedding/venue?q=zzzznotfound')->assertOk();
        $this->assertSame(1, SearchMiss::count());
        $this->travel(11)->minutes();
        $this->visit('/wedding/venue?q=zzzznotfound')->assertOk();
        $this->assertSame(2, SearchMiss::count());
    }

    public function test_different_scope_is_not_deduplicated(): void
    {
        $this->visit('/wedding/venue?q=zzzznotfound')->assertOk();
        $this->visit('/wedding/catering?q=zzzznotfound')->assertOk();
        $this->assertSame(2, SearchMiss::count());
    }

    public function test_short_and_empty_queries_are_skipped(): void
    {
        $this->log('', 'global');
        $this->log('   ', 'global');
        $this->log('a', 'global');
        $this->log(' a ', 'global');
        $this->assertSame(0, SearchMiss::count());

        $this->log('ab', 'global');
        $this->assertSame(1, SearchMiss::count());
    }

    public function test_query_is_normalized_and_capped_at_100(): void
    {
        $this->assertSame('gedung pernikahan', SearchMissLog::normalize("  Gedung\t\tPERNIKAHAN \n"));
        $long = str_repeat('é', 150);
        $norm = SearchMissLog::normalize($long);
        $this->assertSame(100, mb_strlen($norm));
        $this->assertSame(str_repeat('é', 100), $norm);

        $this->log("  GEDUNG   Pernikahan ", 'global');
        $this->assertSame('gedung pernikahan', SearchMiss::sole()->query);

        $this->log(str_repeat('x', 250), 'global');
        $this->assertSame(100, mb_strlen(SearchMiss::query()->latest('id')->first()->query));
    }

    public function test_no_ip_or_user_columns(): void
    {
        $cols = Schema::getColumnListing('search_misses');
        sort($cols);
        $this->assertSame(['created_at', 'filters', 'id', 'query', 'scope'], $cols);
        $this->assertFalse(Schema::hasColumn('search_misses', 'ip'));
        $this->assertFalse(Schema::hasColumn('search_misses', 'user_id'));
    }

    public function test_record_never_throws(): void
    {
        Schema::drop('search_misses');
        $this->log('zzzznotfound', 'global'); // tidak boleh melempar
        $this->assertTrue(true);
    }

    public function test_filters_are_stored_as_json(): void
    {
        $this->log('zzzznotfound', 'wedding/venue', ['area' => 'jakarta-selatan', 'harga' => '', 'terverifikasi' => '1']);
        $row = SearchMiss::sole();
        $this->assertSame(['area' => 'jakarta-selatan', 'terverifikasi' => '1'], $row->filters);
        $this->assertDatabaseHas('search_misses', ['query' => 'zzzznotfound']);
    }

    public function test_filters_keep_only_known_keys_and_valid_option_ids(): void
    {
        // Kunci tak dikenal (email, q, urut, kategori), nilai ngawur, tipe salah, dan band di luar
        // daftar opsi semuanya dibuang; kunci yang sah di-ksort (urutan JSON stabil).
        $clean = SearchMissLog::sanitizeFilters([
            'tipe' => 'indoor',            // band sah (venue)
            'harga' => 'bogus-band',       // nilai tak sah
            'kapasitas' => 'lt150',        // band sah
            'halal' => 'ya',               // flag hanya "1"
            'terverifikasi' => '1',        // flag sah
            'kategori' => 'venue',         // bukan kunci filter
            'email' => 'x@example.com',    // bukan kunci filter, di luar daftar
            'urut' => 'harga',
            'area' => 'depok,narnia,jakarta-selatan', // hanya area dikenal, urut katalog
        ], 'wedding/venue');

        $this->assertSame([
            'area' => 'jakarta-selatan,depok',
            'kapasitas' => 'lt150',
            'terverifikasi' => '1',
            'tipe' => 'indoor',
        ], $clean);
        $this->assertSame(array_keys($clean), array_values(array_unique(array_keys($clean))));
        $keys = array_keys($clean);
        $sorted = $keys;
        sort($sorted);
        $this->assertSame($sorted, $keys, 'kunci di-ksort');

        // Flag tanpa kunci dikenal / nilai band untuk kunci flag → dibuang.
        $this->assertSame([], SearchMissLog::sanitizeFilters(['halal' => 'lt30'], 'wedding/catering'));

        // Global: `type` (jenis acara dikenal) boleh; kunci Listing lain tetap sah.
        $this->assertSame(
            ['area' => 'depok', 'harga' => 'lt30', 'type' => 'wedding'],
            SearchMissLog::sanitizeFilters(['type' => 'wedding', 'area' => 'depok', 'harga' => 'lt30', 'q' => 'x'], 'global')
        );
        $this->assertSame([], SearchMissLog::sanitizeFilters(['type' => 'nope'], 'global'));

        // Nilai string panjang dipotong 40 karakter (nilai sah = gabungan area yang dikenal).
        $long = SearchMissLog::sanitizeFilters(['area' => 'jakarta-selatan,jakarta-pusat,jakarta-barat,jakarta-timur'], 'wedding/venue');
        $this->assertSame(40, mb_strlen($long['area']));
        $this->assertSame('jakarta-selatan,jakarta-pusat,jakarta-ba', $long['area']);

        // Kosong setelah dibersihkan → null di DB.
        $this->log('zzzznotfound', 'wedding/venue', ['email' => 'x@example.com', 'harga' => 'bogus']);
        $this->assertNull(SearchMiss::sole()->filters);
    }

    public function test_listing_stores_sanitised_filters_only(): void
    {
        // Query string penuh sampah: hanya filter yang dikenal & sah yang tersimpan.
        $this->livewire(
            ['kategori' => 'venue', 'q' => 'zzzznotfound', 'area' => 'depok', 'harga' => 'lt30', 'kapasitas' => 'bogus', 'email' => 'a@b.c', 'urut' => 'harga'],
            ['type' => 'wedding', 'cat' => '']
        )->assertOk();
        $row = SearchMiss::sole();
        // 'harga' => 'lt30' sah (band harga venue); 'kapasitas' => 'bogus' & 'email' & 'urut' dibuang.
        $this->assertSame(['area' => 'depok', 'harga' => 'lt30'], $row->filters);
    }

    /* ---------------- guard: cookie sesi, batas per menit, PII ---------------- */

    public function test_without_session_cookie_is_not_logged(): void
    {
        // Request tanpa cookie sesi (bot / crawler) tidak dicatat, baik halaman daftar maupun /cari.
        $this->get('/wedding/venue?q=zzzznotfound')->assertOk();
        $this->getJson('/cari?q=zzzznotfound')->assertOk();
        $this->assertSame(0, SearchMiss::count());

        // SearchMissLog::record langsung tanpa cookie sesi juga dilewati.
        $this->withoutSessionCookie();
        SearchMissLog::record('zzzznotfound', 'global');
        $this->assertSame(0, SearchMiss::count());

        // Dengan cookie sesi, dicatat.
        $this->visit('/wedding/venue?q=zzzznotfound')->assertOk();
        $this->assertSame(1, SearchMiss::count());
    }

    public function test_global_cap_reached_is_not_logged(): void
    {
        $this->travelTo(now()->startOfMinute());
        $cookie = [(string) config('session.cookie') => 'test-session-id'];
        $logged = 0;
        // 70 kueri berbeda dari sesi berbeda (tanpa dedupe): hanya 60 yang tercatat per menit.
        for ($i = 0; $i < 70; $i++) {
            $this->call('GET', '/wedding/venue?q=zzzznotfound'.$i, [], $cookie)->assertOk();
        }
        $this->assertSame(60, SearchMiss::count());
        $this->assertDatabaseMissing('search_misses', ['query' => 'zzzznotfound69']);

        // Menit berikutnya (kunci cache baru) pencatatan jalan lagi.
        $this->travel(1)->minutes();
        $this->call('GET', '/wedding/venue?q=zzzznotfoundagain', [], $cookie)->assertOk();
        $this->assertSame(61, SearchMiss::count());
    }

    public function test_query_with_at_sign_is_not_logged(): void
    {
        $this->visit('/wedding/venue?q=budi%40contoh.id')->assertOk();
        $this->visit('/cari?q=budi%40contoh.id', json: true)->assertOk();
        $this->log('@handle', 'global');
        $this->assertSame(0, SearchMiss::count());

        // Tanpa '@' tetap dicatat.
        $this->visit('/wedding/venue?q=budicontoh')->assertOk();
        $this->assertSame(1, SearchMiss::count());
    }

    public function test_query_with_eight_or_more_digits_is_not_logged(): void
    {
        // Nomor telepon (8+ digit) dilewati; 7 digit tetap dicatat.
        $this->visit('/wedding/venue?q=081234567890')->assertOk();
        $this->visit('/cari?q=08123456', json: true)->assertOk();
        $this->log('08123456', 'global');
        $this->assertSame(0, SearchMiss::count());

        $this->visit('/wedding/venue?q=gedung0812345')->assertOk();
        $this->assertSame(1, SearchMiss::count());
    }

    /* ---------------- global search: bundle-only bukan miss ---------------- */

    public function test_global_search_bundle_only_match_is_not_logged(): void
    {
        // "intimate" tidak cocok ke vendor mana pun, tetapi cocok ke bundle Paket Intimate Wedding.
        $d = $this->visit('/cari?q=intimate', json: true)->assertOk()->json();
        $this->assertSame([], $d['groups']);
        $this->assertNotEmpty($d['bundles']);
        $this->assertSame(0, SearchMiss::count());

        // Kueri yang benar-benar tanpa hasil (vendor & bundle) tetap dicatat.
        $this->visit('/cari?q=zzzznotfound', json: true)->assertOk();
        $this->assertSame(1, SearchMiss::count());
    }

    /* ---------------- admin ---------------- */

    public function test_admin_page_renders_grouped_and_sorted(): void
    {
        $this->travelTo(now()->startOfMinute());
        $this->miss('zzz alpha', 'global', now()->subDays(2));
        $this->miss('zzz alpha', 'global', now()->subDay());
        $this->miss('zzz alpha', 'global', now()->subHours(3));
        $this->miss('zzz beta', 'wedding/venue', now()->subDay());
        $this->miss('zzz old', 'global', now()->subDays(60));

        $this->actingAs($this->admin());
        $res = $this->get('/admin/pencarian-tanpa-hasil')->assertOk();
        $res->assertSee('Pencarian tanpa hasil');
        $res->assertSee('Pencarian global');
        $res->assertSee('zzz alpha');
        $res->assertSee('3');
        $res->assertSee('zzz alpha')->assertSee('zzz beta');
        $res->assertSee('venue · Wedding');
        $this->assertSame('venue · Wedding', ManageSearchMisses::scopeLabel('wedding/venue'));
        $this->assertSame('Semua vendor · Wedding', ManageSearchMisses::scopeLabel('wedding/vendor'));
        $this->assertSame('Pencarian global', ManageSearchMisses::scopeLabel('global'));

        // Urut jumlah menurun: alpha (3) sebelum beta/old (1); bawaan 30 hari → old tidak tampil.
        $html = $res->getContent();
        $this->assertLessThan(strpos($html, 'zzz beta'), strpos($html, 'zzz alpha'));
        $this->assertStringNotContainsString('zzz old', $html);

        // 7 hari: alpha & beta (1 hari lalu) tampil.
        $res7 = $this->get('/admin/pencarian-tanpa-hasil?hari=7')->assertOk();
        $res7->assertSee('zzz alpha')->assertSee('zzz beta');
        // 90 hari: old ikut tampil.
        $this->get('/admin/pencarian-tanpa-hasil?hari=90')->assertOk()->assertSee('zzz old');
    }

    public function test_admin_page_day_buttons_and_sorting(): void
    {
        $this->miss('zzz alpha', 'global', now()->subDays(2));
        $this->miss('zzz alpha', 'global', now()->subDay());
        $this->miss('zzz beta', 'global', now());

        $this->actingAs($this->admin());
        Livewire::test(ManageSearchMisses::class)
            ->assertCanSeeTableRecords(
                SearchMiss::query()->select('query', 'scope')->selectRaw('MIN(id) as id')->selectRaw('COUNT(*) as hits_count')->selectRaw('MAX(created_at) as last_seen_at')->groupBy('query', 'scope')->get(),
                inOrder: true,
            )
            ->call('setDays', 7)
            ->assertSet('days', 7)
            ->call('setDays', 999)
            ->assertSet('days', 30);
    }

    /** Teks tiap baris <tr> tabel (tanpa tag, spasi dirapatkan). */
    private function tableRows(string $html): array
    {
        preg_match_all('/<tr[^>]*>(.*?)<\/tr>/s', $html, $m);
        $rows = [];
        foreach ($m[1] as $row) {
            $rows[] = trim((string) preg_replace('/\s+/', ' ', strip_tags($row)));
        }

        return $rows;
    }

    public function test_admin_page_sorts_by_hits_then_last_seen_desc(): void
    {
        $this->travelTo(now()->startOfMinute());
        // Empat kueri dengan jumlah sama (1): urut kedua = terakhir terlihat menurun.
        $this->miss('zzz older', 'global', now()->subHours(5));
        $this->miss('zzz newest', 'global', now()->subMinutes(5));
        $this->miss('zzz middle', 'global', now()->subHours(1));
        $this->miss('zzz oldest', 'global', now()->subDays(3));
        // Jumlah lebih banyak selalu di atas, walau lebih lama.
        $this->miss('zzz top', 'global', now()->subDays(10));
        $this->miss('zzz top', 'global', now()->subDays(9));

        $this->actingAs($this->admin());
        $res = $this->get('/admin/pencarian-tanpa-hasil')->assertOk();
        $rows = $this->tableRows($res->getContent());
        $names = array_values(array_filter(array_map(function ($row) {
            return preg_match('/^(zzz \w+)/', $row, $m) ? $m[1] : null;
        }, $rows)));
        $this->assertSame(['zzz top', 'zzz newest', 'zzz middle', 'zzz older', 'zzz oldest'], $names);
    }

    public function test_admin_table_column_sorting_overrides_default_order(): void
    {
        $this->travelTo(now()->startOfMinute());
        // aaa: 3 hit, terakhir 30 menit lalu; ccc: 1 hit, 1 jam lalu; bbb: 1 hit, 20 hari lalu.
        $this->miss('aaa', 'global', now()->subMinutes(60));
        $this->miss('aaa', 'global', now()->subMinutes(45));
        $this->miss('aaa', 'global', now()->subMinutes(30));
        $this->miss('ccc', 'global', now()->subHour());
        $this->miss('bbb', 'global', now()->subDays(20));

        $this->actingAs($this->admin());
        $component = Livewire::test(ManageSearchMisses::class);

        // Akses atribut langsung: nama accessor `query` terbayang oleh metode Eloquent Builder::query().
        $queries = fn ($c) => collect($c->instance()->getTableRecords()->getCollection())
            ->map(fn ($r) => $r->getAttributes()['query'])->values()->all();

        // Bawaan: hits_count desc → last_seen_at desc → aaa, ccc, bbb.
        $this->assertSame(['aaa', 'ccc', 'bbb'], $queries($component));

        // Urut kolom "Jumlah" menaik: 1-hit dulu (ccc sebelum bbb), aaa terakhir.
        $component->call('sortTable', 'hits_count', 'asc');
        $this->assertSame(['ccc', 'bbb', 'aaa'], $queries($component));

        // Urut "Terakhir terlihat" menaik: paling lama dulu → bbb, ccc, aaa.
        $component->call('sortTable', 'last_seen_at', 'asc');
        $this->assertSame(['bbb', 'ccc', 'aaa'], $queries($component));

        // Menurun: terbaru dulu → aaa (30 menit lalu), lalu ccc (1 jam), lalu bbb (20 hari).
        $component->call('sortTable', 'last_seen_at', 'desc');
        $this->assertSame(['aaa', 'ccc', 'bbb'], $queries($component));

        // Urut kolom dihapus (toggle desc → null): kembali ke bawaan hits_count desc → last_seen_at desc.
        $component->call('sortTable', 'last_seen_at');
        $this->assertSame(['aaa', 'ccc', 'bbb'], $queries($component));
    }

    public function test_admin_page_shows_filter_marker_only_when_filters_present(): void
    {
        $this->travelTo(now()->startOfMinute());
        $with = new SearchMiss(['query' => 'zzz filtered', 'scope' => 'wedding/venue', 'filters' => ['area' => 'depok']]);
        $with->created_at = now()->subHour();
        $with->save();
        $this->miss('zzz plain', 'wedding/venue', now()->subHours(2));

        $this->actingAs($this->admin());
        $res = $this->get('/admin/pencarian-tanpa-hasil')->assertOk();
        $rows = $this->tableRows($res->getContent());
        $filtered = collect($rows)->first(fn ($r) => str_contains($r, 'zzz filtered'));
        $plain = collect($rows)->first(fn ($r) => str_contains($r, 'zzz plain'));
        $this->assertNotNull($filtered);
        $this->assertNotNull($plain);
        // Baris dengan filter punya penanda "+filter", baris tanpa filter tidak.
        $this->assertStringContainsString('+filter', $filtered);
        $this->assertStringNotContainsString('+filter', $plain);
    }

    public function test_admin_page_counts_grouping(): void
    {
        foreach ([1, 2, 3] as $i) {
            $this->miss('zzz same', 'wedding/venue', now()->subMinutes($i));
        }
        $this->miss('zzz same', 'global', now());

        $page = Livewire::test(ManageSearchMisses::class)->instance();
        $rows = $page->getTableRecords();
        $this->assertCount(2, $rows);
        $byScope = $rows->keyBy('scope');
        $this->assertEquals(3, $byScope['wedding/venue']->hits_count);
        $this->assertEquals(1, $byScope['global']->hits_count);
    }

    public function test_guest_and_non_admin_are_denied(): void
    {
        $this->get('/admin/pencarian-tanpa-hasil')->assertRedirect('/admin/login');

        auth()->logout();
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $res = $this->get('/admin/pencarian-tanpa-hasil');
        $this->assertContains($res->getStatusCode(), [403, 302]);
    }

    /* ---------------- retensi ---------------- */

    public function test_prune_command_deletes_rows_older_than_12_months(): void
    {
        foreach ([['zzz old', 13], ['zzz fresh', 11]] as [$q, $months]) {
            $m = new SearchMiss(['query' => $q, 'scope' => 'global']);
            $m->created_at = now()->subMonths($months);
            $m->save();
        }

        $this->artisan('search:prune-misses')->assertSuccessful();

        $this->assertSame(0, SearchMiss::where('query', 'zzz old')->count());
        $this->assertSame(1, SearchMiss::where('query', 'zzz fresh')->count());
    }

    public function test_prune_is_scheduled_daily(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'search:prune-misses'));
        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->first()->expression);
    }
}
