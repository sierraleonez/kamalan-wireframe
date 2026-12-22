# Plan: video vendor V4 — pemutar di halaman vendor lewat domain kita (serah terima Caddy)

Lanjutan V3 (job ffmpeg → `videos/{vendor_id}/{uuid}.mp4` + `{uuid}.webp` di `r2_private`, baris
`ready`). V4 menampilkan video siap tayang di halaman vendor dengan **alamat domain kita**:
`/media/video/{video}` dan `/media/video/{video}/poster`. Laravel tidak pernah mengalirkan byte;
ia membalas header internal `X-Kamalan-Private` berisi tautan GET R2 bertanda tangan (umur 60 dtk),
lalu **Caddy** (`reverse_proxy` + `handle_response`, snippet `deploy/caddy/private-video.caddy`)
mengambil dari R2. Klien tidak pernah melihat host R2. Satu-satunya jalur produksi; tidak ada
nginx.

## Rute publik (`routes/web.php`, tanpa login, tanpa middleware sesi/CSRF/cookie)

| Rute | Isi | Content-Type | Cache-Control | Lain |
|---|---|---|---|---|
| `GET /media/video/{video}` | MP4 siap tayang | `video/mp4` | `private, max-age=3600` | `Content-Disposition: inline`; `X-Content-Type-Options: nosniff`; lewat Caddy (header serah terima dari Laravel): `X-Kamalan-Private: <tautan R2>` + `X-Kamalan-Host/Sni/Upstream` + `Content-Type/Cache-Control/Content-Disposition` (badan 200 kosong; Caddy yang mengambil byte) |
| `GET /media/video/{video}/poster` | sampul WebP | `image/webp` | `public, max-age=86400` (vendor publik) / `private, no-store` (jalur admin: vendor belum tayang / baris belum tertaut) | `Content-Disposition: inline`; `X-Content-Type-Options: nosniff`; admin boleh melihat sampul vendor yang belum tayang |
| `GET /media/video/{video}/webm` | **hanya cadangan lokal** (local/testing) | `video/webm` | `private, max-age=3600` | `X-Content-Type-Options: nosniff`; selalu 404 di produksi |

- **404** (tanpa pesan) bila: id bukan angka / tidak ada / belum `ready` / belum punya `key`
  (atau `poster_key` untuk sampul); vendor tidak punya halaman publik — aturan yang sama dengan
  halaman vendor (`Catalog::vendor($slug)` ada, kategori, area, minimal satu jenis acara). Video
  vendor belum tayang → 404 juga untuk admin. Sampul: admin (`is_admin`) boleh, termasuk baris
  tanpa `vendor_id` (unggahan yang belum disimpan / mode buat vendor).
- Di produksi (`APP_ENV=production`) permintaan **tanpa penanda Caddy** (`X-Kamalan-Proxy` yang
  cocok dengan `MEDIA_VIDEO_PROXY_SECRET`) selalu **404** — PHP tidak pernah mengalirkan byte.
- Grup rute memakai `withoutMiddleware([StartSession, ShareErrorsFromSession, ValidateCsrfToken,
  AddQueuedCookiesToResponse])` sehingga respons media tidak membawa cookie sesi/XSRF (aman
  di-cache browser/CDN; dites: tanpa `Set-Cookie`). Pengecekan admin (`isAdmin`) membaca ID user
  langsung dari store sesi dengan kunci `login_web_` + `sha1(SessionGuard::class)`
  (`SessionGuard::getName()`), lalu `User::find` + `is_admin` — tanpa `Auth::guard()->user()`,
  jadi tidak ada jalur remember-me, migrasi sesi, atau event `Login` (vendor belum tayang →
  sampul `private, no-store`; vendor publik tetap `public, max-age=86400`).
- Semua respons media (video, sampul, `/webm`, termasuk 416 dan serah terima Caddy) membawa
  `X-Content-Type-Options: nosniff`.
- `/media` ditambahkan ke `Catalog::RESERVED` (tidak bentrok dengan slug vendor).

## R2 lifecycle

