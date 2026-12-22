<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Catalog\GlobalSearch;
use App\Search\Suggest;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Card P3c-3: saran ejaan "Maksud kamu: …?" (App\Search\Suggest), "Ada N hasil di {Type} →",
 * status kosong di endpoint /cari dan halaman /cari.
 */
class GlobalSuggestTest extends TestCase
{
    /** Template panel header (#gs-tpl) dari HTML halaman. */
    private function headerTemplate(string $html): string
    {
        $start = strpos($html, '<script type="application/json" id="gs-tpl">');
        $this->assertNotFalse($start, 'tanpa #gs-tpl');
        $from = $start + strlen('<script type="application/json" id="gs-tpl">');
        $tpl = json_decode(substr($html, $from, strpos($html, '</script>', $from) - $from));
        $this->assertIsString($tpl);

        return $tpl;
    }

    /* ---------------- ambang & kamus ---------------- */

    public function test_thresholds_and_dictionary_come_from_the_catalog(): void
    {
        // Ambang: 1 suntingan untuk 4–6 huruf, 2 untuk ≥ 7 huruf, kata < 4 huruf dilewati.
        $this->assertSame(0, Suggest::threshold(3));
        $this->assertSame(1, Suggest::threshold(4));
        $this->assertSame(1, Suggest::threshold(6));
        $this->assertSame(2, Suggest::threshold(7));
        $this->assertSame(2, Suggest::threshold(12));

        // Kamus: nama vendor publik + nama kategori + nama area.
        $dict = Catalog::suggestDictionary();
        $this->assertContains('Ballroom Kebayoran', $dict);
        $this->assertContains('Catering', $dict);
        $this->assertContains('Jakarta Selatan', $dict);
        $this->assertContains('Depok', $dict);
        // Vendor tanpa jenis acara (tidak tampil di daftar publik) tidak masuk kamus: kata
        // "kebayoran" hilang dari kamus → "kebayorann" tidak lagi disarankan.
        $this->assertSame('kebayoran', Suggest::for('kebayorann'));
        $this->assertSame('serambi', Suggest::for('serambii'));
        $v = \App\Models\Vendor::where('slug', 'ballroom-kebayoran')->sole();
        DB::table('occasion_vendor')->where('vendor_id', $v->id)->delete();
        Catalog::flush();
        $this->assertNotContains('Ballroom Kebayoran', Catalog::suggestDictionary());
        // Vendor itu satu-satunya sumber kata "kebayoran" di kamus → koreksi "kebayorann" hilang.
        $found = false;
        foreach (Catalog::suggestDictionary() as $name) {
            if (in_array('kebayoran', \App\Catalog\Search::tokens($name), true)) {
                $found = true;
            }
        }
        $this->assertFalse($found, 'kata "kebayoran" tidak boleh tersisa di kamus');
        // "ballrom" → "ballroom" (kategori Venue, 33 vendor) tetap disarankan.
        $this->assertSame('ballroom', Suggest::for('ballrom'));
    }

    public function test_typo_hits_and_non_hits(): void
    {
        // 4–6 huruf, 1 suntingan → kena.
        $this->assertSame('depok', Suggest::for('depokk'));
        $this->assertSame('bogor', Suggest::for('bogorr'));
        // 4–6 huruf, 2 suntingan → tidak (ambang 1).
        $this->assertNull(Suggest::for('bogokkk'));
        // ≥ 7 huruf, 2 suntingan → kena.
        $this->assertSame('tangerang', Suggest::for('tangereng'));
        $this->assertSame('tangerang', Suggest::for('tangrang'));
        $this->assertSame('dokumentasi', Suggest::for('dokumntsi'));
        // ≥ 7 huruf, 3 suntingan → tidak (ambang 2). "tangerang" = 9 huruf, "tangerrnggg" = 3.
        $this->assertNull(Suggest::for('tangerrnggg'));
        $this->assertNull(Suggest::for('dokumntsii'));
        // Kueri utuh (bukan per kata): "ballrom" → "ballroom".
        $this->assertSame('ballroom', Suggest::for('ballrom'));
        // Frasa: satu kata dikoreksi ke kata/frasa kamus, kata lain dibiarkan.
        $this->assertSame('jakarta selatan', Suggest::for('jakarta selatn'));
        $this->assertSame('jakarta selatan', Suggest::for('jakrta selatan'));
        // Huruf besar/kecil, aksen, dan tanda baca dinormalisasi.
        $this->assertSame('depok', Suggest::for('  Depókk! '));
        $this->assertSame('katering halal', Suggest::for('Katerng halal'));
        $this->assertSame('jakarta selatan', Suggest::for('JAKARTA  Selatn'));
        // Kueri yang sudah benar → tidak pernah menyarankan dirinya sendiri: di GlobalSearch kueri
        // yang punya hasil tidak pernah diberi saran (walau Suggest::for sendiri bisa mengoreksi
        // satu kata yang kebetulan cocok dengan kata kamus lain, mis. "kemayoran" → "kebayoran",
        // "jakarta selatan" → "jakarta selaras": nama vendor tidak pernah jadi saran utuh dan
        // kueri itu sudah punya hasil).
        foreach (['ballroom', 'depok', 'Depok', 'DEKORASI', 'kemayoran', 'jakarta selatan'] as $ok) {
            $this->assertSame([], GlobalSearch::search($ok)['groups'] === [] ? ['no'] : [], $ok.' harus punya hasil');
            $this->assertNull(GlobalSearch::search($ok)['suggestion'], $ok);
        }
        // Kata < 4 huruf dilewati.
        $this->assertNull(Suggest::for('dk'));
        $this->assertNull(Suggest::for('ba'));
        $this->assertNull(Suggest::for('dek'));
    }

