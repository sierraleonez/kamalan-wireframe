<?php

namespace Tests\Feature;

use App\Models\Vendor;
use App\Support\VendorPackages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Gambar "Paket harga" di halaman vendor: petak berukuran sama, klik membuka penampil layar penuh. */
class PackagePreviewTest extends TestCase
{
    private const PAGE = '/wedding/venue/ballroom-kebayoran';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function add(int $n, bool $captions = true): void
    {
        foreach (range(1, $n) as $i) {
            VendorPackages::addBytes(Vendor::findOrFail(104), UploadedFile::fake()->image("p$i.jpg", 400 + $i * 100, 600)->get(), $captions ? "Paket $i" : null);
        }
    }

    public function test_no_section_without_package_photos(): void
    {
        $this->get(self::PAGE)->assertOk()->assertDontSee('Paket harga')->assertDontSee('packageViewer', false);
    }

    public function test_single_package_is_one_tile_with_viewer_but_no_arrows(): void
    {
        $this->add(1);

        $html = $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('class="pkg-grid"', $html);
        $this->assertSame(1, substr_count($html, 'class="pkg-tile"'));
        $this->assertStringContainsString('Paket 1', $html);
        $this->assertStringContainsString('<dialog class="viewer pkg-viewer"', $html);
        $this->assertStringNotContainsString('viewer-nav', $html);
        $this->assertStringNotContainsString('viewer-count', $html);
    }

    public function test_multiple_packages_show_tiles_and_a_swipeable_zoomable_viewer(): void
    {
        $this->add(3);

        $html = $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('packageViewer(', $html);
        $this->assertSame(3, substr_count($html, 'class="pkg-tile"'));
        $this->assertStringContainsString('aria-label="Lihat paket harga 2 dari 3: Paket 2"', $html);
        $this->assertStringContainsString('class="pkg-cap"', $html);
        $this->assertStringContainsString('aria-label="Paket sebelumnya"', $html);
        $this->assertStringContainsString('aria-label="Paket berikutnya"', $html);
        $this->assertStringContainsString('@touchstart="start($event)"', $html);
        $this->assertStringContainsString('@touchmove.prevent="move($event)"', $html);
        // Tanpa skrip lightbox lama dan tanpa gaya inline lama.
        $this->assertStringNotContainsString('openLightbox', $html);
        $this->assertStringNotContainsString('pkg-viewer-img', $html);
    }

    public function test_caption_line_is_skipped_when_no_package_has_a_caption(): void
    {
        $this->add(2, false);

        $html = $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'class="pkg-tile"'));
        $this->assertStringNotContainsString('class="pkg-cap"', $html);
    }
}
