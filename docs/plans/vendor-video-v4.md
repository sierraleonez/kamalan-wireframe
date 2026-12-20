# Plan: video vendor V4 — pemutar di halaman vendor lewat domain kita (X-Accel-Redirect)

Lanjutan V3 (job ffmpeg → `videos/{vendor_id}/{uuid}.mp4` + `{uuid}.webp` di `r2_private`, baris
`ready`). V4 menampilkan video siap tayang di halaman vendor dengan **alamat domain kita**:
`/media/video/{video}` dan `/media/video/{video}/poster`. Laravel tidak pernah mengalirkan byte;
ia membalas `X-Accel-Redirect` berisi tautan GET R2 bertanda tangan (umur 60 dtk), lalu nginx
mengambil dari R2 (`deploy/nginx/private-r2.conf`). Klien tidak pernah melihat host R2.

## Rute publik (`routes/web.php`, tanpa login, tanpa middleware sesi/CSRF/cookie)

| Rute | Isi | Content-Type | Cache-Control | Lain |
|---|---|---|---|---|
| `GET /media/video/{video}` | MP4 siap tayang | `video/mp4` | `private, max-age=3600` | `Content-Disposition: inline`; lewat nginx: `X-Accel-Redirect: /_private_r2/<host>/<path>?<query>` (badan 200 kosong) |
| `GET /media/video/{video}/poster` | sampul WebP | `image/webp` | `public, max-age=86400` | `Content-Disposition: inline`; admin boleh melihat sampul vendor yang belum tayang |
| `GET /media/video/{video}/webm` | **hanya cadangan lokal** (local/testing) | `video/webm` | `private, max-age=3600` | selalu 404 di produksi |

- **404** (tanpa pesan) bila: id bukan angka / tidak ada / belum `ready` / belum punya `key`
  (atau `poster_key` untuk sampul); vendor tidak punya halaman publik — aturan yang sama dengan
  halaman vendor (`Catalog::vendor($slug)` ada, kategori, area, minimal satu jenis acara). Video
  vendor belum tayang → 404 juga untuk admin. Sampul: admin (`is_admin` + `canAccessPanel`) boleh,
  termasuk baris tanpa `vendor_id` (unggahan yang belum disimpan / mode buat vendor).
- Grup rute memakai `withoutMiddleware([StartSession, ShareErrorsFromSession, ValidateCsrfToken,
  AddQueuedCookiesToResponse])` sehingga respons media tidak membawa cookie sesi/XSRF (aman
  di-cache browser/CDN; dites: tanpa `Set-Cookie`). Pengecekan admin memakai guard `web` yang
  membaca cookie auth yang sudah ada.
- `/media` ditambahkan ke `Catalog::RESERVED` (tidak bentrok dengan slug vendor).

## Serah terima nginx (`app/Support/NginxVideo.php`, `deploy/nginx/private-r2.conf`)

- `NginxVideo::presignedGet($video, $key, $mime)` — tautan GET R2 bertanda tangan lewat klien S3
  `VendorVideoUploads::client()` (bisa ditukar di tes lewat `fakeClient()`), `ResponseContentType` =
  MIME, TTL `media.video.presign_ttl` (60 dtk). Bucket/kunci dari `r2_private` (`VendorVideo::disk()`
  menolak bucket kosong / sama dengan bucket publik).
- `NginxVideo::internalUri($url)` — memecah tautan jadi `/_private_r2/<host><path>?<query>`
  (prefix dari `media.video.accel_prefix`; host dan query divalidasi: tanpa `..`, tanpa spasi/CRLF).
- Header respons dari PHP: `X-Accel-Redirect`, `Content-Type`, `Cache-Control`,
  `Content-Disposition: inline` (ditulis eksplisit supaya nginx tidak memakai default sendiri).
