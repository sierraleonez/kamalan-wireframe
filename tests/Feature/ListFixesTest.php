<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Kartu #37: urut bekerja di semua bentuk halaman daftar, tanpa "Hasil untuk", opsi nonaktif tak bisa diklik. */
class ListFixesTest extends TestCase
{
    /** Slug kartu berurutan di daftar yang dirender (hanya <a class="thumb-wrap">). */
    private function order(string $url): array
    {
        $html = $this->get($url)->assertOk()->getContent();
        preg_match_all('#<a[^>]*class="thumb-wrap"[^>]*href="[^"]*/([^/"]+)"#', $html, $m);
        if (! $m[1]) {
            preg_match_all('#<a[^>]*href="[^"]*/([^/"]+)"[^>]*class="thumb-wrap"#', $html, $m);
        }

        return $m[1];
    }

    public static function shapes(): array
    {
        return [
            'kategori' => ['/wedding/venue', 'harga'],
            'pendarat area' => ['/wedding/venue/jakarta-selatan', 'harga'],
            'multi-area' => ['/wedding/venue?area=jakarta-selatan,bekasi', 'kapasitas'],
            'semua vendor' => ['/wedding/vendor', 'harga'],
        ];
    }

    /** @dataProvider shapes */
    public function test_sort_reorders_cards(string $url, string $sort): void
    {
        $base = $this->order($url);
        $this->assertNotEmpty($base);
        $join = str_contains($url, '?') ? '&' : '?';
        $sorted = $this->order($url.$join.'urut='.$sort);
        $this->assertNotSame($base, $sorted, "urut={$sort} harus mengubah urutan kartu di {$url}");
    }

    public function test_sort_reorders_via_livewire_component(): void
    {
        $lw = \Livewire\Livewire::test(\App\Livewire\Listing::class, ['type' => 'wedding', 'cat' => 'venue']);
        $before = $lw->html();
        $after = $lw->set('urut', 'harga')->html();
        $this->assertNotSame(
            $this->slugs($before),
            $this->slugs($after)
        );
    }

    private function slugs(string $html): array
    {
        preg_match_all('#<a[^>]*class="thumb-wrap"[^>]*href="[^"]*/([^/"]+)"#', $html, $m);

        return $m[1];
    }

    public function test_no_search_note_in_count_line(): void
    {
        foreach (['/wedding/venue?q=kebayoran', '/wedding/venue/jakarta-selatan?q=kebayoran', '/wedding/vendor?q=ballroom'] as $u) {
            $html = $this->get($u)->assertOk()->getContent();
            $this->assertStringNotContainsString('Hasil untuk', $html, $u);
            $this->assertStringNotContainsString('snote', $html, $u);
        }
    }

    public function test_disabled_options_have_no_wire_click_or_href(): void
    {
        $html = preg_replace('/<!--.*?-->/s', '', $this->get('/wedding/venue/jakarta-selatan?q=kebayoran')->assertOk()->getContent());
        preg_match_all('#<(button|a|span)\b[^>]*is-disabled[^>]*>#', $html, $m);
        $this->assertNotEmpty($m[0]);
        foreach ($m[0] as $tag) {
            $this->assertStringNotContainsString('wire:click', $tag);
            $this->assertStringNotContainsString('href=', $tag);
            $this->assertStringContainsString('aria-disabled="true"', $tag);
            if (str_starts_with($tag, '<button')) {
                $this->assertMatchesRegularExpression('#\sdisabled[\s>]#', $tag);
            }
        }

        $multi = preg_replace('/<!--.*?-->/s', '', $this->get('/wedding/venue?area=jakarta-selatan,bekasi&q=kebayoran')->assertOk()->getContent());
        preg_match_all('#<(button|a|span)\b[^>]*is-disabled[^>]*>#', $multi, $mm);
        $this->assertNotEmpty($mm[0]);
        foreach ($mm[0] as $tag) {
            $this->assertStringNotContainsString('<a ', $tag);
            $this->assertStringNotContainsString('href=', $tag);
            $this->assertStringNotContainsString('wire:click', $tag);
        }
    }
}