    public function test_short_words_inside_a_query_are_ignored(): void
    {
        // "dk" (2 huruf) dan "du" (2 huruf) tidak pernah dikoreksi; hanya kata panjangnya. Kata
        // pendek yang salah ikut terbawa apa adanya: "depokk dk" → "Depok dk" tidak punya hasil,
        // jadi tidak disarankan; "depokk du" → "Depok du" punya hasil (23 vendor) → disarankan.
        $this->assertSame('depok du', Suggest::for('depokk du'));
        $this->assertNull(Suggest::for('depokk dk'));
        // Kata yang sudah cocok di kamus dibiarkan apa adanya; "katerng" → "katering" (kata area/vendor).
        $this->assertSame('katering halal', Suggest::for('katerng halal'));
        $this->assertNull(Suggest::for('x'));
        // Semua kata pendek → tidak ada saran (walau "dk" berjarak 1 dari "depok").
        $this->assertNull(Suggest::for('dk bk jk'));
        $this->assertNull(Suggest::for('du'));
        // Kata pendek yang salah ketik tidak membuat kata lain dikoreksi.
        $this->assertNull(Suggest::for('xx depokk'));
    }

    public function test_no_suggestion_when_corrected_query_has_no_results(): void
    {
        // "veneu" → kandidat "venue" (kategori Venue): tapi "venue" TIDAK punya hasil di pencarian
        // global (teks cari vendor tidak memuat kata "venue") → tidak ada saran, walau "veneu"
        // punya kandidat di kamus.
        $this->assertSame([], GlobalSearch::search('veneu')['groups']);
        $this->assertNull(Suggest::for('veneu'));
        $this->assertNull(GlobalSearch::search('veneu')['suggestion']);
        // Kandidat yang hasilnya hanya ada di jenis acara lain: Suggest::for dengan lingkup chip =
        // null, tapi GlobalSearch tetap mengirimnya (bersama "Ada N hasil di …").
        // "dokumentasii" → "dokumentasi" (ada di Wedding 30, tidak ada di Social Gathering).
        $this->assertNull(Suggest::for('dokumentasii', 'social-gathering'));
        $this->assertSame('dokumentasi', Suggest::for('dokumentasii'));
        $d = GlobalSearch::search('dokumentasii', 'social-gathering');
        $this->assertSame('dokumentasi', $d['suggestion']);
        $this->assertNull($d['elsewhere']);
        $this->assertSame('wedding', GlobalSearch::search('dokumentasi', 'social-gathering')['elsewhere']['type']);
        // Di lingkup chip: "dekorasii" tidak disarankan untuk Social Gathering (0 hasil di sana),
        // tapi GlobalSearch tetap mengirim "dekorasi" (31 hasil di Wedding, 31 di Corporate).
        $this->assertNull(Suggest::for('dekorasii', 'social-gathering'));
        $d = GlobalSearch::search('dekorasii', 'social-gathering');
        $this->assertSame('dekorasi', $d['suggestion']);
        $this->assertNull($d['elsewhere']);
        // Halaman /cari untuk saran yang cuma cocok di luar chip: tautan saran ke Semua (bukan type=social-gathering).
        $html = $this->get('/cari?q=dekorasii&type=social-gathering')->assertOk()->getContent();
        $this->assertStringContainsString('data-cari-suggest-link href="/cari?q=dekorasi"', $html);
        // "dekorasi" yang disarankan memang punya hasil (≥ 1) — "beaauty" yang kandidatnya ada di
        // kamus kategori tapi 0 hasil di mana pun tidak pernah disarankan.
        $this->assertNotNull(GlobalSearch::search('dekorasi')['seeAll']);
        $this->assertNull(Suggest::for('beaauty'));
        // Kandidat yang punya hasil → saran.
        $this->assertSame('ballroom', GlobalSearch::search('ballrom')['suggestion']);
        $this->assertSame('ballroom', GlobalSearch::search('ballrom', 'wedding')['suggestion']);
        // Yang sudah ada hasil tidak pernah diberi saran.
        $this->assertNull(GlobalSearch::search('ballroom')['suggestion']);
        // Kueri tanpa hasil & tanpa kandidat → null.
        $this->assertNull(Suggest::for('zzzzqqqq'));
        $this->assertNull(GlobalSearch::search('zzzzqqqq')['suggestion']);
    }

