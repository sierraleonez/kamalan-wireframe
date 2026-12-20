<?php

namespace App\Http\Controllers;

use App\Catalog\Catalog;
use App\Models\Area;
use App\Models\Category;
use App\Models\Vendor;
use App\Models\VendorVideo;
use App\Support\NginxVideo;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Rute publik media video vendor (V4), tanpa login:
 *   GET /media/video/{video}           MP4 siap tayang
 *   GET /media/video/{video}/poster    sampul WebP (admin: boleh juga untuk vendor yang belum tampil di katalog)
 *   GET /media/video/{video}/webm      HANYA cadangan lokal (local/testing), lihat fallbackWebm()
 *
 * Laravel tidak mengalirkan byte: ia membalas X-Accel-Redirect ke lokasi internal nginx
 * (deploy/nginx/private-r2.conf) berisi tautan GET R2 bertanda tangan (umur ~60 dtk). nginx yang
 * mengambil dari R2 (Range ikut diteruskan; klien hanya melihat domain kita). Tanpa nginx di luar
 * produksi (APP_ENV local/testing, media.video.accel_fallback) controller mengalirkan berkas
 * dari disk media.video.disk sendiri; di produksi cabang itu tidak pernah aktif.
 *
 * Aturan 404 (sama dengan halaman vendor publik): video harus 'ready', punya kunci objek, dan
 * vendornya punya halaman publik — ada di katalog publik (Catalog::vendor) dengan kategori, area,
 * dan minimal satu jenis acara. Tanpa pesan (404 tidak membocorkan alasan).
 */
class VendorMediaController extends Controller
{
    public const CACHE_VIDEO = 'private, max-age=3600';

    public const CACHE_POSTER = 'public, max-age=86400';

    public function video(Request $request, string $video): SymfonyResponse
    {
        $row = $this->findReady($video);
        if ($row === null || blank($row->key)) {
            abort(404);
        }
        if ($this->publicVendor($row) === null) {
            abort(404);
        }

        return $this->serve($request, $row, (string) $row->key, 'video/mp4', self::CACHE_VIDEO);
    }

    /**
     * CADANGAN LOKAL saja (local/testing): /media/video/{id}/webm — salinan WebM dari berkas disk
     * yang sama ({uuid}.mp4 → {uuid}.webm) supaya pemeriksaan browser tanpa codec H.264 (Chromium
     * resmi Linux) tetap bisa memutar & seek. Di produksi tidak ada berkas .webm dan cabang ini
     * ditolak (404).
     */
    public function webm(Request $request, string $video): SymfonyResponse
    {
        if (! $this->fallbackWebm()) {
            abort(404);
        }
        $row = $this->findReady($video);
        if ($row === null || blank($row->key) || $this->publicVendor($row) === null) {
            abort(404);
        }

        $this->fallbackWebm = true;

        try {
            return $this->serve($request, $row, (string) $row->key, 'video/mp4', self::CACHE_VIDEO);
        } finally {
            $this->fallbackWebm = false;
        }
    }

    /** Hanya di luar produksi (local/testing): tidak pernah di produksi; nginx tetap 404 (deliver). */
    private function fallbackWebm(): bool
    {
        return ! app()->environment('production')
            && (bool) config('media.video.accel_fallback', true)
            && ! NginxVideo::viaNginx(request());
    }

    /** Penanda internal (tidak dari request): streamLocal() menyajikan salinan .webm untuk /webm. */
    private bool $fallbackWebm = false;

    public function poster(Request $request, string $video): SymfonyResponse
    {
        $row = $this->findReady($video);
        if ($row === null || blank($row->poster_key)) {
            abort(404);
        }
        // Sampul boleh dilihat admin untuk video vendor yang belum tampil di katalog publik (bagian
        // Video di form admin); baris yang belum tertaut ke vendor harus tampil di form (pendingVideos).
        // Untuk pengunjung: aturan yang sama dengan video — vendor harus punya halaman publik.
        if ($this->publicVendor($row) === null && ! $this->isAdmin($request)) {
            abort(404);
        }

        return $this->serve($request, $row, (string) $row->poster_key, 'image/webp', self::CACHE_POSTER);
    }

    /** Baris video dengan id numerik yang sudah 'ready'. Id lain (bukan angka, tidak ada, belum siap) → null. */
    private function findReady(string $id): ?VendorVideo
    {
        if (! ctype_digit($id) || strlen($id) > 18 || (int) $id < 1) {
            return null;
        }

        $row = VendorVideo::query()->find((int) $id);

        return $row && $row->isReady() ? $row : null;
    }

    /** Akun tim: aturan yang sama dengan panel admin (EnsureAdmin / User::canAccessPanel). */
    private function isAdmin(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && $user->is_admin === true && $user->canAccessPanel(Filament::getPanel('admin'));
    }

    /**
     * Vendor yang tampil di halaman publik: ada di katalog publik dan semua relasi yang dipakai
     * Pages::detail() ada (kategori, area, jenis acara). null = tidak boleh diakses publik.
     */
    private function publicVendor(VendorVideo $row): ?Vendor
    {
        if ($row->vendor_id === null) {
            return null;
        }
        $vendor = $row->vendor;
        if ($vendor === null || Catalog::vendor((string) $vendor->slug) === null) {
            return null;
        }
        if (! Category::query()->whereKey($vendor->category_id)->exists()
            || ! Area::query()->whereKey($vendor->area_id)->exists()
            || ! $vendor->occasions()->exists()) {
            return null;   // halaman vendor (/{type}/{cat}/{slug}) juga 404 untuk vendor seperti ini
        }

        return $vendor;
    }