Hanya aturan "abort incomplete multipart uploads" yang boleh dipasang di bucket `r2_private`
(mis. lifecycle rule R2 dengan `AbortIncompleteMultipartUpload`). **Jangan pernah** memasang
aturan object-expiry (kedaluwarsa objek/hari) pada prefix `videos/` maupun `videos/tmp/`:
dengan `media.video.processing` mati (default), video yang sudah `ready` tetap hidup di
`videos/tmp/` (kunci `videos/tmp/{uuid}.{ext}` dipakai langsung sebagai `key`, lihat
`VendorVideoUploads::finish()`), jadi aturan kedaluwarsa di sana akan menghapus video siap
tayang. Pembersihan sisa unggahan yang tidak pernah selesai dilakukan harian oleh
`media:prune-video-tmp` (baris `uploading` / belum tertaut ke vendor yang lebih tua dari
`media.video.tmp_retention_hours`; baris `ready` milik vendor tidak disentuh), bukan lifecycle.

## Serah terima Caddy (`app/Support/CaddyVideo.php`, `deploy/caddy/private-video.caddy`)

- `CaddyVideo::presignedGet($video, $key, $mime)` — tautan GET R2 bertanda tangan lewat klien S3
  `VendorVideoUploads::client()` (bisa ditukar di tes lewat `fakeClient()`), `ResponseContentType` =
  MIME, TTL `media.video.presign_ttl` (60 dtk). Bucket/kunci dari `r2_private` (`VendorVideo::disk()`
  menolak bucket kosong / sama dengan bucket publik).
- `CaddyVideo::target($url)` — memecah tautan jadi `host` (otoritas apa adanya, termasuk port
  non-standar karena SigV4 mengikat header `Host`), `hostname` (SNI, tanpa port), `path`, `query`,
  `upstream` (`host:port`; port dari tautan, default 443 https / 80 http). Divalidasi: tanpa
  kredensial, tanpa `..`, tanpa CRLF/spasi/backslash, skema `http`/`https` saja.
- `CaddyVideo::headers($url, $mime, $cache)` — header respons dari PHP (serah terima):
  - `X-Kamalan-Private` — tautan R2 bertanda tangan penuh (INTERNAL, tidak pernah sampai klien);
  - `X-Kamalan-Host` — header `Host` ke R2 (= otoritas tautan, termasuk port);
  - `X-Kamalan-Sni` — SNI TLS ke R2 (hostname tanpa port);
  - `X-Kamalan-Upstream` — alamat dial Caddy ke R2 (`host:port`);
  - `Content-Type`, `Cache-Control`, `Content-Disposition: inline`.
- Bagaimana snippet memuat **satu permintaan klien → Laravel sekali, lalu R2 sekali** (rinci di komentar file):

  | Tahap | Siapa → siapa | Request | Respons |
  |---|---|---|---|
  | 1 | Klien → Caddy → Laravel `127.0.0.1:8125` (atau 8025 di tes) | Caddy menambah `header_up X-Kamalan-Proxy "{env.KAMALAN_PRIVATE_VIDEO_SECRET}"` (menimpa kiriman klien; env kosong → header kosong) dan `header_up -X-Kamalan-Private/-Host/-Sni/-Upstream` (buang kiriman klien); `Range`/`If-Range` klien ikut | Laravel: 200 badan kosong + `X-Kamalan-Private/Host/Sni/Upstream` + `Content-Type/Cache-Control/Content-Disposition` (atau 404: belum `ready`, id salah, tanpa penanda yang cocok di produksi — termasuk rahasia kosong) |
  | 2 | Caddy (`handle_response @kamalan_private`) → `X-Kamalan-Upstream` (R2) — **tanpa memanggil Laravel lagi** | `rewrite * "{http.reverse_proxy.header.X-Kamalan-Private}"` lalu `uri path_regexp "^https?:/+(?:[^/]+)?(/.*)$" "$1"` (origin dibuang, path+query apa adanya); `transport http { tls; tls_server_name {http.reverse_proxy.header.X-Kamalan-Sni} }`; `header_up Host {http.reverse_proxy.header.X-Kamalan-Host}`; `header_up -X-Kamalan-*` (semua), `-X-Forwarded-For/-Proto/-Host`, `-Authorization`, `-Cookie`; `Range`/`If-Range` + `User-Agent` klien ikut | R2: 200/206/416 + `Content-Range`, `Content-Length`, `ETag`, `Accept-Ranges` … Caddy membuang `x-amz-*`, `Set-Cookie`, `Server`, `Via`, `X-Kamalan-*`, `Cache-Control`/`Expires`/`Content-Disposition`/`Content-Type` milik R2 (`header_down`); `copy_response_headers { include Content-Type Cache-Control Content-Disposition }` menyalin ketiganya dari respons Laravel (respons R2 menggantikannya); `flush_interval -1` (streaming, tanpa buffering) |
  | — | Klien ← Caddy | — | domain kita saja: `Content-Type`/`Cache-Control`/`Content-Disposition` Laravel, `Content-Range`/`Content-Length` R2, **tanpa** host R2 / `x-amz-*` / `Set-Cookie` / `Server` R2 / `X-Kamalan-*` / `Location` / body presigned |

