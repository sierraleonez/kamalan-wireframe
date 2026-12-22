<?php

namespace Tests\Feature;

use App\Catalog\Pages;
use App\Catalog\Present as P;
use App\Livewire\Listing;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Daftar tanpa batas (card #14, P2b): paging server ?halaman=N (tanpa JS / crawler), batas
 * ukuran batch (9 HP / 12 desktop — server tidak pernah percaya nilai lain), kanonis & rel
 * prev/next, dan nilai halaman tidak sah yang tidak pernah 500.
 */
class InfiniteScrollTest extends TestCase
{
    /** Bulatkan ke atas total/batch, minimal 1. */
    private function lastPage(int $total): int
    {
        return max(1, (int) ceil($total / Pages::BATCH));
    }

    /** Jumlah kartu di daftar (bukan kartu rekomendasi di bawahnya) dari HTML. */
    private function cardCount(string $html): int
    {
        $start = strpos($html, 'class="lresults"');
        $this->assertNotFalse($start, 'daftar .lresults ada di HTML');
        $end = strpos($html, 'class="feed-more"', $start);
        $region = substr($html, $start, $end === false ? null : $end - $start);

        return substr_count($region, '<article class="card');
    }

    /* ---------------- halaman valid: tiap halaman = kartu 1..N×12 ---------------- */

    public function test_halaman_renders_cumulative_server_pages(): void
    {
        $total = Pages::listing('wedding', 'venue', null, [])['total'];
        $this->assertGreaterThan(24, $total, 'katalog demo punya cukup venue untuk beberapa halaman');
        $last = $this->lastPage($total);

        // Halaman 1 (tanpa ?halaman) = 1 batch server = 12 kartu.
        $first = $this->get('/wedding/venue')->assertOk();
        $this->assertSame(min(12, $total), $this->cardCount($first->getContent()));

        for ($n = 2; $n <= min($last, 6); $n++) {
            $html = $this->get('/wedding/venue?halaman='.$n)->assertOk()->getContent();
            $this->assertSame(min($n * Pages::BATCH, $total), $this->cardCount($html), "?halaman=$n memuat kartu 1..".($n * 12));
        }

        // Halaman terakhir memuat semua kartu (1..total) dan tidak punya tautan "berikutnya".
        $end = $this->get('/wedding/venue?halaman='.$last)->assertOk()->getContent();
        $this->assertSame($total, $this->cardCount($end));
        $this->assertStringNotContainsString('rel="next"', $end);
        $this->assertStringContainsString('<a class="btn btn-line pager-prev" href="/wedding/venue?halaman='.($last - 1).'" rel="prev">', $end);

        // Lebih dari halaman terakhir dijepit ke halaman terakhir: tetap 1..total, kanonis = halaman terakhir.
        $over = $this->get('/wedding/venue?halaman='.$last.'&x=1')->assertOk()->getContent();
        $this->assertSame($total, $this->cardCount($over));
        $beyond = $this->get('/wedding/venue?halaman='.($last + 5))->assertOk()->getContent();
        $this->assertSame($total, $this->cardCount($beyond));
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/venue').'?halaman='.$last.'">', $beyond);
    }

    public function test_halaman_pager_links_keep_filters_and_q_last(): void
    {
        // Filter tipe (banyak hasil) + q: tautan pager mempertahankan filter, q selalu terakhir.
        // (Di dokumen HTML, & di atribut href divalidasi sebagai &amp;.)
        $html = $this->get('/wedding/venue?tipe=outdoor&q=a&halaman=2')->assertOk()->getContent();
        $this->assertStringContainsString('<a class="btn btn-line pager-prev" href="/wedding/venue?tipe=outdoor&amp;q=a" rel="prev">', $html);
        $this->assertStringContainsString('<a class="btn btn-line pager-next" href="/wedding/venue?tipe=outdoor&amp;halaman=3&amp;q=a" rel="next">', $html);
        preg_match_all('/<a class="btn btn-line pager-(prev|next)" href="([^"]*)"/', $html, $m, PREG_SET_ORDER);
        $this->assertCount(2, $m);
        foreach ($m as [, $dir, $href]) {
            $href = html_entity_decode($href);
            // Tautan pager mempertahankan filter & q; q selalu terakhir.
            $this->assertStringEndsWith('q=a', $href, $dir.' q terakhir: '.$href);
        }
        // Rel prev/next di <nav data-pager> memakai rel yang benar (prev di halaman 2 → tanpa ?halaman,
        // next → halaman 3), sama dengan tautan pager tanpa JS.
        $this->assertStringContainsString('rel="prev"', $html);
        $this->assertStringContainsString('rel="next"', $html);
        // Halaman 1 dengan filter+q: berikutnya = halaman 2, filter & q urutan sama (q terakhir).
        $this->get('/wedding/venue?tipe=outdoor&q=a')->assertOk()
            ->assertSee('<a class="btn btn-line pager-next" href="/wedding/venue?tipe=outdoor&amp;halaman=2&amp;q=a" rel="next">', false);
        // Halaman 2 tanpa filter: sebelumnya = alamat halaman 1 (tanpa ?halaman).
        $this->get('/wedding/venue?q=a&halaman=2')->assertOk()
            ->assertSee('<a class="btn btn-line pager-prev" href="/wedding/venue?q=a" rel="prev">', false);
    }

    /* ---------------- nilai halaman tidak sah: tidak pernah 500 ---------------- */

    public function test_invalid_halaman_never_500_and_falls_back_to_page_one(): void
    {
        $first = $this->get('/wedding/venue')->assertOk()->getContent();
        $firstCount = $this->cardCount($first);
        $this->assertSame(min(12, Pages::listing('wedding', 'venue', null, [])['total']), $firstCount);

        foreach (['0', '-1', 'abc', '1.5', ' 2x', '+2', '', 'halaman[]=1'] as $raw) {
            $url = $raw === 'halaman[]=1' ? '/wedding/venue?halaman[]=1' : '/wedding/venue?halaman='.urlencode($raw);
            $res = $this->get($url);
            $res->assertOk();
            $html = $res->getContent();
            $this->assertSame($firstCount, $this->cardCount($html), "nilai tidak sah '$raw' = halaman 1");
            $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/venue').'">', $html, "kanonis halaman 1 untuk '$raw'");
            $this->assertStringContainsString('<a class="btn btn-line pager-next" href="/wedding/venue?halaman=2" rel="next">', $html);
        }

        // Nilai tidak sah juga aman di halaman semua vendor & halaman pendarat area.
        $this->get('/wedding/vendor?halaman[]=x')->assertOk();
        $this->get('/wedding/vendor?halaman=-3')->assertOk();
        $this->get('/wedding/venue/jakarta-selatan?halaman[]=x')->assertOk();
        $this->get('/wedding/venue/jakarta-selatan?halaman=0')->assertOk();

        // Nilai berupa angka yang melewati halaman terakhir (termasuk puluhan digit: tidak overflow)
        // dijepit ke halaman terakhir, bukan 500 dan bukan halaman 1.
        $vendors = $this->get('/wedding/vendor')->assertOk()->getContent();
        $vendorsCount = $this->cardCount($vendors);
        $vTotal = Pages::listing('wedding', null, null, [])['total'];
        $vLast = $this->lastPage($vTotal);
        foreach (['1000000', '999999999999999999999999'] as $huge) {
            $html = $this->get('/wedding/vendor?halaman='.$huge)->assertOk()->getContent();
            $this->assertSame($vTotal, $this->cardCount($html), "halaman=$huge dijepit ke halaman terakhir");
            $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/vendor').'?halaman='.$vLast.'">', $html);
        }
        $this->assertSame(min(12, $vTotal), $vendorsCount);
    }

    /* ---------------- batas batch: server hanya menerima 9 atau 12 ---------------- */

    public function test_batch_size_only_accepts_9_or_12(): void
    {
        $this->assertSame(9, Pages::batchSize(9));
        $this->assertSame(12, Pages::batchSize(12));
        $this->assertSame(12, Pages::batchSize(1));
        $this->assertSame(12, Pages::batchSize(5));
        $this->assertSame(12, Pages::batchSize(24));
        $this->assertSame(12, Pages::batchSize(100));
        $this->assertSame(12, Pages::batchSize(0));
        $this->assertSame(12, Pages::batchSize(-9));
        $this->assertSame(12, Pages::batchSize('9'));
        $this->assertSame(12, Pages::batchSize(null));
        $this->assertSame(12, Pages::batchSize([9]));
    }

    public function test_listing_component_more_and_goto_page_clamp_batch_and_total(): void
    {
        $total = Pages::listing('wedding', 'venue', null, [])['total'];
        $this->assertGreaterThan(24, $total);

        // Lebih dari 12 dipaksa 12: more(100) = halaman 2 × 12 = 24, bukan 100.
        $lw = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('setBatch', 12)
            ->assertSet('batch', 12)
            ->assertSet('shown', 12)
            ->call('more', 100)
            ->assertSet('batch', 12)
            ->assertSet('page', 2)
            ->assertSet('shown', 24);
        $this->assertSame(24, $lw->get('shown'));

        // Nilai 5 tidak dikenal: dipaksa 12 (halaman 3 × 12 = 36), tidak pernah 9 atau 5.
        $lw->call('more', 5)->assertSet('batch', 12)->assertSet('page', 3)->assertSet('shown', 36);

        // 9 sah (HP): halaman 1 = 9 kartu; gotoPage(2, 9) = 18.
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('setBatch', 9)
            ->assertSet('batch', 9)
            ->assertSet('shown', 9)
            ->call('gotoPage', 2, 9)
            ->assertSet('page', 2)
            ->assertSet('shown', 18)
            ->call('gotoPage', 2, 100)
            ->assertSet('batch', 12)
            ->assertSet('shown', 24);

        // Halaman demi halaman berhenti di total; more() setelah halaman terakhir tidak menambah.
        $lw = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])->call('setBatch', 12);
        for ($i = 0; $i < 50; $i++) {
            $lw->call('more', 12);
        }
        $lw->assertSet('page', $this->lastPage($total))->assertSet('shown', $total);
    }

    public function test_more_accepts_9_batch_from_phone(): void
    {
        $lw = Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('more', 9)
            ->assertSet('batch', 9)
            ->assertSet('page', 2)
            ->assertSet('shown', 18)
            ->assertSee('data-page="2"', false)
            ->assertSee('data-shown="18"', false);
        $this->assertSame(18, $lw->get('shown'));
    }

    /* ---------------- filter/urut/area/cari reset ke batch pertama ---------------- */

    public function test_filter_change_resets_to_page_one(): void
    {
        // Halaman 2 dibuka lewat ?halaman=2 (tanpa JS) → komponen hidrasi di halaman 2 × batch server.
        Livewire::withQueryParams(['halaman' => 2])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->assertSet('page', 2)
            ->assertSet('shown', 24)
            ->set('tipe', 'outdoor')
            ->assertSet('page', 1)
            ->assertSet('shown', 12);

        // Urutan (sort) berubah → halaman 1.
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('gotoPage', 3, 12)
            ->assertSet('page', 3)
            ->set('urut', 'price-asc')
            ->assertSet('page', 1)
            ->assertSet('shown', 12);

        // Area di halaman kategori: toggleArea menavigasi ke halaman pendarat area (komponen baru,
        // halaman 1). Di halaman semua vendor toggleArea juga menavigasi (navigate: true).
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('gotoPage', 3, 12)
            ->assertSet('page', 3)
            ->call('toggleArea', 'jakarta-selatan')
            ->assertRedirect('/wedding/venue/jakarta-selatan');
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => ''])
            ->call('gotoPage', 3, 12)
            ->assertSet('page', 3)
            ->call('toggle', 'terverifikasi')
            ->assertRedirect();

        // Filter lain & area di tempat: reset ke halaman 1 × batch.
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('gotoPage', 3, 12)
            ->set('kapasitas', '150-300')
            ->assertSet('page', 1)
            ->assertSet('shown', 12);
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('gotoPage', 3, 12)
            ->set('tipe', 'outdoor')
            ->assertSet('page', 1)
            ->assertSet('shown', 12)
            ->call('remove', 'tipe')
            ->assertSet('page', 1)
            ->assertSet('shown', 12);
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('gotoPage', 3, 12)
            ->call('setAreas', ['jakarta-selatan'])
            ->assertSet('page', 1)
            ->assertSet('shown', 12);

        // Pencarian (q) berubah → halaman 1, q tetap.
        Livewire::withQueryParams(['q' => 'a'])
            ->test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('gotoPage', 2, 12)
            ->assertSet('page', 2)
            ->set('searchQ', 'ballroom')
            ->assertSet('q', 'ballroom')
            ->assertSet('page', 1)
            ->assertSet('shown', 12);

        // Chip cepat HP (pickOpt) → halaman 1.
        Livewire::test(Listing::class, ['type' => 'wedding', 'cat' => 'venue'])
            ->call('gotoPage', 3, 12)
            ->call('pickOpt', 'kapasitas', 'lt150')
            ->assertSet('page', 1)
            ->assertSet('shown', 12);
    }

    /* ---------------- kanonis, og:url, tautan pager ---------------- */

    public function test_canonical_and_pager_links_for_paged_listings(): void
    {
        // Halaman 1: kanonis tanpa ?halaman; hanya tautan pager "berikutnya" (halaman 2).
        $p1 = $this->get('/wedding/venue')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/venue').'">', $p1);
        $this->assertStringContainsString('<meta property="og:url" content="'.url('/wedding/venue').'">', $p1);
        $this->assertStringContainsString('<nav class="pager" data-pager aria-label="Halaman daftar" data-next-page="2">', $p1);
        $this->assertStringNotContainsString('rel="prev"', $p1);
        $this->assertStringContainsString('<a class="btn btn-line pager-next" href="/wedding/venue?halaman=2" rel="next">', $p1);

        // Halaman 2: kanonis & og:url menunjuk diri sendiri dengan ?halaman=2; tautan pager prev & next lengkap.
        $p2 = $this->get('/wedding/venue?halaman=2')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/venue').'?halaman=2">', $p2);
        $this->assertStringContainsString('<meta property="og:url" content="'.url('/wedding/venue').'?halaman=2">', $p2);
        $this->assertStringContainsString('<a class="btn btn-line pager-prev" href="/wedding/venue" rel="prev">', $p2);
        $this->assertStringContainsString('<a class="btn btn-line pager-next" href="/wedding/venue?halaman=3" rel="next">', $p2);

        // Semua vendor: kanonis halaman N = /{type}/vendor?halaman=N (filter lain tidak ikut kanonis).
        $all = $this->get('/wedding/vendor?halaman=2')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/vendor').'?halaman=2">', $all);
        $this->assertStringContainsString('<a class="btn btn-line pager-prev" href="/wedding/vendor" rel="prev">', $all);
        $this->assertStringContainsString('<a class="btn btn-line pager-next" href="/wedding/vendor?halaman=3" rel="next">', $all);

        // Halaman pendarat area (/wedding/venue/jakarta-selatan): kanonis tetap tanpa ?halaman.
        $area = $this->get('/wedding/venue/jakarta-selatan?halaman=2')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/wedding/venue/jakarta-selatan').'">', $area);
        $this->assertStringNotContainsString('canonical" href="'.url('/wedding/venue/jakarta-selatan').'?halaman', $area);

        // Halaman detail vendor (bukan daftar) tidak membawa blok pager/rel paging.
        $v = \App\Catalog\Catalog::vendorsOf('wedding', 'venue')[0];
        $detail = $this->get('/wedding/venue/'.$v['slug'])->assertOk()->getContent();
        $this->assertStringNotContainsString('data-pager', $detail);
        $this->assertStringNotContainsString('rel="next"', $detail);
    }

    public function test_pager_array_exposes_page_metadata(): void
    {
        $total = Pages::listing('wedding', 'venue', null, [])['total'];
        $last = $this->lastPage($total);
        $p = Pages::listing('wedding', 'venue', null, [], Pages::BATCH, page: 2, batch: Pages::BATCH);
        $this->assertSame(2, $p['pager']['page']);
        $this->assertSame($last, $p['pager']['last']);
        $this->assertSame(Pages::BATCH, $p['pager']['batch']);
        $this->assertSame('/wedding/venue', $p['pager']['prev']);
        $this->assertSame('/wedding/venue?halaman=3', $p['pager']['next']);
        $this->assertTrue($p['pager']['hasMore']);
        $this->assertSame(min(24, $total), $p['shown']);

        // Halaman terakhir: tanpa next; halaman 1: tanpa prev.
        $end = Pages::listing('wedding', 'venue', null, [], Pages::BATCH, page: $last, batch: Pages::BATCH);
        $this->assertNull($end['pager']['next']);
        $this->assertFalse($end['pager']['hasMore']);
        $one = Pages::listing('wedding', 'venue', null, [], Pages::BATCH, page: 1, batch: Pages::BATCH);
        $this->assertNull($one['pager']['prev']);
        $this->assertSame('/wedding/venue?halaman=2', $one['pager']['next']);

        // Nomor halaman di luar 1..last dijepit; 0/negatif = halaman 1.
        $this->assertSame($last, Pages::pageParam((string) ($last + 9), $last));
        $this->assertNull(Pages::pageParam('0', $last));
        $this->assertNull(Pages::pageParam('-4', $last));
        $this->assertNull(Pages::pageParam('1', $last));
        $this->assertNull(Pages::pageParam(['2'], $last));
        $this->assertSame(2, Pages::pageParam('2', $last));
        $this->assertSame(2, Pages::pageParam('002', $last));
        $this->assertSame($last, Pages::pageParam('999999999999999999999999999999', $last));
    }

    /* ---------------- tanpa JS: tautan pager & teks akhir ---------------- */

    public function test_no_js_pager_markup_and_end_message(): void
    {
        $total = Pages::listing('wedding', 'venue', null, [])['total'];
        $last = $this->lastPage($total);
        $html = $this->get('/wedding/venue?halaman='.$last)->assertOk()->getContent();
        $this->assertStringContainsString('data-pager', $html);
        $this->assertStringContainsString('Halaman sebelumnya', $html);
        $this->assertStringNotContainsString('Halaman berikutnya', $html);
        // Pesan akhir (tampil setelah JS memuat semua): teks + tautan formulir permintaan.
        $this->assertStringContainsString('Sudah semua', $html);
        $this->assertStringContainsString('Belum ketemu?', $html);
        $this->assertStringContainsString('Biar kami carikan', $html);
        $this->assertStringContainsString('data-feed-end', $html);

        // Pager memakai url yang sama dengan tautan rel (Present::path: area, filter, q terakhir).
        $this->assertSame('/wedding/venue?halaman=2', P::listingPath('wedding', 'venue', null, ['halaman' => 2]));
    }
}
