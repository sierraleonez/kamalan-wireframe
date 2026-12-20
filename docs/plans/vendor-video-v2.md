# Plan: video vendor V2 — unggah admin dengan tautan bertanda tangan (buat + edit)

Lanjutan V1 (tabel `vendor_videos`, bucket R2 privat `r2_private`). V3 (ffmpeg) dan V4 (pemutar)
belum ada; V2 hanya menyimpan video dan mengantrekan job pemrosesan palsu `App\Jobs\ProcessVendorVideo`
di antrean `video`.

## Alur

1. **Mulai** — browser `POST /admin/videos/start` dengan `vendor_id` (halaman edit) atau `upload_token`
   (halaman buat), `mime`, `bytes`, opsional `duration_s`. Server memilih kunci sendiri:
   `videos/tmp/{uuid}.{ext}` (ekstensi dari `config/media.php` → `media.video.mime`: mp4/mov/webm),
   membuat multipart upload di bucket privat, menyimpan baris `vendor_videos` berstatus `uploading`
   (`s3_upload_id`, `expected_bytes`), lalu mengembalikan tautan **PUT** `UploadPart` bertanda tangan
   (satu kunci, satu bagian, umur `media.video.upload_ttl` = 15 menit, bagian 16 MB, maks. 100 bagian).
   Tidak ada tautan GET; `key`/`tmp_key`/`poster_key` dari klien diabaikan.
2. **Unggah bagian** — browser `PUT` tiap bagian langsung ke R2 (XHR, progress, 3 percobaan ulang
   untuk galat jaringan/5xx), membaca header `ETag` respons.
3. **Selesai** — edit: `POST /admin/videos/{id}/complete`; halaman buat: `POST /admin/videos/{id}/attach`
   (header `X-Upload-Token`). Server `CompleteMultipartUpload` → `HeadObject` → ukuran nyata masuk
   `bytes` → tolak bila > 500 MB (objek dihapus, baris `failed`) → status `processing`.
   - Edit (sudah ada `vendor_id`): job `ProcessVendorVideo` dikirim ke antrean `video`.
   - Buat: job belum dikirim; video menunggu `upload_token` formulir.
4. **Batal** — `POST /admin/videos/{id}/abort` (hanya saat `uploading`; selain itu 409):
   `AbortMultipartUpload` + hapus baris.
5. **Saat vendor dibuat** (`CreateVendor::afterCreate`) — `VendorVideoUploads::attachToVendor($record, $token)`
   menautkan baris milik `upload_token` yang sudah selesai diunggah (`processing`/`ready`) ke vendor
   baru (`vendor_id`, `upload_token` → null, `sort`), lalu mengirim job untuk yang `processing`.

Batas **3 video per vendor** (status `uploading|processing|ready`; `failed` tidak dihitung) ditegakkan
di server di dalam transaksi dengan kunci baris: `vendors` untuk halaman edit, `upload_token` untuk
halaman buat. Saat halaman buat, hitungannya per `upload_token` formulir.

## Halaman admin

- Form vendor (buat & edit) punya bagian **Video** (setelah Foto): input file (MP4/MOV/WebM),
  daftar baris dengan status (`Mengunggah` / `Memproses` / `Siap` / `Gagal`), progress bar, keterangan
  (PATCH, maks. 160 karakter), urutan ↑/↓ (`/move`), Hapus (boleh saat `processing`), Batalkan saat
  mengunggah. Video `ready` tanpa sampul memakai placeholder "▶ Sampul" (V4 mengisi `poster_url`).
- **Simpan/Create ditahan selama ada unggahan berjalan**: tombol submit di form diberi `disabled` +
  `aria-disabled`, ada penjaga event `submit`, `beforeunload` memperingatkan, dan pesan
  "Tunggu unggahan video selesai (N%)" tampil ([data-testid="video-busy"] dan `[data-video-busy-msg]`).
  Saat semua unggahan selesai (status `processing`), Simpan kembali aktif: video boleh disimpan
  sementara diproses. Selama ada yang `processing`, halaman mem-poll tiap 3 detik (edit:
  `$wire.videos()`, buat: `$wire.pendingVideos()`).
- Menyimpan form vendor tidak menyentuh baris video.

## Endpoint dan otorisasi

Semua di `routes/web.php` (sesi web → CSRF + `auth` + `admin` + `throttle:300,1`), kecuali `start`
ditambah rate limit `video-start:{userId}` 20/menit (429 + `Retry-After`). Middleware `admin`
(`App\Http\Middleware\EnsureAdmin`) mewajibkan `is_admin` true — aturan yang sama dengan
`User::canAccessPanel()` untuk panel Filament; pengunjung yang sudah masuk (akun tanpa kata sandi,
`is_admin` false) ditolak 403 JSON, tamu 401 JSON.

