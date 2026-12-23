<?php

namespace App\Http\Controllers;

use App\Catalog\Catalog;
use App\Models\Area;
use App\Models\Category;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorVideo;
use App\Support\CaddyVideo;
use App\Support\VendorVideoUploads;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Session\CookieSessionHandler;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Rute publik media video vendor (V4), tanpa login:
 *   GET /media/video/{video}           MP4 siap tayang
 *   GET /media/video/{video}/poster    sampul WebP/JPEG (admin: boleh juga untuk vendor yang belum tampil di katalog)
 *   GET /media/video/{video}/webm      HANYA cadangan lokal (local/testing), lihat fallbackWebm()
 *
 * Di produksi Laravel tidak mengalirkan byte: ia menyerahkan respons ke Caddy
 * (deploy/caddy/private-video.caddy) lewat header internal X-Kamalan-Private (+ Host/Sni/Upstream)
 * berisi tautan GET R2 bertanda tangan (umur ~60 dtk). Caddy yang mengambil dari R2 (Range ikut
 * diteruskan → 206; klien hanya melihat domain kita, tautan R2 tidak pernah sampai ke browser).
 * Serah terima hanya diberikan bila permintaan membawa penanda Caddy X-Kamalan-Proxy yang cocok
 * dengan MEDIA_VIDEO_PROXY_SECRET; tanpa itu di produksi rute media menjawab 404 (tidak pernah
 * stream dari PHP). Di luar produksi (APP_ENV local/testing, media.video.accel_fallback) dan
 * tanpa penanda Caddy, controller mengalirkan berkas dari disk media.video.disk sendiri (dengan
 * Range 206) untuk tes otomatis dan `php artisan serve`.
 *
 * Aturan 404 (sama dengan halaman vendor publik): video harus 'ready', punya kunci objek, dan
 * vendornya punya halaman publik — ada di katalog publik (Catalog::vendor) dengan kategori, area,
 * dan minimal satu jenis acara. Tanpa pesan (404 tidak membocorkan alasan).
 */
class VendorMediaController extends Controller
{
    public const CACHE_VIDEO = 'private, max-age=3600';

    public const CACHE_POSTER = 'public, max-age=86400';

    /** Jalur admin (vendor belum tampil publik / baris belum tertaut): tidak boleh di-cache bersama. */
    public const CACHE_PRIVATE = 'private, no-store';

    /** Cegah browser menebak-nebak tipe berkas (video/sampul disajikan dari domain kita). */
    public const NOSNIFF = ['X-Content-Type-Options' => 'nosniff'];

