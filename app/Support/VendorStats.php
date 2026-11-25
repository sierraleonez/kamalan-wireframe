<?php

namespace App\Support;

use App\Models\Vendor;
use App\Models\WaClick;

/** Statistik satu vendor untuk admin: kunjungan & simpan (Umami) + klik WhatsApp (server). */
final class VendorStats
{
    public const RANGES = [7, 30, 90];

    public const PLACEMENTS = ['HOME' => 'Beranda', 'LIST' => 'Listing', 'DETAIL' => 'Halaman vendor', 'KOLEKSI' => 'Koleksi', 'SAVED' => 'Tersimpan', 'BUNDLE' => 'Halaman bundle'];

    public static function for(Vendor $vendor): array
    {
        $cat = $vendor->category?->slug ?? '';
        $out = [];
        foreach (self::RANGES as $days) {
            $from = now()->subDays($days)->toDateString();
            $clicks = (int) WaClick::where('vendor_id', $vendor->id)->where('day', '>', $from)->sum('clicks');
            $views = Umami::vendorViews($cat, $vendor->slug, $days);
            $out[$days] = [
                'views' => $views,
                'clicks' => $clicks,
                'rate' => $views ? round(100 * $clicks / $views, 1) : null,
                'saves' => Umami::eventCount('save', 'vendor', $vendor->slug, $days),
            ];
        }
        $by = WaClick::where('vendor_id', $vendor->id)->where('day', '>', now()->subDays(30)->toDateString())
            ->selectRaw('placement, sum(clicks) as n')->groupBy('placement')->orderByDesc('n')->pluck('n', 'placement');

        return [
            'ranges' => $out,
            'placements' => $by->map(fn ($n, $p) => ['label' => self::PLACEMENTS[$p] ?? $p, 'n' => (int) $n])->values()->all(),
            'umami' => Umami::configured(),
            'umamiOk' => $out[30]['views'] !== null,
        ];
    }
}
