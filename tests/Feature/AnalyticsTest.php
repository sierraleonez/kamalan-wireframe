<?php

namespace Tests\Feature;

use App\Filament\Resources\Vendors\Pages\EditVendor;
use App\Filament\Resources\Vendors\Pages\ListVendors;
use App\Filament\Widgets\TopVendorClicks;
use App\Models\User;
use App\Models\Vendor;
use App\Models\WaClick;
use App\Support\Umami;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Analitik: skrip Umami (bukan untuk admin), hitungan klik WhatsApp di server, angka per vendor di admin. */
class AnalyticsTest extends TestCase
{
    private const UA = ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile Safari'];

    private function umami(): void
    {
        config(['services.umami' => ['url' => 'https://stats.example.test', 'website_id' => 'site-123', 'username' => 'viewer', 'password' => 'secret']]);
    }

    private function vendor(): Vendor
    {
        return Vendor::where('slug', 'ballroom-kebayoran')->first();
    }

    public function test_whatsapp_clicks_are_counted_per_day_occasion_and_placement(): void
    {
        $ref = $this->vendor()->ref;
        $this->get("/go/$ref?t=wedding&p=DETAIL", self::UA)->assertRedirect();
        $this->get("/go/$ref?t=wedding&p=DETAIL", self::UA);
        $this->get("/go/$ref?t=corporate&p=LIST", self::UA);
        $this->get("/go/$ref?t=wedding&p=DETAIL", ['User-Agent' => 'WhatsApp/2.23 link preview bot']);   // bot: tidak dihitung
        $this->actingAs(User::factory()->create())->get("/go/$ref?t=wedding&p=DETAIL", self::UA);          // admin: tidak dihitung

        $rows = WaClick::orderBy('type')->get(['vendor_id', 'type', 'placement', 'clicks'])->toArray();
        $this->assertSame([
            ['vendor_id' => $this->vendor()->id, 'type' => 'corporate', 'placement' => 'LIST', 'clicks' => 1],
            ['vendor_id' => $this->vendor()->id, 'type' => 'wedding', 'placement' => 'DETAIL', 'clicks' => 2],
        ], $rows);
    }

    public function test_umami_script_only_when_configured_and_never_for_admins(): void
    {
        $this->get('/')->assertDontSee('script.js', false);
        $this->umami();
        $this->get('/wedding')->assertSee('<script defer src="https://stats.example.test/script.js" data-website-id="site-123" data-domains="', false);
        $this->actingAs(User::factory()->create())->get('/wedding')->assertDontSee('script.js', false);
        $this->actingAs(User::factory()->visitor()->create())->get('/wedding')->assertSee('script.js', false);
    }

    public function test_server_side_events_are_sent_once_after_a_redirect(): void
    {
        $this->umami();
        $this->withSession(['umami' => [['review', ['ref' => 'VNU-0104', 'rating' => 5, 'photos' => 2]]]])
            ->get('/wedding')->assertSee("umami.track('review', JSON.parse(", false)->assertSee('VNU-0104');
    }

    public function test_admin_sees_vendor_stats_from_umami_and_our_click_counts(): void
    {
        $this->umami();
        Http::fake([
            'stats.example.test/api/auth/login' => Http::response(['token' => 'tok']),
            'stats.example.test/api/websites/site-123/metrics*' => Http::response([
                ['x' => '/wedding/venue/ballroom-kebayoran', 'y' => 40],
                ['x' => '/corporate/venue/ballroom-kebayoran?ref=x', 'y' => 10],
                ['x' => '/wedding/venue/taman-cilandak', 'y' => 99],
            ]),
            'stats.example.test/api/websites/site-123/event-data/values*' => Http::response([['value' => 'ballroom-kebayoran', 'total' => 7], ['value' => 'lain', 'total' => 3]]),
        ]);
        $v = $this->vendor();
        WaClick::create(['day' => now()->subDays(2), 'ref' => $v->ref, 'vendor_id' => $v->id, 'type' => 'wedding', 'placement' => 'DETAIL', 'clicks' => 4]);
        WaClick::create(['day' => now()->subDays(20), 'ref' => $v->ref, 'vendor_id' => $v->id, 'type' => 'wedding', 'placement' => 'HOME', 'clicks' => 1]);

        $this->assertSame(50, Umami::vendorViews('venue', 'ballroom-kebayoran', 30));
        $this->assertSame(7, Umami::eventCount('save', 'vendor', 'ballroom-kebayoran', 30));
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer tok') || str_ends_with($r->url(), '/api/auth/login'));

        $this->actingAs(User::factory()->create());
        Livewire::test(EditVendor::class, ['record' => $v->id])->assertSee('Kunjungan halaman')->assertSee('Halaman vendor 4')->assertSee('10%');
        Livewire::test(ListVendors::class)->assertTableColumnStateSet('wa_30', 5, $v);
        Livewire::test(TopVendorClicks::class)->assertCanSeeTableRecords([$v]);
    }

    public function test_umami_down_keeps_the_admin_working(): void
    {
        $this->umami();
        Http::fake(['stats.example.test/*' => Http::response('down', 500)]);
        $this->assertNull(Umami::vendorViews('venue', 'ballroom-kebayoran', 30));
        $this->actingAs(User::factory()->create());
        Livewire::test(EditVendor::class, ['record' => $this->vendor()->id])->assertSee('Umami belum bisa dihubungi');
    }
}