    /* ---------------- "Ada N hasil di {Type} →" ---------------- */

    public function test_elsewhere_points_to_another_type_with_results(): void
    {
        // "dokumentasi" tidak ada di Social Gathering, tapi ada di Wedding (30).
        $d = GlobalSearch::search('dokumentasi', 'social-gathering');
        $this->assertSame([], $d['groups']);
        $this->assertSame(['type' => 'wedding', 'name' => 'Wedding', 'count' => 30, 'href' => '/cari?q='.'dokumentasi'.'&type=wedding'], $d['elsewhere']);
        $this->assertStringContainsString('"elsewhere":{"type":"wedding","name":"Wedding","count":30', $this->get('/cari?'.http_build_query(['q' => 'dokumentasi', 'type' => 'social-gathering']), ['Accept' => 'application/json'])->getContent());
        // Chip Semua & kueri tanpa hasil: null.
        $this->assertNull(GlobalSearch::search('zzzzqqqq')['elsewhere']);
        // Tidak ada tempat lain yang punya hasil → null.
        $this->assertNull(GlobalSearch::search('zzzzqqqq')['elsewhere']);
        $this->assertNull(GlobalSearch::search('dekorasi', 'wedding')['elsewhere']);
        // Ada hasil di chip aktif → tidak ada "di tempat lain".
        $this->assertNull(GlobalSearch::search('ballroom', 'wedding')['elsewhere']);
    }

    /* ---------------- halaman /cari (HTML) ---------------- */

    public function test_cari_page_renders_the_empty_state(): void
    {
        $res = $this->get('/cari?q=ballrom');
        $res->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
        $html = $res->getContent();
        // Tanpa hasil: "Tidak ada hasil untuk 'q'" + saran "Maksud kamu: <b>ballroom</b>?".
        $this->assertStringContainsString('data-cari-empty', $html);
        $this->assertStringContainsString('<h2 class="cari-empty-h">Tidak ada hasil untuk &quot;ballrom&quot;</h2>', $html);
        $this->assertStringContainsString('Maksud kamu: <b><a data-cari-suggest-link href="/cari?q=ballroom">ballroom</a></b>?', $html);
        // 3 tips.
        $this->assertStringContainsString('Periksa ejaan', $html);
        $this->assertStringContainsString('kata yang lebih sedikit', $html);
        $this->assertStringContainsString('nama kategori atau area', $html);
        // Grid kategori Wedding (default) memakai ubin kategori yang sama.
        $this->assertStringContainsString('class="cats"', $html);
        $this->assertStringContainsString('href="/wedding/venue"', $html);
        $this->assertStringContainsString('href="/wedding/catering"', $html);
        // CTA "Biar kami carikan" terisi q.
        $this->assertStringContainsString('Biar kami carikan', $html);
        $this->assertStringContainsString('/kasih-tau-kami?cari=ballrom', $html);
        // /kasih-tau-kami?cari=… mengisi "Yang kamu cari" di form.
        $form = $this->get('/kasih-tau-kami?cari=ballrom')->assertOk()->getContent();
        $this->assertStringContainsString('>ballrom</textarea>', $form);
    }