- Snippet `deploy/nginx/private-r2.conf` (di-include di dalam `server { ... }` HTTPS kamalan):
  - `location ^~ /_private_r2/ { internal; ... }` → tidak bisa diminta langsung dari luar (404);
  - `rewrite ^/_private_r2/(?<r2_host>[A-Za-z0-9.\-]+(?::[0-9]+)?)(?<r2_path>/.*)$ $r2_path break;` lalu
    `proxy_pass https://$r2_host$r2_uri$is_args$args;` dengan `resolver 1.1.1.1 1.0.0.1 valid=300s;`
    (host di-resolve saat permintaan, bukan saat nginx start);
  - `proxy_ssl_server_name on; proxy_ssl_name $r2_host;` + `Host $r2_host` (SNI), `Authorization ""`;
  - `Range`/`If-Range` diteruskan apa adanya → 206 dari R2 (seeking);
  - `proxy_buffering off; proxy_request_buffering off; proxy_max_temp_file_size 0; proxy_read_timeout 300s;`
    → byte mengalir langsung, PHP-FPM selesai seketika;
  - `proxy_hide_header x-amz-*` (daftar per-header, bekerja di semua versi nginx) + `Server`;
  - `proxy_pass_header Content-Type|Cache-Control|Content-Disposition|Accept-Ranges`
    (header Laravel tidak ditimpa default nginx);
  - penanda `proxy_set_header X-Accel-Nginx 1;` (untuk PHP-FPM: `fastcgi_param X-Accel-Nginx 1;`
    di `location ~ \.php$`, lihat header snippet). Laravel (`NginxVideo::viaNginx`) hanya membalas
    `X-Accel-Redirect` bila penanda ada.
- Jumlah `proxy_hide_header` membuat hash proxy_pass membesar; bila `nginx -t` menolak
  ("could not build proxy_headers_hash"), naikkan `proxy_headers_hash_bucket_size 128;
  proxy_headers_hash_max_size 1024;` di `http {}` (konfigurasi contoh dengan angka ini lolos
  `nginx -t` 1.31.11).
- **Produksi saat ini memakai Caddy** (`/etc/caddy/Caddyfile`, `reverse_proxy 127.0.0.1:8125`),
  tanpa nginx. Caddy meneruskan `X-Accel-Redirect` sebagai header biasa dengan badan kosong
  (poster kosong, video tidak bisa diputar). Snippet nginx ini disiapkan untuk saat front-end
  pindah ke nginx. `deploy/deploy.sh` tidak memasang nginx/Caddy.

## Cadangan lokal (HANYA local/testing, tidak pernah di produksi)

`NginxVideo::allowsLocalFallback()` = `! app()->environment('production') &&
config('media.video.accel_fallback', true)`. Permintaan tanpa penanda `X-Accel-Nginx` (mis.
`php artisan serve`, Playwright) di local/testing dialirkan sendiri oleh controller dari disk
`media.video.disk` (palsu di tes) dengan dukungan Range (206/416) — untuk menguji pemutar tanpa
nginx. Di produksi (`APP_ENV=production`) cabang ini tidak pernah aktif; permintaan tanpa penanda
tetap 200 + `X-Accel-Redirect` tanpa badan (nginx selalu mengirim penanda lewat snippet).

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

- `tests/Feature/VendorVideoPlaybackTest.php` (19 tes): header tiap rute, 404 aturan publik,
  `X-Accel-Redirect` + presign TTL/kunci, prefix configurable, cadangan lokal Range 206/416,
  nonaktif di produksi, sampul admin, form admin, galeri urut foto→video, /webm lokal-only.
- `tests/browser/run-vendor-video-v4.sh` (+ `vendor-video-v4-entrypoint.sh`, `vendor-video-v4.mjs`):
  Playwright di 127.0.0.1:8024 (container `kamalan-php`, sqlite, disk lokal), memutar, seek → 206,
  poster, caption, satu video berbunyi, chip, sampul asli admin.
- `GOLDEN_WRITE` tidak dipakai; `tests/fixtures/vendor-pages` tidak berubah.
