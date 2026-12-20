# Plan: video vendor V3 — pemrosesan job ffmpeg (720p MP4 + sampul)

Lanjutan V2 (unggah admin bertanda tangan, antrean `video`). Mengganti stub
`App\Jobs\ProcessVendorVideo` dengan job sungguhan: unduh `tmp_key` dari `r2_private` →
ffprobe → remux atau transcode H.264 ≤ 720p + AAC → sampul WebP → unggah keduanya → baris `ready`.
V4 (pemutar) belum ada.

## Alur `ProcessVendorVideo::handle()`

1. **Muat ulang baris** — `VendorVideo::find($id)`.
   - Baris tidak ada (dihapus): hapus objek yang tercatat di model (`tmp_key`, `key`, `poster_key`
     milik job lama) `deleteKeysQuietly`, lalu berhenti. Baris tidak pernah dibuat ulang.
   - Status bukan `processing` (mis. `uploading`, sudah `ready`/`failed`): log, berhenti; objeknya
     milik status itu dan tidak disentuh.
2. **Unduh `tmp_key`** — `readStream` chunk 1 MB → `fwrite` ke `storage/app/tmp/video-{uuid}/input`
   (tidak pernah dimuat utuh ke memori). Kunci tujuan selalu dipilih server:
   `videos/{vendor_id}/{uuid}.mp4` dan `videos/{vendor_id}/{uuid}.webp`.
3. **ffprobe** (`-v error -print_format json -show_format -show_streams <input>`) — stream
   `attached_pic` (sampul tertanam) diabaikan. Harus ada stream video dan durasi ≤
   `media.video.max_seconds` (180 dtk) + toleransi 0,5 dtk pembulatan kontainer. Kalau tidak →
   baris `failed` + alasan Indonesia, semua objek baris (termasuk `tmp_key`) dihapus, tanpa mengulang.
   Durasi, lebar, tinggi, pixel format, audio (codec + kanal) dicatat dari probe.
4. **ffmpeg** — jalur dipilih `VideoFfmpeg::needsTranscode()`:
   - **Remux** (`-c copy`) kalau H.264 4:2:0 (`yuv420p`/`yuvj420p`), audio AAC atau tanpa audio,
     dimensi sudah sesuai aturan ukuran (sisi terpendek ≤ 720, genap) dan ≤ 921 600 px (level 3.1 High).
     Hanya stream pertama `-map 0:v:0` (+ `-map 0:a:0` atau `-an`).
   - **Transcode** selain itu (HEVC/MOV dari iPhone, VP9, > 720p, audio non-AAC, dimensi ganjil,
     dsb.): `libx264 -preset veryfast -crf 23 -pix_fmt yuv420p -profile:v high -ac 1|2` + AAC
     `128k` (mono tetap 1 kanal, lainnya 2), `-threads 2 -filter_threads 2`.
   - **Sampul** — WebP (`libwebp`, `-quality 82`, satu bingkai) di `poster_seconds` = 1 dtk, atau
     detik 0 kalau durasi ≤ 1 dtk; lebar ≤ 1280 (tidak diperbesar, genap), tinggi ikut rasio;
     potret: sisi terpanjang juga ≤ 1280.
   - **Metadata dibuang** di semua jalur (`stripArgs`): `-map_metadata -1 -map_chapters -1
     -map_metadata:s -1 -map_metadata:g -1` (lokasi/`location`/`©xyz`, judul, komentar,
     `handler_name`, chapter tidak ikut ke hasil; tag `language=und` dan `handler_name` bawaan ffmpeg
     tetap ada).
   - Semua panggilan melalui Symfony `Process` dengan **daftar argumen** (tanpa shell, tanpa
     rangkaian string perintah); `nice -n 10` di depan biner ffmpeg kalau `nice` ada (dicari di
     `PATH`, `/usr/bin`, `/bin`; tidak ada → ffmpeg langsung).
5. **Unggah** MP4 (`video/mp4`) dan sampul (`image/webp`) ke `r2_private` secara streaming
   (`writeStream` dari handle berkas, `visibility=private`).
6. **Commit** dalam `DB::transaction` dengan `lockForUpdate()`: baris harus masih ada dan berstatus
   `processing`. Setelah **kedua** unggahan sukses: `key`, `poster_key`, `tmp_key = null`,
   `status = ready`, `error = null`, `duration_s = max(1, round(durasi probe))`, `width`/`height`
   = dimensi hasil akhir (ffprobe output), `bytes` = ukuran MP4 final. Kalau baris hilang/berubah
   selama job: tidak ada yang ditulis; objek yang sudah diunggah dihapus, `tmp_key` ikut dihapus
   kalau baris sudah tidak ada.
