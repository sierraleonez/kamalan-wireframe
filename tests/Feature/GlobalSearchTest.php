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
        // Semua: SATU blok "Kategori & area" (bukan satu per jenis acara), maks. GROUP_LIMIT baris.
        $this->assertCount(1, $d['groups']);
        $g = $d['groups'][0];
        $this->assertNull($g['type']);
        $this->assertLessThanOrEqual(GlobalSearch::GROUP_LIMIT, count($g['rows']));
        $this->assertSame(GlobalSearch::GROUP_LIMIT, count($g['rows']));
        foreach ($g['rows'] as $r) {
            $this->assertContains($r['kind'], ['cat', 'area']);
            $this->assertGreaterThan(0, $r['meta']);
            $this->assertContains($r['type'], array_keys(Catalog::types()));
            $this->assertSame(Catalog::type($r['type'])['name'], $r['typeName']);
            $this->assertStringContainsString('/'.$r['type'].'/vendor?', $r['href']);
            $this->assertStringContainsString('q=jakarta%20selatan', $r['href']);
            // Jenis acaranya tertulis di baris (tidak ada judul per jenis acara).
            $this->assertStringContainsString($r['typeName'], $r['label']);
        }
        // Kategori dulu, lalu area; di dalamnya jumlah hasil terbanyak dulu.
        $kinds = array_column($g['rows'], 'kind');
        $cats = array_values(array_filter($kinds, fn ($k) => $k === 'cat'));
        $areas = array_values(array_filter($kinds, fn ($k) => $k === 'area'));
        $this->assertSame([...$cats, ...$areas], $kinds, 'baris kategori sebelum baris area');
        $byKind = fn (string $k) => array_column(array_filter($g['rows'], fn ($r) => $r['kind'] === $k), 'meta');
        foreach (['cat', 'area'] as $k) {
            $counts = $byKind($k);
            $sorted = $counts;
            rsort($sorted);
            $this->assertSame($sorted, $counts, 'baris '.$k.' urut jumlah menurun');
        }
        $this->assertSame(152, $g['total']);
        $this->assertSame('+39 lainnya di semua jenis acara', $g['moreText']);
        $this->assertSame(39, $g['more']);
        $this->assertSame(
            ['wedding' => 36, 'corporate' => 23, 'ulang-tahun' => 24, 'baby-kids' => 18, 'social-gathering' => 22, 'perayaan' => 29],
            $g['counts'],
        );
        // "Venue di Wedding · 16" → /wedding/vendor?kategori=venue&q=… (jalur daftar yang sama).
        $venue = collect($g['rows'])->firstWhere('label', 'Venue di Wedding');
        $this->assertNotNull($venue);
        $this->assertSame('wedding', $venue['type']);
        $this->assertSame(16, $venue['meta']);
        $this->assertSame('/wedding/vendor?kategori=venue&q=jakarta%20selatan', $venue['href']);
        $this->assertSame(count(Catalog::vendorsOf('wedding', 'venue', 'jakarta-selatan')), $venue['meta']);
        // Satu jenis acara, kueri yang baris areanya masuk 4 besar: satu blok, label menyebut
        // jenis acara & area (bukan "Area · …" tanpa konteks).
        $one = $this->searchJson('ballroom', 'wedding');
        $this->assertCount(1, $one['groups']);
        $this->assertLessThanOrEqual(GlobalSearch::GROUP_LIMIT, count($one['groups'][0]['rows']));
        $area = collect($one['groups'][0]['rows'])->firstWhere('kind', 'area');
        $this->assertNotNull($area);
        $this->assertSame('Area · Depok · Wedding', $area['label']);
        $this->assertSame('wedding', $area['type']);
        $this->assertSame(3, $area['meta']);
        $this->assertSame(count(Search::filter(Catalog::vendorsOf('wedding', null, 'depok'), 'ballroom')), $area['meta']);
        $this->assertSame('/wedding/vendor?area=depok&q=ballroom', $area['href']);
        // Wedding saja: kategori "Venue di Wedding" dulu, lalu area (Depok 3 dulu, baru seri 2/1
        // sesuai urutan katalog).
        $this->assertSame(['cat', 'area', 'area', 'area'], array_column($one['groups'][0]['rows'], 'kind'));
        $this->assertSame(['Venue di Wedding', 'Area · Depok · Wedding', 'Area · Jakarta Selatan · Wedding', 'Area · Jakarta Barat · Wedding'], array_column($one['groups'][0]['rows'], 'label'));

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

    public function test_category_area_block_is_always_one_block_of_at_most_four_rows(): void
    {
        // Apa pun chip-nya: satu blok, maks. 4 baris — tidak berulang per jenis acara.
        foreach ([null, 'wedding', 'corporate', 'ulang-tahun', 'baby-kids', 'social-gathering', 'perayaan'] as $type) {
            foreach (['ballroom', 'jakarta selatan', 'catering halal', 'venue', 'rooftop', 'kebayoran'] as $q) {
                $d = $this->searchJson($q, $type);
                if ($d['groups'] === []) {
                    continue;
                }
                $this->assertCount(1, $d['groups'], $q.' / '.($type ?? 'Semua'));
                $g = $d['groups'][0];
                $this->assertNull($g['type']);
                $this->assertNotEmpty($g['rows']);
                $this->assertLessThanOrEqual(GlobalSearch::GROUP_LIMIT, count($g['rows']), $q.' / '.($type ?? 'Semua'));
                $this->assertGreaterThanOrEqual(1, count($g['rows']));
                if ($type !== null) {
                    foreach ($g['rows'] as $r) {
                        $this->assertSame($type, $r['type'], $q.' / '.$type);
                        $this->assertStringStartsWith('/'.$type.'/vendor?', $r['href']);
                    }
                }
            }
        }
    }

    public function test_ballroom_rows_are_ranked_categories_first_then_areas_by_count(): void
    {
        $d = $this->searchJson('ballroom');
        $this->assertCount(1, $d['groups']);
        $rows = $d['groups'][0]['rows'];
        $this->assertCount(GlobalSearch::GROUP_LIMIT, $rows);
        // Semua baris teratas adalah kategori (venue, 10/8/5/4) — area belum masuk 4 besar.
        $this->assertSame(['cat', 'cat', 'cat', 'cat'], array_column($rows, 'kind'));
        $this->assertSame([
            ['Venue di Corporate', 10, 'corporate'],
            ['Venue di Wedding', 8, 'wedding'],
            ['Venue di Celebration', 5, 'perayaan'],
            ['Venue di Social Gathering', 4, 'social-gathering'],
        ], array_map(fn ($r) => [$r['label'], $r['meta'], $r['type']], $rows));
        // Tiap baris kategori = hitungan Search::filter untuk kategori & jenis acara itu.
        foreach ($rows as $r) {
            parse_str(parse_url($r['href'], PHP_URL_QUERY), $qs);
            $this->assertSame($r['type'], explode('/', trim(parse_url($r['href'], PHP_URL_PATH), '/'))[0]);
            $this->assertSame('ballroom', $qs['q']);
            $this->assertSame(
                count(Search::filter(Catalog::vendorsOf($r['type'], $qs['kategori']), 'ballroom')),
                $r['meta'],
                $r['label'],
            );
        }
        // Satu jenis acara (Corporate): kategori "Venue di Corporate" dulu, lalu area (jumlah menurun).
        $corp = $this->searchJson('ballroom', 'corporate');
        $cr = $corp['groups'][0]['rows'];
        $this->assertSame('cat', $cr[0]['kind']);
        $this->assertSame('Venue di Corporate', $cr[0]['label']);
        $this->assertSame(10, $cr[0]['meta']);
        $areaRows = array_slice($cr, 1);
        $this->assertNotEmpty($areaRows);
        foreach ($areaRows as $r) {
            $this->assertSame('area', $r['kind']);
            $this->assertSame('corporate', $r['type']);
            $this->assertStringEndsWith(' · Corporate', $r['label']);
            parse_str(parse_url($r['href'], PHP_URL_QUERY), $qs);
            $this->assertArrayHasKey('area', $qs);
            $this->assertArrayNotHasKey('kategori', $qs);
            $this->assertSame('ballroom', $qs['q']);
            $this->assertSame(count(Search::filter(Catalog::vendorsOf('corporate', null, $qs['area']), 'ballroom')), $r['meta']);
        }
        $areaCounts = array_column($areaRows, 'meta');
        $sorted = $areaCounts;
        rsort($sorted);
        $this->assertSame($sorted, $areaCounts, 'baris area urut jumlah menurun');
        $this->assertSame(10, $corp['groups'][0]['counts']['corporate']);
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
        // Tetap satu blok; semua barisnya dari jenis acara yang dipilih.
        $this->assertCount(1, $corp['groups']);
        $this->assertSame(['corporate'], array_values(array_unique(array_column($corp['groups'][0]['rows'], 'type'))));
        $this->assertSame(['corporate'], array_keys($corp['groups'][0]['counts']));
        $this->assertSame('Venue di Corporate', $corp['groups'][0]['rows'][0]['label']);
        $this->assertNotSame($all['groups'], $corp['groups']);
        foreach ($corp['vendors'] as $v) {
            $this->assertSame('corporate', $v['type']);
            $this->assertContains('corporate', Catalog::vendor($v['slug'])['types']);
            $this->assertStringStartsWith('/corporate/', $v['href']);
        }
        // Satu jenis acara juga dibatasi GROUP_LIMIT (4) — sama dengan Semua.
        $this->assertLessThanOrEqual(GlobalSearch::GROUP_LIMIT, count($corp['groups'][0]['rows']));
        $this->assertSame(GlobalSearch::GROUP_LIMIT, count($corp['groups'][0]['rows']));
        $this->assertSame('+4 lainnya di Corporate', $corp['groups'][0]['moreText']);
        // Type tidak dikenal = Semua.
        $bad = $this->searchJson('ballroom', 'tidak-ada');
        $this->assertNull($bad['type']);
        $this->assertSame($all['groups'], $bad['groups']);
        // Hanya jenis acara pilihan untuk bundle.
        $this->assertTrue(collect($this->searchJson('wedding', 'corporate')['bundles'])->every(fn ($b) => $b['type'] === 'corporate'));
    }

    public function test_see_all_targets_chosen_type_or_type_with_most_results(): void
    {
        // Semua (tanpa jenis acara): "Lihat semua" → halaman hasil semua jenis acara /cari?q=…
        // (card #36), bukan daftar satu jenis acara; label menyebut total vendor lintas jenis acara.
        $d = $this->searchJson('ballroom');
        $counts = $d['groups'][0]['counts'];
        $max = max($counts);
        $this->assertSame($max, $d['best']['count']);
        $this->assertSame(array_search($max, $counts, true), $d['best']['type']);
        $this->assertSame('corporate', $d['best']['type']);
        $this->assertNull($d['seeAll']['type']);
        $this->assertNull($d['seeAll']['name']);
        $this->assertSame('/cari?q=ballroom', $d['seeAll']['href']);
        $this->assertSame(array_sum($counts), $d['groups'][0]['total']);
        $this->assertSame(array_sum($counts), $d['seeAll']['total']);
        $this->assertSame(array_sum($counts), $d['seeAll']['count']);
        $this->assertStringNotContainsString(Catalog::type($d['best']['type'])['name'], (string) $d['seeAll']['name']);
        $this->assertSame(['wedding', 'corporate', 'ulang-tahun', 'baby-kids', 'social-gathering', 'perayaan'], array_keys($counts));

        // Jenis acara dipilih: lihat semua ke jenis acara itu (tidak berubah).
        $corp = $this->searchJson('ballroom', 'corporate');
        $this->assertSame('/corporate/vendor?q=ballroom', $corp['seeAll']['href']);
        $this->assertSame('corporate', $corp['seeAll']['type']);

        // Tanpa hasil: tidak ada lihat semua.
        $none = $this->searchJson('zzzz-tidak-ada-vendor');
        $this->assertSame([], $none['groups']);
        $this->assertSame([], $none['vendors']);
        $this->assertSame([], $none['bundles']);
        $this->assertNull($none['seeAll']);
        $this->assertNull($none['best']);
    }

    public function test_see_all_href_for_all_types_and_for_one_type(): void
    {
        // Helper: Semua → /cari?q=…; satu jenis acara → /{type}/vendor?q=….
        $this->assertSame('/cari?q=ballroom', GlobalSearch::allResultsHref('ballroom'));
        $this->assertSame('/cari?q=jakarta+selatan', GlobalSearch::allResultsHref('jakarta selatan'));
        $this->assertSame('/wedding/vendor?q=ballroom', GlobalSearch::seeAllHref('wedding', 'ballroom'));
        $this->assertSame('/wedding/vendor?q=jakarta%20selatan', GlobalSearch::seeAllHref('wedding', 'jakarta selatan'));
        $this->assertSame('/cari?q=ballroom', GlobalSearch::search('ballroom', null)['seeAll']['href']);
        $this->assertSame('/wedding/vendor?q=ballroom', GlobalSearch::search('ballroom', 'wedding')['seeAll']['href']);
    }

    public function test_see_all_target_is_a_working_listing_page_with_q(): void
    {
        // Semua: halaman /cari memuat semua jenis acara (HTML, bukan JSON panel).
        $d = $this->searchJson('ballroom');
        $path = $d['seeAll']['href'];
        $this->assertSame('/cari?q=ballroom', $path);
        $html = $this->get($path)->assertOk();
        $this->assertStringStartsWith('text/html', (string) $html->headers->get('content-type'));
        $content = $html->getContent();
        $this->assertStringContainsString('Hasil untuk', $content);
        $total = array_sum($d['groups'][0]['counts']);
        $this->assertStringContainsString('Di semua jenis acara: '.$total.' vendor cocok.', $content);
        // Tanpa jenis acara dipilih: halaman tidak menautkan dirinya sendiri (card #36) — satunya
        // href="/cari?q=ballroom" hanya chip "Semua" yang sedang aktif, bukan tautan <a class="gs-all">
        // atau <a class="gs-more">; baris "Lihat semua hasil (N)" tidak dirender, dan baris "+N lainnya"
        // jadi <span> tanpa href yang mengarahkan ke chip jenis acara di atas.
        $this->assertSame(1, substr_count($content, 'href="/cari?q=ballroom"'));
        $this->assertDoesNotMatchRegularExpression('#<a\b[^>]*class="(gs-all|cari-all)[^"]*"[^>]*href="/cari\?q=ballroom"#', $content);
        $this->assertDoesNotMatchRegularExpression('#<a\b[^>]*href="/cari\?q=ballroom"[^>]*>\s*<span class="gs-t">Lihat semua#', $content);
        $this->assertStringNotContainsString('Lihat semua hasil ('.$total.')', $content);
        $this->assertStringNotContainsString('cari-all', $content);
        $this->assertGreaterThan(0, $d['groups'][0]['more']);
        $this->assertStringContainsString('+'.$d['groups'][0]['more'].' lainnya, pilih jenis acara di atas untuk melihat semuanya', $content);
        $this->assertDoesNotMatchRegularExpression('#<a\b[^>]*class="gs-more"#', $content);
        $this->assertStringContainsString('<span class="gs-more">+'.$d['groups'][0]['more'].' lainnya, pilih jenis acara di atas untuk melihat semuanya</span>', $content);
        parse_str(parse_url($path, PHP_URL_QUERY), $qs);
        $this->assertSame('ballroom', $qs['q']);
        $this->assertArrayNotHasKey('type', $qs);
        // Jenis acara dipilih: kedua tautan (baris "+N lainnya" dan "Lihat semua hasil") mengarah ke
        // halaman daftar jenis acara itu /{type}/vendor?q=… (tidak berubah).
        $wed = $this->get('/cari?q=ballroom&type=wedding')->assertOk()->getContent();
        $this->assertStringContainsString('href="/wedding/vendor?q=ballroom"', $wed);
        $this->assertStringContainsString('class="gs-all cari-all" href="/wedding/vendor?q=ballroom"', $wed);
        $this->assertMatchesRegularExpression('#<a class="gs-more" href="/wedding/vendor\?q=ballroom">\+[0-9]+ lainnya di Wedding · Lihat semua</a>#', $wed);
        $this->assertStringNotContainsString('pilih jenis acara di atas', $wed);
        $this->assertStringContainsString('Lihat semua hasil "ballroom"', $wed);
        // Dengan jenis acara dipilih tidak ada tautan hasil yang menaut ke /cari?…: chip "Semua" ke
        // /cari?q=ballroom tetap ada (reset jenis acara), tapi dua tautan hasil (baris "+N lainnya" dan
        // "Lihat semua hasil") hanya ke /wedding/vendor?q=ballroom — tidak ada <a> yang menaut ke diri sendiri.
        $this->assertSame(2, substr_count($wed, 'href="/wedding/vendor?q=ballroom"'));
        $this->assertStringNotContainsString('class="cari-all" href="/cari?', $wed);
        $this->assertStringNotContainsString('class="gs-more" href="/cari?', $wed);
        $this->assertDoesNotMatchRegularExpression('#<a\b[^>]*class="[^"]*(gs-all|cari-all|gs-more)[^"]*"[^>]*href="/cari\?#', $wed);
        $corp = $this->searchJson('ballroom', 'corporate');
        $listPath = $corp['seeAll']['href'];
        $this->assertSame('/corporate/vendor?q=ballroom', $listPath);
        $this->get($listPath)->assertOk()->assertDontSee('Hasil untuk', false);
        parse_str(parse_url($listPath, PHP_URL_QUERY), $lqs);
        $this->assertSame('ballroom', $lqs['q']);
        [$type] = explode('/', trim($listPath, '/'));
        $p = Pages::listing($type, null, null, $lqs, 1000);
        $this->assertGreaterThan(0, $p['total']);
        $this->assertSame($corp['best']['count'], $p['total']);
    }

    public function test_cari_page_without_type_never_links_to_itself(): void
    {
        // Card #36 finding: /cari tanpa jenis acara dipilih tidak pernah menautkan halaman ke dirinya sendiri.
        $html = $this->get('/cari?q=ballroom')->assertOk()->getContent();
        // Satu-satunya href="/cari?q=ballroom" adalah chip "Semua" yang aktif; tidak ada <a> lain
        // (tanpa tautan "Lihat semua hasil (N)" dan tanpa <a class="gs-more">) yang menaut ke halaman ini.
        $this->assertSame(1, substr_count($html, 'href="/cari?q=ballroom"'));
        $this->assertMatchesRegularExpression('#<a class="gs-chip on" href="/cari\?q=ballroom">Semua</a>#', $html);
        $this->assertStringNotContainsString('class="gs-all cari-all"', $html);
        $this->assertStringNotContainsString('<a class="gs-more"', $html);
        $this->assertStringNotContainsString('Lihat semua hasil (', $html);
        $this->assertStringContainsString('pilih jenis acara di atas', $html);
        // Dengan jenis acara dipilih: tautan "Lihat semua" tetap ke /{type}/vendor?q=….
        $wed = $this->get('/cari?q=ballroom&type=wedding')->assertOk()->getContent();
        $this->assertStringContainsString('href="/wedding/vendor?q=ballroom"', $wed);
        // Panel header (template #gs-tpl di halaman) tetap memuat seeAllLabel / submit tak berubah:
        // "Lihat semua hasil (N)" JS diarahkan ke /cari?q=… (Semua) lewat allResultsHref.
        $js = file_get_contents(resource_path('js/blade.js'));
        $this->assertStringContainsString("this.go('/cari?q='", $js);
        $this->assertStringContainsString('get seeAllLabel()', $js);
    }

    public function test_matching_is_the_same_as_the_list_search(): void
    {
        // Satu pencocok: jumlah & daftar vendor per grup = Search::filter di daftar, tanpa pencocok kedua.
        foreach (['catering halal', 'kebayoran', 'rooftop', 'jaksel', 'indoor outdoor'] as $q) {
            $d = $this->searchJson($q, 'wedding');
            $want = array_column(Search::filter(Catalog::vendorsOf('wedding', null), $q), 'slug');
            $this->assertNotEmpty($want, $q);
            $this->assertCount(1, $d['groups'], $q);
            $this->assertSame(count($want), $d['groups'][0]['total'], $q);
            $this->assertSame(['wedding' => count($want)], $d['groups'][0]['counts'], $q);
            // Jumlah per kategori & per area di baris = hitungan Search::filter yang sama.
            foreach ($d['groups'][0]['rows'] as $r) {
                parse_str(parse_url($r['href'], PHP_URL_QUERY), $qs);
                $this->assertSame('wedding', $r['type'], $q.' '.$r['label']);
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
        // Vendor yang dihapus dari semua jenis acara juga tidak ikut dihitung (wedding 8 → 7,
        // corporate 10 → 9, total 33 → 29 karena vendor itu terdaftar di 4 jenis acara).
        $this->assertSame(7, $all['groups'][0]['counts']['wedding']);
        $this->assertSame(9, $all['groups'][0]['counts']['corporate']);
        $this->assertSame(29, $all['groups'][0]['total']);
        foreach ($all['groups'][0]['rows'] as $r) {
            parse_str(parse_url($r['href'], PHP_URL_QUERY), $qs);
            $this->assertSame(
                count(Search::filter(Catalog::vendorsOf($r['type'], $qs['kategori'] ?? null, $qs['area'] ?? null), 'ballroom')),
                $r['meta'],
                $r['label'],
            );
        }

        // Vendor yang hanya terdaftar di corporate: muncul di Semua (hitungan & vendor), tidak saat
        // disaring ke wedding.
        $v->forceFill(['name' => 'Zebra Khusus Ballroom'])->save();
        DB::table('occasion_vendor')->insert(['vendor_id' => $v->id, 'occasion_id' => DB::table('occasions')->where('slug', 'corporate')->value('id')]);
        Catalog::flush();
        $all = $this->searchJson('zebra khusus ballroom');
        $this->assertCount(1, $all['groups']);
        $this->assertSame(['corporate' => 1], $all['groups'][0]['counts']);
        $this->assertSame('Venue di Corporate', $all['groups'][0]['rows'][0]['label']);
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
        $this->getJson('/cari?q=ballroom')->assertOk()->assertJsonPath('seeAll.href', '/cari?q=ballroom')
            ->assertJsonPath('seeAll.type', null)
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
            // Pemicu HP (ikon kaca pembesar), aria, form GET biasa (tanpa JS) ke /cari?q= (Semua).
            $this->assertStringContainsString('data-gs-open', $tpl, $path);
            $this->assertStringContainsString('openPhone($event)', $tpl, $path);
            $this->assertStringContainsString('<form class="nsearch-form" data-gs-form method="GET" action="/cari" role="search"', $tpl, $path);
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

    public function test_more_text_is_a_see_all_link_not_in_the_keyboard_index(): void
    {
        // "+N lainnya" adalah <a> ke href lihat semua (bukan <p> mati); tidak punya role="option"/data-index.
        $tpl = $this->headerTemplate($this->get('/')->assertOk()->getContent());
        $this->assertStringContainsString('<a class="gs-more"', $tpl);
        $this->assertStringNotContainsString('<p class="gs-more"', $tpl);
        $this->assertStringContainsString(':href="g.href"', $tpl);
        $this->assertStringContainsString("' · Lihat semua'", $tpl);
        $this->assertDoesNotMatchRegularExpression('/<a class="gs-more"[^>]*(role="option"|data-index)/', $tpl);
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
