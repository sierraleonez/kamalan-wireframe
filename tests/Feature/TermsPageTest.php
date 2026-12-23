<?php

namespace Tests\Feature;

use App\Filament\Pages\TermsContent;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** Syarat & ketentuan (card #45): halaman publik, tautan footer, dan suntingan di admin. */
class TermsPageTest extends TestCase
{
    public function test_page_renders_seeded_content(): void
    {
        $html = $this->get('/syarat-ketentuan')->assertOk()
            ->assertSee('<title>Syarat &amp; ketentuan — Kamalan Event Hub</title>', false)
            ->assertSee('<meta name="description" content="Syarat &amp; ketentuan penggunaan Kamalan Event Hub untuk pengguna dan vendor.">', false)
            ->assertSee('<p class="eyebrow">Syarat &amp; ketentuan</p>', false)
            ->assertSee('<h1 class="display">Syarat &amp; ketentuan</h1>', false)
            ->assertSee('Ketentuan Umum')
            ->assertSee('<div class="prose" style="max-width:62ch">', false)
            ->assertDontSee('<h1>SYARAT &amp; KETENTUAN</h1>', false)
            ->getContent();

        // Tanggal migrasi di locale Indonesia (bulan bisa tampil dengan atau tanpa diakritik, mis. "Desember").
        $this->assertSame(1, preg_match('/Terakhir diperbarui: <time datetime="2026-12-23">23 \w+ 2026<\/time>/u', $html), 'tanggal pembaruan tidak tampil');
    }

    public function test_body_is_rendered_from_the_setting_as_markdown(): void
    {
        Setting::put('terms_body', "## Baru\n\n- satu\n- dua");

        $this->get('/syarat-ketentuan')->assertOk()->assertSee('Baru')
            ->assertSee('<h2>Baru</h2>', false)->assertSee('<li>satu</li>', false);
    }

    public function test_raw_html_in_the_body_is_escaped(): void
    {
        Setting::put('terms_body', 'Halo <script>alert(1)</script> dunia');

        $this->get('/syarat-ketentuan')->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_footer_links_to_the_terms_page(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('<a href="/syarat-ketentuan" wire:navigate>Syarat &amp; ketentuan</a>', false);
        $this->get('/wedding')->assertOk()->assertSee('href="/syarat-ketentuan"', false);
    }

    public function test_admin_page_requires_login_and_renders_for_admin(): void
    {
        $this->get('/admin/syarat-ketentuan')->assertRedirect('/admin/login');

        $this->actingAs(User::factory()->create());
        $this->get('/admin/syarat-ketentuan')->assertOk()->assertSee('Syarat &amp; ketentuan', false);
    }

    public function test_migration_only_seeds_when_body_is_missing_or_empty(): void
    {
        $migration = require database_path('migrations/2026_12_23_000001_seed_terms_content.php');
        Setting::put('terms_body', '## Sudah disunting');
        Setting::put('terms_updated_at', '2026-12-01');
        $migration->up();

        $this->assertSame('## Sudah disunting', Setting::value('terms_body'));
        $this->assertSame('2026-12-01', Setting::value('terms_updated_at'));

        Setting::put('terms_body', '');
        $migration->up();
        $this->assertStringContainsString('## 1. Ketentuan Umum', Setting::value('terms_body'));
        $this->assertSame('2026-12-23', Setting::value('terms_updated_at'));

        $migration->down();
        $this->assertStringContainsString('## 1. Ketentuan Umum', Setting::value('terms_body'));
    }

    public function test_saving_in_admin_updates_body_and_date(): void
    {
        $this->actingAs(User::factory()->create());
        $this->travelTo(Carbon::parse('2026-12-24 10:00:00'));

        Livewire::test(TermsContent::class)
            ->assertFormSet(['terms_body' => Setting::value('terms_body')])
            ->fillForm(['terms_body' => '## Baru'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Syarat & ketentuan disimpan');

        $this->assertSame('## Baru', Setting::value('terms_body'));
        $this->assertSame('2026-12-24', Setting::value('terms_updated_at'));

        $html = $this->get('/syarat-ketentuan')->assertOk()->assertSee('<h2>Baru</h2>', false)->getContent();
        $this->assertSame(1, preg_match('/Terakhir diperbarui: <time datetime="2026-12-24">24 \w+ 2026<\/time>/u', $html), 'tanggal pembaruan tidak ikut berubah');
    }
}
