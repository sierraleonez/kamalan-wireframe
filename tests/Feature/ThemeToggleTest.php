<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Sakelar tema (Terang / Gelap, mengikuti perangkat sampai dipilih) dan aturan CSS mode gelap. */
class ThemeToggleTest extends TestCase
{
    public function test_header_has_the_theme_switch_with_state_label(): void
    {
        $html = $this->get('/')->assertOk()
            ->assertSee('data-theme-btn', false)
            ->assertSee('role="switch"', false)
            ->assertSee('aria-checked="false"', false)
            ->assertSee('aria-label="Tema gelap"', false)
            ->getContent();
        $this->assertStringContainsString('ti-light', $html);
        $this->assertStringContainsString('ti-dark', $html);
        $this->assertStringNotContainsString('ti-auto', $html);
        $this->assertStringNotContainsString('ikuti perangkat', $html);
    }

    public function test_theme_script_runs_in_head_before_the_stylesheet(): void
    {
        $html = $this->get('/')->getContent();
        $script = strpos($html, 'kamalan-theme');
        $this->assertNotFalse($script);
        $this->assertLessThan(strpos($html, '</head>'), $script);
        $css = preg_match('/<link[^>]+stylesheet[^>]+build\/assets\/site|<link[^>]+build\/assets\/site[^>]+stylesheet/', $html, $m, PREG_OFFSET_CAPTURE);
        if ($css) {
            $this->assertLessThan($m[0][1], $script);
        }
        // Google Fonts juga stylesheet: skrip tema harus lebih dulu dari semuanya.
        $this->assertLessThan(strpos($html, 'rel="stylesheet"'), $script);
    }

    public function test_theme_color_metas_can_be_overridden_and_logo_is_css_switched(): void
    {
        $html = $this->get('/')->getContent();
        $this->assertSame(2, substr_count($html, '<meta name="theme-color"'));
        $this->assertStringContainsString('class="lg-dark"', $html);
        $this->assertStringNotContainsString('<picture', $html);
    }

    public function test_coming_soon_screen_has_the_button_and_script(): void
    {
        $this->actingAs(\App\Models\User::factory()->create());
        \Livewire\Livewire::test(\App\Filament\Pages\ComingSoonSettings::class)
            ->fillForm(['enabled' => true, 'title' => 'Sebentar lagi!', 'text' => 'Kami sedang bersiap.', 'launch' => ''])
            ->call('save')->assertHasNoFormErrors();
        auth()->logout();
        $html = $this->get('/')->getContent();
        $this->assertStringContainsString('soon-copy', $html);
        $this->assertStringContainsString('data-theme-btn', $html);
        $this->assertStringContainsString('kamalan-theme', $html);
    }

    public function test_every_dark_rule_is_guarded_by_media_and_has_a_forced_dark_twin(): void
    {
        $css = file_get_contents(resource_path('css/site.css'));
        $not = ':root:not([data-theme="light"])';
        $dark = ':root[data-theme="dark"]';

        preg_match_all('/^(:root:not\(\[data-theme="light"\]\)[^{\n]*)\{(.*)$/m', $css, $all, PREG_SET_ORDER);
        $this->assertNotEmpty($all);
        foreach ($all as $m) {
            $line = $m[0];
            if (trim(substr($m[1], strlen($not))) === '') {
                // blok token: @media harus tepat di dalamnya
                $this->assertStringContainsString($line."\n  @media (prefers-color-scheme: dark){", $css);

                continue;
            }
            $this->assertStringStartsWith('@media (prefers-color-scheme: dark){', $m[2], 'Tanpa @media dark: '.$line);
            foreach (explode(',', $m[1]) as $sel) {
                $sel = trim($sel);
                $this->assertStringStartsWith($not, $sel, 'Selector tanpa :not light: '.$line);
                // pasangan paksa-gelap dengan selector yang sama
                $twin = $dark.substr($sel, strlen($not));
                $this->assertMatchesRegularExpression('/^(?:[^{\n]*,)?'.preg_quote($twin, '/').'(?:,[^{\n]*)?\{/m', $css, 'Tidak ada padanan [data-theme="dark"]: '.$sel);
            }
        }
    }
}
