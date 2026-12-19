<?php

namespace Tests\Feature;

use App\Models\Vendor;
use App\Support\VendorPackages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Pratinjau "Paket harga" di halaman vendor: satu gambar besar berukuran sama, panah, dan daftar mungil. */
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
        $this->get(self::PAGE)->assertOk()->assertDontSee('Paket harga')->assertDontSee('packagePreview', false);
    }

    public function test_single_package_is_one_image_without_arrows_or_thumbnails(): void
    {
        $this->add(1);

        $html = $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('class="pkg-view"', $html);
        $this->assertStringContainsString('class="pkg-img on"', $html);
        $this->assertStringContainsString('Paket 1', $html);
        $this->assertStringNotContainsString('hero-nav', $html);
        $this->assertStringNotContainsString('pkg-thumb', $html);
        $this->assertStringNotContainsString('pkg-viewer', $html);
    }

    public function test_multiple_packages_show_arrows_and_a_thumbnail_strip(): void
    {
        $this->add(3);

        $html = $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('packagePreview(', $html);
        $this->assertStringContainsString('aria-label="Paket sebelumnya"', $html);
        $this->assertStringContainsString('aria-label="Paket berikutnya"', $html);
        $this->assertSame(3, substr_count($html, 'class="pkg-thumb"'));
        $this->assertSame(1, substr_count($html, 'aria-current="true"'));
        $this->assertStringContainsString('aria-label="Paket 2 dari 3: Paket 2"', $html);
        $this->assertStringContainsString('class="pkg-cap"', $html);
        // Tanpa skrip lightbox lama dan tanpa gaya inline lama.
        $this->assertStringNotContainsString('openLightbox', $html);
        $this->assertStringNotContainsString('pkg-viewer', $html);
    }

    public function test_caption_line_is_skipped_when_no_package_has_a_caption(): void
    {
        $this->add(2, false);

        $html = $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('class="pkg-thumb"', $html);
        $this->assertStringNotContainsString('class="pkg-cap"', $html);
    }
}