    /**
     * X-Accel-Redirect (nginx) atau, tanpa nginx di luar produksi, cadangan lokal dari disk.
     * Respons dari sini bisa di-cache (sampul publik 1 hari, video privat 1 jam), jadi cookie sesi
     * (sisa StartSession di grup web) dibuang supaya tidak ikut tersimpan di cache browser/CDN.
     */
    private function serve(Request $request, VendorVideo $row, string $key, string $mime, string $cache): SymfonyResponse
    {
        return $this->stripCookies($this->deliver($request, $row, $key, $mime, $cache));
    }

    private function stripCookies(SymfonyResponse $response): SymfonyResponse
    {
        foreach ($response->headers->getCookies() as $cookie) {
            $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
        }
        // ResponseHeaderBag::remove('set-cookie') mengosongkan daftar cookie sekaligus header.
        // Response::sendHeaders() hanya mengirim cookie dari header Set-Cookie, jadi ini cukup.
        $response->headers->remove('set-cookie');
        // Middleware web setelah controller (StartSession, ValidateCsrfToken) bisa menambah cookie
        // lagi bila sesi belum terpasang di request (tanpa cookie sesi masuk). Bila itu terjadi,
        // tangani lewat tanpa-middleware juga di routes/web.php; di sini cukup bersihkan yang ada.

        return $response;
    }

    private function deliver(Request $request, VendorVideo $row, string $key, string $mime, string $cache): SymfonyResponse
    {
        if (NginxVideo::viaNginx($request) || ! NginxVideo::allowsLocalFallback()) {
            try {
                $url = NginxVideo::presignedGet($row, $key, $mime);
            } catch (Throwable $e) {
                Log::warning('Media video: gagal membuat tautan R2 bertanda tangan', [
                    'video_id' => $row->id, 'error' => $e->getMessage(),
                ]);
                abort(404);
            }
            $parts = NginxVideo::internalUri($url);

            return response('', 200, NginxVideo::headers($parts['uri'], $mime, $cache));
        }

        return $this->streamLocal($request, $key, $mime, $cache);
    }

    /**
     * CADANGAN LOKAL saja (tidak pernah di produksi; APP_ENV local/testing tanpa nginx): alirkan
     * berkas dari disk media.video.disk (palsu di tes) dengan dukungan Range (206) untuk menguji pemutar.
     */
    private function streamLocal(Request $request, string $key, string $mime, string $cache): StreamedResponse|SymfonyResponse
    {
        $disk = VendorVideo::disk();
        // Hanya cadangan lokal (APP_ENV local/testing): untuk pemeriksaan browser tanpa codec H.264
        // (Chromium resmi Linux), /media/video/{id}/webm menyajikan salinan WebM uji berdasarkan
        // path disk yang sama ({uuid}.mp4 → {uuid}.webm). Di produksi cabang ini tidak pernah ada
        // (selalu X-Accel-Redirect); di sini cek dulu supaya berkas .mp4 tidak wajib ada.
        if ($this->fallbackWebm && $mime === 'video/mp4') {
            $webmKey = $key === '' ? '' : preg_replace('/\.mp4$/i', '.webm', $key);
            if ($webmKey !== $key && $disk->exists($webmKey)) {
                $key = $webmKey;
                $mime = 'video/webm';
            } else {
                abort(404);   // /webm tanpa salinan .webm uji → 404 (bukan mengalirkan MP4)
            }
        }
        if (! $disk->exists($key)) {
            abort(404);
        }
        $rangeHeader = (string) $request->headers->get('Range', '');
        $size = (int) $disk->size($key);
        $range = $this->parseRange($rangeHeader, $size);

        if ($range === false) {
            return response('', 416, [
                'Content-Range' => 'bytes */'.$size,
                'Content-Type' => $mime,
                'Cache-Control' => $cache,
                'Accept-Ranges' => 'bytes',
            ]);
        }

        $start = $range[0] ?? 0;
        $end = $range[1] ?? ($size - 1);
        $length = $size > 0 ? $end - $start + 1 : 0;

        $headers = [
            'Content-Type' => $mime,
            'Cache-Control' => $cache,
            'Content-Disposition' => 'inline',
            'Accept-Ranges' => 'bytes',
            'Content-Length' => (string) $length,
        ];
        if ($range !== null) {
            $headers['Content-Range'] = 'bytes '.$start.'-'.$end.'/'.$size;
        }

        return new StreamedResponse(function () use ($disk, $key, $start, $length) {
            if ($length <= 0) {
                return;
            }
            $stream = $disk->readStream($key);
            if (! is_resource($stream)) {
                return;
            }
            if ($start > 0) {
                fseek($stream, $start);
            }
            $left = $length;
            while ($left > 0 && ! feof($stream)) {
                $chunk = fread($stream, (int) min(65536, $left));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $left -= strlen($chunk);
            }
            fclose($stream);
        }, $range === null ? 200 : 206, $headers);
    }

    /**
     * "bytes=awal-akhir" / "bytes=awal-" / "bytes=-n" (satu rentang; selain itu diabaikan → kirim utuh).
     *
     * @return array{0:int,1:int}|null|false  [awal, akhir] | null (utuh) | false (416)
     */
    private function parseRange(string $header, int $size): array|null|false
    {
        if (! preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($size <= 0) {
            return false;
        }
        if ($m[1] === '') {
            $n = (int) $m[2];
            if ($n <= 0) {
                return false;
            }
            $start = max(0, $size - $n);
            $end = $size - 1;
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            if ($start > $end || $start >= $size) {
                return false;
            }
        }

        return [$start, $end];
    }
}