| Metode & path | Otorisasi |
|---|---|
| `POST /admin/videos/start` | admin login; payload wajib tepat satu dari `vendor_id` (exists) atau `upload_token` (uuid) |
| `POST /admin/videos/{video}/complete` | baris milik vendor (`vendor_id` terisi): admin mana pun; baris halaman buat (`vendor_id` null): `X-Upload-Token` harus sama dengan `upload_token` baris (403) |
| `POST /admin/videos/{video}/attach` | sama; 409 bila baris sudah milik vendor |
| `POST /admin/videos/{video}/abort` | sama; 409 bila status bukan `uploading` |
| `PATCH /admin/videos/{video}/caption` | sama |
| `POST /admin/videos/{video}/move` | sama |
| `DELETE /admin/videos/{video}` | sama; objek dihapus lewat disk `r2_private`; multipart berjalan dibatalkan dulu |

Tanpa login → 401 (JSON). Login sebagai pengunjung (bukan admin) → 403 (JSON), tanpa efek samping.
Semua admin boleh mengelola baris milik vendor mana pun (panel admin).

## CORS bucket R2 privat

Browser mengunggah `PUT` langsung ke `https://<account-id>.r2.cloudflarestorage.com/<R2_PRIVATE_BUCKET>/...`
dari origin panel admin. Pasang aturan CORS di bucket R2 privat (Cloudflare dashboard → R2 →
bucket → Settings → CORS Policy). `ETag` wajib di-expose agar JS bisa membacanya; hanya `PUT`
yang dibutuhkan. Ganti `https://kamalan.eventaries.cloud` dengan origin admin sebenarnya (tambahkan
origin staging/lokal bila perlu, mis. `http://localhost:8000`, satu origin per entri array):

```json
[
  {
    "AllowedOrigins": ["https://kamalan.eventaries.cloud"],
    "AllowedMethods": ["PUT"],
    "AllowedHeaders": ["Content-Type"],
    "ExposeHeaders": ["ETag"],
    "MaxAgeSeconds": 3600
  }
]
```

`Content-Type` adalah satu-satunya header yang dikirim `XMLHttpRequest` saat `PUT` bagian (browser
menambahkannya otomatis). `ExposeHeaders: ["ETag"]` wajib: tanpa itu `getResponseHeader('ETag')`
mengembalikan null dan unggahan gagal diselesaikan.

## Variabel lingkungan

Tidak ada variabel baru. `r2_private` memakai `R2_PRIVATE_*` (fallback ke `R2_*`); lihat
`.env.example`. `QUEUE_CONNECTION=database` di produksi, job video masuk antrean `video`.

## Batasan V2 (menyusul)

- V3: `ProcessVendorVideo::handle()` masih no-op (TODO V3): ffmpeg → 720p H.264, sampul, durasi,
  `key`/`poster_key`, status `ready`/`failed`. Antrean `video`.
- V4: rute pemutar/sampul bertanda tangan; `poster_url` masih null.
- Drag-and-drop urutan belum; sementara tombol ↑/↓.

## Uji

- `tests/Feature/VendorVideoUploadTest.php` — start (bagian 16 MB, kunci server, hanya PUT,
  MIME/ukuran/durasi, rate limit, batas 3 dengan transaksi+kunci), complete (urut bagian, idempoten,
  HeadObject, oversize, kegagalan S3), abort, otorisasi per baris & middleware web, alur buat
  (attach + afterCreate), caption, hapus, move, render halaman, akun pengunjung (non-admin) ditolak
  403 di semua endpoint tanpa baris/objek/S3 berubah. Klien S3 palsu (Mockery) — tanpa jaringan,
  tanpa bucket sungguhan.
- `tests/browser/vendor-video.mjs` — pemeriksaan Playwright (lihat kepala berkas): halaman edit (Simpan
  ditolak selama unggahan berjalan, aktif lagi saat `processing`; retry 503; caption; hapus saat
  processing; simpan form saat processing) dan halaman buat (`/attach` → processing → Create → video
  tertaut ke vendor baru). Jalankan satu perintah: `sh tests/browser/run-vendor-video.sh` (container
  `kamalan-php`, server PHP di 8023, stub S3 `tests/browser/fake-s3.mjs` di 9023, Playwright di host;
  semua dihentikan setelah selesai; `KEEP=1` untuk debugging).
