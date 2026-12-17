<?php

namespace Tests\Feature;

use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Models\Category;
use App\Models\User;
use App\Support\ImageStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Banner carousel di halaman daftar vendor tiap kategori. */
class CategoryBannerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->actingAs(User::factory()->create());
    }

    private function slide(string $name, string $alt): array
    {
        return ['image' => ['f'.$name => UploadedFile::fake()->image($name.'.jpg', 1800 + strlen($alt) * 10, 700)], 'image_url' => null, 'image_alt' => $alt];
    }

    private function png(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($im);

        return ob_get_clean();
    }

    private function save(Category $c, array $slides, int $interval = 4): void
    {
        Livewire::test(ManageCategories::class)
            ->callTableAction('edit', $c, data: ['hero_slides' => $slides, 'hero_interval' => $interval])
            ->assertHasNoTableActionErrors();
    }

    public function test_admin_saves_banner_slides_and_listing_renders_them(): void
    {
        $venue = Category::where('slug', 'venue')->sole();
        $this->save($venue, ['a' => $this->slide('a', 'Ballroom'), 'b' => $this->slide('b', 'Taman')], 7);

        $venue->refresh();
        $this->assertCount(2, $venue->hero_slides);
        $this->assertSame(7, $venue->hero_interval);
        [$first, $second] = $venue->hero_slides;
        $this->assertSame('Ballroom', $first['alt']);
        $this->assertSame(1600, getimagesizefromstring(Storage::disk('public')->get($first['image']))[0]);

        foreach (['/wedding/venue', '/wedding/venue/'.\App\Models\Area::value('slug')] as $path) {
            $this->get($path)->assertOk()
                ->assertSee(ImageStore::url($first['image']), false)->assertSee(ImageStore::url($second['image']), false)
                ->assertSee('Ballroom')->assertSee('Taman')
                ->assertSee('heroCarousel(2, 7)', false)->assertSee('fetchpriority="high"', false)->assertSee('loading="lazy"', false);
        }
        // kategori lain tidak terpengaruh
        $this->get('/wedding/catering')->assertDontSee('data-category-banner', false);
    }

    public function test_admin_form_shows_existing_slides_and_removed_ones_are_deleted(): void
    {
        $venue = Category::where('slug', 'venue')->sole();
        $this->save($venue, ['a' => $this->slide('a', 'Ballroom'), 'b' => $this->slide('b', 'Taman')]);
        [$first, $second] = $venue->fresh()->hero_slides;

        // buka formulir: foto tersimpan terisi kembali; buang yang kedua lewat state, ganti alt, simpan tanpa unggahan baru
        $form = Livewire::test(ManageCategories::class)->mountTableAction('edit', $venue);
        $keys = array_keys($form->get('mountedActions.0.data.hero_slides'));
        $this->assertCount(2, $keys);
        $form->set('mountedActions.0.data.hero_slides.'.$keys[0].'.image_alt', 'Ballroom baru')
            ->set('mountedActions.0.data.hero_slides', [$keys[0] => $form->get('mountedActions.0.data.hero_slides.'.$keys[0])])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        $venue->refresh();
        $this->assertSame([['image' => $first['image'], 'alt' => 'Ballroom baru']], $venue->hero_slides);
        Storage::disk('public')->assertExists($first['image']);
        Storage::disk('public')->assertMissing($second['image']);

        $this->save($venue, []);
        $this->assertNull($venue->fresh()->hero_slides);
        Storage::disk('public')->assertMissing($first['image']);
    }

    public function test_no_banner_when_empty(): void
    {
        $this->get('/wedding/venue')->assertOk()->assertDontSee('data-category-banner', false)->assertDontSee('cat-banner', false);
    }

    public function test_single_slide_is_static_without_controls(): void
    {
        $this->save(Category::where('slug', 'venue')->sole(), ['a' => $this->slide('a', 'Ballroom')]);

        $this->get('/wedding/venue')->assertOk()->assertSee('data-category-banner', false)->assertSee('Ballroom')
            ->assertSee('fetchpriority="high"', false)
            ->assertDontSee('heroCarousel', false)->assertDontSee('hero-nav', false)->assertDontSee('hero-dots', false);
    }

    public function test_banner_images_are_not_pruned(): void
    {
        $venue = Category::where('slug', 'venue')->sole();
        $this->save($venue, ['a' => $this->slide('a', 'Ballroom')]);
        $path = $venue->fresh()->hero_slides[0]['image'];
        $this->assertTrue(ImageStore::usedPaths()->contains($path));

        Storage::disk('public')->put(ImageStore::DIR.'/orphan.webp', 'x');
        touch(Storage::disk('public')->path(ImageStore::DIR.'/orphan.webp'), time() - 7200);
        touch(Storage::disk('public')->path($path), time() - 7200);
        Artisan::call('media:prune', ['--delete' => true]);
        Storage::disk('public')->assertExists($path);
        Storage::disk('public')->assertMissing(ImageStore::DIR.'/orphan.webp');
    }

    public function test_failed_banner_link_keeps_previous_photos_on_disk_and_in_record(): void
    {
        $venue = Category::where('slug', 'venue')->sole();
        $this->save($venue, ['a' => $this->slide('a', 'Ballroom')]);
        Storage::disk('public')->put($main = ImageStore::DIR.'/kategori-venue-old.webp', 'x');
        $venue->update(['image' => $main]);
        $slide = $venue->fresh()->hero_slides[0]['image'];

        \Illuminate\Support\Facades\Http::fake([
            'example.test/good.png' => \Illuminate\Support\Facades\Http::response($this->png(900, 600), 200),
            '*' => \Illuminate\Support\Facades\Http::response('nope', 404),
        ]);
        Livewire::test(ManageCategories::class)->callTableAction('edit', $venue, data: [
            'image' => null, 'image_url' => 'https://example.test/good.png', 'image_alt' => 'y', 'hero_interval' => 5,
            'hero_slides' => [
                'k' => ['image' => ['u' => $slide], 'image_url' => null, 'image_alt' => 'Diubah'],
                'new' => ['image' => [], 'image_url' => 'https://example.test/x.jpg', 'image_alt' => 'Rusak'],
            ],
        ]);

        $venue->refresh();
        $this->assertSame($main, $venue->image);
        $this->assertSame([['image' => $slide, 'alt' => 'Ballroom']], $venue->hero_slides);
        Storage::disk('public')->assertExists([$main, $slide]);
        // Filament's own raw upload (content/uploads/*) is not ours to clean; media:prune handles it. Everything else is original.
        $files = array_values(array_filter(Storage::disk('public')->allFiles(ImageStore::DIR), fn ($f) => ! str_starts_with($f, ImageStore::DIR.'/uploads/')));
        $this->assertEqualsCanonicalizing([$main, $slide], $files);
        $this->assertSame([], array_values(array_filter($files, fn ($f) => str_contains($f, 'kategori-venue-') && $f !== $main)));
    }

    public function test_identical_duplicate_slide_survives_when_other_copy_is_removed(): void
    {
        $venue = Category::where('slug', 'venue')->sole();
        $same = fn () => ['image' => ['f' => UploadedFile::fake()->image('d.jpg', 1900, 700)], 'image_url' => null, 'image_alt' => 'Sama'];
        $this->save($venue, ['a' => $same(), 'b' => $same()]);
        $slides = $venue->fresh()->hero_slides;
        $this->assertCount(2, $slides);
        $this->assertSame($slides[0]['image'], $slides[1]['image']);

        $form = Livewire::test(ManageCategories::class)->mountTableAction('edit', $venue);
        $keys = array_keys($form->get('mountedActions.0.data.hero_slides'));
        $form->set('mountedActions.0.data.hero_slides', [$keys[0] => $form->get('mountedActions.0.data.hero_slides.'.$keys[0])])
            ->callMountedTableAction()->assertHasNoTableActionErrors();
        Storage::disk('public')->assertExists($slides[0]['image']);
        $this->assertSame($slides[0]['image'], $venue->fresh()->hero_slides[0]['image']);
    }
}
