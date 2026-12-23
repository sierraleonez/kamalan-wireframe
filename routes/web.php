<?php

use App\Catalog\Catalog;
use App\Http\Controllers\AccountController as A;
use App\Http\Controllers\SiteController as S;
use App\Http\Controllers\VendorSignupController;
use Illuminate\Support\Facades\Route;

$type = Catalog::typePattern(); // slug apa pun selain kata yang dipakai halaman lain (tanpa query database)

$slug = '[a-z0-9-]+';

Route::get('/', [S::class, 'home']);
Route::get('/bundle', [S::class, 'bundles']);
Route::get('/koleksi', [S::class, 'collections']);
Route::get('/koleksi/{slug}', [S::class, 'collection'])->where('slug', $slug);
Route::get('/tersimpan', [S::class, 'saved']);
Route::get('/tersimpan/data', [S::class, 'savedData']);
Route::get('/kasih-tau-kami', [S::class, 'form']);
Route::post('/kasih-tau-kami', [S::class, 'submit']);
Route::get('/kasih-tau-kami/terkirim', [S::class, 'success']);
Route::get('/daftarkan-usaha', [VendorSignupController::class, 'form']);
Route::post('/daftarkan-usaha', [VendorSignupController::class, 'submit']);
Route::get('/daftarkan-usaha/terkirim', [VendorSignupController::class, 'done']);
// Akun pengunjung (ACCOUNTS=true): masuk tanpa kata sandi, ♡ dan catatan Tersimpan per akun.
Route::middleware(App\Http\Middleware\AccountsEnabled::class)->group(function () {
    Route::get('/masuk', [A::class, 'show']);
    Route::post('/masuk', [A::class, 'send'])->middleware('throttle:30,1');
    Route::get('/masuk/kode', [A::class, 'code']);
    Route::post('/masuk/kode', [A::class, 'verify'])->middleware('throttle:30,1');
    Route::post('/masuk/kirim-ulang', [A::class, 'resend'])->middleware('throttle:10,1');
    Route::get('/auth/google', [A::class, 'google']);
    Route::get('/auth/google/callback', [A::class, 'googleCallback']);
    Route::middleware('auth')->group(function () {
        Route::get('/masuk/nama', [A::class, 'name']);
        Route::post('/masuk/nama', [A::class, 'saveName']);
        Route::post('/keluar', [A::class, 'logout']);
        Route::post('/akun/simpan', [A::class, 'toggle']);
        Route::post('/akun/catatan', [A::class, 'note']);
        Route::post('/akun/impor', [A::class, 'import']);
        Route::post('/akun/hapus-semua', [A::class, 'clear']);
        Route::get('/ulasan/{slug}', [App\Http\Controllers\ReviewController::class, 'form'])->where('slug', '[a-z0-9-]+');
        Route::post('/ulasan/{slug}', [App\Http\Controllers\ReviewController::class, 'save'])->where('slug', '[a-z0-9-]+')->middleware('throttle:10,1');
        Route::post('/ulasan/{slug}/hapus', [App\Http\Controllers\ReviewController::class, 'destroy'])->where('slug', '[a-z0-9-]+');
    });
});
// Unggahan video vendor V2 (admin). Wajib login ADMIN: 'auth' (guard web, sama dengan panel Filament;
// tamu → 401 JSON) lalu 'admin' (is_admin true, aturan yang sama dengan User::canAccessPanel();
// pengunjung yang masuk → 403 JSON), plus CSRF (routes/web.php); otorisasi per baris (vendor /
// upload_token) di VendorVideoController. Batas mulai unggahan (RateLimiter) di controller;
// throttle umum dilebur dulu supaya hanya berlaku pada grup ini.
Route::middleware(['auth', 'admin', 'throttle:300,1'])->prefix('admin/videos')->name('admin.videos.')->group(function () {
    Route::post('start', [App\Http\Controllers\VendorVideoController::class, 'start'])->name('start');
    Route::post('{video}/complete', [App\Http\Controllers\VendorVideoController::class, 'complete'])->name('complete');
    Route::post('{video}/abort', [App\Http\Controllers\VendorVideoController::class, 'abort'])->name('abort');
    Route::post('{video}/attach', [App\Http\Controllers\VendorVideoController::class, 'attach'])->name('attach');
    Route::patch('{video}/caption', [App\Http\Controllers\VendorVideoController::class, 'caption'])->name('caption');
    Route::post('{video}/move', [App\Http\Controllers\VendorVideoController::class, 'move'])->name('move');
    Route::delete('{video}', [App\Http\Controllers\VendorVideoController::class, 'destroy'])->name('destroy');
});
// Media video vendor (V4): pemutar & sampul lewat domain kita, tanpa login. Untuk pembaca Caddy
// (penanda X-Kamalan-Proxy), Laravel hanya membalas header internal X-Kamalan-Private (tautan GET R2
// bertanda tangan; deploy/caddy/private-video.caddy) tanpa badan — PHP tidak pernah mengalirkan byte
// di produksi (tanpa penanda: 404). 404 juga untuk video yang belum 'ready' atau vendor yang tidak
// tampil di katalog publik.
// Tanpa middleware sesi/CSRF/cookie (grup web): respons bisa di-cache (sampul publik 1 hari,
// video privat 1 jam) jadi tidak boleh memasang cookie sesi/XSRF; tidak ada state sesi yang
// dipakai. Admin (sampul vendor belum tayang) dicek lewat guard web yang membaca cookie auth.
Route::withoutMiddleware([\Illuminate\Session\Middleware\StartSession::class, \Illuminate\View\Middleware\ShareErrorsFromSession::class, \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class])
    ->group(function () {
        Route::get('/media/video/{video}', [App\Http\Controllers\VendorMediaController::class, 'video'])->name('media.video');
        Route::get('/media/video/{video}/poster', [App\Http\Controllers\VendorMediaController::class, 'poster'])->name('media.video.poster');
        // Cadangan lokal (local/testing) untuk browser tanpa codec H.264: selalu 404 di produksi.
        Route::get('/media/video/{video}/webm', [App\Http\Controllers\VendorMediaController::class, 'webm'])->name('media.video.webm');
    });
Route::get('/privasi', [S::class, 'privacy']);
Route::get('/syarat-ketentuan', [S::class, 'terms']);
Route::get('/go/{ref}', [S::class, 'go'])->where('ref', '[A-Z]{3}-[0-9]{4}');

// Pencarian global di header (card #16): JSON baca saja, 60 permintaan/menit per IP.
Route::get('/cari', App\Http\Controllers\GlobalSearchController::class)->middleware('throttle:60,1');

Route::get('/{type}', [S::class, 'branch'])->where('type', $type);
Route::get('/{type}/bundle', [S::class, 'bundles'])->where('type', $type);
Route::get('/{type}/bundle/{slug}', [S::class, 'bundle'])->where(['type' => $type, 'slug' => $slug]);
// Semua vendor satu jenis acara: satu halaman, pilihan kategori & area lewat query string.
// Harus di atas /{type}/{cat}; "vendor" dicegah jadi slug kategori (Catalog::RESERVED_CATEGORY).
Route::get('/{type}/vendor', [S::class, 'allVendors'])->where('type', $type);
Route::get('/{type}/{cat}', [S::class, 'listing'])->where(['type' => $type, 'cat' => $slug]);
Route::get('/{type}/{cat}/{slug}', [S::class, 'areaOrVendor'])->where(['type' => $type, 'cat' => $slug, 'slug' => $slug]);