7. **Hapus `tmp_key`** setelah baris committed `ready` (gagal dihapus hanya di-log; video tetap ready).

`finally` selalu menghapus `storage/app/tmp/video-{uuid}` (input, output, sampul).

## Aturan ukuran (H = `media.video.height` = 720)

"720p" = **sisi terpendek ≤ 720** (video vendor kebanyakan direkam ponsel, sering potret):
sisi terpendek keluaran = `min(H, sisi terpendek sumber)` (tidak pernah > 720, tidak pernah
diperbesar); sisi terpanjang = `sisi terpanjang × sisi_terpendek_out / sisi_terpendek_sumber`,
dibulatkan ke genap ke bawah; keduanya genap (syarat yuv420p). Remux (`needsTranscode`) memakai
aturan yang sama: video dianggap "sudah ≤ 720p" kalau sisi terpendeknya ≤ 720 (dan keduanya genap).

| Sumber | Hasil |
|---|---|
| 1920×1080, 3840×2160 (16:9 lanskap) | 1280×720 |
| 1440×1080 (4:3) | 960×720 |
| 640×360 | tetap 640×360 (tidak diperbesar) |
| 1080×1920 (9:16 potret) | 720×1280 |
| 720×1280 (9:16 potret) | tetap 720×1280 (tidak diperbesar) |
| 1080×1350 (4:5 potret) | 720×900 |
| 1080×1080 (persegi) | 720×720 |
| 642×361 (ganjil) | 640×360 |

Filter: `scale={w}:{h}:flags=bicubic,setsar=1`. Sampul: lebar `min(1280, lebar sumber)` genap,
tinggi ikut rasio; untuk potret sisi terpanjang (tinggi) juga dibatasi 1280 (1080×1920 → 720×1280).

## Argumen ffmpeg/ffprobe

Prefix: `nice -n 10` (kalau tersedia). Biner dari `config('media.video.ffmpeg')` /
`config('media.video.ffprobe')` (default `/usr/bin/ffmpeg`, `/usr/bin/ffprobe`; `.env`:
`VIDEO_FFMPEG`, `VIDEO_FFPROBE`).

- **ffprobe**: `-v error -print_format json -show_format -show_streams <input>` (batas 120 dtk).
- **Remux**: `-nostdin -hide_banner -loglevel error -y -i <input> -map 0:v:0 (-map 0:a:0 | -an)
  -map_metadata -1 -map_chapters -1 -map_metadata:s -1 -map_metadata:g -1 -c copy -movflags
  +faststart -f mp4 <output.mp4>`
- **Transcode**: `-nostdin -hide_banner -loglevel error -y -threads 2 -filter_threads 2 -i <input>
  -map 0:v:0 (-map 0:a:0 | -an) -map_metadata -1 -map_chapters -1 -map_metadata:s -1
  -map_metadata:g -1 -vf scale={w}:{h}:flags=bicubic,setsar=1 -c:v libx264 -preset veryfast -crf 23
  -pix_fmt yuv420p -profile:v high [-c:a aac -b:a 128k -ac 1|2] -movflags +faststart -f mp4
  <output.mp4>`
- **Sampul**: `-nostdin -hide_banner -loglevel error -y -threads 2 -filter_threads 2 [-ss 1.000]
  -i <input> -map 0:v:0 -an -sn -dn -map_metadata -1 -map_chapters -1 -map_metadata:s -1
  -map_metadata:g -1 -vf scale={pw}:{ph}:flags=bicubic,setsar=1 -frames:v 1 -c:v libwebp -quality 82
  -f webp <poster.webp>` (`-ss 1.000` hanya kalau durasi > 1 dtk).

## Timeout, percobaan, kegagalan

- Job: antrean `video`, `$timeout = 1200`, `$tries = 3`, `$backoff = [30, 120]` (dari
  `media.video.job_timeout/job_tries/job_backoff`). Urutan:
  **1200 (job) < 1500 (`--timeout` kamalan-queue.service) < 1800 (`DB_QUEUE_RETRY_AFTER`)**.
  Batas per proses: ffmpeg 1080 dtk, ffprobe 120 dtk (Symfony Process membunuh proses).