- Header yang dilihat browser (klien → Caddy → klien):

  | Header | `/media/video/{id}` | `/media/video/{id}/poster` | Keterangan |
  |---|---|---|---|
  | Status | 200 / 206 / 416 | 200 | 206 + `Content-Range` bila `Range` (seek) |
  | `Content-Type` | `video/mp4` | `image/webp` | dari Laravel (disalin lewat `copy_response_headers`) |
  | `Cache-Control` | `private, max-age=3600` | `public, max-age=86400` | dari Laravel |
  | `Content-Disposition` | `inline` | `inline` | dari Laravel |
  | `Content-Range`, `Content-Length`, `Accept-Ranges`, `ETag`, `Last-Modified` | dari R2 | dari R2 | nilainya wajar untuk klien |
  | `Set-Cookie`, `x-amz-*`, `Server` (R2), `Via`, `X-Kamalan-*`, `Location` | tidak ada | tidak ada | dibuang Laravel (`stripCookies`) + Caddy (`header_down`) |
  | `Server` | `Caddy` | `Caddy` | milik Caddy sendiri |

- Mengapa bentuk snippet begitu (semua dibuktikan dengan Caddy sungguhan, `tests/proxy/run-caddy-v4.sh`):
  - `handle_response` hanya cocok lewat `header`/`status` (bukan `expression`), dan `copy_response_headers`
    harus ditulis sebelum `rewrite`/`reverse_proxy` di dalam blok; placeholder header respons Laravel
    hanya tersedia sebagai `{http.reverse_proxy.header.X-...}` (bukan `{http.request.header.*}`).
  - `tls_server_name` wajib untuk R2 (Cloudflare) dan untuk fake-r2 di tes; host berupa IP literal
    tidak dikirimi SNI oleh Go (RFC 6066), karena itu endpoint R2 tes memakai `https://localhost:9443`.
  - `X-Kamalan-Host` (otoritas tautan, termasuk port non-standar) dipakai sebagai `Host` ke R2 karena
    SigV4 mengikat header `Host`; `X-Kamalan-Upstream` terpisah karena dial membutuhkan `host:port`.
  - `header_up -X-Forwarded-*` berada setelah operasi transport Caddy (yang otomatis menambah
    `X-Forwarded-*`), jadi dihapus terakhir sebelum ke R2.
- Versi Caddy: butuh **v2.11+** (server: v2.11.4; diuji: `caddy:2-alpine` v2.11.9).
- Server PHP (`kamalan.service` = `php8.4 artisan serve --port=8125`): `artisan serve` TIDAK di-override
  (router bawaan Laravel). `handle_response` tidak memanggil Laravel lagi — log debug Caddy
  (`tests/proxy/run-caddy-v4.sh`, `tests/proxy/analyze-caddy-debug.mjs`) membuktikan tiap permintaan
  klien = tepat 1 roundtrip ke Laravel + 1 roundtrip ke R2. 

## Pemasangan di server (`kamalan.eventaries.cloud`)

