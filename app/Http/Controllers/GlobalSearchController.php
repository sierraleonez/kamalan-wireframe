<?php

namespace App\Http\Controllers;

use App\Catalog\GlobalSearch;
use App\Http\Middleware\ComingSoonGate;
use App\Support\ComingSoon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pencarian global di header (card #16, P3b): GET /cari?q=…&type=… (baca saja, JSON).
 * Aturan pencocokan ada di App\Catalog\GlobalSearch (memakai App\Catalog\Search); GET, jadi tanpa
 * CSRF; dibatasi 60/menit per IP (rute). Kueri dirapikan dan dibatasi Search::MAX_LENGTH.
 * Saat mode Segera hadir aktif: 404 kosong, tanpa data katalog, untuk pengunjung.
 */
class GlobalSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        // Jaring pengaman kalau rute ini pernah dipasang tanpa middleware ComingSoonGate.
        if (ComingSoon::active() && ($notFound = ComingSoonGate::searchResponse($request)) !== null) {
            return $notFound;
        }
        $type = $request->query('type');
        $type = is_string($type) && $type !== '' ? $type : null;

        return response()->json(
            GlobalSearch::search($request->query('q'), $type, (bool) $request->user()?->is_admin),
            200,
            [],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        )->header('Cache-Control', 'no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