    public function video(Request $request, string $video): SymfonyResponse
    {
        $row = $this->findReady($video);
        if ($row === null || blank($row->key)) {
            abort(404);
        }
        if ($this->publicVendor($row) === null) {
            abort(404);
        }

        $mime = filled($row->mime) ? (string) $row->mime : 'video/mp4';

        return $this->serve($request, $row, (string) $row->key, $mime, self::CACHE_VIDEO);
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
            return $this->serve($request, $row, (string) $row->key, filled($row->mime) ? (string) $row->mime : 'video/mp4', self::CACHE_VIDEO);
        } finally {
            $this->fallbackWebm = false;
        }
    }

    /** Hanya di luar produksi (local/testing): tidak pernah di produksi; lewat Caddy tetap 404. */
    private function fallbackWebm(): bool
    {
        return ! app()->environment('production')
            && (bool) config('media.video.accel_fallback', true)
            && ! CaddyVideo::viaCaddy(request());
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
        $public = $this->publicVendor($row) !== null;
        if (! $public && ! $this->isAdmin($request)) {
            abort(404);
        }

        // Sampul publik di-cache 1 hari; sampul untuk admin dari vendor yang belum tayang (atau baris
        // yang belum tertaut) tidak boleh disimpan cache bersama: private, no-store.
        $cache = $public ? self::CACHE_POSTER : self::CACHE_PRIVATE;

        // Jenis sampul yang tersimpan (WebP atau JPEG dari browser); baris lama tanpa poster_mime = WebP (V3).
        return $this->serve($request, $row, (string) $row->poster_key, VendorVideoUploads::posterMimeFor($row), $cache);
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

    /**
     * Akun tim: same rule as the admin panel (is_admin, the flag Filament's User::canAccessPanel reads).
     *
     * Rute media sengaja tanpa middleware StartSession (respons boleh di-cache), jadi $request->user()
     * selalu null di sini walau cookie sesi admin ikut terkirim. Jangan panggil Auth::guard()->user():
     * itu bisa memakai cookie "remember me", memigrasi sesi, dan menembakkan event Login (sesi
     * berubah pada respons yang seharusnya tanpa cookie). Yang dibaca hanya ID user yang tersimpan di
     * store sesi dengan kunci yang sama dengan guard web (SessionGuard::getName()), lalu User::find +
     * is_admin. Tanpa cookie sesi, tanpa cookie remember, tanpa menulis apa pun ke sesi.
     */
    private function isAdmin(Request $request): bool
    {
        $sessionId = $request->cookies->get((string) config('session.cookie'));
        if (! is_string($sessionId) || $sessionId === '') {
            return false;
        }

        // Kunci yang sama dengan yang ditulis guard web saat login ('login_web_'.sha1(SessionGuard::class));
        // getName() milik guard dipakai bila guard tersedia supaya tidak pernah menyimpang.
        $key = 'login_web_'.sha1(SessionGuard::class);
        $guard = auth()->guard('web');
        if ($guard instanceof SessionGuard) {
            $key = $guard->getName();
        }

        // Sesi hanya dibaca; id dari cookie sudah didekripsi EncryptCookies. Jangan pernah memanggil
        // $guard->user(): itu bisa memakai cookie remember-me, memigrasi sesi, dan menembakkan Login.
        // Store ini tidak pernah di-save dan tidak memasang cookie; start() hanya memuat isi sesi
        // dari handler (untuk id cookie yang tidak valid Store memakai id acak → kosong → bukan admin).
        $session = app('session')->driver();
        // Driver `cookie` (produksi) membaca payload dari cookie REQUEST lewat handler, dan handler itu
        // baru diberi request oleh StartSession, yang sengaja tidak dipakai rute ini. Tanpa ini
        // CookieSessionHandler::read() melempar "property cookies on null" (500 untuk admin).
        $handler = $session->getHandler();
        if ($handler instanceof CookieSessionHandler) {
            $handler->setRequest($request);
        }
        $session->setId($sessionId);
        $session->start();
        $userId = $session->get($key);
        if (! is_int($userId) && ! (is_string($userId) && ctype_digit($userId))) {
            return false;
        }

        $user = User::query()->find((int) $userId);

        return $user !== null && $user->is_admin === true;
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
     * Serah terima ke Caddy (header X-Kamalan-Private) atau, tanpa penanda Caddy di luar produksi,
     * cadangan lokal dari disk. Respons dari sini bisa di-cache (sampul publik 1 hari, video privat
     * 1 jam, jalur admin private, no-store), jadi cookie sesi (sisa StartSession di grup web)
     * dibuang supaya tidak ikut tersimpan di cache browser/CDN. Semua respons media (video, sampul,
     * termasuk 416 dan serah terima Caddy) membawa X-Content-Type-Options: nosniff.
     */
    private function serve(Request $request, VendorVideo $row, string $key, string $mime, string $cache): SymfonyResponse
    {
        $response = $this->stripCookies($this->deliver($request, $row, $key, $mime, $cache));
        foreach (self::NOSNIFF as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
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
        if (CaddyVideo::viaCaddy($request)) {
            try {
                $url = CaddyVideo::presignedGet($row, $key, $mime);
                $headers = CaddyVideo::headers($url, $mime, $cache);
            } catch (Throwable $e) {
                Log::warning('Media video: gagal membuat tautan R2 bertanda tangan', [
                    'video_id' => $row->id, 'error' => $e->getMessage(),
                ]);
                abort(404);
            }

            return response('', 200, $headers);
        }

        // Tanpa penanda Caddy: di produksi TIDAK PERNAH stream dari PHP (404), di luar produksi
        // cadangan lokal (stream dari disk, dengan Range) bila media.video.accel_fallback aktif.
        if (app()->environment('production') || ! CaddyVideo::allowsLocalFallback()) {
            abort(404);
        }

        return $this->streamLocal($request, $key, $mime, $cache);
    }

    /**
     * CADANGAN LOKAL saja (tidak pernah di produksi; APP_ENV local/testing tanpa Caddy): alirkan
     * berkas dari disk media.video.disk (palsu di tes) dengan dukungan Range (206) untuk menguji pemutar.
     */
    private function streamLocal(Request $request, string $key, string $mime, string $cache): StreamedResponse|SymfonyResponse
    {
        $disk = VendorVideo::disk();
        // Hanya cadangan lokal (APP_ENV local/testing): untuk pemeriksaan browser tanpa codec H.264
        // (Chromium resmi Linux), /media/video/{id}/webm menyajikan salinan WebM uji berdasarkan
        // path disk yang sama ({uuid}.mp4 → {uuid}.webm). Di produksi cabang ini tidak pernah ada
        // (tanpa penanda Caddy selalu 404); di sini cek dulu supaya berkas .mp4 tidak wajib ada.
        if ($this->fallbackWebm) {
            if ($mime === 'video/webm') {
                // Unggahan WebM asli: sudah WebM, sajikan apa adanya.
            } elseif ($mime === 'video/mp4') {
                $webmKey = $key === '' ? '' : preg_replace('/\.mp4$/i', '.webm', $key);
                if ($webmKey !== $key && $disk->exists($webmKey)) {
                    $key = $webmKey;
                    $mime = 'video/webm';
                } else {
                    abort(404);   // /webm tanpa salinan .webm uji → 404 (bukan mengalirkan MP4)
                }
            } else {
                abort(404);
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
