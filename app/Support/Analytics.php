<?php

namespace App\Support;

use App\Models\Bundle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Analitik pengunjung: Umami (halaman dan event, di browser) + hitungan klik WhatsApp di server
 * (/go/{ref}). Admin dan bot tidak dihitung; tidak ada data pribadi yang dikirim.
 */
final class Analytics
{
    /** Skrip Umami dipasang di halaman ini? (sudah diatur, dan bukan admin). */
    public static function tracking(?Request $request = null): bool
    {
        $request ??= request();

        return filled(config('services.umami.url')) && filled(config('services.umami.website_id'))
            && ! $request->user()?->is_admin;
    }

    public static function scriptUrl(): string
    {
        return rtrim((string) config('services.umami.url'), '/').'/script.js';
    }

    public static function isBot(Request $request): bool
    {
        return (bool) preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|headless|curl|wget|python/i', (string) $request->userAgent());
    }

    /** Tambah satu klik WhatsApp untuk hari ini. */
    public static function countClick(Request $request, string $kind, array $item, string $type, string $placement): void
    {
        if ($request->user()?->is_admin || self::isBot($request)) {
            return;
        }
        $row = [
            'day' => now()->toDateString(),
            'ref' => $item['ref'],
            'type' => $type,
            'placement' => substr($placement, 0, 20),
        ];
        $ids = [
            'vendor_id' => $kind === 'v' ? $item['id'] : null,
            'bundle_id' => $kind === 'b' ? Bundle::where('ref', $item['ref'])->value('id') : null,
        ];
        DB::table('wa_clicks')->upsert([$row + $ids + ['clicks' => 1]], ['day', 'ref', 'type', 'placement'], ['clicks' => DB::raw('clicks + 1')]);
    }
}