1. Buat rahasia bersama: `php -r 'echo bin2hex(random_bytes(24)), PHP_EOL;'`.
2. `.env` Laravel (`/home/ubuntu/kamalan-wireframe/.env`): `MEDIA_VIDEO_PROXY_SECRET=<rahasia>`.
3. Lingkungan layanan Caddy (Caddy dijalankan dengan `--environ`, tidak ada drop-in saat ini):
   `/etc/systemd/system/caddy.service.d/kamalan.conf` berisi `[Service]` + `EnvironmentFile=/etc/caddy/kamalan.env`;
   `/etc/caddy/kamalan.env` (mode 0640, `root:caddy`): `KAMALAN_PRIVATE_VIDEO_SECRET=<rahasia yang sama>`.
   `sudo systemctl daemon-reload`.
4. Salin snippet: `sudo install -D -m 0644 deploy/caddy/private-video.caddy /etc/caddy/private-video.caddy`.
5. Di `/etc/caddy/Caddyfile`, blok `kamalan.eventaries.cloud` menjadi (cukup tambah satu baris `import`):

   ```caddy
   kamalan.eventaries.cloud {
       tls /etc/caddy/certs/kamalan-fullchain.crt /etc/caddy/certs/kamalan.pem
       reverse_proxy 127.0.0.1:8125 {
           header_up X-Forwarded-Proto https
           header_up X-Forwarded-Host {host}
           import /etc/caddy/private-video.caddy
       }
   }
   ```

6. Validasi lalu muat ulang tanpa memutus koneksi:
   `sudo caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile` lalu `sudo systemctl reload caddy`.
   `deploy/deploy.sh` hanya me-reload `php8.4-fpm` (tidak dipakai Caddy), jadi setelah deploy jalankan
   `sudo systemctl restart kamalan` supaya `kamalan.service` memakai kode V4 (VendorMediaController +
   CaddyVideo). Urutan: `deploy/deploy.sh` → restart `kamalan` → `caddy validate` → `reload caddy`.
7. Cek: `curl -sI https://kamalan.eventaries.cloud/media/video/<id>` → `200 video/mp4`, `Content-Disposition: inline`,
   `Cache-Control: private, max-age=3600`, tanpa `X-Kamalan-*`/`x-amz-*`/`cloudflarestorage`;
   `curl -sI -H 'Range: bytes=0-99' …` → `206` + `Content-Range: bytes 0-99/<total>`; tanpa `MEDIA_VIDEO_PROXY_SECRET`
   (atau salah) → 404.
8. Caddy lama atau tanpa snippet → `/media/video/...` di produksi 404 (sengaja: tidak pernah stream dari PHP).

## Cadangan lokal (HANYA local/testing, tidak pernah di produksi)

`CaddyVideo::allowsLocalFallback()` = `! app()->environment('production') &&
config('media.video.accel_fallback', true)`. Permintaan tanpa penanda `X-Kamalan-Proxy` (mis.
`php artisan serve` tanpa Caddy, Playwright) di local/testing dialirkan sendiri oleh controller dari
disk `media.video.disk` (palsu di tes) dengan dukungan Range (206/416) — untuk menguji pemutar tanpa
Caddy. Di produksi (`APP_ENV=production`) cabang ini tidak pernah aktif: tanpa penanda yang cocok
selalu 404.

`/media/video/{id}/webm` hanya ada di cabang ini: salinan WebM uji (`{uuid}.mp4` → `{uuid}.webm`)
supaya Chromium resmi Linux (codec H.264/AAC nonaktif) tetap bisa memutar & seek di Playwright.
Di produksi selalu 404. `config/filesystems.php` menerima `R2_PRIVATE_DRIVER=local` +
`R2_PRIVATE_ROOT` hanya untuk uji lokal (disk biasa, bukan S3).

## Katalog & halaman vendor

- `Catalog::vendor()` menambahkan `videos` per vendor: baris `ready` ber-`key`, urut `sort, id`
  (`id, src=/media/video/{id}, poster=/media/video/{id}/poster|null, caption, duration, width, height`).
- `Pages::detail()` menambahkan `videos` (key, durationLabel, aria "Putar video N dari M, m:ss").
- `resources/views/pages/detail.blade.php`: foto tetap pertama (sampul besar dulu, `fetchpriority=high`,
  LCP tidak berubah); video tampil sebagai tile setelah foto di galeri (poster + ▶ + durasi "1:24"),
  chip "▶ Video" melompat ke video pertama. Klik membuka penampil `<video controls playsinline
  preload="none" poster=…>` dengan `src=/media/video/{id}`; tidak pernah autoplay; hanya satu video
  berbunyi (handler `play` global + `onlyOne()`); caption tampil di penampil; label aksesibel
  "Putar video 1 dari 2, 1:24". Tanpa video, halaman persis sama (golden fixture tetap).