- `WithoutOverlapping('vendor-video-{id}')` (`dontRelease`) mencegah dua job memproses baris sama.
- **Penolakan isi** (`VideoProcessingException`: bukan video, durasi lebih, ffmpeg menolak berkas,
  keluaran kosong, `tmp_key` kosong) → baris `failed` + pesan Indonesia, semua objek baris dihapus,
  job tidak melempar (tidak diulang).
- **Galat sistem** (ffmpeg timeout exit 124, R2/jaringan, gagal tulis temp, `tmp_key` hilang di R2)
  → dilempar supaya queue mengulang dengan backoff; objek yang terlanjur diunggah percobaan itu
  dihapus dari R2, `tmp_key` dipertahankan, baris tetap `processing`.
- `failed(Throwable)` (dipanggil worker setelah percobaan terakhir habis atau timeout):
  - `VideoProcessingException` → `failed` + pesan, objek dihapus.
  - Galat sistem → `failed` + `"Pemrosesan video gagal karena gangguan sistem. Coba unggah ulang
    videonya."`, `tmp_key` dipertahankan, detail (video_id, vendor_id, tmp_key, kelas, pesan)
    di-log; `failed(null)` (timeout/OOM) → `"Pemrosesan video gagal atau melewati batas waktu. Coba
    unggah ulang videonya."`.
  - Sisa unggahan yatim dari job yang dibunuh setelah mengunggah tapi sebelum commit (kunci hanya
    ada di memori job) dibersihkan, kecuali kunci milik baris lain. Baris yang sudah
    `ready`/`failed` tidak disentuh; baris yang sudah dihapus tidak dibuat ulang (objeknya
    dirapikan).

Pesan gagal yang tampil ke admin (`vendor_videos.error`):

- `File bukan video yang bisa diproses. Unggah file MP4, MOV, atau WebM.`
- `Durasi video lebih dari {max} detik. Potong videonya, lalu unggah ulang.`
- `Video gagal dikonversi ke 720p ({baris pertama stderr}). Coba unggah ulang dengan format MP4, MOV, atau WebM.`
- `Video gagal dikonversi ke 720p. Coba unggah ulang.` (keluaran kosong)
- `Sampul video gagal dibuat. Coba unggah ulang.`
- `Unggahan video tidak ditemukan. Coba unggah ulang.` (`tmp_key` kosong di baris)
- `Video tidak bisa diproses. Unggah ulang video dengan format MP4, MOV, atau WebM.` (cadangan)
- `Pemrosesan video gagal karena gangguan sistem. Coba unggah ulang videonya.`
- `Pemrosesan video gagal atau melewati batas waktu. Coba unggah ulang videonya.`

## Uji

- `tests/Feature/ProcessVendorVideoTest.php` — job dengan `Storage::fake('r2_private')` dan sampel
  kecil sungguhan yang dibuat ffmpeg saat tes (`tests/Support/VideoSamples.php`, testsrc 0,5–4 dtk):
  HEVC `.mov` 1080p → H.264 1280×720 + AAC + WebP + faststart; H.264 ≤ 720p remux (`-c copy`,
  dicek lewat `VideoFfmpeg::fake()`), dengan/tanpa audio; potret 1080×1920 → 720×1280 (+ sampul
  720×1280); video 0,5 dtk
  sampul bingkai pertama; durasi lebih (batas diturunkan & default 180 dtk, toleransi 0,5 dtk) dan
  bukan video → `failed` + pesan Indonesia + objek dihapus; metadata lokasi/judul/handler dibuang;
  baris dihapus sebelum/saat job (tidak dibuat ulang, unggahan + `tmp_key` dihapus); baris bukan
  `processing` dilewati; galat sistem saat unggah → lempar, `tmp_key` tetap, `failed()` menandai
  `failed` + log; timeout ffmpeg = galat sistem (`tests/Support/bin/sleep-ffmpeg.sh`); `failed()`
  dengan unggahan yatim. Tanpa ffmpeg/ffprobe di jalur config, tes yang butuh ffmpeg sungguhan
  di-skip dengan pesan jelas (`VideoSamples::requireFfmpeg()`).
- `tests/Feature/VideoFfmpegTest.php` — murni: jalur biner dari config/env, aturan
  `outputSize`/`needsTranscode`, daftar argumen remux/transcode/sampul/metadata, `nice -n 10`,
  perekam `fake()`.

Jalankan: `docker run --rm -e APP_URL=https://kamalan.eventaries.cloud -v "$PWD":/app -w /app
kamalan-php:latest sh -c 'apk add --no-cache nodejs ffmpeg >/dev/null && php artisan test'`.
