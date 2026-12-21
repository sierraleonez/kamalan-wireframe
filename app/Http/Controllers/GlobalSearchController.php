<?php

namespace App\Http\Controllers;

use App\Catalog\GlobalSearch;
use App\Catalog\Pages;
use App\Http\Middleware\ComingSoonGate;
use App\Support\ComingSoon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Pencarian global di header (card #16, P3b): GET /cari?q=…&type=….
 * - Klien panel header (fetch Accept: application/json): JSON GlobalSearch::search (baca saja).
 * - Browser biasa (GET /cari?q=…&type=…): halaman hasil /cari (card P3c-3) — halaman yang sama
 *   dengan panel header: saran ejaan "Maksud kamu?", "Ada N hasil di {Type} →", dan status kosong.
 * Aturan pencocokan ada di App\Catalog\GlobalSearch (memakai App\Catalog\Search); GET, jadi tanpa
 * CSRF; dibatasi 60/menit per IP (rute). Kueri dirapikan dan dibatasi Search::MAX_LENGTH.
 * Saat mode Segera hadir aktif: 404 kosong, tanpa data katalog, untuk pengunjung.
 */
class GlobalSearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse|Response
    {
        // Jaring pengaman kalau rute ini pernah dipasang tanpa middleware ComingSoonGate.
        if (ComingSoon::active() && ($notFound = ComingSoonGate::searchResponse($request)) !== null) {
            return $notFound;
        }
        $type = $request->query('type');
        $type = is_string($type) && $type !== '' ? $type : null;
        $data = GlobalSearch::search($request->query('q'), $type, (bool) $request->user()?->is_admin);

        if ($request->expectsJson()) {
            return response()->json(
                $data,
                200,
                [],
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
            )->header('Cache-Control', 'no-store')
                ->header('X-Content-Type-Options', 'nosniff');
        }

        return $this->page($data)
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex');
    }

    /** Halaman /cari: dirender dari data yang sama dengan JSON panel header. */
    private function page(array $data): Response
    {
        $query = ['q' => $data['q']];
        if ($data['type'] !== null) {
            $query['type'] = $data['type'];
        }

        return response()->view('pages.cari', ['p' => Pages::cari($data, $query)]);
    }
}