- `resources/js/blade.js`: `gallery(items, videos)` — `go()`/`close()` mereset entri supaya klik
  ulang (chip) selalu membuka entri yang dituju dan video tidak mewarisi posisi main sebelumnya.

## Admin

- Bagian Video (`vendor-video-section.blade.php`) memakai `poster_url = /media/video/{id}/poster`
  untuk video `ready` (menggantikan placeholder "▶ Sampul"); baris belum siap tetap placeholder.
  Sampul vendor belum tayang boleh dilihat admin lewat rute sampul yang sama.

## Uji

- `tests/Feature/VendorVideoPlaybackTest.php` (19 tes): header serah terima tiap rute
  (`X-Kamalan-Private/Host/Sni/Upstream` + `Content-Type/Cache-Control/Content-Disposition`, presign
  TTL/kunci, badan kosong), aturan 404 publik, produksi tanpa penanda → 404 dan tidak stream,
  penanda harus sama persis dengan `MEDIA_VIDEO_PROXY_SECRET`, `CaddyVideo::target()` (host/SNI/
  upstream, port non-standar, validasi), cadangan lokal Range 206/416, sampul admin, form admin,
  galeri urut foto→video, `/webm` lokal-only.
- `tests/proxy/run-caddy-v4.sh` (+ `fake-r2.mjs`, `caddy-v4.mjs`, `caddy-Caddyfile`,
  `gen-r2-certs.sh`, `proxy-entrypoint.sh`): **bukti Caddy sungguhan** — `caddy:2-alpine` (v2.11.x)
  di depan Laravel `APP_ENV=production` (`php artisan serve`, router bawaan Laravel) + fake
  R2 (HTTPS `:9443`, SigV4 diverifikasi, `SNICallback`) dengan snippet yang sama dengan produksi.
  Membuktikan 200/206/416, byte MP4/WebP asli, `Content-Range`, header Laravel dipertahankan,
  tanpa kebocoran host R2/`x-amz-*`/`Set-Cookie`/`Server` R2/`X-Kamalan-*`, penanda klien tidak bisa
  dipalsukan, tanpa penanda di produksi 404, R2 tidak menerima `Authorization`/`Cookie`/`X-Forwarded-*`,
  dan pemutar Playwright (galeri, poster, fetch MP4 + Range). Log debug Caddy (global `debug` di
  `tests/proxy/caddy-Caddyfile`) dibuktikan `caddy-v4.mjs` + `analyze-caddy-debug.mjs`: tiap transaksi
  klien = 1 panggilan ke Laravel + 1 ke R2 (tidak ada panggilan kedua ke Laravel); klien mengirim
  `X-Kamalan-Proxy` salah/benar ditimpa Caddy dan perilakunya tidak berubah; `X-Kamalan-Private`
  kiriman klien tidak sampai ke Laravel. Mode `SECRET_MODE=empty` (`caddy-v4-empty.mjs` + mock
  Laravel): kedua rahasia kosong → media 404, tanpa presign, header ke Laravel = "" (bukan nilai klien).
  Jalankan: `sh tests/proxy/run-caddy-v4.sh` dan `SECRET_MODE=empty sh tests/proxy/run-caddy-v4.sh`
  (butuh Docker, Node 22 + Playwright di host, image `kamalan-php:latest`; `KEEP=1` menahan container).
- `tests/browser/run-vendor-video-v4.sh` (+ `vendor-video-v4-entrypoint.sh`, `vendor-video-v4.mjs`):
  Playwright di 127.0.0.1:8024 (container `kamalan-php`, sqlite, disk lokal), cadangan lokal: memutar,
  seek → 206, poster, caption, satu video berbunyi, chip, sampul asli admin.
- `GOLDEN_WRITE` tidak dipakai; `tests/fixtures/vendor-pages` tidak berubah.