    public function test_cari_page_shows_elsewhere_and_active_type_grid(): void
    {
        $res = $this->get('/cari?q=dokumentasi&type=social-gathering');
        $res->assertOk();
        $html = $res->getContent();
        $this->assertStringContainsString('Ada 30 hasil di Wedding →', $html);
        $this->assertMatchesRegularExpression('/data-cari-elsewhere[^>]*href="[^"]*q=dokumentasi[^"]*type=wedding/', $html);
        $this->assertStringContainsString('<h2 class="cari-empty-h">Tidak ada hasil untuk &quot;dokumentasi&quot;</h2>', $html);
        // Ubin kategori memakai jenis acara yang sedang aktif (Social Gathering), bukan Wedding.
        $this->assertStringContainsString('href="/social-gathering/venue"', $html);
        $this->assertStringNotContainsString('<a class="cat" href="/wedding/', $html);
        // Tanpa tempat lain → tidak ada tautan "Ada N hasil".
        $this->assertStringNotContainsString('data-cari-elsewhere', $this->get('/cari?q=zzzzqqqq')->getContent());
    }

    public function test_cari_page_results_have_links_and_never_a_suggestion(): void
    {
        $html = $this->get('/cari?q=ballroom')->assertOk()->getContent();
        $this->assertStringContainsString('data-cari-results', $html);
        $this->assertStringContainsString('Venue di Corporate', $html);
        // Semua jenis acara (card #36): halaman tidak menautkan dirinya sendiri — satu-satunya
        // href="/cari?q=ballroom" adalah chip "Semua" yang aktif; tanpa "Lihat semua hasil (N)";
        // baris "+N lainnya" jadi <span> yang mengarahkan ke chip jenis acara.
        $total = array_sum(GlobalSearch::search('ballroom')['groups'][0]['counts']);
        $this->assertSame(1, substr_count($html, 'href="/cari?q=ballroom"'));
        $this->assertStringNotContainsString('class="gs-all cari-all"', $html);
        $this->assertStringNotContainsString('<a class="gs-more"', $html);
        $this->assertStringNotContainsString('Lihat semua hasil ('.$total.')', $html);
        $this->assertStringContainsString('pilih jenis acara di atas untuk melihat semuanya', $html);
        // Chip jenis acara tetap ada dan menaut ke /cari?q=ballroom&type=….
        $this->assertStringContainsString('href="/cari?q=ballroom&amp;type=wedding"', $html);
        $this->assertStringContainsString('href="/cari?q=ballroom&amp;type=corporate"', $html);
        $this->assertStringNotContainsString('data-cari-empty', $html);
        $this->assertStringNotContainsString('data-cari-suggest-toggle', $html);
        // Kueri dengan hasil tidak pernah diberi saran (walau salah satu katanya "mirip" kata kamus).
        $html = $this->get('/cari?q=jakarta%20selatan')->assertOk()->getContent();
        $this->assertStringContainsString('data-cari-results', $html);
        // Template #gs-tpl memang memuat teks saran (disembunyikan sampai ada saran), tapi area hasil
        // /cari sendiri tidak memuat saran: <main> sebelum #gs-tpl.
        $main = substr($html, strpos($html, '<main'), strpos($html, 'id="gs-tpl"') - strpos($html, '<main'));
        $this->assertStringNotContainsString('Maksud kamu', $main);
        $this->assertStringNotContainsString('data-cari-suggest', $main);
    }

    public function test_q_is_escaped_everywhere_in_empty_state(): void
    {
        $q = '"><img src=x onerror=alert(1)><b>zzz</b>';
        // Halaman /cari: semua kemunculan q di-escape.
        $html = $this->get('/cari?'.http_build_query(['q' => $q]))->assertOk()->getContent();
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<b>zzz</b>', $html);
        // e() memakai ENT_QUOTES/ENT_SUBSTITUTE: semua tanda kutip, < > jadi entitas.
        $this->assertStringContainsString('<h2 class="cari-empty-h">Tidak ada hasil untuk &quot;&quot;&gt;&lt;img src=x onerror=alert(1)&gt;&lt;b&gt;zzz&lt;/b&gt;&quot;</h2>', $html);
        $this->assertStringContainsString('&lt;b&gt;zzz&lt;/b&gt;', $html);
        // /kasih-tau-kami?cari=… (CTA "Biar kami carikan"): nilai di textarea di-escape.
        $form = $this->get('/kasih-tau-kami?'.http_build_query(['cari' => $q]))->assertOk()->getContent();
        $this->assertStringNotContainsString('<img src=x', $form);
        $this->assertStringContainsString('&quot;&gt;&lt;img src=x onerror=alert(1)&gt;', $form);
        // JSON /cari: q ter-escape (JSON_HEX_*), tidak ada < > mentah.
        $raw = $this->get('/cari?'.http_build_query(['q' => $q]), ['Accept' => 'application/json'])->assertOk()->getContent();
        $this->assertStringNotContainsString('<', $raw);
        $this->assertStringContainsString('\u003Cimg src=x', $raw);
        // Template header (#gs-tpl): markup kosong memakai x-text (bukan x-html), jadi q dari
        // state Alpine tidak pernah ditafsirkan sebagai HTML.
        $tpl = $this->headerTemplate($this->get('/')->assertOk()->getContent());
        $this->assertStringContainsString("'Tidak ada hasil untuk &quot;' + trimmed + '&quot;'", $tpl);
        $this->assertStringContainsString('x-text="suggestion"', $tpl);
        $this->assertStringContainsString('x-text="elsewhereText"', $tpl);
        $this->assertDoesNotMatchRegularExpression('/x-html="(?!icons\[)/', $tpl);
    }

    public function test_header_template_carries_the_empty_state_markup(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $start = strpos($html, '<script type="application/json" id="gs-tpl">');
        $from = $start + strlen('<script type="application/json" id="gs-tpl">');
        $tpl = json_decode(substr($html, $from, strpos($html, '</script>', $from) - $from));
        // Empty state + saran di panel header (di dalam #gs-tpl saja; tidak ada markup statis baru di layout).
        $this->assertStringContainsString('data-gs-empty', $tpl);
        $this->assertStringContainsString('Maksud kamu', $tpl);
        $this->assertStringContainsString('data-gs-suggest', $tpl);
        $this->assertStringContainsString('data-gs-tips', $tpl);
        $this->assertStringContainsString('data-gs-cats', $tpl);
        $this->assertStringContainsString('data-gs-demand', $tpl);
        $this->assertStringContainsString('data-gs-elsewhere', $tpl);
        $this->assertStringContainsString('class="gs-cat"', $tpl);
        // Grid dirender di klien dari cfg.grids[gridType]: tidak ada markup ubin per jenis acara.
        $this->assertStringContainsString('x-for="c in gridItems"', $tpl);
        $this->assertStringNotContainsString('data-gs-grid="wedding"', $tpl);
        $this->assertStringNotContainsString('href="/wedding/venue"', html_entity_decode(preg_replace('/data-cfg="[^"]*"/', '', $tpl)));
    }

    /* ---------------- probing: tanpa pencatatan, dibatasi ---------------- */

    public function test_probing_candidates_logs_only_the_typed_query(): void
    {
        $cookie = [(string) config('session.cookie') => 'test-session-id'];
        // "ballrom" tanpa hasil, kandidat "ballroom" diuji lewat GlobalSearch::search(log: false).
        $res = $this->call('GET', '/cari', ['q' => 'ballrom'], $cookie, [], ['HTTP_ACCEPT' => 'application/json']);
        $res->assertOk();
        $this->assertSame('ballroom', $res->json('suggestion'));
        $this->assertSame(['ballrom'], \App\Models\SearchMiss::pluck('query')->all());
        $this->assertGreaterThanOrEqual(1, Suggest::lastProbeCount());
    }

    public function test_internal_search_with_log_false_never_logs(): void
    {
        $this->call('GET', '/', [], [(string) config('session.cookie') => 'test-session-id']);
        GlobalSearch::search('zzzzqqqq', null, false, false);
        $this->assertSame(0, \App\Models\SearchMiss::count());
        GlobalSearch::search('zzzzqqqq');
        $this->assertSame(1, \App\Models\SearchMiss::count());
    }

    public function test_candidate_probes_are_capped(): void
    {
        foreach (['bogr', 'ballrom', 'jakrta selatn', 'katerng', 'zzzzz', 'dekorsi'] as $q) {
            Suggest::for($q);
            $this->assertLessThanOrEqual(Suggest::MAX_CANDIDATES, Suggest::lastProbeCount(), $q);
        }
        $this->assertSame(5, Suggest::MAX_CANDIDATES);
    }
}
